<?php
// src/modules/inventory/receiving.php — รับวัสดุเข้าคลัง (stock_receipts / stock_receipt_items)
// รองรับ Multi-Warehouse, Save Draft ก่อนโพสต์จริง (postReceiptDraft), Multi-UOM (Pack -> Base),
// VAT / ส่วนลด, ผูกผู้ขาย/สัญญา/ใบตรวจรับ และกักกันล็อตอัตโนมัติ (ISO 15189 Quarantine)
// โดยคงความเข้ากันได้ย้อนหลัง 100% กับ receiveStock() และ _receiveStockItem() เดิมทุกประการ

require_once __DIR__ . '/materials.php';
require_once __DIR__ . '/lots.php';
require_once __DIR__ . '/ledger.php';
require_once __DIR__ . '/warehouses.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/fiscal_year.php';

function _rcvIsValidYmd(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

function _rcvIsStrictDecimal($value): bool
{
    if ($value === null) {
        return false;
    }
    $s = trim((string)$value);
    return $s !== '' && (bool)preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $s);
}

/**
 * คำนวณแปลงหน่วยบรรจุ (Pack -> Base) และราคาต่อหน่วยฐาน
 * @return array{
 *   material_id:int, input_unit_id:?int, input_qty:string, conversion_factor:string,
 *   pack_unit_cost:string, qty:string, unit_cost:string, line_total:string,
 *   lot_no:?string, expiry_date:?string, inspection_item_id:?int, is_quarantined:int
 * }
 */
