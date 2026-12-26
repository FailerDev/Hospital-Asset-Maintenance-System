<?php
// src/modules/inventory/stock_counts.php — ตรวจนับสต็อกวัสดุคงคลัง (stock_counts / stock_count_items)
//
// *** ตรวจนับปรับยอดระดับล็อต ไม่ใช่ระดับวัสดุ (การตัดสินใจด้านสถาปัตยกรรมที่ล็อกไว้แล้ว) ***
// stock_count_items หนึ่งแถวต่อหนึ่งล็อต — ผู้นับต้องนับแยกแต่ละล็อตจริง หนักกว่าการนับแค่ยอดรวม
// แต่ให้ผลที่สืบสาวได้ว่าล็อตไหนขาดหรือเกินจากของจริง ซึ่งสำคัญกว่าความสะดวกเวลาต้องอธิบายผล
// ตรวจนับให้ผู้ตรวจสอบ (ดู .superpowers/sdd/B04-task2-brief.md หัวข้อการตัดสินใจด้านสถาปัตยกรรม)
//
// *** doc_no เป็น NULL ตั้งแต่ startStockCount() จนกว่า finalizeStockCount() จะสำเร็จ ***
// รอบที่ยังเป็น draft ยังไม่ใช่เอกสารทางการ ยังแก้ไขได้อิสระ (recordCountResult() แก้ซ้ำได้)
// เลขที่เอกสารจ่ายให้ตอนปิดรอบเท่านั้น เพื่อไม่ให้รอบที่เริ่มแล้วแต่ไม่เคยปิด (ถูกขัดจังหวะ หรือ
// ถูกยกเลิกกลางทาง) กินเลขทิ้งไปเปล่า ๆ — draft ค้างอยู่ได้ไม่มีกำหนด ช่องว่างในเลขที่เอกสารที่ไม่มี
// เอกสารจริงรองรับคือสิ่งที่ผู้ตรวจสอบบัญชีจะถามหาในภายหลัง
//
// *** startStockCount() ต้องสแนปช็อต qty_system ในธุรกรรมเดียวกับการสร้างแถว ***
// อ่าน material_lots.qty_remaining แล้วเขียนลง stock_count_items.qty_system ต้องอยู่ใน
// transaction เดียวกับการสร้างหัวเอกสาร ไม่งั้นยอดอาจขยับได้ระหว่างที่กำลังเริ่มรอบ ถ้ามีอีก
// กระบวนการหนึ่งโพสต์ ledger เข้าล็อตเดียวกันในช่วงเวลานั้นพอดี (แม้จะเป็นหน้าต่างเวลาสั้นมากก็ตาม)
//
// *** finalizeStockCount() คือจุดที่การตรวจนับมาบรรจบกับ postLedger() ***
// วนทุกแถวที่ qty_actual <> qty_system เรียก postLedger() ด้วย txn_type='adjust' ทีละล็อต — ข้าม
// แถวที่ตรงกันพอดี (qty_change จะเป็น 0) อย่างชัดเจนในลูป แทนที่จะเรียก postLedger() แล้วปล่อยให้
// โยน exception ออกมาแล้วดักจับทิ้ง เพราะ postLedger() ปฏิเสธ qty_change = 0 เสมอ (กฎของไฟล์นั้น
// ที่ระบุว่ารายการที่ไม่เปลี่ยนอะไรไม่ควรมีอยู่ในบัญชี) — การดักจับ exception ที่คาดไว้แล้วว่าจะ
// เกิดขึ้นบ่อย (ล็อตส่วนใหญ่ในรอบตรวจนับจริงมักนับตรงกับระบบ) เป็นการควบคุม flow ที่สับสน จึงต้อง
// ตรวจก่อนเรียกเสมอ
//
// *** ลำดับภายในธุรกรรมของ finalizeStockCount() ห้ามสลับ ***
//   1. ตรวจว่ารอบเป็น draft
//   2. ตรวจว่าทุกแถวใน stock_count_items มี qty_actual ไม่เป็น null (นับครบทุกล็อตแล้ว) — ต้อง
//      ตรวจก่อนเรียก nextDocNo() เสมอ เหตุผลเดียวกับ receiveStock()/returnStock(): nextDocNo()
//      กินเลขจริงทันทีที่เรียก ปิดรอบที่นับไม่ครบไม่ควรกินเลขเอกสารทิ้งไปเปล่า ๆ
//   3. จ่ายเลขที่เอกสาร nextDocNo('mcnt', $fiscalYearId) เป็นคำสั่งแรกในธุรกรรม หลังข้อ 2 ผ่านแล้ว
//   4. วนทุกแถว ข้ามแถวที่ qty_actual = qty_system เรียก postLedger() ทีละแถวที่เหลือ
//   5. UPDATE stock_counts SET status='finalized', doc_no=?, finalized_at=NOW()
//   6. คืนรายการที่ถูกปรับ (ไม่รวมแถวที่ไม่มีการปรับ)
//      ถ้าแถวใดในลูปข้อ 4 ล้มเหลว ทั้งธุรกรรมต้อง rollback ทั้งหมด รวมถึงแถวก่อนหน้าที่ "สำเร็จ"
//      ไปแล้วในลูปเดียวกันด้วย (ดูการพิสูจน์ข้อนี้ใน tools/verify_stock_count.php ข้อ 10)

