<?php
// public/pm/inventory/receive.php — บันทึกใบรับวัสดุเข้าคลัง Smart Receiving 2.0 (Multi-Warehouse, Multi-UOM, GS1/Barcode, Draft & 2-Step Review)
// กฎเหล็ก: ห้ามมีอักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'บันทึกใบรับเข้า';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.receipt.create');

require_once __DIR__ . '/_warehouse_bar.php';
require_once __DIR__ . '/../../../src/modules/inventory/receiving.php';
require_once __DIR__ . '/../../../src/modules/inventory/materials.php';
require_once __DIR__ . '/../../../src/modules/procurement/vendors.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';
require_once __DIR__ . '/../../../src/modules/shared/attachments.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * แปลงรูปแบบวันที่ไทย พ.ศ./ค.ศ. หรือ ดด/ปปปป (วันสิ้นเดือนอัตโนมัติ) ให้เป็น YYYY-MM-DD
 */
function rcvParseFlexibleDate(?string $raw): ?string
{
    $s = trim((string)$raw);
    if ($s === '') {
        return null;
    }
    // ISO YYYY-MM-DD (อาจเผลอคีย์ปี พ.ศ. เช่น 2570-06-30)
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $s, $m)) {
        $y = (int)$m[1];
        if ($y >= 2400) {
            $y -= 543;
        }
        $mo = (int)$m[2];
        $d  = (int)$m[3];
        if (checkdate($mo, $d, $y)) {
            return sprintf('%04d-%02d-%02d', $y, $mo, $d);
        }
        return $s;
    }
    // วว/ดด/ปปปป หรือ วว-ดด-ปปปป
    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})$/', $s, $m)) {
        $d  = (int)$m[1];
        $mo = (int)$m[2];
        $y  = (int)$m[3];
        if ($y < 100) {
            // 2 หลัก: ถ้า >= 60 มักเป็น พ.ศ. ย่อ (เช่น 70 = 2570 -> 2027), ถ้าน้อยกว่า 60 เป็น ค.ศ. ย่อ (เช่น 28 = 2028)
            $y = ($y >= 60) ? (2500 + $y - 543) : (2000 + $y);
        } elseif ($y >= 2400) {
            $y -= 543;
        }
        if (checkdate($mo, $d, $y)) {
            return sprintf('%04d-%02d-%02d', $y, $mo, $d);
        }
    }
    // ดด/ปปปป หรือ ดด/ปป -> วันสิ้นเดือนอัตโนมัติ (นิยมบนกล่องยา EXP 06/2028 หรือ 06/2571 หรือ 06/71)
    if (preg_match('/^(\d{1,2})[\/\-](\d{2,4})$/', $s, $m)) {
        $mo = (int)$m[1];
        $y  = (int)$m[2];
        if ($y < 100) {
            $y = ($y >= 60) ? (2500 + $y - 543) : (2000 + $y);
        } elseif ($y >= 2400) {
            $y -= 543;
        }
        if ($mo >= 1 && $mo <= 12 && $y >= 1900 && $y <= 2200) {
            $lastDay = (int)date('t', mktime(0, 0, 0, $mo, 1, $y));
            return sprintf('%04d-%02d-%02d', $y, $mo, $lastDay);
        }
    }
    return $s;
}

/**
 * แปลง YYYY-MM-DD เป็น วว/ดด/ปปปป (พ.ศ.) สำหรับแสดงในช่องกรอกวันหมดอายุแบบไทย
 */
function rcvFormatThaiInputDate(?string $ymd): string
{
    $s = trim((string)$ymd);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        return $s;
    }
    $yBe = (int)$m[1] + 543;
    return $m[3] . '/' . $m[2] . '/' . $yBe;
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$today  = date('Y-m-d');

// รายการคลังที่ผู้ใช้มีสิทธิ์รับของเข้า (Strict user_warehouses — ห้าม fallback แสดงทุกคลัง)
$receivableWarehouses = userAllowedWarehouses($userId, 'inventory.receipt.create');
$noWarehouseAccess    = empty($receivableWarehouses);
$receivableMap = [];
foreach ($receivableWarehouses as $rw) {
    $receivableMap[(int)$rw['id']] = $rw;
}