function _rcvNormalizeAndValidateItem(
    array $item,
    int $lineNo,
    array $warehouse,
    bool $isPosting,
    bool $allowMissingLotMeta = false
): array {
    global $pdo;

    $materialId = (int)($item['material_id'] ?? 0);
    $material = materialGet($materialId);
    if ($material === null) {
        throw new InvalidArgumentException("รายการที่ {$lineNo}: ไม่พบวัสดุรหัส {$materialId}");
    }
    if ($material['deleted_at'] !== null) {
        throw new InvalidArgumentException(
            "รายการที่ {$lineNo}: วัสดุ \"{$material['code']}\" ถูกปิดใช้งาน (soft delete) ไปแล้ว รับเข้าเพิ่มไม่ได้"
        );
    }

    $baseUnitId = $material['unit_id'] !== null ? (int)$material['unit_id'] : null;
    $inputUnitId = (isset($item['input_unit_id']) && (int)$item['input_unit_id'] > 0)
        ? (int)$item['input_unit_id']
        : $baseUnitId;

    $factor = '1.0000';
    if (isset($item['conversion_factor']) && trim((string)$item['conversion_factor']) !== '') {
        if (!_rcvIsStrictDecimal($item['conversion_factor'])) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: conversion_factor ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง");
        }
        $factor = bcadd(trim((string)$item['conversion_factor']), '0', 4);
        if (bccomp($factor, '0', 4) <= 0) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: conversion_factor ต้องมากกว่า 0");
        }
    } elseif ($inputUnitId !== null && $baseUnitId !== null && $inputUnitId !== $baseUnitId) {
        $muStmt = $pdo->prepare("SELECT conversion_factor FROM `material_units` WHERE material_id = ? AND unit_id = ?");
        $muStmt->execute([$materialId, $inputUnitId]);
        $foundFactor = $muStmt->fetchColumn();
        if ($foundFactor !== false) {
            $factor = bcadd((string)$foundFactor, '0', 4);
        }
    }

    $hasInputQty = isset($item['input_qty']) && trim((string)$item['input_qty']) !== '';
    if ($hasInputQty) {
        if (!_rcvIsStrictDecimal($item['input_qty'])) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: input_qty ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง");
        }
        $inputQty = bcadd(trim((string)$item['input_qty']), '0', 3);
        if (bccomp($inputQty, '0', 3) <= 0) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: จำนวนที่รับต้องมากกว่า 0");
        }
        $qtyBase = bcmul($inputQty, $factor, 3);
    } else {
        $qtyRaw = $item['qty'] ?? null;
        if (!_rcvIsStrictDecimal($qtyRaw)) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: qty ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง และไม่เป็นค่าว่าง");
        }
        $qtyBase = bcadd(trim((string)$qtyRaw), '0', 3);
        if (bccomp($qtyBase, '0', 3) <= 0) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: qty ต้องมากกว่า 0 (ได้รับ {$qtyBase})");
        }
        $inputQty = (bccomp($factor, '1.0000', 4) === 0) ? $qtyBase : bcdiv($qtyBase, $factor, 3);
    }

    $hasPackCost = isset($item['pack_unit_cost']) && trim((string)$item['pack_unit_cost']) !== '';
    if ($hasPackCost) {
        if (!_rcvIsStrictDecimal($item['pack_unit_cost'])) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: ราคาต่อหน่วยบรรจุต้องเป็นตัวเลขทศนิยมที่ถูกต้อง");
        }
        $packCost = bcadd(trim((string)$item['pack_unit_cost']), '0', 4);
        if (bccomp($packCost, '0', 4) < 0) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: ราคาต่อหน่วยบรรจุต้องไม่ติดลบ");
        }
        $lineTotal = bcmul($inputQty, $packCost, 2);
        $unitCostBase = bccomp($qtyBase, '0', 3) > 0
            ? bcdiv(bcmul($inputQty, $packCost, 6), $qtyBase, 4)
            : '0.0000';
    } else {
        $unitCostRaw = $item['unit_cost'] ?? ($isPosting ? null : '0');
        if (!_rcvIsStrictDecimal($unitCostRaw)) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: unit_cost ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง และไม่เป็นค่าว่าง");
        }
        $unitCostBase = bcadd(trim((string)$unitCostRaw), '0', 4);
        if (bccomp($unitCostBase, '0', 4) < 0) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: unit_cost ต้องไม่ติดลบ (ได้รับ {$unitCostBase})");
        }
        $packCost = bcmul($unitCostBase, $factor, 4);
        $lineTotal = isset($item['line_total']) && _rcvIsStrictDecimal($item['line_total'])
            ? bcadd(trim((string)$item['line_total']), '0', 2)
            : bcmul($qtyBase, $unitCostBase, 2);
    }

    $today = date('Y-m-d');
    $expiryDate = null;
    if (isset($item['expiry_date']) && $item['expiry_date'] !== null && trim((string)$item['expiry_date']) !== '') {
        $expiryDate = trim((string)$item['expiry_date']);
        if (!_rcvIsValidYmd($expiryDate)) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: expiry_date รูปแบบไม่ถูกต้อง (ต้องเป็น YYYY-MM-DD)");
        }
        if ($isPosting && $expiryDate < $today) {
            throw new InvalidArgumentException(
                "รายการที่ {$lineNo}: วัสดุ \"{$material['code']}\" ระบุวันหมดอายุ {$expiryDate} ซึ่งผ่านมาแล้ว "
                . "ไม่สามารถรับเข้าคลังปกติได้ — ถ้าต้องการรับของหมดอายุจริงเป็นกรณีพิเศษ กรุณาติดต่อผู้ดูแลระบบ "
                . "เพื่อดำเนินการแยกต่างหาก ไม่ใช่รับเข้าผ่านหน้าจอนี้"
            );
        }
    }

    $lotNo = (isset($item['lot_no']) && trim((string)$item['lot_no']) !== '') ? trim((string)$item['lot_no']) : null;
    if ($lotNo !== null && mb_strlen($lotNo) > 60) {
        throw new InvalidArgumentException("รายการที่ {$lineNo}: เลขล็อต (lot_no) ต้องยาวไม่เกิน 60 ตัวอักษร");
    }

    // บังคับกฎโปรไฟล์คลังตอนโพสต์จริง (เช่น คลังยาและคลัง Lab บังคับเลขล็อตและวันหมดอายุ)
    if ($isPosting && !$allowMissingLotMeta) {
        if ((int)($warehouse['require_lot_no'] ?? 0) === 1 && $lotNo === null) {
            throw new InvalidArgumentException(
                "รายการที่ {$lineNo}: คลัง \"{$warehouse['name_th']}\" บังคับต้องระบุเลขล็อต (Lot No.) สำหรับวัสดุ \"{$material['code']}\""
            );
        }
        if ((int)($warehouse['require_expiry_date'] ?? 0) === 1 && $expiryDate === null) {
            throw new InvalidArgumentException(
                "รายการที่ {$lineNo}: คลัง \"{$warehouse['name_th']}\" บังคับต้องระบุวันหมดอายุสำหรับวัสดุ \"{$material['code']}\""
            );
        }
    }

    $defaultQuar = (int)($warehouse['default_quarantine_on_receive'] ?? 0) === 1;
    // ถ้าเป็นการลงทะเบียนอัตโนมัติจากตรวจรับเข้าคลังที่บังคับล็อต/วันหมดอายุแต่ยังไม่ได้กรอก ให้กักกันไว้ก่อน
    $missingRequiredMeta = $allowMissingLotMeta && (
        ((int)($warehouse['require_lot_no'] ?? 0) === 1 && $lotNo === null)
        || ((int)($warehouse['require_expiry_date'] ?? 0) === 1 && $expiryDate === null)
    );
    $isQuarantined = (!empty($item['is_quarantined']) || $defaultQuar || $missingRequiredMeta) ? 1 : 0;

    $inspItemId = (!empty($item['inspection_item_id']) && (int)$item['inspection_item_id'] > 0)
        ? (int)$item['inspection_item_id'] : null;

    return [
        'material_id'        => $materialId,
        'input_unit_id'      => $inputUnitId,
        'input_qty'          => $inputQty,
        'conversion_factor'  => $factor,
        'pack_unit_cost'     => $packCost,
        'qty'                => $qtyBase,
        'unit_cost'          => $unitCostBase,
        'line_total'         => $lineTotal,
        'lot_no'             => $lotNo,
        'expiry_date'        => $expiryDate,
        'inspection_item_id' => $inspItemId,
        'is_quarantined'     => $isQuarantined,
    ];
}