require_once __DIR__ . '/materials.php';
require_once __DIR__ . '/lots.php';
require_once __DIR__ . '/ledger.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/fiscal_year.php';

function _cntIsValidYmd(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

function _cntIsStrictDecimal($value): bool
{
    if ($value === null) {
        return false;
    }
    $s = trim((string)$value);
    return $s !== '' && (bool)preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $s);
}

/**
 * เริ่มรอบตรวจนับใหม่พร้อมสแนปช็อตยอดระบบ ณ ขณะนั้น คืน id ของ stock_counts ที่สร้าง
 *
 * @param array{count_date: string, note?: ?string, fiscal_year_id?: ?int} $header
 * @param list<int> $lotIds ล็อตที่จะนับรอบนี้
 *
 * โยน InvalidArgumentException เมื่อ input ไม่ถูกต้อง (ยังไม่แตะฐานข้อมูลเลยตอนโยน ยกเว้น
 * query อ่านเพื่อตรวจสอบ)
 */
function startStockCount(array $header, array $lotIds, ?int $userId = null): int
{
    global $pdo;

    $warehouseId = (!empty($header['warehouse_id']) && (int)$header['warehouse_id'] > 0)
        ? (int)$header['warehouse_id'] : null;
    $locationFilter = (isset($header['location_filter']) && trim((string)$header['location_filter']) !== '')
        ? mb_substr(trim((string)$header['location_filter']), 0, 150) : null;
    $isBlindCount = !empty($header['is_blind_count']) ? 1 : 0;
    $committeeId = (!empty($header['committee_id']) && (int)$header['committee_id'] > 0)
        ? (int)$header['committee_id'] : null;

    if (!$lotIds && !empty($header['auto_select_lots'])) {
        $autoWh = $warehouseId ?? 1;
        $autoSql = "SELECT ml.id
                    FROM `material_lots` ml
                    JOIN `materials` m ON m.id = ml.material_id
                    LEFT JOIN `warehouse_materials` wm ON wm.warehouse_id = ml.warehouse_id AND wm.material_id = ml.material_id
                    WHERE ml.warehouse_id = ? AND ml.qty_remaining > 0 AND m.deleted_at IS NULL";
        $autoVals = [$autoWh];
        if ($locationFilter !== null) {
            $autoSql .= " AND COALESCE(wm.bin_location, m.location, '') LIKE ?";
            $autoVals[] = '%' . $locationFilter . '%';
        }
        $autoSql .= " ORDER BY COALESCE(wm.bin_location, m.location, ''), m.code ASC, ml.expiry_sort ASC, ml.id ASC";
        $autoStmt = $pdo->prepare($autoSql);
        $autoStmt->execute($autoVals);
        $lotIds = array_map('intval', $autoStmt->fetchAll(PDO::FETCH_COLUMN));
    }

    // =================================================================
    // ข้อ 1: ตรวจก่อนแตะฐานข้อมูล — $lotIds ต้องไม่ว่าง แต่ละ id ต้องมีอยู่จริง
    // =================================================================
    if (!$lotIds) {
        throw new InvalidArgumentException('รอบตรวจนับต้องมีอย่างน้อยหนึ่งล็อต — รอบที่ไม่มีล็อตไม่ควรมีอยู่');
    }

    $countDate = trim((string)($header['count_date'] ?? ''));
    if (!_cntIsValidYmd($countDate)) {
        throw new InvalidArgumentException('กรุณาระบุวันที่ตรวจนับ (count_date) ให้ถูกต้อง (รูปแบบ YYYY-MM-DD)');
    }

    $fiscalYearId = (isset($header['fiscal_year_id']) && $header['fiscal_year_id'] !== null && $header['fiscal_year_id'] !== '')
        ? (int)$header['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException(
            'ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อนเริ่มตรวจนับ'
        );
    }
    $fyChk = $pdo->prepare("SELECT COUNT(*) FROM `fiscal_years` WHERE id = ?");
    $fyChk->execute([$fiscalYearId]);
    if ((int)$fyChk->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    $note = (isset($header['note']) && trim((string)$header['note']) !== '') ? trim((string)$header['note']) : null;
    if ($note !== null && mb_strlen($note) > 500) {
        throw new InvalidArgumentException('หมายเหตุ (note) ต้องยาวไม่เกิน 500 ตัวอักษร');
    }

    // ตรวจว่าล็อตทุกตัวใน $lotIds มีอยู่จริงก่อนแตะฐานข้อมูล — พบ id ที่ไม่มีจริงตัวใดก็โยนทันที
    $uniqueLotIds = array_values(array_unique(array_map('intval', $lotIds)));
    $lots = [];
    foreach ($uniqueLotIds as $lotId) {
        $lot = lotGet($lotId);
        if ($lot === null) {
            throw new InvalidArgumentException("ไม่พบล็อตรหัส {$lotId}");
        }
        $lotWh = (int)($lot['warehouse_id'] ?? 1);
        if ($warehouseId === null) {
            $warehouseId = $lotWh;
        } elseif ($warehouseId !== $lotWh) {
            throw new InvalidArgumentException("ล็อต #{$lotId} ไม่ได้อยู่ในคลังเดียวกันกับรอบตรวจนับ (#{$warehouseId})");
        }
        $lots[] = $lot;
    }
    $warehouseId = $warehouseId ?? 1;

    // =================================================================
    // ข้อ 2: ทำทั้งหมดในหนึ่งธุรกรรม — เข้าร่วม transaction ของผู้เรียกถ้ามีอยู่แล้ว
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        // ---- สร้างหัวเอกสารสถานะ draft — ไม่จ่ายเลขที่เอกสารตอนนี้ (doc_no เป็น NULL) ----
        $insHeader = $pdo->prepare(
            "INSERT INTO `stock_counts`
                (warehouse_id, fiscal_year_id, count_date, status, location_filter, is_blind_count, committee_id, note, created_by)
             VALUES (?, ?, ?, 'draft', ?, ?, ?, ?, ?)"
        );
        $insHeader->execute([$warehouseId, $fiscalYearId, $countDate, $locationFilter, $isBlindCount, $committeeId, $note, $userId]);
        $countId = (int)$pdo->lastInsertId();

        // ---- สแนปช็อต qty_system ต้องอ่านในธุรกรรมเดียวกับการสร้างแถวนี้เสมอ (ดูคอมเมนต์หัวไฟล์) ----
        // อ่านค่า qty_remaining "สด" จากฐานข้อมูลตรงนี้อีกครั้ง (ไม่ใช้ค่าจาก $lots ที่อ่านไว้
        // ก่อนเปิด transaction) เพื่อให้สแนปช็อตเป็นค่าล่าสุด ณ วินาทีที่กำลังเขียนแถวจริง
        $lockLot = $pdo->prepare("SELECT `qty_remaining`, `material_id` FROM `material_lots` WHERE id = ? FOR UPDATE");
        $insItem = $pdo->prepare(
            "INSERT INTO `stock_count_items` (count_id, lot_id, material_id, qty_system) VALUES (?, ?, ?, ?)"
        );
        foreach ($uniqueLotIds as $lotId) {
            $lockLot->execute([$lotId]);
            $row = $lockLot->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                // แทบเป็นไปไม่ได้เพราะเช็คไปแล้วในข้อ 1 แต่กันไว้เผื่อแถวถูกลบระหว่างกลาง (race)
                throw new InvalidArgumentException("ไม่พบล็อตรหัส {$lotId}");
            }
            $qtySystem = bcadd((string)$row['qty_remaining'], '0', 3);
            $insItem->execute([$countId, $lotId, (int)$row['material_id'], $qtySystem]);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('stock_count_start', 'stock_counts', $countId, "เริ่มรอบตรวจนับสต็อก #{$countId} (" . count($uniqueLotIds) . " ล็อต)");
        }

        return $countId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * แถว stock_count_items หนึ่งแถว (พร้อมสถานะรอบที่มันสังกัด) หรือ null ถ้าไม่พบ
 */