// ---------------------------------------------------------------------------
// AJAX endpoint: ดึงรายการวัสดุจากใบตรวจรับ (Inspection Pull)
// ---------------------------------------------------------------------------
if (isset($_GET['ajax']) && $_GET['ajax'] === 'inspection') {
    header('Content-Type: application/json; charset=UTF-8');
    if ($noWarehouseAccess) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'คุณยังไม่ได้รับมอบสิทธิ์รับเข้าประจำคลังวัสดุ'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $inspId = (int)($_GET['id'] ?? 0);
    try {
        $data = $inspId > 0 ? inspectionItemsForReceiving($inspId) : null;
        if ($data === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'message' => 'ไม่พบใบตรวจรับที่ระบุ'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode(['ok' => true, 'inspection' => $data], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('receive.php (ajax inspection): ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'ไม่สามารถดึงข้อมูลใบตรวจรับได้'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

$defaultWhId = 0;
if (!$noWarehouseAccess) {
    $candActive = (int)(activeWarehouseId($userId) ?? 0);
    if ($candActive > 0 && isset($receivableMap[$candActive])) {
        $defaultWhId = $candActive;
    } else {
        $defaultWhId = (int)$receivableWarehouses[0]['id'];
    }
    if (isset($_GET['warehouse_id']) && isset($receivableMap[(int)$_GET['warehouse_id']])) {
        $defaultWhId = (int)$_GET['warehouse_id'];
        setActiveWarehouse($defaultWhId);
    }
}

$draftId    = isset($_GET['draft_id']) ? (int)$_GET['draft_id'] : (isset($_POST['draft_id']) ? (int)$_POST['draft_id'] : 0);
$savedFlash = !empty($_GET['saved']) ? 'บันทึกร่างใบรับเข้าคลังเรียบร้อยแล้ว (ยังไม่ตัดสต็อกและยังไม่กินเลขที่เอกสาร สามารถแก้ไขต่อได้)' : null;
if (!empty($_SESSION['rcv_flash_ok'])) {
    $savedFlash = (string)$_SESSION['rcv_flash_ok'];
    unset($_SESSION['rcv_flash_ok']);
}

$error = null;

// ---------------------------------------------------------------------------
// POST: ลบร่างใบรับเข้า
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_draft') {
    $delId = (int)($_POST['delete_draft_id'] ?? 0);
    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } else {
        try {
            $dr = $delId > 0 ? receiptGet($delId) : null;
            if ($dr === null || ($dr['status'] ?? '') !== 'draft') {
                throw new InvalidArgumentException('ไม่พบร่างใบรับเข้าที่ต้องการลบ หรือถูกโพสต์ไปแล้ว');
            }
            if (!canOnWarehouse('inventory.receipt.create', (int)$dr['warehouse_id'], $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์ลบร่างใบรับเข้าของคลังนี้');
            }
            deleteReceiptDraft($delId, $userId);
            $_SESSION['rcv_flash_ok'] = 'ลบร่างใบรับเข้า #' . $delId . ' เรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/inventory/receive'));
            exit;
        } catch (PDOException $e) {
            error_log('receive.php (delete_draft): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('receive.php (delete_draft): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง';
        }
    }
}

// ---------------------------------------------------------------------------
// ค่าเริ่มต้นหัวเอกสาร & รายการ (หรือโหลดจาก ?draft_id= / ?inspection_id= / ?material_id=)
// ---------------------------------------------------------------------------
$header = [
    'warehouse_id'      => $defaultWhId,
    'receipt_date'      => $today,
    'vendor_id'         => '',
    'source'            => '',
    'contract_id'       => '',
    'inspection_id'     => '',
    'invoice_no'        => '',
    'delivery_note_no'  => '',
    'funding_source_id' => '',
    'vat_mode'          => 'none',
    'discount_amount'   => '0.00',
    'note'              => '',
];
$items = [];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($draftId > 0) {
        $loadedDraft = receiptGet($draftId);
        if ($loadedDraft === null) {
            $error = "ไม่พบร่างใบรับเข้ารหัส #{$draftId}";
            $draftId = 0;
        } elseif (($loadedDraft['status'] ?? 'posted') !== 'draft') {
            header('Location: ' . publicUrl('pm/inventory/receive_view?id=' . $draftId));
            exit;
        } elseif (!canOnWarehouse('inventory.receipt.create', (int)$loadedDraft['warehouse_id'], $userId)) {
            $error = 'คุณไม่มีสิทธิ์แก้ไขร่างใบรับเข้าของคลังนี้';
            $draftId = 0;
        } else {
            $header = [
                'warehouse_id'      => (int)$loadedDraft['warehouse_id'],
                'receipt_date'      => (string)$loadedDraft['receipt_date'],
                'vendor_id'         => $loadedDraft['vendor_id'] !== null ? (string)$loadedDraft['vendor_id'] : '',
                'source'            => (string)($loadedDraft['source'] ?? ''),
                'contract_id'       => $loadedDraft['contract_id'] !== null ? (string)$loadedDraft['contract_id'] : '',
                'inspection_id'     => $loadedDraft['inspection_id'] !== null ? (string)$loadedDraft['inspection_id'] : '',
                'invoice_no'        => (string)($loadedDraft['invoice_no'] ?? ''),
                'delivery_note_no'  => (string)($loadedDraft['delivery_note_no'] ?? ''),
                'funding_source_id' => $loadedDraft['funding_source_id'] !== null ? (string)$loadedDraft['funding_source_id'] : '',
                'vat_mode'          => (string)($loadedDraft['vat_mode'] ?? 'none'),
                'discount_amount'   => number_format((float)($loadedDraft['discount_amount'] ?? 0), 2, '.', ''),
                'note'              => (string)($loadedDraft['note'] ?? ''),
            ];
            setActiveWarehouse((int)$loadedDraft['warehouse_id']);
            foreach ($loadedDraft['items'] as $di) {
                $items[] = [
                    'material_id'        => (int)$di['material_id'],
                    'input_unit_id'      => $di['input_unit_id'] !== null ? (int)$di['input_unit_id'] : '',
                    'conversion_factor'  => (string)($di['conversion_factor'] ?? '1.0000'),
                    'input_qty'          => formatQty($di['input_qty'] ?? $di['qty']),
                    'pack_unit_cost'     => (string)($di['pack_unit_cost'] ?? $di['unit_cost']),
                    'lot_no'             => (string)($di['lot_no'] ?? ''),
                    'expiry_date'        => (string)($di['expiry_date'] ?? ''),
                    'inspection_item_id' => $di['inspection_item_id'] !== null ? (int)$di['inspection_item_id'] : '',
                    'is_quarantined'     => (int)($di['is_quarantined'] ?? 0),
                ];
            }
        }
    } elseif (!empty($_GET['inspection_id'])) {
        $pullId = (int)$_GET['inspection_id'];
        $pulled = $pullId > 0 ? inspectionItemsForReceiving($pullId) : null;
        if ($pulled !== null) {
            $header['inspection_id']    = (string)$pulled['id'];
            $header['contract_id']      = $pulled['contract_id'] !== null ? (string)$pulled['contract_id'] : '';
            $header['vendor_id']        = $pulled['vendor_id'] !== null ? (string)$pulled['vendor_id'] : '';
            $header['source']           = (string)($pulled['vendor_name'] ?? ('ตรวจรับ ' . ($pulled['doc_no'] ?? ('#' . $pullId))));
            $header['invoice_no']       = (string)($pulled['invoice_no'] ?? '');
            $header['delivery_note_no'] = (string)($pulled['delivery_note_no'] ?? '');
            $header['receipt_date']     = !empty($pulled['inspection_date']) ? (string)$pulled['inspection_date'] : $today;
            $header['note']             = 'ดึงรายการจากใบตรวจรับ ' . ($pulled['doc_no'] ?: ('#' . $pullId));

            // หากไม่ได้บังคับ warehouse_id ใน URL และรายการแรกมี primary_warehouse_id ที่ผู้ใช้มีสิทธิ์ ให้สลับไปคลังนั้นอัตโนมัติ
            if (empty($_GET['warehouse_id']) && !empty($pulled['items'][0]['primary_warehouse_id'])) {
                $candWh = (int)$pulled['items'][0]['primary_warehouse_id'];
                if (isset($receivableMap[$candWh])) {
                    $header['warehouse_id'] = $candWh;
                    setActiveWarehouse($candWh);
                }
            }
            $whQuarDefault = (int)($receivableMap[(int)$header['warehouse_id']]['default_quarantine_on_receive'] ?? 0);
            foreach ($pulled['items'] as $pi) {
                $items[] = [
                    'material_id'        => (int)$pi['material_id'],
                    'input_unit_id'      => $pi['unit_id'] !== null ? (int)$pi['unit_id'] : '',
                    'conversion_factor'  => '1.0000',
                    'input_qty'          => formatQty($pi['qty']),
                    'pack_unit_cost'     => (string)$pi['unit_cost'],
                    'lot_no'             => '',
                    'expiry_date'        => '',
                    'inspection_item_id' => (int)$pi['inspection_item_id'],
                    'is_quarantined'     => $whQuarDefault,
                ];
            }
        }
    } elseif (!empty($_GET['material_id'])) {
        $preMatId = (int)$_GET['material_id'];
        $preMat   = $preMatId > 0 ? materialGet($preMatId) : null;
        if ($preMat !== null && $preMat['deleted_at'] === null) {
            $whQuarDefault = (int)($receivableMap[(int)$header['warehouse_id']]['default_quarantine_on_receive'] ?? 0);
            $items[] = [
                'material_id'        => $preMatId,
                'input_unit_id'      => $preMat['unit_id'] !== null ? (int)$preMat['unit_id'] : '',
                'conversion_factor'  => '1.0000',
                'input_qty'          => '',
                'pack_unit_cost'     => (float)$preMat['default_price'] > 0 ? (string)$preMat['default_price'] : '',
                'lot_no'             => '',
                'expiry_date'        => '',
                'inspection_item_id' => '',
                'is_quarantined'     => $whQuarDefault,
            ];
        }
    }
}

// ---------------------------------------------------------------------------
// POST: บันทึกร่าง (save_draft) หรือ ยืนยันรับเข้าคลังจริง (post_receipt)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['save_draft', 'post_receipt'], true)) {
    $postAction = (string)$_POST['action'];
    $draftId    = (int)($_POST['draft_id'] ?? 0);

    $header = [
        'warehouse_id'      => (int)($_POST['warehouse_id'] ?? $defaultWhId),
        'receipt_date'      => rcvParseFlexibleDate((string)($_POST['receipt_date'] ?? '')) ?? trim((string)($_POST['receipt_date'] ?? '')),
        'vendor_id'         => trim((string)($_POST['vendor_id'] ?? '')),
        'source'            => trim((string)($_POST['source'] ?? '')),
        'contract_id'       => trim((string)($_POST['contract_id'] ?? '')),
        'inspection_id'     => trim((string)($_POST['inspection_id'] ?? '')),
        'invoice_no'        => trim((string)($_POST['invoice_no'] ?? '')),
        'delivery_note_no'  => trim((string)($_POST['delivery_note_no'] ?? '')),
        'funding_source_id' => trim((string)($_POST['funding_source_id'] ?? '')),
        'vat_mode'          => trim((string)($_POST['vat_mode'] ?? 'none')),
        'discount_amount'   => trim((string)($_POST['discount_amount'] ?? '0')),
        'note'              => trim((string)($_POST['note'] ?? '')),
    ];

    $rawMatIds   = is_array($_POST['material_id'] ?? null)        ? $_POST['material_id']        : [];
    $rawUnitIds  = is_array($_POST['input_unit_id'] ?? null)      ? $_POST['input_unit_id']      : [];
    $rawFactors  = is_array($_POST['conversion_factor'] ?? null)  ? $_POST['conversion_factor']  : [];
    $rawInQtys   = is_array($_POST['input_qty'] ?? null)          ? $_POST['input_qty']          : [];
    $rawPackCost = is_array($_POST['pack_unit_cost'] ?? null)     ? $_POST['pack_unit_cost']     : [];
    $rawLots     = is_array($_POST['lot_no'] ?? null)             ? $_POST['lot_no']             : [];
    $rawExps     = is_array($_POST['expiry_date'] ?? null)        ? $_POST['expiry_date']        : [];
    $rawInspIt   = is_array($_POST['inspection_item_id'] ?? null) ? $_POST['inspection_item_id'] : [];
    $rawQuar     = is_array($_POST['is_quarantined'] ?? null)     ? $_POST['is_quarantined']     : [];

    $rowCount = max(count($rawMatIds), count($rawInQtys), count($rawPackCost), count($rawLots), count($rawExps));
    $items = [];
    for ($i = 0; $i < $rowCount; $i++) {
        $mRaw = trim((string)($rawMatIds[$i] ?? ''));
        $qRaw = trim((string)($rawInQtys[$i] ?? ''));
        $cRaw = trim((string)($rawPackCost[$i] ?? ''));
        $lRaw = trim((string)($rawLots[$i] ?? ''));
        $eRaw = trim((string)($rawExps[$i] ?? ''));

        if ($mRaw === '' && $qRaw === '' && $cRaw === '' && $lRaw === '' && $eRaw === '') {
            continue;
        }
        $parsedExp = rcvParseFlexibleDate($eRaw);
        $items[] = [
            'material_id'        => (int)$mRaw,
            'input_unit_id'      => trim((string)($rawUnitIds[$i] ?? '')) !== '' ? (int)$rawUnitIds[$i] : null,
            'conversion_factor'  => trim((string)($rawFactors[$i] ?? '')) !== '' ? trim((string)$rawFactors[$i]) : '1.0000',
            'input_qty'          => $qRaw !== '' ? $qRaw : ($postAction === 'save_draft' ? '1' : ''),
            'pack_unit_cost'     => $cRaw !== '' ? $cRaw : ($postAction === 'save_draft' ? '0' : ''),
            'lot_no'             => $lRaw !== '' ? $lRaw : null,
            'expiry_date'        => ($parsedExp !== null && $parsedExp !== '') ? $parsedExp : null,
            'inspection_item_id' => trim((string)($rawInspIt[$i] ?? '')) !== '' ? (int)$rawInspIt[$i] : null,
            'is_quarantined'     => !empty($rawQuar[$i]) ? 1 : 0,
        ];
    }

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } elseif (!canOnWarehouse('inventory.receipt.create', (int)$header['warehouse_id'], $userId)) {
        $error = 'คุณไม่มีสิทธิ์บันทึกรับวัสดุเข้าคลังที่เลือก';
    } else {
        try {
            setActiveWarehouse((int)$header['warehouse_id']);
            if ($postAction === 'save_draft') {
                $savedId = saveReceiptDraft($header, $items, $userId, $draftId > 0 ? $draftId : null);
                if (isset($_FILES['attachment']) && (int)($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    attachFile('stock_receipt', $savedId, $_FILES['attachment'], $userId);
                }
                header('Location: ' . publicUrl('pm/inventory/receive?draft_id=' . $savedId . '&saved=1'));
                exit;
            } else {
                if ($draftId > 0) {
                    saveReceiptDraft($header, $items, $userId, $draftId);
                    $receiptId = postReceiptDraft($draftId, $userId);
                } else {
                    $receiptId = receiveStock($header, $items, $userId);
                }
                if (isset($_FILES['attachment']) && (int)($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    attachFile('stock_receipt', $receiptId, $_FILES['attachment'], $userId);
                }
                header('Location: ' . publicUrl('pm/inventory/receive_view?id=' . $receiptId));
                exit;
            }
        } catch (PDOException $e) {
            error_log('receive.php: ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('receive.php: ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
}

// ---------------------------------------------------------------------------
// โหลดข้อมูลอ้างอิงสำหรับ Client-Side Spreadsheet & Comboboxes
// ---------------------------------------------------------------------------
$fundingSources      = masterList('funding_sources', true);
$allUnits            = masterList('units', true);
$unitMap             = array_column($allUnits, 'name_th', 'id');
$vendors             = vendorList(['active_only' => true]);
$savedDrafts         = receiptDraftList(null);
$unpulledInspections = unpulledInspectionsForReceiving(null);

// กรองเฉพาะใบร่างในคลังที่ผู้ใช้มีสิทธิ์รับเข้า
$savedDrafts = array_values(array_filter($savedDrafts, fn($d) => isset($receivableMap[(int)$d['warehouse_id']])));

// โหลดรายการวัสดุ + ยอดคงเหลือรายคลัง + หน่วยบรรจุ (Multi-UOM) + ราคาล็อตล่าสุดใน query ชุดเดียว (ไม่ N+1)
$rawMaterials = materialList(['is_active' => true]);

$packUnitsByMat = [];
try {
    $muRows = $pdo->query(
        "SELECT mu.*, u.name_th AS unit_name
         FROM `material_units` mu
         JOIN `units` u ON u.id = mu.unit_id
         ORDER BY mu.conversion_factor ASC, mu.id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($muRows as $mu) {
        $mid = (int)$mu['material_id'];
        $packUnitsByMat[$mid][] = [
            'unit_id'            => (int)$mu['unit_id'],
            'unit_name'          => (string)$mu['unit_name'],
            'conversion_factor'  => (float)$mu['conversion_factor'],
            'factor_str'         => (string)$mu['conversion_factor'],
            'barcode'            => (string)($mu['barcode'] ?? ''),
            'last_pack_cost'     => $mu['last_pack_cost'] !== null ? (float)$mu['last_pack_cost'] : null,
            'is_default_receive' => (int)$mu['is_default_receive'] === 1,
        ];
    }
} catch (Throwable $e) {
    // fallback empty
}

$whStockByMat = [];
try {
    $wmRows = $pdo->query("SELECT warehouse_id, material_id, qty_on_hand FROM `warehouse_materials` WHERE qty_on_hand <> 0")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($wmRows as $wm) {
        $whStockByMat[(int)$wm['material_id']][(int)$wm['warehouse_id']] = (float)$wm['qty_on_hand'];
    }
} catch (Throwable $e) {
    // fallback empty
}

$lastLotCostByMat = [];
try {
    $lcRows = $pdo->query(
        "SELECT ml.material_id, ml.unit_cost
         FROM `material_lots` ml
         JOIN (SELECT material_id, MAX(id) AS max_id FROM `material_lots` WHERE unit_cost > 0 GROUP BY material_id) latest
           ON latest.max_id = ml.id"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($lcRows as $lc) {
        $lastLotCostByMat[(int)$lc['material_id']] = (float)$lc['unit_cost'];
    }
} catch (Throwable $e) {
    // fallback empty
}

$materialsJs = [];
foreach ($rawMaterials as $m) {
    $mid = (int)$m['id'];
    $baseUnitId = $m['unit_id'] !== null ? (int)$m['unit_id'] : 0;
    $baseUnitName = $baseUnitId > 0 ? ($unitMap[$baseUnitId] ?? 'หน่วย') : 'หน่วย';
    $lastCost = $lastLotCostByMat[$mid] ?? ((float)$m['default_price'] > 0 ? (float)$m['default_price'] : 0.0);

    $materialsJs[] = [
        'id'           => $mid,
        'code'         => (string)$m['code'],
        'barcode'      => (string)($m['barcode'] ?? ''),
        'name'         => (string)$m['name'],
        'generic_name' => (string)($m['generic_name'] ?? ''),
        'strength'     => (string)($m['strength'] ?? ''),
        'category_id'  => $m['category_id'] !== null ? (int)$m['category_id'] : 0,
        'primary_wh'   => $m['primary_warehouse_id'] !== null ? (int)$m['primary_warehouse_id'] : 1,
        'base_unit_id' => $baseUnitId,
        'base_unit'    => $baseUnitName,
        'default_cost' => (float)$m['default_price'],
        'last_cost'    => $lastCost,
        'storage_temp' => (string)($m['storage_temp'] ?? ''),
        'ven_class'    => (string)($m['ven_class'] ?? ''),
        'high_alert'   => (int)($m['is_high_alert'] ?? 0) === 1,
        'narcotic'     => (int)($m['is_narcotic'] ?? 0) === 1,
        'req_lot_qc'   => (int)($m['require_lot_qc'] ?? 0) === 1,
        'wh_stock'     => $whStockByMat[$mid] ?? new stdClass(),
        'pack_units'   => $packUnitsByMat[$mid] ?? [],
    ];
}

$warehousesJs = [];
foreach ($receivableWarehouses as $rw) {
    $warehousesJs[(int)$rw['id']] = [
        'id'                => (int)$rw['id'],
        'code'              => (string)$rw['code'],
        'name_th'           => (string)$rw['name_th'],
        'profile_type'      => (string)$rw['profile_type'],
        'profile_label'     => whProfileLabel($rw['profile_type']),
        'icon'              => (string)($rw['icon'] ?: 'fa-solid fa-warehouse'),
        'require_lot'       => (int)$rw['require_lot_no'] === 1,
        'require_expiry'    => (int)$rw['require_expiry_date'] === 1,
        'auto_quarantine'   => (int)$rw['default_quarantine_on_receive'] === 1,
        'warn_critical'     => (int)($rw['expiry_warn_days_critical'] ?? 30),
        'warn_days'         => (int)($rw['expiry_warn_days_warn'] ?? 90),
        'category_ids'      => $rw['category_ids'] ?? [],
    ];
}

$vendorsJs = array_map(fn($v) => [
    'id'     => (int)$v['id'],
    'code'   => (string)$v['vendor_code'],
    'name'   => (string)$v['name'],
    'tax_id' => (string)($v['tax_id'] ?? ''),
], $vendors);

$unitsJs = array_map(fn($u) => [
    'id'   => (int)$u['id'],
    'name' => (string)$u['name_th'],
], $allUnits);

$docNoPreview = null;
try {
    $docNoPreview = peekDocNo('rcv');
} catch (Throwable $e) {
    error_log('receive.php (peekDocNo): ' . $e->getMessage());
}

$displayItems = $items;
if (empty($displayItems)) {
    $whQuarDefault = (int)($receivableMap[(int)$header['warehouse_id']]['default_quarantine_on_receive'] ?? 0);
    $displayItems = [[
        'material_id'        => '',
        'input_unit_id'      => '',
        'conversion_factor'  => '1.0000',
        'input_qty'          => '',
        'pack_unit_cost'     => '',
        'lot_no'             => '',
        'expiry_date'        => '',
        'inspection_item_id' => '',
        'is_quarantined'     => $whQuarDefault,
    ]];
}

// แปลง expiry_date เป็นข้อความแสดงผล พ.ศ. สำหรับ initial render
foreach ($displayItems as &$dit) {
    $dit['expiry_display'] = !empty($dit['expiry_date']) ? rcvFormatThaiInputDate((string)$dit['expiry_date']) : '';
}
unset($dit);

$existingAttachments = ($draftId > 0) ? listAttachments('stock_receipt', $draftId) : [];

include __DIR__ . '/../../../src/header.php';
?>
<script src="assets/js/html5-qrcode.min.js?v=<?php echo file_exists(__DIR__ . '/../../assets/js/html5-qrcode.min.js') ? filemtime(__DIR__ . '/../../assets/js/html5-qrcode.min.js') : '1'; ?>"></script>
<style>
    .rcv-combo-wrap { position: relative; }
    .rcv-combo-pop {
        position: fixed;
        z-index: 9999;
        min-width: 320px;
        max-height: 288px;
        overflow-y: auto;
        background: var(--surface);
        border: 1px solid var(--card-border);
        border-radius: 12px;
        box-shadow: var(--shadow-hover);
        padding: 4px;
    }
    .rcv-combo-opt {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 10px;
        padding: 8px 10px;
        border-radius: 8px;
        cursor: pointer;
        font-size: 13px;
    }
    .rcv-combo-opt:hover, .rcv-combo-opt.is-active {
        background: var(--sunken);
    }
    .rcv-grid-table {
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
    }
    .rcv-grid-table thead th {
        padding: 10px 10px;
        background: var(--sunken);
        border-bottom: 1px solid var(--border);
        font-size: 12px;
        font-weight: 700;
        color: var(--ink-subtle);
        white-space: nowrap;
        text-align: left;
    }
    .rcv-grid-table tbody td {
        padding: 10px 8px;
        border-bottom: 1px solid var(--border);
        vertical-align: top;
    }
    .rcv-grid-table tbody tr:hover {
        background: color-mix(in srgb, var(--from) 4%, transparent);
    }
    /* โหมดการ์ดสำหรับจอมือถือหรือเมื่อผู้ใช้สลับเป็นโหมดการ์ด */
    .rcv-card-mode #rcvGridWrap {
        padding: 12px 14px;
        overflow-x: visible;
    }
    .rcv-card-mode .rcv-grid-table thead { display: none; }
    .rcv-card-mode .rcv-grid-table,
    .rcv-card-mode .rcv-grid-table tbody {
        display: block;
        min-width: 0 !important;
        width: 100% !important;
        max-width: 100% !important;
    }
    .rcv-card-mode .rcv-grid-table tbody tr {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
        padding: 14px;
        margin-bottom: 12px;
        border: 1px solid var(--card-border);
        border-radius: 14px;
        background: var(--sunken);
        min-width: 0;
        width: 100%;
        box-sizing: border-box;
    }
    .rcv-card-mode .rcv-grid-table tbody td {
        padding: 0;
        border-bottom: 0;
        min-width: 0;
    }
    .rcv-card-mode .rcv-grid-table tbody td.rcv-col-mat { grid-column: span 2; }
    @media (max-width: 420px) {
        .rcv-card-mode .rcv-grid-table tbody tr {
            grid-template-columns: minmax(0, 1fr);
        }
        .rcv-card-mode .rcv-grid-table tbody td.rcv-col-mat {
            grid-column: span 1;
        }
    }
    .rcv-cell-label {
        display: none;
        font-size: 11.5px;
        font-weight: 600;
        color: var(--ink-subtle);
        margin-bottom: 4px;
    }
    .rcv-card-mode .rcv-cell-label { display: block; }
    .rcv-input-err {
        border-color: var(--danger-bg) !important;
        box-shadow: 0 0 0 3px color-mix(in srgb, var(--danger-bg) 16%, transparent) !important;
    }
</style>

<div class="pm-th space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
        ['label' => $draftId > 0 ? ('แก้ไขร่างใบรับเข้า #' . $draftId) : 'บันทึกใบรับเข้า'],
    ]); ?>

    <!-- ============= HEADER BAR ============= -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-xl font-bold fl-t-strong tracking-tight">
                    <?php echo $draftId > 0 ? ('แก้ไขร่างใบรับเข้า #' . (int)$draftId) : 'บันทึกใบรับวัสดุเข้าคลัง'; ?>
                </h2>
                <?php if ($draftId > 0): ?>
                    <span class="fl-status fl-tone-warn"><i class="fa-solid fa-file-pen"></i> สถานะร่าง — ยังไม่ตัดสต็อก</span>
                <?php endif; ?>
            </div>
            <p class="text-sm fl-t-sub mt-0.5">
                รองรับแยกคลัง แปลงหน่วยแพ็ค/กล่อง สแกนบาร์โค้ด GS1-128 บันทึกร่างพักงาน และตรวจสอบตารางสรุปก่อนโพสต์ลงบัญชีเดินสะพัด
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <?php if (!$noWarehouseAccess && !empty($unpulledInspections)): ?>
            <button type="button" onclick="document.getElementById('rcvInspectModal').showModal()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-file-import fl-t-brand"></i>
                ดึงจากใบตรวจรับ (<span class="pm-num"><?php echo count($unpulledInspections); ?></span>)
            </button>
            <?php endif; ?>
            <?php if (!$noWarehouseAccess && !empty($savedDrafts)): ?>
            <button type="button" onclick="document.getElementById('rcvDraftsModal').showModal()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-folder-open" style="color: var(--warn-soft-ink);"></i>
                ใบร่างค้างไว้ (<span class="pm-num"><?php echo count($savedDrafts); ?></span>)
            </button>
            <?php endif; ?>
            <?php if (!$noWarehouseAccess && $docNoPreview !== null): ?>
            <span class="fl-status fl-tone-info" title="เลขจริงจะออกเมื่อกดยืนยันโพสต์รับเข้าคลังเท่านั้น">
                <i class="fa-solid fa-hashtag"></i> เลขตัวอย่าง: <span class="pm-num"><?php echo h($docNoPreview); ?></span>
            </span>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl(can('inventory.material.view') ? 'pm/inventory/index' : 'pm/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับ
            </a>
        </div>
    </div>

    <?php if ($savedFlash !== null): ?>
        <?php echo renderFlash('ok', $savedFlash); ?>
    <?php endif; ?>
    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <?php if ($noWarehouseAccess): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-warehouse"></i>
            <b>ยังไม่ได้รับมอบสิทธิ์ประจำคลังวัสดุ</b>
            <p>บัญชีของคุณยังไม่ได้รับมอบหมายสิทธิ์รับวัสดุเข้าคลังใด กรุณาติดต่อหัวหน้าพัสดุหรือผู้ดูแลระบบเพื่อกำหนดสิทธิ์ประจำคลัง</p>
        </div>
    </section>
    <?php else: ?>
    <!-- ============= DYNAMIC WAREHOUSE RULE BANNER ============= -->
    <div id="rcvWarehouseBanner" class="fl-box" style="border-left: 4px solid var(--from);">
        <div class="px-4 py-3 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
            <div class="flex items-center gap-3">
                <div class="fl-tile fl-tone-brand" style="width: 38px; height: 38px;">
                    <i id="rcvWhIcon" class="fa-solid fa-warehouse"></i>
                </div>
                <div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="text-xs font-semibold fl-t-sub">กำลังรับวัสดุเข้าคลัง:</span>
                        <strong id="rcvWhTitle" class="text-sm font-bold fl-t-strong">-</strong>
                        <span id="rcvWhProfileBadge" class="fl-status fl-tone-brand">-</span>
                    </div>
                    <div id="rcvWhRulePills" class="flex flex-wrap items-center gap-1.5 mt-1"></div>
                </div>
            </div>
            <?php if ($draftId > 0): ?>
            <form method="POST" action="<?php echo h(publicUrl('pm/inventory/receive')); ?>" id="rcvDeleteDraftForm" class="shrink-0">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="delete_draft">
                <input type="hidden" name="delete_draft_id" value="<?php echo (int)$draftId; ?>">
                <button type="submit" class="cc-btn cc-btn-danger cc-btn-sm">
                    <i class="fa-solid fa-trash"></i> ลบร่างนี้
                </button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============= MAIN RECEIVING FORM ============= -->
    <form method="POST" id="rcvForm" enctype="multipart/form-data"
          action="<?php echo h(publicUrl('pm/inventory/receive' . ($draftId > 0 ? '?draft_id=' . $draftId : ''))); ?>"
          class="space-y-5">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" id="rcvFormAction" value="post_receipt">
        <input type="hidden" name="draft_id" value="<?php echo (int)$draftId; ?>">
        <input type="hidden" name="contract_id" id="f_contract_id" value="<?php echo h((string)$header['contract_id']); ?>">
        <input type="hidden" name="inspection_id" id="f_inspection_id" value="<?php echo h((string)$header['inspection_id']); ?>">

        <!-- ============= SECTION 1: ข้อมูลหัวเอกสารอัจฉริยะ ============= -->
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-file-invoice fl-t-brand"></i> ข้อมูลหัวเอกสารใบรับเข้า</h3>
                <?php if (!empty($header['inspection_id'])): ?>
                <span class="fl-status fl-tone-ok" id="rcvLinkedInspBadge">
                    <i class="fa-solid fa-link"></i> เชื่อมใบตรวจรับ #<?php echo h((string)$header['inspection_id']); ?>
                </span>
                <?php else: ?>
                <span class="fl-status fl-tone-ok hidden" id="rcvLinkedInspBadge"></span>
                <?php endif; ?>
            </div>
            <div class="fl-box-body grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="fl-field">
                    <label for="f_warehouse_id" class="cc-label">คลังวัสดุที่รับเข้า <span class="text-rose-500">*</span></label>
                    <select id="f_warehouse_id" name="warehouse_id" required class="cc-select">
                        <?php foreach ($receivableWarehouses as $rw): ?>
                        <option value="<?php echo (int)$rw['id']; ?>" <?php echo ((int)$header['warehouse_id'] === (int)$rw['id']) ? 'selected' : ''; ?>>
                            <?php echo h($rw['code'] . ' — ' . $rw['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="fl-field">
                    <label for="f_receipt_date" class="cc-label">วันที่รับเข้า <span class="text-rose-500">*</span></label>
                    <input type="date" id="f_receipt_date" name="receipt_date" required
                           value="<?php echo h($header['receipt_date']); ?>" class="cc-input pm-num">
                    <span id="rcvThaiReceiptDateHint" class="text-[11px] fl-t-brand font-semibold"></span>
                </div>

                <div class="fl-field lg:col-span-2">
                    <label for="f_vendor_search" class="cc-label">ผู้ขาย / แหล่งที่มา (ค้นหาทะเบียนผู้ขาย หรือพิมพ์ชื่อหน่วยงาน/บริจาค)</label>
                    <div class="rcv-combo-wrap">
                        <div class="relative">
                            <input type="text" id="f_vendor_search" name="source" maxlength="150" autocomplete="off"
                                   value="<?php echo h($header['source']); ?>"
                                   placeholder="พิมพ์ชื่อบริษัทผู้ขาย เลขผู้เสียภาษี หรือแหล่งที่มา..."
                                   class="cc-input pr-9">
                            <button type="button" id="rcvVendorClearBtn" class=" absolute right-2 top-1/2 -translate-y-1/2 text-xs fl-t-sub hover:fl-t-strong <?php echo $header['vendor_id'] !== '' ? '' : 'hidden'; ?>" title="ล้างผู้ขายที่เลือก">
                                <i class="fa-solid fa-circle-xmark"></i>
                            </button>
                        </div>
                        <input type="hidden" id="f_vendor_id" name="vendor_id" value="<?php echo h((string)$header['vendor_id']); ?>">
                        <div id="rcvVendorPop" class="rcv-combo-pop hidden"></div>
                    </div>
                    <span id="rcvVendorHint" class="text-[11px] fl-t-sub">
                        <?php if ($header['vendor_id'] !== ''): ?>
                            <i class="fa-solid fa-building-circle-check fl-t-brand"></i> ผูกกับทะเบียนผู้ขายรหัส #<?php echo h((string)$header['vendor_id']); ?>
                        <?php else: ?>
                            เลือกจากรายการเพื่อผูกทะเบียนผู้ขาย หรือพิมพ์ข้อความอิสระกรณีรับโอน/รับบริจาค
                        <?php endif; ?>
                    </span>
                </div>

                <div class="fl-field">
                    <label for="f_delivery_note_no" class="cc-label">เลขที่ใบส่งของ</label>
                    <input type="text" id="f_delivery_note_no" name="delivery_note_no" maxlength="100"
                           value="<?php echo h($header['delivery_note_no']); ?>" placeholder="เช่น DN-2569-0041" class="cc-input">
                </div>

                <div class="fl-field">
                    <label for="f_invoice_no" class="cc-label">เลขที่ใบกำกับภาษี / ใบเสร็จ</label>
                    <input type="text" id="f_invoice_no" name="invoice_no" maxlength="100"
                           value="<?php echo h($header['invoice_no']); ?>" placeholder="เช่น INV-88412" class="cc-input">
                </div>

                <div class="fl-field">
                    <label for="f_funding_source_id" class="cc-label">แหล่งเงินงบประมาณ</label>
                    <select id="f_funding_source_id" name="funding_source_id" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <?php foreach ($fundingSources as $fs): ?>
                        <option value="<?php echo (int)$fs['id']; ?>" <?php echo ((string)$header['funding_source_id'] === (string)$fs['id']) ? 'selected' : ''; ?>>
                            <?php echo h($fs['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="fl-field">
                    <label for="f_note" class="cc-label">หมายเหตุหัวเอกสาร</label>
                    <input type="text" id="f_note" name="note" maxlength="500"
                           value="<?php echo h($header['note']); ?>" placeholder="อ้างอิง PO / เงื่อนไขเพิ่มเติม" class="cc-input">
                </div>
            </div>
        </section>

        <!-- ============= SECTION 2: รายการวัสดุที่รับเข้า (FAST SPREADSHEET + BARCODE + MULTI-UOM) ============= -->
        <section class="fl-box" id="rcvItemsBox">
            <div class="fl-box-head">
                <div class="flex flex-wrap items-center gap-2.5">
                    <h3><i class="fa-solid fa-boxes-packing fl-t-brand"></i> รายการวัสดุที่รับเข้า</h3>
                    <span class="fl-status fl-tone-neutral pm-num"><span id="rcvRowCountBadge">1</span> แถว</span>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <div class="fl-segmented" role="group" aria-label="สลับรูปแบบตาราง">
                        <button type="button" id="rcvModeTableBtn" class="fl-on" onclick="rcvSetLayoutMode('table')">
                            <i class="fa-solid fa-table-list"></i> ตารางเร็ว
                        </button>
                        <button type="button" id="rcvModeCardBtn" onclick="rcvSetLayoutMode('card')">
                            <i class="fa-solid fa-grip"></i> การ์ดละเอียด
                        </button>
                    </div>
                    <button type="button" onclick="rcvAddBlankRows(1)" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-plus"></i> เพิ่มแถว
                    </button>
                    <button type="button" onclick="rcvAddBlankRows(5)" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-layer-group"></i> +5 แถว
                    </button>
                </div>
            </div>

            <!-- QUICK-ADD & BARCODE / GS1-128 SCAN BAR -->
            <div class="px-4 py-3 fl-bg-sunken border-b fl-bd flex flex-col md:flex-row md:items-center gap-2.5">
                <div class="flex-1 rcv-combo-wrap">
                    <div class="relative">
                        <i class="fa-solid fa-barcode absolute left-3 top-1/2 -translate-y-1/2 fl-t-brand"></i>
                        <input type="text" id="rcvQuickScanInput" autocomplete="off"
                               placeholder="สแกนบาร์โค้ด / GS1-128 หรือพิมพ์รหัส-ชื่อวัสดุ-ชื่อสามัญทางยาเพื่อเพิ่มลงตารางทันที (กด F2)..."
                               class="cc-input pl-9 pr-16">
                        <kbd class="hidden sm:inline-block absolute right-3 top-1/2 -translate-y-1/2 px-1.5 py-0.5 rounded text-[10px] font-semibold border fl-bd" style="background: var(--surface);">F2</kbd>
                    </div>
                    <div id="rcvQuickScanPop" class="rcv-combo-pop hidden"></div>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <button type="button" id="rcvCameraScanBtn" onclick="rcvOpenCameraScanner()" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-camera fl-t-brand"></i> สแกนด้วยกล้อง
                    </button>
                </div>
            </div>

            <!-- SPREADSHEET TABLE -->
            <div class="fl-table-wrap" id="rcvGridWrap">
                <table class="rcv-grid-table min-w-[1040px]" id="rcvGridTable">
                    <thead>
                        <tr>
                            <th style="width: 36px;">#</th>
                            <th style="min-width: 260px;">วัสดุ / เวชภัณฑ์ <span class="text-rose-500">*</span></th>
                            <th style="width: 165px;">หน่วยที่รับ (Pack/Base)</th>
                            <th style="width: 115px;" class="text-right">จำนวนที่รับ <span class="text-rose-500">*</span></th>
                            <th style="width: 140px;" class="text-right">ราคา/หน่วยรับ (บาท) <span class="text-rose-500">*</span></th>
                            <th style="width: 145px;">เลขล็อต <span id="rcvThLotReq" class="text-rose-500 hidden">*</span></th>
                            <th style="width: 175px;">วันหมดอายุ (พ.ศ.) <span id="rcvThExpReq" class="text-rose-500 hidden">*</span></th>
                            <th style="width: 125px;" class="text-right">รวมเป็นเงิน</th>
                            <th style="width: 78px;" class="text-right">จัดการ</th>
                        </tr>
                    </thead>
                    <tbody id="rcvRowsBody"></tbody>
                </table>
            </div>

            <!-- FOOTER: แนบไฟล์บิล + VAT / ส่วนลด + ยอดสุทธิ -->
            <div class="p-4 fl-bg-sunken border-t fl-bd grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
                <div class="lg:col-span-6 space-y-2">
                    <label for="f_attachment" class="cc-label">
                        <i class="fa-solid fa-paperclip fl-t-brand"></i>
                        แนบไฟล์ใบส่งของ / ใบกำกับภาษี / ใบรับรอง COA (ไม่บังคับ — แนบเพิ่มภายหลังได้)
                    </label>
                    <input type="file" id="f_attachment" name="attachment"
                           accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx"
                           class="block w-full text-xs fl-t file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold">
                    <?php if (!empty($existingAttachments)): ?>
                        <div class="text-xs fl-t-sub flex flex-wrap items-center gap-2 pt-1">
                            <span>ไฟล์แนบแล้วในร่างนี้:</span>
                            <?php foreach ($existingAttachments as $ea): ?>
                                <a href="<?php echo h(publicUrl('pm/attachment?id=' . (int)$ea['id'])); ?>" target="_blank" class="fl-status fl-tone-info hover:underline">
                                    <i class="fa-solid fa-file-lines"></i> <?php echo h($ea['original_name']); ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="lg:col-span-6 space-y-3">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="fl-field">
                            <label for="f_vat_mode" class="cc-label">รูปแบบภาษีมูลค่าเพิ่ม (VAT 7%)</label>
                            <select id="f_vat_mode" name="vat_mode" class="cc-select">
                                <option value="none" <?php echo $header['vat_mode'] === 'none' ? 'selected' : ''; ?>>ไม่มี VAT / ยกเว้น VAT</option>
                                <option value="included" <?php echo $header['vat_mode'] === 'included' ? 'selected' : ''; ?>>ราคารวม VAT 7% แล้ว (Incl. VAT)</option>
                                <option value="excluded" <?php echo $header['vat_mode'] === 'excluded' ? 'selected' : ''; ?>>ราคาแยก VAT +7% ท้ายบิล (Excl. VAT)</option>
                            </select>
                        </div>
                        <div class="fl-field">
                            <label for="f_discount_amount" class="cc-label">ส่วนลดท้ายบิล (บาท)</label>
                            <input type="number" id="f_discount_amount" name="discount_amount" step="0.01" min="0"
                                   value="<?php echo h((string)$header['discount_amount']); ?>" class="cc-input pm-num-r">
                        </div>
                    </div>

                    <div class="p-3 rounded-xl border fl-bd space-y-1.5 text-sm" style="background: var(--surface);">
                        <div class="flex justify-between fl-t-sub text-xs">
                            <span>รวมมูลค่าตามรายการ (<span id="rcvSumUnitsText" class="pm-num">0</span> หน่วยย่อยเข้าคลัง)</span>
                            <span class="pm-num"><span id="rcvSubtotalText">0.00</span> บาท</span>
                        </div>
                        <div class="flex justify-between fl-t-sub text-xs" id="rcvDiscountRow" style="display:none;">
                            <span>หักส่วนลดท้ายบิล</span>
                            <span class="pm-num" style="color: var(--danger-soft-ink);">-<span id="rcvDiscountText">0.00</span> บาท</span>
                        </div>
                        <div class="flex justify-between fl-t-sub text-xs" id="rcvVatRow" style="display:none;">
                            <span id="rcvVatLabel">ภาษีมูลค่าเพิ่ม 7%</span>
                            <span class="pm-num"><span id="rcvVatText">0.00</span> บาท</span>
                        </div>
                        <div class="pt-1.5 border-t fl-bd flex justify-between items-baseline">
                            <span class="font-bold fl-t-strong">ยอดสุทธิทั้งสิ้น</span>
                            <span class="text-lg font-extrabold fl-t-strong pm-num"><span id="rcvGrandTotal">0.00</span> บาท</span>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ============= ACTION BUTTONS (บันทึกร่าง vs ตรวจสอบก่อนยืนยันรับเข้าคลัง) ============= -->
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2.5">
                <button type="button" id="rcvSaveDraftBtn" onclick="rcvSubmitAsDraft()" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-floppy-disk fl-t-brand"></i>
                    <span id="rcvSaveDraftLabel">บันทึกร่าง (พักงาน / แก้ไขต่อได้)</span>
                </button>
                <a href="<?php echo h(publicUrl(can('inventory.material.view') ? 'pm/inventory/index' : 'pm/index')); ?>" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-xmark"></i> ยกเลิก
                </a>
            </div>

            <button type="button" id="rcvOpenReviewBtn" onclick="rcvOpenPrePostReview()" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-clipboard-check"></i>
                <span>ตรวจสอบและยืนยันรับเข้าคลัง</span>
                <i class="fa-solid fa-arrow-right"></i>
            </button>
        </div>
    </form>
    <?php endif; ?>
</div>

<!-- ============= MODAL 1: 2-STEP PRE-POST VERIFICATION SUMMARY ============= -->
<dialog id="rcvReviewModal" class="fl-modal fl-modal-lg" aria-labelledby="rcvReviewTitle">
    <div class="fl-modal-shell">
        <div class="fl-modal-head">
            <span id="rcvReviewTitle"><i class="fa-solid fa-shield-check fl-t-brand"></i> ตรวจสอบความถูกต้องก่อนโพสต์รับวัสดุเข้าคลังถาวร</span>
            <button type="button" onclick="document.getElementById('rcvReviewModal').close()" class="fl-iconbtn" style="width:32px;height:32px;" aria-label="ปิด">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="fl-modal-body space-y-4">
            <div id="rcvReviewQuarantineAlert" class="fl-flash fl-flash-warn hidden" style="margin-bottom:0;">
                <i class="fa-solid fa-flask-vial"></i>
                <span>มีรายการที่ตั้งค่า <strong>กักกันล็อตรอตรวจคุณภาพ (ISO 15189 Lot Quarantine)</strong> — ระบบจะรับยอดเข้าคลังแต่ระงับการจ่าย FEFO ไว้ชั่วคราวจนกว่าจะบันทึกผลผ่าน QC</span>
            </div>
            <div id="rcvReviewAnomalyAlert" class="fl-flash fl-flash-warn hidden" style="margin-bottom:0;">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <span id="rcvReviewAnomalyText"></span>
            </div>

            <dl class="fl-details" id="rcvReviewHeaderSummary"></dl>

            <div class="fl-table-wrap rounded-xl border fl-bd">
                <table class="fl-table min-w-[680px]">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>วัสดุ</th>
                            <th class="fl-num">จำนวนที่รับ</th>
                            <th class="fl-num">เข้าสต็อกจริง (หน่วยฐาน)</th>
                            <th class="fl-num">ต้นทุน/หน่วยฐาน</th>
                            <th>ล็อต / วันหมดอายุ</th>
                            <th class="fl-num">รวมเงิน</th>
                        </tr>
                    </thead>
                    <tbody id="rcvReviewItemsBody"></tbody>
                    <tfoot id="rcvReviewItemsFoot"></tfoot>
                </table>
            </div>

            <p class="text-xs fl-t-sub">
                <i class="fa-solid fa-lock"></i>
                เมื่อกดปุ่ม <strong>ยืนยันโพสต์รับเข้าคลังถาวร</strong> ระบบจะออกเลขที่เอกสาร <span class="pm-num">รว.</span> สร้างล็อตวัสดุ และบันทึกบัญชีเดินสะพัด (Immutable Stock Ledger) ซึ่งไม่สามารถแก้ไขย้อนหลังได้
            </p>
        </div>
        <div class="fl-modal-foot">
            <button type="button" onclick="document.getElementById('rcvReviewModal').close()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-pen"></i> กลับไปแก้ไขข้อมูล
            </button>
            <button type="button" id="rcvConfirmPostBtn" onclick="rcvConfirmFinalPost()" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-check-double"></i>
                <span id="rcvConfirmPostLabel">ยืนยันโพสต์รับเข้าคลังถาวร</span>
            </button>
        </div>
    </div>
</dialog>

<!-- ============= MODAL 2: ดึงรายการจากใบตรวจรับ (PO / Inspection Pull) ============= -->
<dialog id="rcvInspectModal" class="fl-modal fl-modal-lg" aria-labelledby="rcvInspectTitle">
    <div class="fl-modal-shell">
        <div class="fl-modal-head">
            <span id="rcvInspectTitle"><i class="fa-solid fa-file-import fl-t-brand"></i> ดึงรายการวัสดุจากใบตรวจรับพัสดุ</span>
            <button type="button" onclick="document.getElementById('rcvInspectModal').close()" class="fl-iconbtn" style="width:32px;height:32px;" aria-label="ปิด">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="fl-modal-body">
            <?php if (empty($unpulledInspections)): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-circle-check"></i>
                    <b>ไม่มีใบตรวจรับวัสดุที่ค้างรับเข้า</b>
                </div>
            <?php else: ?>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[600px]">
                        <thead>
                            <tr>
                                <th>เลขที่ตรวจรับ / สัญญา</th>
                                <th>วันที่ตรวจรับ</th>
                                <th>ผู้ขาย</th>
                                <th class="fl-num">รายการวัสดุ</th>
                                <th class="text-right">เลือกดึงข้อมูล</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($unpulledInspections as $ui): ?>
                            <tr>
                                <td class="font-semibold fl-t-strong pm-num">
                                    <?php echo h($ui['doc_no'] ?: ('#' . (int)$ui['id'])); ?>
                                    <?php if (!empty($ui['contract_doc_no'])): ?>
                                        <span class="block text-xs fl-t-sub">สัญญา: <?php echo h($ui['contract_doc_no']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo h(thaiDate($ui['inspection_date'], false)); ?></td>
                                <td><?php echo h($ui['vendor_name'] ?? '-'); ?></td>
                                <td class="pm-num-r font-semibold"><?php echo (int)$ui['material_item_count']; ?></td>
                                <td class="text-right">
                                    <button type="button" onclick="rcvPullInspection(<?php echo (int)$ui['id']; ?>)" class="cc-btn cc-btn-primary cc-btn-sm">
                                        <i class="fa-solid fa-download"></i> ดึงลงตาราง
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <div class="fl-modal-foot">
            <button type="button" onclick="document.getElementById('rcvInspectModal').close()" class="cc-btn cc-btn-ghost">ปิด</button>
        </div>
    </div>
</dialog>

<!-- ============= MODAL 3: รายการร่างใบรับเข้าที่บันทึกค้างไว้ ============= -->
<dialog id="rcvDraftsModal" class="fl-modal fl-modal-lg" aria-labelledby="rcvDraftsTitle">
    <div class="fl-modal-shell">
        <div class="fl-modal-head">
            <span id="rcvDraftsTitle"><i class="fa-solid fa-folder-open fl-t-brand"></i> ร่างใบรับเข้าที่บันทึกพักไว้</span>
            <button type="button" onclick="document.getElementById('rcvDraftsModal').close()" class="fl-iconbtn" style="width:32px;height:32px;" aria-label="ปิด">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="fl-modal-body">
            <?php if (empty($savedDrafts)): ?>
                <div class="fl-empty"><i class="fa-solid fa-inbox"></i><b>ไม่มีใบร่างค้างอยู่</b></div>
            <?php else: ?>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[600px]">
                        <thead>
                            <tr>
                                <th>รหัสร่าง</th>
                                <th>คลังปลายทาง</th>
                                <th>วันที่รับ</th>
                                <th>ผู้ขาย / แหล่งที่มา</th>
                                <th class="fl-num">รายการ</th>
                                <th class="fl-num">มูลค่า</th>
                                <th class="text-right">ดำเนินการ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($savedDrafts as $sd): ?>
                            <tr>
                                <td class="font-semibold fl-t-strong pm-num">ร่าง #<?php echo (int)$sd['id']; ?></td>
                                <td><span class="fl-status fl-tone-brand"><?php echo h($sd['warehouse_name']); ?></span></td>
                                <td><?php echo h(thaiDate($sd['receipt_date'], false)); ?></td>
                                <td><?php echo h($sd['vendor_name'] ?? ($sd['source'] ?? '-')); ?></td>
                                <td class="pm-num-r"><?php echo (int)$sd['item_count']; ?></td>
                                <td class="pm-num-r font-semibold"><?php echo number_format((float)$sd['total_amount'], 2); ?></td>
                                <td class="text-right">
                                    <a href="<?php echo h(publicUrl('pm/inventory/receive?draft_id=' . (int)$sd['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                        <i class="fa-solid fa-pen-to-square"></i> เปิดทำต่อ
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <div class="fl-modal-foot">
            <button type="button" onclick="document.getElementById('rcvDraftsModal').close()" class="cc-btn cc-btn-ghost">ปิด</button>
        </div>
    </div>
</dialog>

<!-- ============= MODAL 4: CAMERA BARCODE / QR / GS1-128 SCANNER ============= -->
<dialog id="rcvCameraModal" class="fl-modal fl-modal-sm" aria-labelledby="rcvCameraTitle">
    <div class="fl-modal-shell">
        <div class="fl-modal-head">
            <span id="rcvCameraTitle"><i class="fa-solid fa-camera fl-t-brand"></i> สแกนบาร์โค้ด / QR / GS1-128</span>
            <button type="button" onclick="rcvCloseCameraScanner()" class="fl-iconbtn" style="width:32px;height:32px;" aria-label="ปิดกล้อง">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="fl-modal-body space-y-3">
            <div id="rcvQrReader" class="rounded-xl overflow-hidden bg-slate-900 min-h-[240px]"></div>
            <p class="text-xs fl-t-sub text-center">หันกล้องไปที่บาร์โค้ดบนกล่องวัสดุ/ยา ระบบจะเพิ่มรายการและถอดรหัส Lot/วันหมดอายุ (GS1-128) ให้อัตโนมัติ</p>
        </div>
        <div class="fl-modal-foot">
            <button type="button" onclick="rcvCloseCameraScanner()" class="cc-btn cc-btn-ghost">ปิดกล้อง</button>
        </div>
    </div>
</dialog>

<script>
var RCV_WAREHOUSES   = <?php echo json_encode($warehousesJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
var RCV_MATERIALS    = <?php echo json_encode($materialsJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
var RCV_VENDORS      = <?php echo json_encode($vendorsJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
var RCV_ALL_UNITS    = <?php echo json_encode($unitsJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
var RCV_INITIAL_ROWS = <?php echo json_encode($displayItems, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
var RCV_AJAX_URL     = <?php echo json_encode(publicUrl('pm/inventory/receive'), JSON_UNESCAPED_UNICODE); ?>;

var RCV_MAT_BY_ID = {};
RCV_MATERIALS.forEach(function (m) { RCV_MAT_BY_ID[m.id] = m; });

var rcvDirty = false;
var rcvSubmitting = false;
var rcvHtml5Qr = null;
var rcvActivePop = null;

// ---------------------------------------------------------------------------
// Body-Portaled Fixed Positioning Engine (แก้ปัญหา .fl-box overflow:clip และ .fl-table-wrap ตัดเมนูค้นหา)
// ---------------------------------------------------------------------------
function rcvBindPortal(input, pop, tr) {
    if (!input || !pop) return;
    input._comboPop = pop;
    pop._comboInput = input;
    pop._comboRow   = tr || null;
    if (tr) {
        tr._matPop = pop;
    }
    pop.classList.add('pm-th');
    if (pop.parentNode !== document.body) {
        document.body.appendChild(pop);
    }
}

function rcvPositionPortal(input, pop) {
    if (!input || !pop || pop.classList.contains('hidden')) return;
    if (!document.body.contains(input)) {
        rcvClosePortal(pop);
        return;
    }
    var rect = input.getBoundingClientRect();
    if ((rect.width === 0 && rect.height === 0) || rect.bottom < 0 || rect.top > window.innerHeight) {
        rcvClosePortal(pop);
        return;
    }

    var vw = window.innerWidth || document.documentElement.clientWidth || 1024;
    var vh = window.innerHeight || document.documentElement.clientHeight || 768;
    var width = Math.min(Math.max(rect.width, 320), vw - 16);
    var left  = Math.max(8, Math.min(rect.left, vw - width - 8));

    pop.style.position = 'fixed';
    pop.style.zIndex   = '9999';
    pop.style.left     = left + 'px';
    pop.style.width    = width + 'px';
    pop.style.right    = 'auto';

    var spaceBelow = vh - rect.bottom - 12;
    var spaceAbove = rect.top - 12;

    if (spaceBelow < 200 && spaceAbove > spaceBelow) {
        pop.style.top       = 'auto';
        pop.style.bottom    = (vh - rect.top + 4) + 'px';
        pop.style.maxHeight = Math.min(288, Math.max(120, spaceAbove)) + 'px';
    } else {
        pop.style.bottom    = 'auto';
        pop.style.top       = (rect.bottom + 4) + 'px';
        pop.style.maxHeight = Math.min(288, Math.max(150, spaceBelow)) + 'px';
    }
}

function rcvOpenPortal(input, pop) {
    if (!input || !pop) return;
    if (pop.parentNode !== document.body) {
        document.body.appendChild(pop);
    }
    if (rcvActivePop && rcvActivePop !== pop) {
        rcvClosePortal(rcvActivePop);
    }
    pop.classList.remove('hidden');
    rcvActivePop = pop;
    rcvPositionPortal(input, pop);
}

function rcvClosePortal(pop) {
    if (!pop) return;
    var inp = pop._comboInput;
    var tr  = pop._comboRow;
    pop.classList.add('hidden');
    pop.querySelectorAll('.rcv-combo-opt.is-active').forEach(function (el) {
        el.classList.remove('is-active');
    });
    if (rcvActivePop === pop) {
        rcvActivePop = null;
    }
    if (tr && inp && inp.classList.contains('rcv-mat-search')) {
        var idEl = tr.querySelector('.rcv-mat-id');
        if (idEl && !idEl.value && inp.value.trim() !== '') {
            inp.value = '';
        }
    }
}

function rcvHandlePortalKeynav(e, input, pop, cfg) {
    if (!input || !pop) return;
    var opts = cfg || {};
    var isHidden = pop.classList.contains('hidden');

    if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (isHidden && typeof opts.onOpen === 'function') {
            opts.onOpen();
            isHidden = pop.classList.contains('hidden');
        }
        if (isHidden) return;
        var itemsDown = Array.from(pop.querySelectorAll('.rcv-combo-opt'));
        if (!itemsDown.length) return;
        var curDown = itemsDown.findIndex(function (el) { return el.classList.contains('is-active'); });
        var nextIdx = curDown < 0 ? 0 : Math.min(curDown + 1, itemsDown.length - 1);
        itemsDown.forEach(function (el, idx) { el.classList.toggle('is-active', idx === nextIdx); });
        itemsDown[nextIdx].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'ArrowUp') {
        if (isHidden) return;
        e.preventDefault();
        var itemsUp = Array.from(pop.querySelectorAll('.rcv-combo-opt'));
        if (!itemsUp.length) return;
        var curUp = itemsUp.findIndex(function (el) { return el.classList.contains('is-active'); });
        var prevIdx = curUp <= 0 ? 0 : (curUp - 1);
        itemsUp.forEach(function (el, idx) { el.classList.toggle('is-active', idx === prevIdx); });
        itemsUp[prevIdx].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'Enter') {
        e.preventDefault();
        var activeOpt = !isHidden ? pop.querySelector('.rcv-combo-opt.is-active') : null;
        if (activeOpt && typeof opts.onSelect === 'function') {
            opts.onSelect(activeOpt);
            return;
        }
        if (typeof opts.onBarcodeEnter === 'function' && opts.onBarcodeEnter()) {
            return;
        }
        if (opts.selectFirstOnEnter && !isHidden) {
            var firstOpt = pop.querySelector('.rcv-combo-opt');
            if (firstOpt && typeof opts.onSelect === 'function') {
                opts.onSelect(firstOpt);
                return;
            }
        }
        if (!isHidden) {
            rcvClosePortal(pop);
        }
    } else if (e.key === 'Escape') {
        if (!isHidden) {
            e.preventDefault();
            e.stopPropagation();
            rcvClosePortal(pop);
        }
    }
}

function rcvDestroyRowPortal(tr) {
    if (!tr) return;
    var inp = tr.querySelector('.rcv-mat-search');
    var pop = tr._matPop || (inp ? inp._comboPop : null);
    if (pop) {
        if (rcvActivePop === pop) {
            rcvActivePop = null;
        }
        if (pop.parentNode) {
            pop.parentNode.removeChild(pop);
        }
        pop._comboInput = null;
        pop._comboRow   = null;
    }
    if (inp) {
        inp._comboPop = null;
    }
    tr._matPop = null;
}

function rcvClearAllRows() {
    var tbody = document.getElementById('rcvRowsBody');
    if (!tbody) return;
    tbody.querySelectorAll('tr.rcv-row').forEach(rcvDestroyRowPortal);
    tbody.innerHTML = '';
}

window.addEventListener('scroll', function (e) {
    if (!rcvActivePop) return;
    if (e.target === rcvActivePop || (e.target && rcvActivePop.contains && rcvActivePop.contains(e.target))) {
        return;
    }
    rcvPositionPortal(rcvActivePop._comboInput, rcvActivePop);
}, true);

window.addEventListener('resize', function () {
    if (rcvActivePop && rcvActivePop._comboInput) {
        rcvPositionPortal(rcvActivePop._comboInput, rcvActivePop);
    }
});

document.addEventListener('mousedown', function (e) {
    if (!rcvActivePop) return;
    var inp  = rcvActivePop._comboInput;
    var wrap = inp ? (inp.closest('.rcv-combo-wrap') || inp) : null;
    if ((!wrap || !wrap.contains(e.target)) && !rcvActivePop.contains(e.target)) {
        rcvClosePortal(rcvActivePop);
    }
});

document.addEventListener('focusin', function (e) {
    if (!rcvActivePop) return;
    var inp  = rcvActivePop._comboInput;
    var wrap = inp ? (inp.closest('.rcv-combo-wrap') || inp) : null;
    if ((!wrap || !wrap.contains(e.target)) && !rcvActivePop.contains(e.target)) {
        rcvClosePortal(rcvActivePop);
    }
});

function rcvEsc(s) {
    var d = document.createElement('div');
    d.textContent = s === null || s === undefined ? '' : String(s);
    return d.innerHTML;
}

function rcvFmtMoney(n) {
    return (isNaN(n) ? 0 : n).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function rcvFmtQty(n) {
    if (isNaN(n)) return '0';
    return (Math.round(n * 1000) / 1000).toLocaleString('th-TH', { maximumFractionDigits: 3 });
}

function rcvCurrentWarehouse() {
    var sel = document.getElementById('f_warehouse_id');
    var wid = sel ? parseInt(sel.value, 10) : 1;
    return RCV_WAREHOUSES[wid] || Object.values(RCV_WAREHOUSES)[0] || {
        id: 1, name_th: 'คลังพัสดุกลาง', profile_label: 'พัสดุทั่วไป', icon: 'fa-solid fa-warehouse',
        require_lot: false, require_expiry: false, auto_quarantine: false, warn_critical: 30, warn_days: 90, category_ids: []
    };
}

// ---------------------------------------------------------------------------
// แปลงวันที่ไทย พ.ศ. / ดด/ปปปป <-> ISO YYYY-MM-DD
// ---------------------------------------------------------------------------
function rcvParseExpiryToIso(raw) {
    var s = String(raw || '').trim();
    if (!s) return { iso: '', valid: true, display: '' };

    var y, mo, d;
    var mIso = s.match(/^(\d{4})-(\d{1,2})-(\d{1,2})$/);
    if (mIso) {
        y = parseInt(mIso[1], 10);
        if (y >= 2400) y -= 543;
        mo = parseInt(mIso[2], 10);
        d  = parseInt(mIso[3], 10);
    } else {
        var mDmy = s.match(/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})$/);
        if (mDmy) {
            d  = parseInt(mDmy[1], 10);
            mo = parseInt(mDmy[2], 10);
            y  = parseInt(mDmy[3], 10);
            if (y < 100) y = (y >= 60) ? (2500 + y - 543) : (2000 + y);
            else if (y >= 2400) y -= 543;
        } else {
            var mMy = s.match(/^(\d{1,2})[\/\-](\d{2,4})$/);
            if (mMy) {
                mo = parseInt(mMy[1], 10);
                y  = parseInt(mMy[2], 10);
                if (y < 100) y = (y >= 60) ? (2500 + y - 543) : (2000 + y);
                else if (y >= 2400) y -= 543;
                if (mo >= 1 && mo <= 12 && y >= 1900 && y <= 2200) {
                    d = new Date(y, mo, 0).getDate();
                }
            }
        }
    }

    if (!y || !mo || !d || mo < 1 || mo > 12 || d < 1 || d > 31) {
        return { iso: '', valid: false, display: s };
    }
    var check = new Date(y, mo - 1, d);
    if (check.getFullYear() !== y || (check.getMonth() + 1) !== mo || check.getDate() !== d) {
        return { iso: '', valid: false, display: s };
    }
    var mm = String(mo).padStart(2, '0');
    var dd = String(d).padStart(2, '0');
    return {
        iso: y + '-' + mm + '-' + dd,
        valid: true,
        display: dd + '/' + mm + '/' + (y + 543)
    };
}

function rcvFormatThaiLongDate(isoYmd) {
    if (!isoYmd || !/^\d{4}-\d{2}-\d{2}$/.test(isoYmd)) return '-';
    var parts = isoYmd.split('-');
    var months = ['ม.ค.','ก.พ.','มี.ค.','เม.ย.','พ.ค.','มิ.ย.','ก.ค.','ส.ค.','ก.ย.','ต.ค.','พ.ย.','ธ.ค.'];
    var yBe = parseInt(parts[0], 10) + 543;
    var mIdx = parseInt(parts[1], 10) - 1;
    var day = parseInt(parts[2], 10);
    return day + ' ' + (months[mIdx] || '') + ' ' + yBe;
}

function rcvUpdateReceiptDateHint() {
    var el = document.getElementById('f_receipt_date');
    var hint = document.getElementById('rcvThaiReceiptDateHint');
    if (el && hint) {
        hint.textContent = el.value ? ('ตรงกับวันที่ ' + rcvFormatThaiLongDate(el.value) + ' (พ.ศ.)') : '';
    }
}

// ---------------------------------------------------------------------------
// อัปเดตแถบแสดงกติกาประจำคลังเมื่อสลับคลัง
// ---------------------------------------------------------------------------
function rcvSyncWarehouseRules(applyQuarantineDefault) {
    var wh = rcvCurrentWarehouse();
    document.getElementById('rcvWhIcon').className = wh.icon || 'fa-solid fa-warehouse';
    document.getElementById('rcvWhTitle').textContent = wh.code + ' — ' + wh.name_th;
    document.getElementById('rcvWhProfileBadge').textContent = wh.profile_label;

    var pills = [];
    if (wh.require_lot) {
        pills.push('<span class="fl-status fl-tone-info"><i class="fa-solid fa-barcode"></i> บังคับระบุเลขล็อตทุกแถว</span>');
    } else {
        pills.push('<span class="fl-status fl-tone-neutral">เลขล็อตไม่บังคับ</span>');
    }
    if (wh.require_expiry) {
        pills.push('<span class="fl-status fl-tone-warn"><i class="fa-solid fa-calendar-check"></i> บังคับวันหมดอายุ (FEFO)</span>');
    }
    if (wh.auto_quarantine) {
        pills.push('<span class="fl-status fl-tone-bad"><i class="fa-solid fa-flask-vial"></i> กักกันล็อตรอตรวจ Lot QC อัตโนมัติ (ISO 15189)</span>');
    }
    document.getElementById('rcvWhRulePills').innerHTML = pills.join(' ');

    document.getElementById('rcvThLotReq').classList.toggle('hidden', !wh.require_lot);
    document.getElementById('rcvThExpReq').classList.toggle('hidden', !wh.require_expiry);

    document.querySelectorAll('#rcvRowsBody tr.rcv-row').forEach(function (tr) {
        if (applyQuarantineDefault) {
            var qCb = tr.querySelector('.rcv-quar-cb');
            if (qCb) qCb.checked = !!wh.auto_quarantine;
        }
        rcvRefreshRowMaterialHint(tr);
        rcvRefreshRowExpiryHint(tr);
    });
}

// ---------------------------------------------------------------------------
// Searchable Vendor Combobox (Body-Portaled Fixed Positioning)
// ---------------------------------------------------------------------------
(function () {
    var vInput = document.getElementById('f_vendor_search');
    var vIdEl  = document.getElementById('f_vendor_id');
    var vPop   = document.getElementById('rcvVendorPop');
    var vClear = document.getElementById('rcvVendorClearBtn');
    var vHint  = document.getElementById('rcvVendorHint');
    if (!vInput || !vPop) return;

    rcvBindPortal(vInput, vPop, null);

    function renderVendors(q) {
        var term = q.trim().toLowerCase();
        var list = RCV_VENDORS.filter(function (v) {
            return term === '' || (v.code + ' ' + v.name + ' ' + v.tax_id).toLowerCase().indexOf(term) !== -1;
        }).slice(0, 25);
        if (list.length === 0) {
            vPop.innerHTML = '<div class="px-3 py-2 text-xs fl-t-sub">ไม่พบในทะเบียนผู้ขาย — ระบบจะบันทึกเป็นชื่อแหล่งที่มาอิสระ</div>';
        } else {
            vPop.innerHTML = list.map(function (v) {
                return '<div class="rcv-combo-opt" data-vid="' + v.id + '" data-vname="' + rcvEsc(v.name) + '">'
                    + '<div><strong class="fl-t-strong">' + rcvEsc(v.name) + '</strong>'
                    + '<span class="block text-[11px] fl-t-sub">' + rcvEsc(v.code) + (v.tax_id ? (' · Tax ID: ' + rcvEsc(v.tax_id)) : '') + '</span></div>'
                    + '<span class="fl-status fl-tone-brand">เลือก</span></div>';
            }).join('');
        }
        rcvOpenPortal(vInput, vPop);
    }

    function pickVendorOpt(opt) {
        if (!opt) return;
        vIdEl.value = opt.getAttribute('data-vid');
        vInput.value = opt.getAttribute('data-vname');
        vClear.classList.remove('hidden');
        vHint.innerHTML = '<i class="fa-solid fa-building-circle-check fl-t-brand"></i> ผูกกับทะเบียนผู้ขาย: <strong>' + rcvEsc(vInput.value) + '</strong>';
        rcvClosePortal(vPop);
        rcvDirty = true;
    }

    vInput.addEventListener('focus', function () { renderVendors(vInput.value); });
    vInput.addEventListener('input', function () {
        rcvDirty = true;
        vIdEl.value = '';
        vClear.classList.add('hidden');
        vHint.textContent = 'กำลังระบุเป็นแหล่งที่มาอิสระ (คลิกรายการเพื่อผูกทะเบียนผู้ขาย)';
        renderVendors(vInput.value);
    });
    vInput.addEventListener('keydown', function (e) {
        rcvHandlePortalKeynav(e, vInput, vPop, {
            onOpen: function () { renderVendors(vInput.value); },
            onSelect: pickVendorOpt,
            selectFirstOnEnter: false
        });
    });
    vPop.addEventListener('mousedown', function (e) {
        var opt = e.target.closest('.rcv-combo-opt');
        if (!opt) return;
        e.preventDefault();
        pickVendorOpt(opt);
    });
    vClear.addEventListener('click', function () {
        vIdEl.value = '';
        vInput.value = '';
        vClear.classList.add('hidden');
        vHint.textContent = 'เลือกจากรายการเพื่อผูกทะเบียนผู้ขาย หรือพิมพ์ข้อความอิสระ';
        vInput.focus();
    });
})();

// ---------------------------------------------------------------------------
// Spreadsheet Row Builder & Multi-UOM Logic
// ---------------------------------------------------------------------------
function rcvFilterMaterialsForWarehouse(query) {
    var wh = rcvCurrentWarehouse();
    var q = String(query || '').trim().toLowerCase();
    var matched = RCV_MATERIALS.filter(function (m) {
        if (q === '') return true;
        var hay = (m.code + ' ' + m.barcode + ' ' + m.name + ' ' + m.generic_name + ' ' + m.strength).toLowerCase();
        if (hay.indexOf(q) !== -1) return true;
        return (m.pack_units || []).some(function (pu) { return pu.barcode && pu.barcode.toLowerCase().indexOf(q) !== -1; });
    });

    matched.sort(function (a, b) {
        var aWh = (a.primary_wh === wh.id || (wh.category_ids || []).indexOf(a.category_id) !== -1) ? 1 : 0;
        var bWh = (b.primary_wh === wh.id || (wh.category_ids || []).indexOf(b.category_id) !== -1) ? 1 : 0;
        if (aWh !== bWh) return bWh - aWh;
        return a.code.localeCompare(b.code);
    });
    return matched.slice(0, 35);
}

function rcvRenderMaterialOptionHtml(m) {
    var wh = rcvCurrentWarehouse();
    var stock = (m.wh_stock && m.wh_stock[wh.id] !== undefined) ? m.wh_stock[wh.id] : 0;
    var badges = '';
    if (m.high_alert) badges += ' <span class="fl-status fl-tone-bad">HAD</span>';
    if (m.narcotic) badges += ' <span class="fl-status fl-tone-warn">เสพติด/ควบคุม</span>';
    if (m.storage_temp && m.storage_temp !== 'RT') badges += ' <span class="fl-status fl-tone-info">' + rcvEsc(m.storage_temp) + '</span>';

    return '<div class="rcv-combo-opt" data-mid="' + m.id + '">'
        + '<div class="min-w-0">'
            + '<div class="font-semibold fl-t-strong"><span class="pm-num">' + rcvEsc(m.code) + '</span> — ' + rcvEsc(m.name) + badges + '</div>'
            + (m.generic_name ? '<div class="text-[11px] fl-t-sub">' + rcvEsc(m.generic_name + (m.strength ? ' (' + m.strength + ')' : '')) + '</div>' : '')
        + '</div>'
        + '<div class="text-right shrink-0 text-xs">'
            + '<span class="font-semibold fl-t-brand pm-num">' + rcvFmtQty(stock) + ' ' + rcvEsc(m.base_unit) + '</span>'
            + '<span class="block text-[10px] fl-t-sub">ในคลังนี้</span>'
        + '</div>'
    + '</div>';
}

function rcvAddRow(data) {
    var wh = rcvCurrentWarehouse();
    var d = Object.assign({
        material_id: '',
        input_unit_id: '',
        conversion_factor: '1.0000',
        input_qty: '',
        pack_unit_cost: '',
        lot_no: '',
        expiry_date: '',
        expiry_display: '',
        inspection_item_id: '',
        is_quarantined: wh.auto_quarantine ? 1 : 0
    }, data || {});

    if (d.expiry_date && !d.expiry_display) {
        var parsed = rcvParseExpiryToIso(d.expiry_date);
        d.expiry_display = parsed.display;
        d.expiry_date = parsed.iso;
    }

    var mat = d.material_id ? RCV_MAT_BY_ID[parseInt(d.material_id, 10)] : null;
    var matLabel = mat ? (mat.code + ' — ' + mat.name) : '';

    var tr = document.createElement('tr');
    tr.className = 'rcv-row';
    tr.innerHTML = ''
        + '<td class="text-xs font-bold fl-t-sub pm-num pt-3 rcv-row-idx">1</td>'
        + '<td class="rcv-col-mat">'
            + '<span class="rcv-cell-label">วัสดุ / เวชภัณฑ์</span>'
            + '<div class="rcv-combo-wrap">'
                + '<input type="text" class="cc-input rcv-mat-search" autocomplete="off" placeholder="พิมพ์รหัส / ชื่อวัสดุ / ชื่อสามัญ..." value="' + rcvEsc(matLabel) + '">'
                + '<input type="hidden" name="material_id[]" class="rcv-mat-id" value="' + rcvEsc(d.material_id) + '">'
                + '<input type="hidden" name="inspection_item_id[]" class="rcv-insp-item-id" value="' + rcvEsc(d.inspection_item_id) + '">'
                + '<div class="rcv-combo-pop rcv-mat-pop hidden"></div>'
            + '</div>'
            + '<div class="rcv-mat-meta flex flex-wrap items-center gap-1.5 mt-1 text-[11px] fl-t-sub"></div>'
        + '</td>'
        + '<td>'
            + '<span class="rcv-cell-label">หน่วยที่รับเข้า</span>'
            + '<select name="input_unit_id[]" class="cc-select rcv-unit-select"></select>'
            + '<div class="rcv-custom-factor-wrap hidden mt-1 flex items-center gap-1">'
                + '<span class="text-[11px] fl-t-sub">x</span>'
                + '<input type="number" step="0.0001" min="0.0001" class="cc-input pm-num-r rcv-factor-visible" style="height:28px;font-size:12px;" placeholder="ตัวคูณ">'
            + '</div>'
            + '<input type="hidden" name="conversion_factor[]" class="rcv-factor-input" value="' + rcvEsc(d.conversion_factor || '1.0000') + '">'
        + '</td>'
        + '<td>'
            + '<span class="rcv-cell-label">จำนวนที่รับ</span>'
            + '<input type="number" name="input_qty[]" step="0.001" min="0.001" class="cc-input pm-num-r rcv-qty-input" placeholder="0" value="' + rcvEsc(d.input_qty) + '">'
            + '<div class="rcv-base-qty-hint text-[11px] font-semibold fl-t-brand text-right mt-1 pm-num"></div>'
        + '</td>'
        + '<td>'
            + '<span class="rcv-cell-label">ราคา/หน่วยรับ (บาท)</span>'
            + '<input type="number" name="pack_unit_cost[]" step="0.0001" min="0" class="cc-input pm-num-r rcv-cost-input" placeholder="0.00" value="' + rcvEsc(d.pack_unit_cost) + '">'
            + '<div class="rcv-base-cost-hint text-[11px] fl-t-sub text-right mt-1 pm-num"></div>'
        + '</td>'
        + '<td>'
            + '<span class="rcv-cell-label">เลขล็อต</span>'
            + '<input type="text" name="lot_no[]" maxlength="60" class="cc-input font-mono text-xs rcv-lot-input" placeholder="เช่น LOT2604" value="' + rcvEsc(d.lot_no) + '">'
            + '<label class="inline-flex items-center gap-1.5 text-[11px] fl-t-sub mt-1 cursor-pointer" title="กักกันล็อตนี้ไว้รอตรวจรับรองคุณภาพ (Lot QC) ก่อนเปิดจ่าย FEFO">'
                + '<input type="hidden" class="rcv-quar-hidden" name="is_quarantined[]" value="' + (d.is_quarantined ? '1' : '0') + '">'
                + '<input type="checkbox" class="rcv-quar-cb w-3.5 h-3.5 rounded" ' + (d.is_quarantined ? 'checked' : '') + '>'
                + '<span>กักกันรอ QC</span>'
            + '</label>'
        + '</td>'
        + '<td>'
            + '<span class="rcv-cell-label">วันหมดอายุ (วว/ดด/ปปปป พ.ศ. หรือ ดด/ปป)</span>'
            + '<span class="fl-date cc-input pm-num text-xs">'
                + '<input type="text" class="fl-date-in rcv-exp-text" inputmode="numeric" autocomplete="off" placeholder="วว/ดด/2571 หรือ 06/71" value="' + rcvEsc(d.expiry_display) + '">'
                + '<button type="button" class="fl-date-btn rcv-exp-cal-btn" tabindex="-1" aria-label="เปิดปฏิทินวันหมดอายุ พ.ศ." title="เลือกวันหมดอายุจากปฏิทิน พ.ศ."><i class="fa-solid fa-calendar-days" aria-hidden="true"></i></button>'
                + '<input type="hidden" name="expiry_date[]" class="rcv-exp-iso" value="' + rcvEsc(d.expiry_date) + '">'
            + '</span>'
            + '<div class="rcv-exp-hint text-[11px] mt-1"></div>'
        + '</td>'
        + '<td class="text-right pt-2.5">'
            + '<span class="rcv-cell-label">รวมเป็นเงิน</span>'
            + '<strong class="text-sm font-bold fl-t-strong pm-num rcv-line-total">0.00</strong>'
            + '<span class="block text-[10px] fl-t-sub">บาท</span>'
        + '</td>'
        + '<td class="text-right whitespace-nowrap pt-1.5">'
            + '<div class="inline-flex items-center gap-1">'
                + '<button type="button" class="fl-iconbtn rcv-btn-split" style="width:32px;height:32px;" title="แตกล็อตถัดไปของวัสดุเดิม"><i class="fa-solid fa-clone text-xs"></i></button>'
                + '<button type="button" class="fl-iconbtn rcv-btn-del" style="width:32px;height:32px;color:var(--danger-soft-ink);" title="ลบแถวนี้"><i class="fa-solid fa-trash text-xs"></i></button>'
            + '</div>'
        + '</td>';

    document.getElementById('rcvRowsBody').appendChild(tr);

    // Portal .rcv-mat-pop ออกไปที่ document.body เพื่อไม่ให้ถูก .fl-box / .fl-table-wrap ตัดขอบ
    var rowMatInput = tr.querySelector('.rcv-mat-search');
    var rowMatPop   = tr.querySelector('.rcv-mat-pop');
    rcvBindPortal(rowMatInput, rowMatPop, tr);
    rowMatPop.addEventListener('mousedown', function (e) {
        var opt = e.target.closest('.rcv-combo-opt');
        if (!opt) return;
        e.preventDefault();
        var ownerRow = rowMatPop._comboRow;
        var mid = parseInt(opt.getAttribute('data-mid'), 10);
        var chosenMat = RCV_MAT_BY_ID[mid];
        if (ownerRow && chosenMat) {
            rcvSelectMaterialOnRow(ownerRow, chosenMat);
            var qEl = ownerRow.querySelector('.rcv-qty-input');
            if (qEl) qEl.focus();
        }
    });

    // ผูกปฏิทิน พ.ศ. (FlThaiDate) กับช่องวันหมดอายุของแถวนี้ (รองรับทั้งแถวเริ่มต้นก่อน footer.php และแถวที่เพิ่มภายหลัง)
    rcvBindRowExpiryPicker(tr);

    rcvPopulateUnitOptions(tr, mat, d.input_unit_id, d.conversion_factor);
    rcvRefreshRowMaterialHint(tr);
    rcvRefreshRowExpiryHint(tr);
    rcvRecalcAll();
    return tr;
}

function rcvBindRowExpiryPicker(tr) {
    if (!tr || tr._expPickerBound) return;
    if (!window.FlThaiDate || typeof window.FlThaiDate.attachCustomExpiry !== 'function') return;
    var rowExpText = tr.querySelector('.rcv-exp-text');
    var rowExpBtn  = tr.querySelector('.rcv-exp-cal-btn');
    var rowExpWrap = rowExpText ? rowExpText.closest('.fl-date') : null;
    if (!rowExpText || !rowExpBtn) return;

    tr._expPickerBound = true;
    window.FlThaiDate.attachCustomExpiry(rowExpText, rowExpBtn, {
        anchorEl: rowExpWrap || rowExpText,
        min: <?php echo json_encode($today); ?>,
        getIso: function () {
            return tr.querySelector('.rcv-exp-iso').value || '';
        },
        isRequired: function () {
            return !!rcvCurrentWarehouse().require_expiry;
        },
        onPickIso: function (iso, thaiDisplay) {
            rowExpText.value = thaiDisplay || '';
            tr.querySelector('.rcv-exp-iso').value = iso || '';
            rcvRefreshRowExpiryHint(tr);
            rcvDirty = true;
        }
    });
}

function rcvAddBlankRows(n) {
    var lastTr = null;
    for (var i = 0; i < n; i++) {
        lastTr = rcvAddRow();
    }
    if (lastTr && n === 1) {
        var inp = lastTr.querySelector('.rcv-mat-search');
        if (inp) inp.focus();
    }
}

function rcvPopulateUnitOptions(tr, mat, selectedUnitId, selectedFactor) {
    var sel = tr.querySelector('.rcv-unit-select');
    var factorInput = tr.querySelector('.rcv-factor-input');
    var customWrap  = tr.querySelector('.rcv-custom-factor-wrap');
    var customVis   = tr.querySelector('.rcv-factor-visible');
    if (!sel) return;

    if (!mat) {
        sel.innerHTML = '<option value="" data-factor="1">— เลือกวัสดุก่อน —</option>';
        factorInput.value = '1.0000';
        customWrap.classList.add('hidden');
        return;
    }

    var opts = [];
    opts.push({
        unit_id: mat.base_unit_id,
        label: mat.base_unit + ' (หน่วยย่อย x1)',
        factor: 1,
        cost: mat.last_cost || mat.default_cost || 0,
        is_default: true
    });

    (mat.pack_units || []).forEach(function (pu) {
        if (pu.unit_id === mat.base_unit_id && Math.abs(pu.conversion_factor - 1) < 0.0001) return;
        opts.push({
            unit_id: pu.unit_id,
            label: pu.unit_name + ' (x' + rcvFmtQty(pu.conversion_factor) + ' ' + mat.base_unit + ')',
            factor: pu.conversion_factor,
            cost: pu.last_pack_cost !== null ? pu.last_pack_cost : ((mat.last_cost || mat.default_cost || 0) * pu.conversion_factor),
            is_default: !!pu.is_default_receive
        });
    });

    var html = '';
    var matchedOpt = false;
    var targetUid = selectedUnitId ? parseInt(selectedUnitId, 10) : 0;
    var targetFac = selectedFactor ? parseFloat(selectedFactor) : 0;

    opts.forEach(function (o) {
        var isSel = false;
        if (targetUid > 0) {
            if (o.unit_id === targetUid && (targetFac <= 0 || Math.abs(o.factor - targetFac) < 0.001)) {
                isSel = true;
                matchedOpt = true;
            }
        } else if (o.is_default && !matchedOpt) {
            // ถ้ามี pack ที่ตั้งเป็น is_default_receive ให้เลือกตัวนั้น
            if (o.factor > 1) {
                isSel = true;
                matchedOpt = true;
            }
        }
        html += '<option value="' + o.unit_id + '" data-factor="' + o.factor + '" data-suggest-cost="' + o.cost + '"' + (isSel ? ' selected' : '') + '>'
            + rcvEsc(o.label) + '</option>';
    });

    // เพิ่มตัวเลือกหน่วยบรรจุกำหนดเองจาก RCV_ALL_UNITS
    html += '<optgroup label="กำหนดขนาดบรรจุเอง...">';
    RCV_ALL_UNITS.forEach(function (u) {
        if (u.id === mat.base_unit_id) return;
        var customSel = (!matchedOpt && targetUid === u.id && targetFac > 0);
        if (customSel) matchedOpt = true;
        html += '<option value="' + u.id + '" data-custom="1" data-factor="' + (customSel ? targetFac : '') + '"' + (customSel ? ' selected' : '') + '>'
            + rcvEsc(u.name + ' (ระบุจำนวน ' + mat.base_unit + '/แพ็ค)') + '</option>';
    });
    html += '</optgroup>';

    sel.innerHTML = html;
    if (!matchedOpt && sel.options.length > 0) {
        sel.selectedIndex = 0;
    }

    var curOpt = sel.options[sel.selectedIndex];
    if (curOpt && curOpt.getAttribute('data-custom') === '1') {
        customWrap.classList.remove('hidden');
        var fac = targetFac > 0 ? targetFac : 1;
        customVis.value = fac;
        factorInput.value = fac.toFixed(4);
    } else {
        customWrap.classList.add('hidden');
        var stdFac = curOpt ? (parseFloat(curOpt.getAttribute('data-factor')) || 1) : 1;
        factorInput.value = stdFac.toFixed(4);
    }
}

function rcvSelectMaterialOnRow(tr, mat, packOverride) {
    var mSearch = tr.querySelector('.rcv-mat-search');
    tr.querySelector('.rcv-mat-id').value = mat.id;
    mSearch.value = mat.code + ' — ' + mat.name;
    mSearch.classList.remove('rcv-input-err');
    if (tr._matPop) {
        rcvClosePortal(tr._matPop);
    }

    var uid = packOverride && packOverride.unit_id ? packOverride.unit_id : '';
    var fac = packOverride && packOverride.factor ? packOverride.factor : '';
    rcvPopulateUnitOptions(tr, mat, uid, fac);

    var costInp = tr.querySelector('.rcv-cost-input');
    var sel = tr.querySelector('.rcv-unit-select');
    var curOpt = sel && sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex] : null;
    if (costInp && costInp.value.trim() === '') {
        var sug = packOverride && packOverride.cost !== null && packOverride.cost !== undefined
            ? packOverride.cost
            : (curOpt ? parseFloat(curOpt.getAttribute('data-suggest-cost')) : 0);
        if (sug > 0) {
            costInp.value = (Math.round(sug * 10000) / 10000).toString();
        }
    }

    var wh = rcvCurrentWarehouse();
    var qCb = tr.querySelector('.rcv-quar-cb');
    var qHid = tr.querySelector('.rcv-quar-hidden');
    if (qCb && qHid && (wh.auto_quarantine || mat.req_lot_qc)) {
        qCb.checked = true;
        qHid.value = '1';
    }

    rcvRefreshRowMaterialHint(tr);
    rcvRecalcAll();
    rcvDirty = true;
}

function rcvRefreshRowMaterialHint(tr) {
    var mid = parseInt(tr.querySelector('.rcv-mat-id').value || '0', 10);
    var metaEl = tr.querySelector('.rcv-mat-meta');
    if (!metaEl) return;
    var mat = RCV_MAT_BY_ID[mid];
    if (!mat) {
        metaEl.innerHTML = '';
        return;
    }
    var wh = rcvCurrentWarehouse();
    var stock = (mat.wh_stock && mat.wh_stock[wh.id] !== undefined) ? mat.wh_stock[wh.id] : 0;
    var parts = ['<span>คงเหลือคลังนี้: <strong class="pm-num fl-t-strong">' + rcvFmtQty(stock) + ' ' + rcvEsc(mat.base_unit) + '</strong></span>'];
    if (mat.last_cost > 0) {
        parts.push('<span>ต้นทุนล่าสุด: <span class="pm-num">' + mat.last_cost.toFixed(2) + '</span> บาท/' + rcvEsc(mat.base_unit) + '</span>');
    }
    if (mat.high_alert) {
        parts.push('<span class="fl-status fl-tone-bad"><i class="fa-solid fa-triangle-exclamation"></i> High-Alert Drug</span>');
    }
    if (mat.storage_temp) {
        parts.push('<span class="fl-status fl-tone-info"><i class="fa-solid fa-temperature-low"></i> ' + rcvEsc(mat.storage_temp) + '</span>');
    }
    metaEl.innerHTML = parts.join(' · ');
}

function rcvRefreshRowExpiryHint(tr) {
    var txtEl  = tr.querySelector('.rcv-exp-text');
    var wrapEl = txtEl ? (txtEl.closest('.fl-date') || txtEl) : null;
    var isoEl  = tr.querySelector('.rcv-exp-iso');
    var hintEl = tr.querySelector('.rcv-exp-hint');
    if (!txtEl || !isoEl || !hintEl) return;

    var parsed = rcvParseExpiryToIso(txtEl.value);
    if (!parsed.valid) {
        isoEl.value = '';
        wrapEl.classList.add('rcv-input-err');
        hintEl.innerHTML = '<span style="color:var(--danger-soft-ink);"><i class="fa-solid fa-circle-exclamation"></i> รูปแบบวันที่ไม่ถูกต้อง (เช่น 30/06/2571 หรือ 06/71)</span>';
        return;
    }
    wrapEl.classList.remove('rcv-input-err');
    isoEl.value = parsed.iso;

    if (!parsed.iso) {
        hintEl.innerHTML = '';
        return;
    }

    var todayMidnight = new Date();
    todayMidnight.setHours(0, 0, 0, 0);
    var expParts = parsed.iso.split('-');
    var expDt = new Date(parseInt(expParts[0], 10), parseInt(expParts[1], 10) - 1, parseInt(expParts[2], 10));
    var diffDays = Math.round((expDt.getTime() - todayMidnight.getTime()) / 86400000);
    var wh = rcvCurrentWarehouse();

    if (diffDays < 0) {
        wrapEl.classList.add('rcv-input-err');
        hintEl.innerHTML = '<span style="color:var(--danger-soft-ink);font-weight:600;"><i class="fa-solid fa-ban"></i> หมดอายุแล้ว (' + rcvFormatThaiLongDate(parsed.iso) + ')</span>';
    } else if (diffDays <= (wh.warn_days || 90)) {
        hintEl.innerHTML = '<span style="color:var(--warn-soft-ink);font-weight:600;"><i class="fa-solid fa-triangle-exclamation"></i> อายุสั้น เหลือ ' + diffDays + ' วัน (' + rcvFormatThaiLongDate(parsed.iso) + ')</span>';
    } else {
        var months = Math.floor(diffDays / 30);
        var yrs = Math.floor(months / 12);
        var remM = months % 12;
        var durTxt = yrs > 0 ? (yrs + ' ปี' + (remM > 0 ? ' ' + remM + ' ด.' : '')) : (months + ' เดือน');
        hintEl.innerHTML = '<span style="color:var(--ok-soft-ink);"><i class="fa-solid fa-calendar-check"></i> ' + rcvFormatThaiLongDate(parsed.iso) + ' (อีก ~' + durTxt + ')</span>';
    }
}

function rcvRecalcAll() {
    var rows = document.querySelectorAll('#rcvRowsBody tr.rcv-row');
    var onlyOne = rows.length <= 1;
    var subtotal = 0;
    var totalBaseUnits = 0;

    rows.forEach(function (tr, idx) {
        var idxCell = tr.querySelector('.rcv-row-idx');
        if (idxCell) idxCell.textContent = String(idx + 1);

        var delBtn = tr.querySelector('.rcv-btn-del');
        if (delBtn) delBtn.disabled = onlyOne;

        var mid    = parseInt(tr.querySelector('.rcv-mat-id').value || '0', 10);
        var mat    = RCV_MAT_BY_ID[mid] || null;
        var factor = parseFloat(tr.querySelector('.rcv-factor-input').value || '1') || 1;
        var inQty  = parseFloat(tr.querySelector('.rcv-qty-input').value || '0');
        var pCost  = parseFloat(tr.querySelector('.rcv-cost-input').value || '0');

        var baseQty = (!isNaN(inQty) && inQty > 0) ? (inQty * factor) : 0;
        var lineAmt = (!isNaN(inQty) && inQty > 0 && !isNaN(pCost) && pCost >= 0) ? (inQty * pCost) : 0;
        var baseUnitCost = (baseQty > 0 && !isNaN(pCost) && pCost >= 0) ? (lineAmt / baseQty) : 0;

        subtotal += lineAmt;
        totalBaseUnits += baseQty;

        var qtyHint  = tr.querySelector('.rcv-base-qty-hint');
        var costHint = tr.querySelector('.rcv-base-cost-hint');
        var lineEl   = tr.querySelector('.rcv-line-total');

        if (lineEl) lineEl.textContent = rcvFmtMoney(lineAmt);

        if (qtyHint) {
            if (mat && baseQty > 0) {
                qtyHint.textContent = '= เข้าจริง ' + rcvFmtQty(baseQty) + ' ' + mat.base_unit;
            } else {
                qtyHint.textContent = '';
            }
        }

        if (costHint) {
            if (mat && !isNaN(pCost) && pCost > 0) {
                var html = (factor !== 1 ? ('= ' + baseUnitCost.toFixed(4) + ' บาท/' + rcvEsc(mat.base_unit)) : '');
                var refCost = mat.last_cost || mat.default_cost || 0;
                if (refCost > 0 && baseUnitCost > 0) {
                    var pct = ((baseUnitCost - refCost) / refCost) * 100;
                    if (Math.abs(pct) > 20) {
                        var sign = pct > 0 ? '+' : '';
                        html += (html ? '<br>' : '') + '<span style="color:var(--warn-soft-ink);font-weight:600;"><i class="fa-solid fa-triangle-exclamation"></i> ' + sign + Math.round(pct) + '% จากล่าสุด</span>';
                    }
                }
                costHint.innerHTML = html;
            } else {
                costHint.innerHTML = '';
            }
        }
    });

    document.getElementById('rcvRowCountBadge').textContent = String(rows.length);
    document.getElementById('rcvSumUnitsText').textContent = rcvFmtQty(totalBaseUnits);
    document.getElementById('rcvSubtotalText').textContent = rcvFmtMoney(subtotal);

    var disc = parseFloat(document.getElementById('f_discount_amount').value || '0');
    if (isNaN(disc) || disc < 0) disc = 0;
    var afterDisc = Math.max(0, subtotal - disc);
    var vatMode = document.getElementById('f_vat_mode').value;

    var discRow = document.getElementById('rcvDiscountRow');
    discRow.style.display = disc > 0 ? 'flex' : 'none';
    document.getElementById('rcvDiscountText').textContent = rcvFmtMoney(disc);

    var vatRow   = document.getElementById('rcvVatRow');
    var vatLabel = document.getElementById('rcvVatLabel');
    var vatText  = document.getElementById('rcvVatText');
    var grand    = afterDisc;

    if (vatMode === 'excluded') {
        var vatEx = Math.round(afterDisc * 7) / 100;
        grand = afterDisc + vatEx;
        vatRow.style.display = 'flex';
        vatLabel.textContent = 'บวกภาษีมูลค่าเพิ่ม 7% (Excl. VAT)';
        vatText.textContent = '+' + rcvFmtMoney(vatEx);
    } else if (vatMode === 'included') {
        var vatIn = afterDisc - (afterDisc * 100 / 107);
        vatRow.style.display = 'flex';
        vatLabel.textContent = 'ภาษีมูลค่าเพิ่ม 7% ที่รวมอยู่แล้ว (Incl. VAT)';
        vatText.textContent = rcvFmtMoney(vatIn);
    } else {
        vatRow.style.display = 'none';
    }

    document.getElementById('rcvGrandTotal').textContent = rcvFmtMoney(grand);
}

// ---------------------------------------------------------------------------
// Event Delegation สำหรับตารางรายการ
// ---------------------------------------------------------------------------
(function () {
    var tbody = document.getElementById('rcvRowsBody');

    function openRowMatPortal(inp) {
        var tr = inp.closest('tr.rcv-row');
        var pop = inp._comboPop || (tr ? tr._matPop : null);
        if (!pop) return;
        var list = rcvFilterMaterialsForWarehouse(inp.value);
        pop.innerHTML = list.length
            ? list.map(rcvRenderMaterialOptionHtml).join('')
            : '<div class="px-3 py-2 text-xs fl-t-sub">ไม่พบวัสดุที่ตรงกับคำค้นหา</div>';
        rcvOpenPortal(inp, pop);
    }

    tbody.addEventListener('focusin', function (e) {
        if (e.target.classList.contains('rcv-mat-search')) {
            openRowMatPortal(e.target);
        }
    });

    tbody.addEventListener('keydown', function (e) {
        if (e.target.classList.contains('rcv-mat-search')) {
            var inp = e.target;
            var tr  = inp.closest('tr.rcv-row');
            var pop = inp._comboPop || (tr ? tr._matPop : null);
            if (!pop) return;
            rcvHandlePortalKeynav(e, inp, pop, {
                onOpen: function () { openRowMatPortal(inp); },
                selectFirstOnEnter: true,
                onSelect: function (opt) {
                    var ownerRow = pop._comboRow || tr;
                    var mid = parseInt(opt.getAttribute('data-mid'), 10);
                    var chosenMat = RCV_MAT_BY_ID[mid];
                    if (ownerRow && chosenMat) {
                        rcvSelectMaterialOnRow(ownerRow, chosenMat);
                        var qEl = ownerRow.querySelector('.rcv-qty-input');
                        if (qEl) qEl.focus();
                    }
                }
            });
        }
    });

    tbody.addEventListener('input', function (e) {
        rcvDirty = true;
        var t = e.target;
        var tr = t.closest('tr.rcv-row');
        if (!tr) return;

        if (t.classList.contains('rcv-mat-search')) {
            tr.querySelector('.rcv-mat-id').value = '';
            var pop = t._comboPop || tr._matPop;
            if (pop) {
                var list = rcvFilterMaterialsForWarehouse(t.value);
                pop.innerHTML = list.length
                    ? list.map(rcvRenderMaterialOptionHtml).join('')
                    : '<div class="px-3 py-2 text-xs fl-t-sub">ไม่พบวัสดุที่ตรงกับคำค้นหา</div>';
                rcvOpenPortal(t, pop);
            }
            rcvRefreshRowMaterialHint(tr);
            rcvRecalcAll();
        } else if (t.classList.contains('rcv-qty-input') || t.classList.contains('rcv-cost-input')) {
            t.classList.remove('rcv-input-err');
            rcvRecalcAll();
        } else if (t.classList.contains('rcv-factor-visible')) {
            var fv = parseFloat(t.value || '1');
            tr.querySelector('.rcv-factor-input').value = (!isNaN(fv) && fv > 0 ? fv : 1).toFixed(4);
            rcvRecalcAll();
        } else if (t.classList.contains('rcv-exp-text')) {
            rcvRefreshRowExpiryHint(tr);
        } else if (t.classList.contains('rcv-lot-input')) {
            t.classList.remove('rcv-input-err');
        }
    });

    tbody.addEventListener('change', function (e) {
        rcvDirty = true;
        var t = e.target;
        var tr = t.closest('tr.rcv-row');
        if (!tr) return;

        if (t.classList.contains('rcv-unit-select')) {
            var opt = t.options[t.selectedIndex];
            var customWrap = tr.querySelector('.rcv-custom-factor-wrap');
            var customVis  = tr.querySelector('.rcv-factor-visible');
            var factorInp  = tr.querySelector('.rcv-factor-input');
            if (opt && opt.getAttribute('data-custom') === '1') {
                customWrap.classList.remove('hidden');
                var cf = parseFloat(customVis.value || '1') || 1;
                customVis.value = cf;
                factorInp.value = cf.toFixed(4);
                customVis.focus();
            } else {
                customWrap.classList.add('hidden');
                var sf = opt ? (parseFloat(opt.getAttribute('data-factor')) || 1) : 1;
                factorInp.value = sf.toFixed(4);
                var sugCost = opt ? parseFloat(opt.getAttribute('data-suggest-cost')) : 0;
                var costEl = tr.querySelector('.rcv-cost-input');
                if (costEl && sugCost > 0) {
                    costEl.value = (Math.round(sugCost * 10000) / 10000).toString();
                }
            }
            rcvRecalcAll();
        } else if (t.classList.contains('rcv-quar-cb')) {
            tr.querySelector('.rcv-quar-hidden').value = t.checked ? '1' : '0';
        } else if (t.classList.contains('rcv-exp-text')) {
            var p2 = rcvParseExpiryToIso(t.value);
            if (p2.valid && p2.display) {
                t.value = p2.display;
            }
            rcvRefreshRowExpiryHint(tr);
        }
    });

    tbody.addEventListener('click', function (e) {
        var splitBtn = e.target.closest('.rcv-btn-split');
        if (splitBtn) {
            var tr = splitBtn.closest('tr.rcv-row');
            var mid = tr.querySelector('.rcv-mat-id').value;
            if (!mid) {
                window.pmAlert('กรุณาเลือกวัสดุในแถวนี้ก่อนกดแตกล็อตเพิ่ม', 'info');
                return;
            }
            var cloned = rcvAddRow({
                material_id: mid,
                input_unit_id: tr.querySelector('.rcv-unit-select').value,
                conversion_factor: tr.querySelector('.rcv-factor-input').value,
                input_qty: '',
                pack_unit_cost: tr.querySelector('.rcv-cost-input').value,
                lot_no: '',
                expiry_date: '',
                is_quarantined: tr.querySelector('.rcv-quar-cb').checked ? 1 : 0
            });
            tr.insertAdjacentElement('afterend', cloned);
            rcvRecalcAll();
            cloned.querySelector('.rcv-qty-input').focus();
            rcvDirty = true;
            return;
        }

        var delBtn = e.target.closest('.rcv-btn-del');
        if (delBtn) {
            var rows = tbody.querySelectorAll('tr.rcv-row');
            if (rows.length <= 1) return;
            var delTr = delBtn.closest('tr.rcv-row');
            rcvDestroyRowPortal(delTr);
            delTr.remove();
            rcvRecalcAll();
            rcvDirty = true;
            return;
        }
    });
})();

// ---------------------------------------------------------------------------
// GS1-128 & Barcode / Quick-Add Search Bar (+ F2 Shortcut + Camera Scanner)
// ---------------------------------------------------------------------------
function rcvParseGs1Barcode(code) {
    var raw = String(code || '').trim();
    var out = { gtin: '', lot: '', expiryIso: '' };

    // รูปแบบมีวงเล็บ เช่น (01)08850123456789(17)280630(10)LOT123
    if (raw.indexOf('(01)') !== -1) {
        var m01 = raw.match(/\(01\)(\d{14})/);
        if (m01) out.gtin = m01[1];
        var m17 = raw.match(/\(17\)(\d{6})/);
        if (m17) out.expiryIso = rcvGs1YymmddToIso(m17[1]);
        var m10 = raw.match(/\(10\)([^\(\x1d]+)/);
        if (m10) out.lot = m10[1].trim();
        return out;
    }

    // รูปแบบดิบจากหัวอ่าน GS1-128: 01 + 14 หลัก + 17 + YYMMDD + 10 + LOT
    var clean = raw.replace(/^\]C1/, '');
    var rawMatch = clean.match(/^01(\d{14})(.*)$/);
    if (rawMatch) {
        out.gtin = rawMatch[1];
        var rest = rawMatch[2];
        var safety = 0;
        while (rest.length >= 2 && safety++ < 6) {
            if (rest.indexOf('17') === 0 && rest.length >= 8) {
                out.expiryIso = rcvGs1YymmddToIso(rest.substring(2, 8));
                rest = rest.substring(8);
            } else if (rest.indexOf('11') === 0 && rest.length >= 8) {
                rest = rest.substring(8);
            } else if (rest.indexOf('10') === 0) {
                var gsPos = rest.indexOf('\x1d');
                out.lot = gsPos !== -1 ? rest.substring(2, gsPos) : rest.substring(2);
                break;
            } else {
                break;
            }
        }
    }
    return out;
}

function rcvGs1YymmddToIso(yymmdd) {
    if (!/^\d{6}$/.test(yymmdd)) return '';
    var yy = 2000 + parseInt(yymmdd.substring(0, 2), 10);
    var mm = parseInt(yymmdd.substring(2, 4), 10);
    var dd = parseInt(yymmdd.substring(4, 6), 10);
    if (mm < 1 || mm > 12) return '';
    if (dd === 0) dd = new Date(yy, mm, 0).getDate();
    return yy + '-' + String(mm).padStart(2, '0') + '-' + String(dd).padStart(2, '0');
}

function rcvHandleScannedOrChosenCode(rawText) {
    var q = String(rawText || '').trim();
    if (!q) return false;

    var gs1 = rcvParseGs1Barcode(q);
    var lookupKeys = [q.toLowerCase()];
    if (gs1.gtin) {
        lookupKeys.unshift(gs1.gtin.toLowerCase());
        if (gs1.gtin.charAt(0) === '0') {
            lookupKeys.push(gs1.gtin.substring(1).toLowerCase());
        }
    }

    var foundMat = null;
    var foundPack = null;

    for (var i = 0; i < RCV_MATERIALS.length; i++) {
        var m = RCV_MATERIALS[i];
        if (lookupKeys.indexOf(m.code.toLowerCase()) !== -1 || (m.barcode && lookupKeys.indexOf(m.barcode.toLowerCase()) !== -1)) {
            foundMat = m;
            break;
        }
        var packs = m.pack_units || [];
        for (var j = 0; j < packs.length; j++) {
            if (packs[j].barcode && lookupKeys.indexOf(packs[j].barcode.toLowerCase()) !== -1) {
                foundMat = m;
                foundPack = {
                    unit_id: packs[j].unit_id,
                    factor: packs[j].conversion_factor,
                    cost: packs[j].last_pack_cost
                };
                break;
            }
        }
        if (foundMat) break;
    }

    if (!foundMat) return false;

    rcvAppendOrFillMaterial(foundMat, foundPack, gs1.lot, gs1.expiryIso);
    return true;
}

function rcvAppendOrFillMaterial(mat, packOverride, lotNo, expiryIso) {
    var emptyRow = null;
    document.querySelectorAll('#rcvRowsBody tr.rcv-row').forEach(function (tr) {
        if (!emptyRow && !tr.querySelector('.rcv-mat-id').value) {
            emptyRow = tr;
        }
    });
    var targetTr = emptyRow || rcvAddRow();
    rcvSelectMaterialOnRow(targetTr, mat, packOverride);

    var qtyEl = targetTr.querySelector('.rcv-qty-input');
    if (qtyEl && qtyEl.value.trim() === '') {
        qtyEl.value = '1';
    }
    if (lotNo) {
        targetTr.querySelector('.rcv-lot-input').value = lotNo;
    }
    if (expiryIso) {
        var p = rcvParseExpiryToIso(expiryIso);
        targetTr.querySelector('.rcv-exp-text').value = p.display;
        rcvRefreshRowExpiryHint(targetTr);
    }
    rcvRecalcAll();
    qtyEl.focus();
    qtyEl.select();
}

(function () {
    var qInput = document.getElementById('rcvQuickScanInput');
    var qPop   = document.getElementById('rcvQuickScanPop');
    if (!qInput || !qPop) return;

    rcvBindPortal(qInput, qPop, null);

    function renderQuickScanList() {
        var val = qInput.value.trim();
        if (!val) {
            rcvClosePortal(qPop);
            return;
        }
        var list = rcvFilterMaterialsForWarehouse(val);
        qPop.innerHTML = list.length
            ? list.map(rcvRenderMaterialOptionHtml).join('')
            : '<div class="px-3 py-2 text-xs fl-t-sub">ไม่พบวัสดุที่ตรงกับคำค้น/บาร์โค้ดนี้</div>';
        rcvOpenPortal(qInput, qPop);
    }

    function pickQuickScanOpt(opt) {
        if (!opt) return;
        var mid = parseInt(opt.getAttribute('data-mid'), 10);
        if (RCV_MAT_BY_ID[mid]) {
            rcvAppendOrFillMaterial(RCV_MAT_BY_ID[mid], null, '', '');
            qInput.value = '';
            rcvClosePortal(qPop);
        }
    }

    qInput.addEventListener('focus', function () {
        if (qInput.value.trim()) renderQuickScanList();
    });

    qInput.addEventListener('input', renderQuickScanList);

    qInput.addEventListener('keydown', function (e) {
        rcvHandlePortalKeynav(e, qInput, qPop, {
            onOpen: renderQuickScanList,
            selectFirstOnEnter: true,
            onBarcodeEnter: function () {
                if (rcvHandleScannedOrChosenCode(qInput.value)) {
                    qInput.value = '';
                    rcvClosePortal(qPop);
                    return true;
                }
                return false;
            },
            onSelect: pickQuickScanOpt
        });
    });

    qPop.addEventListener('mousedown', function (e) {
        var opt = e.target.closest('.rcv-combo-opt');
        if (!opt) return;
        e.preventDefault();
        pickQuickScanOpt(opt);
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'F2') {
            e.preventDefault();
            qInput.focus();
            qInput.select();
        }
    });
})();

function rcvOpenCameraScanner() {
    var modal = document.getElementById('rcvCameraModal');
    if (!modal) return;
    if (typeof Html5Qrcode === 'undefined') {
        window.pmAlert('เบราว์เซอร์ไม่สามารถโหลดโมดูลสแกนกล้องได้ กรุณาใช้เครื่องยิงบาร์โค้ด USB หรือพิมพ์ค้นหาแทน', 'warning');
        return;
    }
    if (!modal.open) modal.showModal();
    rcvHtml5Qr = new Html5Qrcode('rcvQrReader');
    rcvHtml5Qr.start(
        { facingMode: 'environment' },
        { fps: 10, qrbox: { width: 250, height: 150 } },
        function (decodedText) {
            var matched = rcvHandleScannedOrChosenCode(decodedText);
            rcvCloseCameraScanner();
            if (!matched) {
                var qInput = document.getElementById('rcvQuickScanInput');
                qInput.value = decodedText;
                qInput.focus();
                window.pmAlert('อ่านรหัส "' + decodedText + '" แล้ว แต่ไม่ตรงกับบาร์โค้ดในทะเบียน กรุณาเลือกจับคู่วัสดุจากช่องค้นหา', 'info');
            }
        },
        function () {}
    ).catch(function () {
        rcvCloseCameraScanner();
        window.pmAlert('ไม่สามารถเปิดกล้องได้ กรุณาอนุญาตสิทธิ์การใช้กล้องบนเบราว์เซอร์ (ต้องใช้งานผ่าน HTTPS หรือ localhost)', 'warning');
    });
}

function rcvCloseCameraScanner() {
    var modal = document.getElementById('rcvCameraModal');
    if (rcvHtml5Qr) {
        var qr = rcvHtml5Qr;
        rcvHtml5Qr = null;
        qr.stop().then(function () { qr.clear(); }).catch(function () {});
    }
    if (modal && modal.open) modal.close();
}

// ---------------------------------------------------------------------------
// ดึงรายการจากใบตรวจรับผ่าน AJAX โดยไม่เสียบริบทหน้า
// ---------------------------------------------------------------------------
function rcvPullInspection(inspId) {
    fetch(RCV_AJAX_URL + '?ajax=inspection&id=' + encodeURIComponent(inspId), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            if (!res.ok || !res.inspection) {
                window.pmAlert(res.message || 'ไม่พบข้อมูลใบตรวจรับ', 'error');
                return;
            }
            var ins = res.inspection;
            document.getElementById('f_inspection_id').value = ins.id || '';
            document.getElementById('f_contract_id').value = ins.contract_id || '';
            if (ins.vendor_id) {
                document.getElementById('f_vendor_id').value = ins.vendor_id;
                document.getElementById('f_vendor_search').value = ins.vendor_name || '';
                document.getElementById('rcvVendorClearBtn').classList.remove('hidden');
            }
            if (ins.invoice_no) document.getElementById('f_invoice_no').value = ins.invoice_no;
            if (ins.delivery_note_no) document.getElementById('f_delivery_note_no').value = ins.delivery_note_no;
            if (ins.inspection_date) {
                document.getElementById('f_receipt_date').value = ins.inspection_date;
                rcvUpdateReceiptDateHint();
            }

            var badge = document.getElementById('rcvLinkedInspBadge');
            if (badge) {
                badge.innerHTML = '<i class="fa-solid fa-link"></i> เชื่อมใบตรวจรับ ' + rcvEsc(ins.doc_no || ('#' + ins.id));
                badge.classList.remove('hidden');
            }

            rcvClearAllRows();
            var wh = rcvCurrentWarehouse();
            (ins.items || []).forEach(function (it) {
                rcvAddRow({
                    material_id: it.material_id,
                    input_unit_id: it.unit_id || '',
                    conversion_factor: '1.0000',
                    input_qty: parseFloat(it.qty || '0').toString(),
                    pack_unit_cost: it.unit_cost || '0',
                    lot_no: '',
                    expiry_date: '',
                    inspection_item_id: it.inspection_item_id || '',
                    is_quarantined: wh.auto_quarantine ? 1 : 0
                });
            });
            if ((ins.items || []).length === 0) {
                rcvAddRow();
            }
            document.getElementById('rcvInspectModal').close();
            rcvDirty = true;
        })
        .catch(function () {
            window.location.href = RCV_AJAX_URL + '?inspection_id=' + encodeURIComponent(inspId);
        });
}

// ---------------------------------------------------------------------------
// Layout Mode (Spreadsheet vs Card), Draft Submit & 2-Step Pre-Post Verification
// ---------------------------------------------------------------------------
function rcvSetLayoutMode(mode) {
    var box = document.getElementById('rcvItemsBox');
    var tblBtn = document.getElementById('rcvModeTableBtn');
    var crdBtn = document.getElementById('rcvModeCardBtn');
    var isCard = (mode === 'card');
    if (box) box.classList.toggle('rcv-card-mode', isCard);
    if (tblBtn) tblBtn.classList.toggle('fl-on', !isCard);
    if (crdBtn) crdBtn.classList.toggle('fl-on', isCard);
}

function rcvSubmitAsDraft() {
    var hasAnyMat = false;
    document.querySelectorAll('#rcvRowsBody tr.rcv-row').forEach(function (tr) {
        if (tr.querySelector('.rcv-mat-id').value) hasAnyMat = true;
        rcvRefreshRowExpiryHint(tr);
    });
    if (!hasAnyMat) {
        window.pmAlert('กรุณาเลือกวัสดุอย่างน้อย 1 รายการก่อนบันทึกร่าง', 'warning');
        return;
    }
    document.getElementById('rcvFormAction').value = 'save_draft';
    rcvSubmitting = true;
    rcvDirty = false;
    var btn = document.getElementById('rcvSaveDraftBtn');
    btn.disabled = true;
    document.getElementById('rcvSaveDraftLabel').textContent = 'กำลังบันทึกร่าง...';
    document.getElementById('rcvForm').submit();
}

function rcvOpenPrePostReview() {
    var wh = rcvCurrentWarehouse();
    var rows = document.querySelectorAll('#rcvRowsBody tr.rcv-row');
    var validItems = [];
    var firstErrEl = null;
    var firstErrMsg = '';
    var hasQuarantine = false;
    var anomalyCount = 0;
    var todayIso = new Date().toISOString().slice(0, 10);

    rows.forEach(function (tr, idx) {
        var lineNo = idx + 1;
        var midStr = tr.querySelector('.rcv-mat-id').value;
        var qtyStr = tr.querySelector('.rcv-qty-input').value.trim();
        var cstStr = tr.querySelector('.rcv-cost-input').value.trim();
        var lotStr = tr.querySelector('.rcv-lot-input').value.trim();
        var expTxt = tr.querySelector('.rcv-exp-text').value.trim();

        if (!midStr && !qtyStr && !cstStr && !lotStr && !expTxt) {
            return; // แถวว่างข้ามอัตโนมัติ
        }

        if (!midStr || !RCV_MAT_BY_ID[parseInt(midStr, 10)]) {
            var mInp = tr.querySelector('.rcv-mat-search');
            mInp.classList.add('rcv-input-err');
            if (!firstErrEl) { firstErrEl = mInp; firstErrMsg = 'แถวที่ ' + lineNo + ': กรุณาเลือกวัสดุจากรายการค้นหา'; }
            return;
        }
        var mat = RCV_MAT_BY_ID[parseInt(midStr, 10)];

        var qty = parseFloat(qtyStr);
        if (isNaN(qty) || qty <= 0) {
            var qInp = tr.querySelector('.rcv-qty-input');
            qInp.classList.add('rcv-input-err');
            if (!firstErrEl) { firstErrEl = qInp; firstErrMsg = 'แถวที่ ' + lineNo + ' (' + mat.code + '): กรุณาระบุจำนวนที่รับมากกว่า 0'; }
            return;
        }

        var cost = parseFloat(cstStr);
        if (cstStr === '' || isNaN(cost) || cost < 0) {
            var cInp = tr.querySelector('.rcv-cost-input');
            cInp.classList.add('rcv-input-err');
            if (!firstErrEl) { firstErrEl = cInp; firstErrMsg = 'แถวที่ ' + lineNo + ' (' + mat.code + '): กรุณาระบุราคาต่อหน่วยรับ (0 หรือมากกว่า)'; }
            return;
        }

        if (wh.require_lot && !lotStr) {
            var lInp = tr.querySelector('.rcv-lot-input');
            lInp.classList.add('rcv-input-err');
            if (!firstErrEl) { firstErrEl = lInp; firstErrMsg = 'แถวที่ ' + lineNo + ' (' + mat.code + '): คลัง "' + wh.name_th + '" บังคับระบุเลขล็อต'; }
            return;
        }

        var expParsed = rcvParseExpiryToIso(expTxt);
        var eInp  = tr.querySelector('.rcv-exp-text');
        var eWrap = eInp ? (eInp.closest('.fl-date') || eInp) : eInp;
        if (!expParsed.valid) {
            eWrap.classList.add('rcv-input-err');
            if (!firstErrEl) { firstErrEl = eInp; firstErrMsg = 'แถวที่ ' + lineNo + ' (' + mat.code + '): รูปแบบวันหมดอายุไม่ถูกต้อง'; }
            return;
        }
        if (wh.require_expiry && !expParsed.iso) {
            eWrap.classList.add('rcv-input-err');
            if (!firstErrEl) { firstErrEl = eInp; firstErrMsg = 'แถวที่ ' + lineNo + ' (' + mat.code + '): คลัง "' + wh.name_th + '" บังคับระบุวันหมดอายุ'; }
            return;
        }
        if (expParsed.iso && expParsed.iso < todayIso) {
            eWrap.classList.add('rcv-input-err');
            if (!firstErrEl) { firstErrEl = eInp; firstErrMsg = 'แถวที่ ' + lineNo + ' (' + mat.code + '): วันหมดอายุผ่านมาแล้ว ไม่สามารถรับเข้าคลังปกติได้'; }
            return;
        }
        tr.querySelector('.rcv-exp-iso').value = expParsed.iso;

        var uSel = tr.querySelector('.rcv-unit-select');
        var uName = (uSel && uSel.options[uSel.selectedIndex]) ? uSel.options[uSel.selectedIndex].text.split(' (')[0] : mat.base_unit;
        var factor = parseFloat(tr.querySelector('.rcv-factor-input').value || '1') || 1;
        var baseQty = qty * factor;
        var lineTotal = qty * cost;
        var baseCost = baseQty > 0 ? (lineTotal / baseQty) : 0;
        var isQuar = tr.querySelector('.rcv-quar-cb').checked;
        if (isQuar) hasQuarantine = true;

        var refCost = mat.last_cost || mat.default_cost || 0;
        if (refCost > 0 && baseCost > 0 && Math.abs((baseCost - refCost) / refCost) > 0.2) {
            anomalyCount++;
        }

        validItems.push({
            mat: mat,
            inQty: qty,
            uName: uName,
            factor: factor,
            baseQty: baseQty,
            baseCost: baseCost,
            lineTotal: lineTotal,
            lot: lotStr || '-',
            expIso: expParsed.iso,
            isQuar: isQuar
        });
    });

    if (firstErrEl) {
        firstErrEl.focus();
        firstErrEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
        window.pmAlert(firstErrMsg, 'warning');
        return;
    }

    if (validItems.length === 0) {
        window.pmAlert('กรุณาเพิ่มรายการวัสดุที่รับเข้าอย่างน้อย 1 รายการ', 'warning');
        return;
    }

    // วาดตารางสรุปใน Modal ตรวจสอบก่อนโพสต์จริง
    document.getElementById('rcvReviewQuarantineAlert').classList.toggle('hidden', !hasQuarantine);
    var anomBox = document.getElementById('rcvReviewAnomalyAlert');
    if (anomalyCount > 0) {
        document.getElementById('rcvReviewAnomalyText').textContent = 'พบ ' + anomalyCount + ' รายการที่ต้นทุนต่อหน่วยย่อยต่างจากราคาล่าสุดเกิน 20% กรุณาตรวจเช็กว่าเลือกหน่วยแพ็ค/หน่วยย่อยถูกต้องก่อนกดยืนยัน';
        anomBox.classList.remove('hidden');
    } else {
        anomBox.classList.add('hidden');
    }

    var rDate = document.getElementById('f_receipt_date').value;
    var src   = document.getElementById('f_vendor_search').value.trim() || '-';
    var invNo = document.getElementById('f_invoice_no').value.trim() || '-';
    var dnNo  = document.getElementById('f_delivery_note_no').value.trim() || '-';

    document.getElementById('rcvReviewHeaderSummary').innerHTML = ''
        + '<div><dt>คลังวัสดุที่รับเข้า</dt><dd>' + rcvEsc(wh.code + ' — ' + wh.name_th) + '</dd></div>'
        + '<div><dt>วันที่รับเข้า</dt><dd>' + rcvEsc(rcvFormatThaiLongDate(rDate)) + '</dd></div>'
        + '<div><dt>ผู้ขาย / แหล่งที่มา</dt><dd>' + rcvEsc(src) + '</dd></div>'
        + '<div><dt>ใบส่งของ / ใบกำกับภาษี</dt><dd>' + rcvEsc(dnNo + ' / ' + invNo) + '</dd></div>';

    var bodyHtml = '';
    validItems.forEach(function (it, i) {
        var qBadge = it.isQuar ? ' <span class="fl-status fl-tone-bad">กักกันรอ QC</span>' : '';
        bodyHtml += '<tr>'
            + '<td class="pm-num">' + (i + 1) + '</td>'
            + '<td><strong class="fl-t-strong pm-num">' + rcvEsc(it.mat.code) + '</strong> — ' + rcvEsc(it.mat.name) + qBadge + '</td>'
            + '<td class="pm-num-r">' + rcvFmtQty(it.inQty) + ' ' + rcvEsc(it.uName) + '</td>'
            + '<td class="pm-num-r font-bold fl-t-brand">' + rcvFmtQty(it.baseQty) + ' ' + rcvEsc(it.mat.base_unit) + '</td>'
            + '<td class="pm-num-r">' + it.baseCost.toFixed(4) + '</td>'
            + '<td class="text-xs">' + rcvEsc(it.lot) + (it.expIso ? ('<span class="block fl-t-sub">หมดอายุ ' + rcvEsc(rcvFormatThaiLongDate(it.expIso)) + '</span>') : '') + '</td>'
            + '<td class="pm-num-r font-semibold">' + rcvFmtMoney(it.lineTotal) + '</td>'
        + '</tr>';
    });
    document.getElementById('rcvReviewItemsBody').innerHTML = bodyHtml;

    var grandTxt = document.getElementById('rcvGrandTotal').textContent;
    document.getElementById('rcvReviewItemsFoot').innerHTML = '<tr>'
        + '<td colspan="6" class="text-right">ยอดสุทธิทั้งสิ้น (รวมส่วนลด/VAT ตามที่เลือก)</td>'
        + '<td class="pm-num-r text-base">' + rcvEsc(grandTxt) + ' บาท</td>'
        + '</tr>';

    document.getElementById('rcvReviewModal').showModal();
}

function rcvConfirmFinalPost() {
    document.getElementById('rcvFormAction').value = 'post_receipt';
    rcvSubmitting = true;
    rcvDirty = false;
    var btn = document.getElementById('rcvConfirmPostBtn');
    btn.disabled = true;
    document.getElementById('rcvConfirmPostLabel').textContent = 'กำลังบันทึกเข้าคลัง...';
    document.getElementById('rcvForm').submit();
}

// ---------------------------------------------------------------------------
// Initialization & Unsaved-Changes Guard
// ---------------------------------------------------------------------------
(function () {
    RCV_INITIAL_ROWS.forEach(function (row) { rcvAddRow(row); });
    rcvSyncWarehouseRules(false);
    rcvUpdateReceiptDateHint();

    // ผูกปฏิทิน พ.ศ. ให้แถวเริ่มต้นหลังจาก footer.php โหลด fl_thai_date.js เสร็จสมบูรณ์
    function rcvBindAllExpiryPickers() {
        document.querySelectorAll('#rcvRowsBody tr.rcv-row').forEach(rcvBindRowExpiryPicker);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', rcvBindAllExpiryPickers);
    } else {
        setTimeout(rcvBindAllExpiryPickers, 0);
    }

    if (window.innerWidth < 768) {
        rcvSetLayoutMode('card');
    }

    document.getElementById('f_warehouse_id').addEventListener('change', function () {
        rcvDirty = true;
        rcvSyncWarehouseRules(true);
    });
    document.getElementById('f_receipt_date').addEventListener('change', function () {
        rcvDirty = true;
        rcvUpdateReceiptDateHint();
    });
    document.getElementById('f_vat_mode').addEventListener('change', function () {
        rcvDirty = true;
        rcvRecalcAll();
    });
    document.getElementById('f_discount_amount').addEventListener('input', function () {
        rcvDirty = true;
        rcvRecalcAll();
    });

    var delForm = document.getElementById('rcvDeleteDraftForm');
    if (delForm) {
        delForm.addEventListener('submit', function (e) {
            if (delForm.dataset.confirmed === '1') return;
            e.preventDefault();
            window.pmConfirm('ยืนยันลบร่างใบรับเข้านี้? (ข้อมูลในร่างจะถูกลบและไม่สามารถกู้คืนได้)', {
                title: 'ยืนยันการลบร่างใบรับเข้า',
                confirmText: 'ลบร่าง',
                danger: true
            }).then(function (ok) {
                if (ok) {
                    delForm.dataset.confirmed = '1';
                    rcvSubmitting = true;
                    rcvDirty = false;
                    delForm.submit();
                }
            });
        });
    }

    window.addEventListener('beforeunload', function (e) {
        if (rcvDirty && !rcvSubmitting) {
            e.preventDefault();
            e.returnValue = 'คุณมีรายการวัสดุที่กรอกค้างไว้ยังไม่ได้บันทึกร่างหรือยืนยันรับเข้าคลัง';
        }
    });
})();
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