function _rcvValidateHeader(array $header, bool $isPosting): array
{
    global $pdo;

    $warehouseId = (isset($header['warehouse_id']) && (int)$header['warehouse_id'] > 0)
        ? (int)$header['warehouse_id']
        : 1;
    $warehouse = warehouseGet($warehouseId);
    if ($warehouse === null) {
        throw new InvalidArgumentException("ไม่พบคลังวัสดุรหัส {$warehouseId}");
    }

    $receiptDate = trim((string)($header['receipt_date'] ?? date('Y-m-d')));
    if (!_rcvIsValidYmd($receiptDate)) {
        throw new InvalidArgumentException('กรุณาระบุวันที่รับเข้า (receipt_date) ให้ถูกต้อง (รูปแบบ YYYY-MM-DD)');
    }

    $fiscalYearId = (isset($header['fiscal_year_id']) && $header['fiscal_year_id'] !== null && $header['fiscal_year_id'] !== '')
        ? (int)$header['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException(
            'ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อนรับเข้า'
        );
    }
    $fyChk = $pdo->prepare("SELECT COUNT(*) FROM `fiscal_years` WHERE id = ?");
    $fyChk->execute([$fiscalYearId]);
    if ((int)$fyChk->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    $fundingSourceId = null;
    if (isset($header['funding_source_id']) && $header['funding_source_id'] !== null && $header['funding_source_id'] !== '') {
        $fundingSourceId = (int)$header['funding_source_id'];
        $fundChk = $pdo->prepare("SELECT COUNT(*) FROM `funding_sources` WHERE id = ?");
        $fundChk->execute([$fundingSourceId]);
        if ((int)$fundChk->fetchColumn() === 0) {
            throw new InvalidArgumentException("ไม่พบแหล่งงบประมาณรหัส {$fundingSourceId}");
        }
    }

    $vendorId = null;
    $vendorName = null;
    if (!empty($header['vendor_id']) && (int)$header['vendor_id'] > 0) {
        $vendorId = (int)$header['vendor_id'];
        $vStmt = $pdo->prepare("SELECT name FROM `vendors` WHERE id = ?");
        $vStmt->execute([$vendorId]);
        $vName = $vStmt->fetchColumn();
        if ($vName === false) {
            throw new InvalidArgumentException("ไม่พบผู้ขายรหัส {$vendorId}");
        }
        $vendorName = (string)$vName;
    }

    $contractId = (!empty($header['contract_id']) && (int)$header['contract_id'] > 0) ? (int)$header['contract_id'] : null;
    $inspectionId = (!empty($header['inspection_id']) && (int)$header['inspection_id'] > 0) ? (int)$header['inspection_id'] : null;

    $source = (isset($header['source']) && trim((string)$header['source']) !== '')
        ? trim((string)$header['source'])
        : $vendorName;
    if ($source !== null && mb_strlen($source) > 150) {
        throw new InvalidArgumentException('แหล่งที่มา (source) ต้องยาวไม่เกิน 150 ตัวอักษร');
    }

    $invoiceNo = (isset($header['invoice_no']) && trim((string)$header['invoice_no']) !== '')
        ? mb_substr(trim((string)$header['invoice_no']), 0, 100) : null;
    $deliveryNoteNo = (isset($header['delivery_note_no']) && trim((string)$header['delivery_note_no']) !== '')
        ? mb_substr(trim((string)$header['delivery_note_no']), 0, 100) : null;

    $vatMode = (string)($header['vat_mode'] ?? 'none');
    if (!in_array($vatMode, ['none', 'included', 'excluded'], true)) {
        throw new InvalidArgumentException("รูปแบบภาษีมูลค่าเพิ่ม (vat_mode) ไม่ถูกต้อง: {$vatMode}");
    }

    $discountRaw = $header['discount_amount'] ?? '0';
    if ($discountRaw === '' || $discountRaw === null) {
        $discountRaw = '0';
    }
    if (!_rcvIsStrictDecimal($discountRaw)) {
        throw new InvalidArgumentException('ส่วนลด (discount_amount) ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง');
    }
    $discountAmount = bcadd(trim((string)$discountRaw), '0', 2);
    if (bccomp($discountAmount, '0', 2) < 0) {
        throw new InvalidArgumentException('ส่วนลด (discount_amount) ต้องไม่ติดลบ');
    }

    $note = (isset($header['note']) && trim((string)$header['note']) !== '') ? trim((string)$header['note']) : null;
    if ($note !== null && mb_strlen($note) > 500) {
        throw new InvalidArgumentException('หมายเหตุ (note) ต้องยาวไม่เกิน 500 ตัวอักษร');
    }

    return [
        'warehouse_id'      => $warehouseId,
        'warehouse'         => $warehouse,
        'receipt_date'      => $receiptDate,
        'fiscal_year_id'    => $fiscalYearId,
        'funding_source_id' => $fundingSourceId,
        'vendor_id'         => $vendorId,
        'contract_id'       => $contractId,
        'inspection_id'     => $inspectionId,
        'source'            => $source,
        'invoice_no'        => $invoiceNo,
        'delivery_note_no'  => $deliveryNoteNo,
        'vat_mode'          => $vatMode,
        'discount_amount'   => $discountAmount,
        'note'              => $note,
    ];
}