function _stockCountItemRow(int $itemId): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT sci.*, sc.status AS count_status
         FROM `stock_count_items` sci
         JOIN `stock_counts` sc ON sc.id = sci.count_id
         WHERE sci.id = ?"
    );
    $stmt->execute([$itemId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * บันทึกผลนับทีละล็อต แก้ซ้ำได้ตราบใดที่รอบยังเป็น draft
 *
 * โยน RuntimeException ถ้ารอบปิด (finalized) ไปแล้ว
 * โยน InvalidArgumentException ถ้า $itemId ไม่ใช่ของ $countId หรือ qty_actual ไม่ถูกต้อง
 */
function recordCountResult(int $countId, int $itemId, string $qtyActual, ?string $varianceReason = null): void
{
    global $pdo;

    $item = _stockCountItemRow($itemId);
    if ($item === null) {
        throw new InvalidArgumentException("ไม่พบรายการตรวจนับรหัส {$itemId}");
    }
    // ---- ข้อ 2: $itemId ต้องเป็นของ $countId ที่ระบุ (กันการกรอกผลข้ามรอบโดยพลาด) ----
    if ((int)$item['count_id'] !== $countId) {
        throw new InvalidArgumentException(
            "รายการตรวจนับรหัส {$itemId} ไม่ใช่ของรอบตรวจนับรหัส {$countId}"
        );
    }
    // ---- ข้อ 1: รอบต้องเป็น draft เท่านั้น ----
    if ($item['count_status'] !== 'draft') {
        throw new RuntimeException(
            "รอบตรวจนับรหัส {$countId} ปิดไปแล้ว (finalized) แก้ไขผลนับเพิ่มไม่ได้"
        );
    }

    // ---- ข้อ 3: qty_actual ต้องไม่ติดลบ (ปฏิเสธ scientific notation) ----
    if (!_cntIsStrictDecimal($qtyActual)) {
        throw new InvalidArgumentException('qty_actual ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง และไม่เป็นค่าว่าง');
    }
    $qty = bcadd(trim($qtyActual), '0', 3);
    if (bccomp($qty, '0', 3) < 0) {
        throw new InvalidArgumentException("qty_actual ต้องไม่ติดลบ (ได้รับ {$qty})");
    }

    // ล็อกหัวรอบตรวจนับด้วย FOR UPDATE กัน race กับ finalizeStockCount()
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $lockHead = $pdo->prepare("SELECT status FROM `stock_counts` WHERE id = ? FOR UPDATE");
        $lockHead->execute([$countId]);
        $lockedStatus = $lockHead->fetchColumn();
        if ($lockedStatus !== 'draft') {
            throw new RuntimeException(
                "รอบตรวจนับรหัส {$countId} ปิดไปแล้ว (finalized) แก้ไขผลนับเพิ่มไม่ได้"
            );
        }

        $reasonClean = ($varianceReason !== null && trim($varianceReason) !== '')
            ? mb_substr(trim($varianceReason), 0, 255) : null;
        if ($varianceReason !== null) {
            $upd = $pdo->prepare("UPDATE `stock_count_items` SET qty_actual = ?, variance_reason = ? WHERE id = ? AND count_id = ?");
            $upd->execute([$qty, $reasonClean, $itemId, $countId]);
        } else {
            $upd = $pdo->prepare("UPDATE `stock_count_items` SET qty_actual = ? WHERE id = ? AND count_id = ?");
            $upd->execute([$qty, $itemId, $countId]);
        }

        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ปิดรอบตรวจนับ ปรับยอดตามผลต่างที่นับได้จริง คืนรายการที่ถูกปรับ (ไม่รวมแถวที่ตรงกันพอดี)
 *
 * @return list<array{item_id: int, lot_id: int, material_id: int, qty_system: string, qty_actual: string, qty_diff: string, ledger_id: int}>
 *
 * โยน RuntimeException ถ้ารอบปิดไปแล้ว หรือมีล็อตที่ยังไม่ได้กรอกผลนับ
 */
function finalizeStockCount(int $countId, ?int $userId = null): array
{
    global $pdo;

    $count = stockCountGet($countId);
    if ($count === null) {
        throw new InvalidArgumentException("ไม่พบรอบตรวจนับรหัส {$countId}");
    }

    // ---- ข้อ 1: รอบต้องเป็น draft เท่านั้น ----
    if ($count['status'] !== 'draft') {
        throw new RuntimeException("รอบตรวจนับรหัส {$countId} ปิดไปแล้ว (finalized) ปิดซ้ำไม่ได้");
    }

    // ---- ข้อ 2: ทุกแถวต้องมี qty_actual ไม่เป็น null — ต้องตรวจก่อนเรียก nextDocNo() เสมอ
    // (ดูคอมเมนต์หัวไฟล์ว่าทำไมลำดับนี้สำคัญที่สุด) ----
    $missing = array_values(array_filter($count['items'], fn($i) => $i['qty_actual'] === null));
    if ($missing) {
        $missingCount = count($missing);
        throw new RuntimeException(
            "ปิดรอบตรวจนับไม่ได้ ยังเหลือ {$missingCount} ล็อตที่ยังไม่ได้กรอกผลนับ"
        );
    }

    $fiscalYearId = (int)$count['fiscal_year_id'];

    // =================================================================
    // ข้อ 3-6: ธุรกรรมเดียวพร้อม FOR UPDATE บนหัวรอบตรวจนับและล็อตที่เกี่ยวข้อง
    //          กัน race ปิดรอบซ้ำ และตรวจว่ายอดล็อตไม่เคลื่อนไหวระหว่างรอบ draft
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        // ล็อกหัวรอบตรวจนับก่อนเสมอ
        $lockCount = $pdo->prepare("SELECT id, warehouse_id, status, fiscal_year_id, count_date FROM `stock_counts` WHERE id = ? FOR UPDATE");
        $lockCount->execute([$countId]);
        $lockedHead = $lockCount->fetch(PDO::FETCH_ASSOC);
        if ($lockedHead === false) {
            throw new InvalidArgumentException("ไม่พบรอบตรวจนับรหัส {$countId}");
        }
        if ($lockedHead['status'] !== 'draft') {
            throw new RuntimeException("รอบตรวจนับรหัส {$countId} ปิดไปแล้ว (finalized) ปิดซ้ำไม่ได้");
        }

        // โหลดรายการย่อยซ้ำใต้ lock เพื่อความสดใหม่ล่าสุด
        $itemStmt = $pdo->prepare(
            "SELECT sci.*, l.lot_no, m.code AS material_code
             FROM `stock_count_items` sci
             JOIN `material_lots` l ON l.id = sci.lot_id
             JOIN `materials` m ON m.id = sci.material_id
             WHERE sci.count_id = ?
             ORDER BY sci.id ASC"
        );
        $itemStmt->execute([$countId]);
        $lockedItems = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        $missingLocked = array_values(array_filter($lockedItems, fn($i) => $i['qty_actual'] === null));
        if ($missingLocked) {
            throw new RuntimeException(
                "ปิดรอบตรวจนับไม่ได้ ยังเหลือ " . count($missingLocked) . " ล็อตที่ยังไม่ได้กรอกผลนับ"
            );
        }

        // ล็อกและตรวจยอดคงเหลือปัจจุบันของทุกล็อตเทียบกับสแนปช็อต qty_system ก่อนจ่ายเลขที่เอกสาร
        $lockLotStmt = $pdo->prepare("SELECT qty_remaining, unit_cost FROM `material_lots` WHERE id = ? FOR UPDATE");
        $lotCosts = [];
        foreach ($lockedItems as $item) {
            $lotId = (int)$item['lot_id'];
            $lockLotStmt->execute([$lotId]);
            $lotRow = $lockLotStmt->fetch(PDO::FETCH_ASSOC);
            if ($lotRow === false) {
                throw new RuntimeException("ไม่พบล็อตรหัส {$lotId} ระหว่างปิดรอบตรวจนับ");
            }
            $liveQty   = bcadd((string)$lotRow['qty_remaining'], '0', 3);
            $snapQty   = bcadd((string)$item['qty_system'], '0', 3);
            if (bccomp($liveQty, $snapQty, 3) !== 0) {
                $lotLabel = ($item['lot_no'] !== null && $item['lot_no'] !== '') ? $item['lot_no'] : "#{$lotId}";
                throw new RuntimeException(
                    "ไม่สามารถปิดรอบได้: ล็อต \"{$lotLabel}\" ของวัสดุ \"{$item['material_code']}\" มีการเคลื่อนไหวสต็อกระหว่างรอตรวจนับ "
                    . "(ยอดตอนเริ่มรอบ {$snapQty} แต่ยอดปัจจุบัน {$liveQty}) กรุณาเริ่มรอบตรวจนับใหม่"
                );
            }
            $lotCosts[$lotId] = bcadd((string)$lotRow['unit_cost'], '0', 4);
        }

        // ---- ข้อ 3: จ่ายเลขที่เอกสาร — หลังตรวจทุกอย่างภายใต้ lock ผ่านหมดแล้ว ----
        $docNo = nextDocNo('mcnt', $fiscalYearId);

        // ---- ข้อ 4: วนทุกแถวที่ qty_actual <> qty_system เรียก postLedger() ทีละแถว ----
        $adjusted = [];
        foreach ($lockedItems as $item) {
            $qtySystem = bcadd((string)$item['qty_system'], '0', 3);
            $qtyActual = bcadd((string)$item['qty_actual'], '0', 3);
            $diff = bcsub($qtyActual, $qtySystem, 3);

            if (bccomp($diff, '0', 3) === 0) {
                continue;
            }

            $lotId = (int)$item['lot_id'];
            $ledgerId = postLedger([
                'warehouse_id'   => (int)($lockedHead['warehouse_id'] ?? 1),
                'material_id'    => (int)$item['material_id'],
                'lot_id'         => $lotId,
                'txn_type'       => 'adjust',
                'qty_change'     => $diff,
                'unit_cost'      => $lotCosts[$lotId] ?? '0.0000',
                'ref_type'       => 'stock_count',
                'ref_id'         => $countId,
                'txn_date'       => $lockedHead['count_date'],
                'doc_no'         => $docNo,
                'user_id'        => $userId,
                'note'           => $item['variance_reason'] ?? null,
                'fiscal_year_id' => $fiscalYearId,
            ]);

            $adjusted[] = [
                'item_id'     => (int)$item['id'],
                'lot_id'      => $lotId,
                'material_id' => (int)$item['material_id'],
                'qty_system'  => $qtySystem,
                'qty_actual'  => $qtyActual,
                'qty_diff'    => $diff,
                'ledger_id'   => $ledgerId,
            ];
        }

        // ---- ข้อ 5: ปิดรอบพร้อม guard status = 'draft' ----
        $upd = $pdo->prepare(
            "UPDATE `stock_counts` SET status = 'finalized', doc_no = ?, finalized_at = NOW() WHERE id = ? AND status = 'draft'"
        );
        $upd->execute([$docNo, $countId]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException("รอบตรวจนับรหัส {$countId} ถูกปิดไปแล้วโดยผู้ใช้อื่น");
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('stock_count_finalize', 'stock_counts', $countId, "ปิดรอบตรวจนับ {$docNo} (ปรับยอด " . count($adjusted) . " ล็อต)");
        }

        return $adjusted;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * หัวรอบตรวจนับหนึ่งรอบ พร้อมรายการย่อย (join กับ material_lots, materials เพื่อคืนชื่อวัสดุ
 * เลขล็อต ยอดระบบ ยอดจริง และผลต่าง) คืน null ถ้าไม่พบ
 */
function stockCountGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT sc.*, w.code AS warehouse_code, w.name_th AS warehouse_name,
                u.fullname AS creator_name, cm.doc_no AS committee_doc_no, cm.committee_type
         FROM `stock_counts` sc
         LEFT JOIN `warehouses` w ON w.id = sc.warehouse_id
         LEFT JOIN `users` u ON u.id = sc.created_by
         LEFT JOIN `committees` cm ON cm.id = sc.committee_id
         WHERE sc.id = ?"
    );
    $stmt->execute([$id]);
    $header = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($header === false) {
        return null;
    }

    $whId = (int)($header['warehouse_id'] ?? 1);
    $itemStmt = $pdo->prepare(
        "SELECT sci.*,
                l.lot_no, l.expiry_date, l.unit_cost,
                m.code AS material_code, m.name AS material_name, m.barcode AS material_barcode,
                un.name_th AS unit_name,
                COALESCE(wm.bin_location, m.location) AS bin_location,
                CASE WHEN sci.qty_actual IS NULL THEN NULL ELSE sci.qty_actual - sci.qty_system END AS qty_diff
         FROM `stock_count_items` sci
         JOIN `material_lots` l ON l.id = sci.lot_id
         JOIN `materials` m ON m.id = sci.material_id
         LEFT JOIN `units` un ON un.id = m.unit_id
         LEFT JOIN `warehouse_materials` wm ON wm.material_id = sci.material_id AND wm.warehouse_id = ?
         WHERE sci.count_id = ?
         ORDER BY COALESCE(wm.bin_location, m.location, ''), m.code ASC, sci.id ASC"
    );
    $itemStmt->execute([$whId, $id]);
    $header['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    return $header;
}

/**
 * รายการรอบตรวจนับสต็อกทั้งหมดในปีงบที่ระบุ (draft ขึ้นก่อน แล้วเรียงตามวันที่/id ล่าสุด)
 * พร้อมจำนวนล็อตทั้งหมดและจำนวนล็อตที่กรอกผลนับแล้ว
 */
function stockCountList(array $filter = []): array
{
    global $pdo;

    $fiscalYearId = (array_key_exists('fiscal_year_id', $filter) && $filter['fiscal_year_id'] !== null && $filter['fiscal_year_id'] !== '')
        ? (int)$filter['fiscal_year_id']
        : viewingFiscalYearId();

    $where = ['sc.fiscal_year_id = ?'];
    $vals  = [$fiscalYearId];

    if (!empty($filter['warehouse_id']) && (int)$filter['warehouse_id'] > 0) {
        $where[] = 'sc.warehouse_id = ?';
        $vals[]  = (int)$filter['warehouse_id'];
    }
    if (!empty($filter['status'])) {
        $where[] = 'sc.status = ?';
        $vals[]  = (string)$filter['status'];
    }

    $limit = isset($filter['limit']) ? max(1, (int)$filter['limit']) : 50;

    $sql = "SELECT sc.*, u.fullname AS creator_name, w.code AS warehouse_code, w.name_th AS warehouse_name,
                   (SELECT COUNT(*) FROM `stock_count_items` sci WHERE sci.count_id = sc.id) AS total_lots,
                   (SELECT COUNT(*) FROM `stock_count_items` sci WHERE sci.count_id = sc.id AND sci.qty_actual IS NOT NULL) AS counted_lots
            FROM `stock_counts` sc
            LEFT JOIN `users` u ON u.id = sc.created_by
            LEFT JOIN `warehouses` w ON w.id = sc.warehouse_id
            WHERE " . implode(' AND ', $where)
         . " ORDER BY (sc.status = 'draft') DESC, sc.count_date DESC, sc.id DESC LIMIT {$limit}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