function _rcvComputeGrandTotal(array $items, string $vatMode, string $discountAmount): string
{
    $subtotal = '0.00';
    foreach ($items as $it) {
        $subtotal = bcadd($subtotal, $it['line_total'] ?? bcmul($it['qty'], $it['unit_cost'], 2), 2);
    }
    $afterDisc = bcsub($subtotal, $discountAmount, 2);
    if (bccomp($afterDisc, '0', 2) < 0) {
        $afterDisc = '0.00';
    }
    if ($vatMode === 'excluded') {
        $vat = bcdiv(bcmul($afterDisc, '7', 4), '100', 2);
        return bcadd($afterDisc, $vat, 2);
    }
    return $afterDisc;
}

/**
 * ประมวลผลหนึ่งรายการของใบรับเข้า: สร้างแถว stock_receipt_items, สร้างแถว material_lots,
 * เติม lot_id กลับเข้ารายการย่อย แล้วโพสต์ ledger หนึ่งครั้ง คืน lot_id ที่สร้าง
 *
 * คง signature เดิม 10 พารามิเตอร์แรกไว้ครบ 100% (สำหรับ tools/verify_receiving.php ข้อ 9)
 * พร้อมพารามิเตอร์เสริม $warehouseId และ $meta สำหรับ Multi-Warehouse / Multi-UOM / Quarantine
 */
function _receiveStockItem(
    int $receiptId,
    int $materialId,
    string $qty,
    string $unitCost,
    ?string $lotNo,
    ?string $expiryDate,
    string $receivedDate,
    int $fiscalYearId,
    ?string $docNo,
    ?int $userId,
    int $warehouseId = 1,
    array $meta = []
): int {
    global $pdo;

    $inspItemId    = $meta['inspection_item_id'] ?? null;
    $inputUnitId   = $meta['input_unit_id'] ?? null;
    $inputQty      = $meta['input_qty'] ?? $qty;
    $convFactor    = $meta['conversion_factor'] ?? '1.0000';
    $packUnitCost  = $meta['pack_unit_cost'] ?? $unitCost;
    $lineTotal     = $meta['line_total'] ?? bcmul($qty, $unitCost, 2);
    $isQuarantined = !empty($meta['is_quarantined']) ? 1 : 0;
    $existingItemId = !empty($meta['existing_item_id']) ? (int)$meta['existing_item_id'] : 0;

    if ($existingItemId > 0) {
        $itemId = $existingItemId;
    } else {
        $insItem = $pdo->prepare(
            "INSERT INTO `stock_receipt_items`
                (receipt_id, inspection_item_id, material_id, input_unit_id, input_qty, conversion_factor,
                 pack_unit_cost, qty, unit_cost, line_total, lot_no, expiry_date, is_quarantined)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $insItem->execute([
            $receiptId, $inspItemId, $materialId, $inputUnitId, $inputQty, $convFactor,
            $packUnitCost, $qty, $unitCost, $lineTotal, $lotNo, $expiryDate, $isQuarantined,
        ]);
        $itemId = (int)$pdo->lastInsertId();
    }

    $expirySort = ($expiryDate !== null && $expiryDate !== '') ? $expiryDate : '9999-12-31';
    $lotStatus  = $isQuarantined ? 'quarantine' : 'available';

    $insLot = $pdo->prepare(
        "INSERT INTO `material_lots`
            (warehouse_id, material_id, lot_no, qty_received, qty_remaining, unit_cost, expiry_date,
             received_date, fiscal_year_id, ref_type, ref_id, lot_status, is_available, expiry_sort)
         VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, 'stock_receipt', ?, ?, 0, ?)"
    );
    $insLot->execute([
        $warehouseId, $materialId, $lotNo, $qty, $unitCost, $expiryDate,
        $receivedDate, $fiscalYearId, $receiptId, $lotStatus, $expirySort,
    ]);
    $lotId = (int)$pdo->lastInsertId();

    $updItem = $pdo->prepare("UPDATE `stock_receipt_items` SET lot_id = ? WHERE id = ?");
    $updItem->execute([$lotId, $itemId]);

    if ($inputUnitId !== null && bccomp((string)$convFactor, '1.0000', 4) !== 0 && bccomp((string)$packUnitCost, '0', 4) > 0) {
        $pdo->prepare("UPDATE `material_units` SET last_pack_cost = ? WHERE material_id = ? AND unit_id = ?")
            ->execute([$packUnitCost, $materialId, $inputUnitId]);
    }

    postLedger([
        'warehouse_id'   => $warehouseId,
        'material_id'    => $materialId,
        'lot_id'         => $lotId,
        'txn_type'       => 'receive',
        'qty_change'     => $qty,
        'ref_type'       => 'stock_receipt',
        'ref_id'         => $receiptId,
        'txn_date'       => $receivedDate,
        'unit_cost'      => $unitCost,
        'doc_no'         => $docNo,
        'user_id'        => $userId,
        'fiscal_year_id' => $fiscalYearId,
    ]);

    return $lotId;
}

/**
 * บันทึกและโพสต์ใบรับวัสดุเข้าคลังทันที (สร้างล็อต + จ่ายเลขที่เอกสาร รว. + ลงบัญชีเดินสะพัด)
 */
function receiveStock(array $header, array $items, ?int $userId = null): int
{
    global $pdo;

    if (!$items) {
        throw new InvalidArgumentException('ใบรับเข้าต้องมีอย่างน้อยหนึ่งรายการ — ใบรับเข้าที่ไม่มีรายการไม่ควรมีอยู่');
    }

    $h = _rcvValidateHeader($header, true);
    $allowMissingLotMeta = !empty($header['allow_missing_lot_meta']);

    $validated = [];
    foreach ($items as $idx => $item) {
        $validated[] = _rcvNormalizeAndValidateItem($item, $idx + 1, $h['warehouse'], true, $allowMissingLotMeta);
    }
    $totalAmount = _rcvComputeGrandTotal($validated, $h['vat_mode'], $h['discount_amount']);

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $docNo = nextDocNo('rcv', $h['fiscal_year_id']);

        $insHeader = $pdo->prepare(
            "INSERT INTO `stock_receipts`
                (warehouse_id, doc_no, status, fiscal_year_id, receipt_date, source, vendor_id, contract_id,
                 inspection_id, invoice_no, delivery_note_no, funding_source_id, vat_mode, discount_amount,
                 total_amount, note, created_by, posted_by, posted_at)
             VALUES (?, ?, 'posted', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
        );
        $insHeader->execute([
            $h['warehouse_id'], $docNo, $h['fiscal_year_id'], $h['receipt_date'], $h['source'],
            $h['vendor_id'], $h['contract_id'], $h['inspection_id'], $h['invoice_no'], $h['delivery_note_no'],
            $h['funding_source_id'], $h['vat_mode'], $h['discount_amount'], $totalAmount, $h['note'],
            $userId, $userId,
        ]);
        $receiptId = (int)$pdo->lastInsertId();

        foreach ($validated as $item) {
            _receiveStockItem(
                $receiptId,
                $item['material_id'],
                $item['qty'],
                $item['unit_cost'],
                $item['lot_no'],
                $item['expiry_date'],
                $h['receipt_date'],
                $h['fiscal_year_id'],
                $docNo,
                $userId,
                $h['warehouse_id'],
                $item
            );
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('stock_receive', 'stock_receipts', $receiptId, "บันทึกใบรับเข้า {$docNo} คลัง #{$h['warehouse_id']} (" . count($validated) . " รายการ)");
        }

        return $receiptId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * บันทึกร่างใบรับวัสดุเข้าคลัง (status='draft', doc_no=NULL) — ยังไม่กินเลขที่เอกสารและยังไม่โพสต์ลง stock_ledger
 * แก้ไขซ้ำได้จนกว่าจะเรียก postReceiptDraft()
 */
function saveReceiptDraft(array $header, array $items, ?int $userId = null, ?int $draftId = null): int
{
    global $pdo;

    if (!$items) {
        throw new InvalidArgumentException('ใบร่างรับเข้าต้องมีอย่างน้อยหนึ่งรายการ');
    }

    $h = _rcvValidateHeader($header, false);
    $validated = [];
    foreach ($items as $idx => $item) {
        $validated[] = _rcvNormalizeAndValidateItem($item, $idx + 1, $h['warehouse'], false, true);
    }
    $totalAmount = _rcvComputeGrandTotal($validated, $h['vat_mode'], $h['discount_amount']);

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        if ($draftId !== null && $draftId > 0) {
            $lock = $pdo->prepare("SELECT status FROM `stock_receipts` WHERE id = ? FOR UPDATE");
            $lock->execute([$draftId]);
            $curStatus = $lock->fetchColumn();
            if ($curStatus === false) {
                throw new InvalidArgumentException("ไม่พบใบร่างรับเข้ารหัส {$draftId}");
            }
            if ($curStatus !== 'draft') {
                throw new RuntimeException("ใบรับเข้ารหัส {$draftId} มีสถานะ '{$curStatus}' ไม่สามารถแก้ไขร่างได้");
            }

            $upd = $pdo->prepare(
                "UPDATE `stock_receipts` SET
                    warehouse_id = ?, fiscal_year_id = ?, receipt_date = ?, source = ?,
                    vendor_id = ?, contract_id = ?, inspection_id = ?, invoice_no = ?, delivery_note_no = ?,
                    funding_source_id = ?, vat_mode = ?, discount_amount = ?, total_amount = ?, note = ?
                 WHERE id = ? AND status = 'draft'"
            );
            $upd->execute([
                $h['warehouse_id'], $h['fiscal_year_id'], $h['receipt_date'], $h['source'],
                $h['vendor_id'], $h['contract_id'], $h['inspection_id'], $h['invoice_no'], $h['delivery_note_no'],
                $h['funding_source_id'], $h['vat_mode'], $h['discount_amount'], $totalAmount, $h['note'],
                $draftId,
            ]);
            $pdo->prepare("DELETE FROM `stock_receipt_items` WHERE receipt_id = ?")->execute([$draftId]);
            $receiptId = $draftId;
        } else {
            $ins = $pdo->prepare(
                "INSERT INTO `stock_receipts`
                    (warehouse_id, doc_no, status, fiscal_year_id, receipt_date, source, vendor_id, contract_id,
                     inspection_id, invoice_no, delivery_note_no, funding_source_id, vat_mode, discount_amount,
                     total_amount, note, created_by)
                 VALUES (?, NULL, 'draft', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $ins->execute([
                $h['warehouse_id'], $h['fiscal_year_id'], $h['receipt_date'], $h['source'],
                $h['vendor_id'], $h['contract_id'], $h['inspection_id'], $h['invoice_no'], $h['delivery_note_no'],
                $h['funding_source_id'], $h['vat_mode'], $h['discount_amount'], $totalAmount, $h['note'],
                $userId,
            ]);
            $receiptId = (int)$pdo->lastInsertId();
        }

        $insItem = $pdo->prepare(
            "INSERT INTO `stock_receipt_items`
                (receipt_id, inspection_item_id, material_id, input_unit_id, input_qty, conversion_factor,
                 pack_unit_cost, qty, unit_cost, line_total, lot_no, expiry_date, is_quarantined)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($validated as $it) {
            $insItem->execute([
                $receiptId, $it['inspection_item_id'], $it['material_id'], $it['input_unit_id'], $it['input_qty'],
                $it['conversion_factor'], $it['pack_unit_cost'], $it['qty'], $it['unit_cost'], $it['line_total'],
                $it['lot_no'], $it['expiry_date'], $it['is_quarantined'],
            ]);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('stock_receipt_draft', 'stock_receipts', $receiptId, "บันทึกร่างใบรับเข้า #{$receiptId} คลัง #{$h['warehouse_id']}");
        }
        return $receiptId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ยืนยันโพสต์ใบร่างรับเข้าคลังเป็นเอกสารทางการ (ออกเลข รว. + สร้างล็อต + ลงบัญชีเดินสะพัด)
 */
function postReceiptDraft(int $draftId, ?int $userId = null): int
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lock = $pdo->prepare("SELECT * FROM `stock_receipts` WHERE id = ? FOR UPDATE");
        $lock->execute([$draftId]);
        $draft = $lock->fetch(PDO::FETCH_ASSOC);
        if ($draft === false) {
            throw new InvalidArgumentException("ไม่พบใบร่างรับเข้ารหัส {$draftId}");
        }
        if ($draft['status'] !== 'draft') {
            throw new RuntimeException("ใบรับเข้ารหัส {$draftId} มีสถานะ '{$draft['status']}' โพสต์ซ้ำไม่ได้");
        }

        $whId = (int)($draft['warehouse_id'] ?? 1);
        $warehouse = warehouseGet($whId);
        if ($warehouse === null) {
            throw new InvalidArgumentException("ไม่พบคลังวัสดุรหัส {$whId}");
        }

        $itemStmt = $pdo->prepare("SELECT * FROM `stock_receipt_items` WHERE receipt_id = ? ORDER BY id ASC FOR UPDATE");
        $itemStmt->execute([$draftId]);
        $rawItems = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rawItems) {
            throw new InvalidArgumentException('ใบร่างนี้ไม่มีรายการวัสดุ ไม่สามารถโพสต์รับเข้าคลังได้');
        }

        $validated = [];
        foreach ($rawItems as $idx => $ri) {
            $norm = _rcvNormalizeAndValidateItem($ri, $idx + 1, $warehouse, true, false);
            $norm['existing_item_id'] = (int)$ri['id'];
            $validated[] = $norm;
        }

        $totalAmount = _rcvComputeGrandTotal($validated, (string)$draft['vat_mode'], (string)$draft['discount_amount']);
        $fiscalYearId = (int)$draft['fiscal_year_id'];

        $docNo = nextDocNo('rcv', $fiscalYearId);

        foreach ($validated as $it) {
            $pdo->prepare(
                "UPDATE `stock_receipt_items`
                 SET qty = ?, unit_cost = ?, line_total = ?, is_quarantined = ?
                 WHERE id = ?"
            )->execute([$it['qty'], $it['unit_cost'], $it['line_total'], $it['is_quarantined'], $it['existing_item_id']]);

            _receiveStockItem(
                $draftId,
                $it['material_id'],
                $it['qty'],
                $it['unit_cost'],
                $it['lot_no'],
                $it['expiry_date'],
                $draft['receipt_date'],
                $fiscalYearId,
                $docNo,
                $userId,
                $whId,
                $it
            );
        }

        $upd = $pdo->prepare(
            "UPDATE `stock_receipts`
             SET doc_no = ?, status = 'posted', total_amount = ?, posted_by = ?, posted_at = NOW()
             WHERE id = ? AND status = 'draft'"
        );
        $upd->execute([$docNo, $totalAmount, $userId, $draftId]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException("ไม่สามารถเปลี่ยนสถานะใบร่าง #{$draftId} เป็นโพสต์แล้วได้");
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('stock_receive_post_draft', 'stock_receipts', $draftId, "โพสต์ใบร่างรับเข้า #{$draftId} เป็น {$docNo}");
        }
        return $draftId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function deleteReceiptDraft(int $draftId, ?int $userId = null): bool
{
    global $pdo;
    $stmt = $pdo->prepare("DELETE FROM `stock_receipts` WHERE id = ? AND status = 'draft'");
    $stmt->execute([$draftId]);
    $ok = $stmt->rowCount() > 0;
    if ($ok && function_exists('logAudit')) {
        logAudit('stock_receipt_draft_delete', 'stock_receipts', $draftId, "ลบใบร่างรับเข้า #{$draftId}");
    }
    return $ok;
}

function receiptDraftList(?int $warehouseId = null): array
{
    return receiptList([
        'warehouse_id' => $warehouseId,
        'status'       => 'draft',
        'all_years'    => true,
    ]);
}

/**
 * ดึงรายการใบตรวจรับที่มีรายการวัสดุสำหรับดึงเข้าหน้าบันทึกใบรับเข้า (PO / Inspection Pull)
 */
function unpulledInspectionsForReceiving(?int $warehouseId = null): array
{
    global $pdo;

    $sql = "SELECT i.*, c.doc_no AS contract_doc_no, c.vendor_id, v.name AS vendor_name,
                   COUNT(ii.id) AS material_item_count
            FROM `inspections` i
            JOIN `inspection_items` ii ON ii.inspection_id = i.id AND ii.target_type = 'material'
            JOIN `materials` m ON m.id = ii.material_id
            LEFT JOIN `contracts` c ON c.id = i.contract_id
            LEFT JOIN `vendors` v ON v.id = c.vendor_id
            WHERE i.result <> 'ไม่ผ่าน'
              AND NOT EXISTS (
                  SELECT 1 FROM `stock_receipt_items` sri
                  JOIN `stock_receipts` sr ON sr.id = sri.receipt_id
                  WHERE sri.inspection_item_id = ii.id AND sr.status <> 'cancelled'
              )
              AND ii.registered_at IS NULL";
    $vals = [];
    if ($warehouseId !== null && $warehouseId > 0) {
        $sql .= " AND (COALESCE(m.primary_warehouse_id, 1) = ? OR m.category_id IN (SELECT category_id FROM `warehouse_categories` WHERE warehouse_id = ?))";
        $vals[] = $warehouseId;
        $vals[] = $warehouseId;
    }
    $sql .= " GROUP BY i.id ORDER BY i.inspection_date DESC, i.id DESC LIMIT 30";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ดึงรายละเอียดใบตรวจรับและรายการวัสดุเพื่อเติมลงฟอร์มใบรับเข้าอัตโนมัติ
 */
function inspectionItemsForReceiving(int $inspectionId): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT i.*, c.doc_no AS contract_doc_no, c.vendor_id, v.name AS vendor_name
         FROM `inspections` i
         LEFT JOIN `contracts` c ON c.id = i.contract_id
         LEFT JOIN `vendors` v ON v.id = c.vendor_id
         WHERE i.id = ?"
    );
    $stmt->execute([$inspectionId]);
    $header = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($header === false) {
        return null;
    }

    $itemStmt = $pdo->prepare(
        "SELECT ii.id AS inspection_item_id, ii.material_id, ii.qty, ii.unit_cost, ii.note,
                m.code AS material_code, m.name AS material_name, m.unit_id, m.primary_warehouse_id,
                u.name_th AS unit_name
         FROM `inspection_items` ii
         JOIN `materials` m ON m.id = ii.material_id
         LEFT JOIN `units` u ON u.id = m.unit_id
         WHERE ii.inspection_id = ? AND ii.target_type = 'material'
         ORDER BY ii.item_no ASC"
    );
    $itemStmt->execute([$inspectionId]);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($items as &$it) {
        $it['pack_units'] = materialUnitsList((int)$it['material_id']);
    }
    unset($it);

    $header['items'] = $items;
    return $header;
}

/**
 * หัวเอกสารใบรับเข้าหนึ่งใบ พร้อมรายการย่อย
 */
function receiptGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT sr.*, w.code AS warehouse_code, w.name_th AS warehouse_name, w.profile_type AS warehouse_profile,
                v.name AS vendor_name, c.doc_no AS contract_doc_no, fs.name_th AS funding_source_name,
                u.fullname AS creator_name, pu.fullname AS poster_name
         FROM `stock_receipts` sr
         LEFT JOIN `warehouses` w ON w.id = sr.warehouse_id
         LEFT JOIN `vendors` v ON v.id = sr.vendor_id
         LEFT JOIN `contracts` c ON c.id = sr.contract_id
         LEFT JOIN `funding_sources` fs ON fs.id = sr.funding_source_id
         LEFT JOIN `users` u ON u.id = sr.created_by
         LEFT JOIN `users` pu ON pu.id = sr.posted_by
         WHERE sr.id = ?"
    );
    $stmt->execute([$id]);
    $header = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($header === false) {
        return null;
    }

    $itemStmt = $pdo->prepare(
        "SELECT ri.*, m.code AS material_code, m.name AS material_name, m.unit_id AS base_unit_id,
                bu.name_th AS base_unit_name, iu.name_th AS input_unit_name,
                ml.lot_status, ml.qty_remaining, ml.in_use_expiry_date
         FROM `stock_receipt_items` ri
         JOIN `materials` m ON m.id = ri.material_id
         LEFT JOIN `units` bu ON bu.id = m.unit_id
         LEFT JOIN `units` iu ON iu.id = ri.input_unit_id
         LEFT JOIN `material_lots` ml ON ml.id = ri.lot_id
         WHERE ri.receipt_id = ?
         ORDER BY ri.id ASC"
    );
    $itemStmt->execute([$id]);
    $header['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    return $header;
}

/**
 * รายการใบรับเข้า เรียงจากวันที่รับล่าสุดไปเก่าสุด
 * filter: fiscal_year_id, warehouse_id, status ('posted' default unless include_drafts=true), date_from, date_to
 */
function receiptList(array $filter = []): array
{
    global $pdo;

    $where = ['1=1'];
    $vals  = [];

    if (empty($filter['all_years'])) {
        $fiscalYearId = (array_key_exists('fiscal_year_id', $filter) && $filter['fiscal_year_id'] !== null && $filter['fiscal_year_id'] !== '')
            ? (int)$filter['fiscal_year_id']
            : viewingFiscalYearId();
        $where[] = 'sr.fiscal_year_id = ?';
        $vals[]  = $fiscalYearId;
    }

    if (!empty($filter['warehouse_id']) && (int)$filter['warehouse_id'] > 0) {
        $where[] = 'sr.warehouse_id = ?';
        $vals[]  = (int)$filter['warehouse_id'];
    }

    if (!empty($filter['status'])) {
        $where[] = 'sr.status = ?';
        $vals[]  = (string)$filter['status'];
    } elseif (empty($filter['include_drafts'])) {
        $where[] = "sr.status = 'posted'";
    }

    if (!empty($filter['date_from'])) {
        $where[] = 'sr.receipt_date >= ?';
        $vals[]  = (string)$filter['date_from'];
    }
    if (!empty($filter['date_to'])) {
        $where[] = 'sr.receipt_date <= ?';
        $vals[]  = (string)$filter['date_to'];
    }

    $sql = "SELECT sr.*, w.code AS warehouse_code, w.name_th AS warehouse_name, v.name AS vendor_name,
                   u.fullname AS creator_name,
                   (SELECT COUNT(*) FROM `stock_receipt_items` sri WHERE sri.receipt_id = sr.id) AS item_count
            FROM `stock_receipts` sr
            LEFT JOIN `warehouses` w ON w.id = sr.warehouse_id
            LEFT JOIN `vendors` v ON v.id = sr.vendor_id
            LEFT JOIN `users` u ON u.id = sr.created_by
            WHERE " . implode(' AND ', $where)
         . " ORDER BY sr.receipt_date DESC, sr.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
