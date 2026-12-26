<?php
// src/modules/inventory/returns.php — คืนวัสดุที่เบิกไปแล้วแต่ไม่ได้ใช้ (stock_returns / stock_return_items)
//
// *** การคืนวัสดุอ้างอิงใบเบิกเดิมเสมอ ไม่ใช่คืนอิสระ (ข้อสำคัญที่สุดของไฟล์นี้) ***
// ผู้คืนต้องเลือกว่าคืนจากรายการที่จ่ายไปครั้งไหน (requisition_issues.id) ยอดกลับเข้า "ล็อตเดิม"
// ที่ระบุไว้ในรายการนั้นเสมอ — ไม่ใช่สร้างล็อตใหม่ — เพราะล็อตเดิมมีวันหมดอายุที่รู้อยู่แล้ว การคืน
// เข้าล็อตใหม่จะทำให้ FEFO ครั้งถัดไปได้ข้อมูลวันหมดอายุที่ผิดไป (ดูการตัดสินใจด้านสถาปัตยกรรมที่
// ล็อกไว้แล้วใน .superpowers/sdd/B04-task1-brief.md) returnStock() จึงไม่รับ lot_id จากผู้เรียกเลย
// — lot_id ถูกอ่านจาก requisition_issues ที่ผู้เรียกอ้างถึงเท่านั้น
//
// *** returnableQty() ต้องคิดยอดคืนสะสมจากทุกครั้งที่เคยคืนมาก่อน ไม่ใช่แค่จำนวนที่เบิกไปเดิม ***
// ถ้าเบิกไป 10 แล้วคืนไปแล้ว 6 (จากใบคืนคนละใบก่อนหน้า) returnableQty() ต้องรายงานเหลือ 4 เท่านั้น
// การคืนอีก 5 ต้องถูกปฏิเสธ — คำนวณจาก requisition_issues.qty ลบผลรวม stock_return_items.qty
// ทั้งหมดที่เคยอ้างอิงถึงแถวนั้นมาก่อน (ไม่ใช่แค่ในธุรกรรมปัจจุบัน)
//
// *** คืนเป็น string ทศนิยม 3 ตำแหน่งเสมอ ไม่ใช่ float ***
// เพื่อเลี่ยงปัญหาการปัดเศษของ float ตอนเทียบจำนวนที่ขอคืนกับยอดที่คืนได้ — ใช้ bcmath ตลอดทั้งไฟล์
// เหมือน receiveStock()/postLedger()
//
// *** ลำดับภายในธุรกรรมของ returnStock() ห้ามสลับ (เหมือน receiveStock()/createRequisition()) ***
//   1. ตรวจ input ทั้งหมด (header + ทุกรายการใน items) ให้ผ่านหมดก่อน — ยังไม่แตะฐานข้อมูลเลย
//      แม้แต่บรรทัดเดียวในขั้นนี้ (นอกจาก query อ่านเพื่อตรวจสอบ เช่น returnableQty())
//      รวมถึงตรวจว่า qty ที่ขอคืนไม่เกิน returnableQty() ของรายการที่จ่ายไปนั้น
//   2. เปิด transaction (หรือเข้าร่วม transaction ของผู้เรียกถ้ามีอยู่แล้ว)
//   3. เรียก nextDocNo('ret', $fiscalYearId) — ต้องเป็นคำสั่งแรกในธุรกรรมเท่านั้น ด้วยเหตุผล
//      เดียวกับ receiveStock()/createRequisition(): nextDocNo() กินเลขจริงทันทีที่เรียก ถ้าเรียก
//      ไปแล้วแต่ขั้นตอนหลังจากนี้ล้มเหลวจน rollback เลขที่จ่ายไปจะหายไปจากลำดับถาวร กลายเป็น
//      ช่องว่างในเลขที่เอกสารราชการที่ผู้ตรวจสอบบัญชีจะถามหาในภายหลัง — ข้อ 1 ข้างบนคือสิ่งที่สร้าง
//      ความมั่นใจว่าทุกอย่างจะสำเร็จก่อนเรียกฟังก์ชันนี้เสมอ
//   4. สร้างแถวหัวเอกสาร stock_returns แล้ววนแต่ละรายการ:
//        4.1 อ่าน lot_id/unit_cost จาก requisition_issues (join material_lots เพื่อได้ material_id)
//        4.2 สร้างแถว stock_return_items
//        4.3 เรียก postLedger() ด้วย txn_type='return', lot_id เป็นล็อตเดิม, qty_change เป็นบวก,
//            ref_type='stock_return', ref_id เป็น id ของ stock_returns ที่เพิ่งสร้าง
//      ถ้ารายการใดในลูปล้มเหลว (exception ใด ๆ) ทั้งธุรกรรมต้อง rollback ทั้งหมด รวมถึงรายการก่อน
//      หน้าที่ "สำเร็จ" ไปแล้วในลูปเดียวกันด้วย — ไม่มีการ commit บางส่วน (ดูการพิสูจน์ข้อนี้ใน
//      tools/verify_returns.php ข้อ 7)
//   5. commit (ถ้าฟังก์ชันนี้เป็นผู้เปิด transaction เอง) แล้วคืน id ของ stock_returns

require_once __DIR__ . '/materials.php';
require_once __DIR__ . '/lots.php';
require_once __DIR__ . '/ledger.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/fiscal_year.php';

function _retIsValidYmd(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

function _retIsStrictDecimal($value): bool
{
    if ($value === null) {
        return false;
    }
    $s = trim((string)$value);
    return $s !== '' && (bool)preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $s);
}

/**
 * รายการที่จ่ายไปหนึ่งแถว (requisition_issues) หรือ null ถ้าไม่พบ
 */
function _returnIssueRow(int $requisitionIssueId): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT ri.id, ri.requisition_item_id, ri.lot_id, ri.qty AS issued_qty, ri.unit_cost,
                l.material_id, l.warehouse_id, l.lot_no, l.expiry_date, l.expiry_sort
         FROM `requisition_issues` ri
         JOIN `material_lots` l ON l.id = ri.lot_id
         WHERE ri.id = ?"
    );
    $stmt->execute([$requisitionIssueId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * จำนวนที่ยังคืนได้จากรายการที่จ่ายไปหนึ่งแถว (requisition_issues) — คำนวณจาก
 * requisition_issues.qty ลบผลรวม stock_return_items.qty ทั้งหมดที่เคยอ้างอิงถึงแถวนั้นมาก่อน
 * (สะสมข้ามทุกใบคืนที่เคยบันทึกไปแล้ว ไม่ใช่แค่ธุรกรรมปัจจุบัน)
 *
 * คืนเป็น string ทศนิยม 3 ตำแหน่งเสมอ (ตรงกับคอลัมน์ decimal(12,3)) เพื่อเลี่ยงปัญหาการปัดเศษ
 * ของ float ตอนเทียบค่า — ผู้เรียกที่ต้องการเทียบค่าต้องใช้ bccomp() ไม่ใช่ตัวดำเนินการเปรียบเทียบ
 * ของ PHP ตรง ๆ
 *
 * โยน InvalidArgumentException เมื่อไม่พบ requisition_issue_id นั้น
 */
function returnableQty(int $requisitionIssueId): string
{
    global $pdo;

    $issue = _returnIssueRow($requisitionIssueId);
    if ($issue === null) {
        throw new InvalidArgumentException("ไม่พบรายการที่จ่ายไปรหัส {$requisitionIssueId}");
    }

    $issuedQty = bcadd((string)$issue['issued_qty'], '0', 3);

    $sumStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(`qty`), 0) FROM `stock_return_items` WHERE requisition_issue_id = ?"
    );
    $sumStmt->execute([$requisitionIssueId]);
    $returnedQty = bcadd((string)$sumStmt->fetchColumn(), '0', 3);

    return bcsub($issuedQty, $returnedQty, 3);
}

/**
 * ประมวลผลหนึ่งรายการคืนที่ตรวจสอบผ่านแล้ว: สร้างแถว stock_return_items แล้วโพสต์ ledger คืนเข้า
 * ล็อตเดิมที่จ่ายไป คืน id ของ stock_return_items ที่สร้าง
 *
 * ต้องถูกเรียกภายใน transaction ของผู้เรียกเสมอ (ไม่เปิด/ปิด transaction เอง) — ไม่ใช่จุดเข้าใช้งาน
 * สาธารณะสำหรับโค้ดอื่นนอกเหนือจาก returnStock() และชุดทดสอบ (เหตุผลเดียวกับ _receiveStockItem()
 * ใน receiving.php — ให้ tools/verify_returns.php เรียกทดสอบกรณี "ล้มกลางทาง" ทีละรายการได้ตรง ๆ)
 */
function _returnStockItem(
    int $returnId,
    int $requisitionIssueId,
    string $qty,
    string $returnDate,
    int $fiscalYearId,
    ?string $docNo,
    ?int $userId,
    string $returnCondition = 'good'
): int {
    global $pdo;

    $issue = _returnIssueRow($requisitionIssueId);
    if ($issue === null) {
        throw new InvalidArgumentException("ไม่พบรายการที่จ่ายไปรหัส {$requisitionIssueId}");
    }

    if (!in_array($returnCondition, ['good', 'quarantine', 'damaged'], true)) {
        throw new InvalidArgumentException("สภาพวัสดุที่คืน (return_condition) ไม่ถูกต้อง: {$returnCondition}");
    }

    $whId = (int)($issue['warehouse_id'] ?? 1);
    $targetLotId = (int)$issue['lot_id'];

    // หากคืนวัสดุในสภาพกักกันรอตรวจ (quarantine) หรือชำรุด (damaged) ให้แยกล็อตลูกที่ไม่อยู่ในคิว FEFO ปกติ (is_available=0)
    if ($returnCondition !== 'good') {
        $childStatus = ($returnCondition === 'damaged') ? 'hold' : 'quarantine';
        $origLotNo = ($issue['lot_no'] !== null && $issue['lot_no'] !== '') ? $issue['lot_no'] : ('LOT#' . $targetLotId);
        $childLotNo = mb_substr($origLotNo . ($returnCondition === 'damaged' ? '-DMG' : '-QRN'), 0, 60);
        $expiryDate = $issue['expiry_date'] ?? null;
        $expirySort = ($expiryDate !== null && $expiryDate !== '') ? $expiryDate : '9999-12-31';

        $insChild = $pdo->prepare(
            "INSERT INTO `material_lots`
                (warehouse_id, material_id, lot_no, qty_received, qty_remaining, unit_cost, expiry_date,
                 received_date, fiscal_year_id, ref_type, ref_id, lot_status, parent_lot_id, qc_note, is_available, expiry_sort)
             VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, 'stock_return', ?, ?, ?, ?, 0, ?)"
        );
        $insChild->execute([
            $whId, (int)$issue['material_id'], $childLotNo, $qty, $issue['unit_cost'],
            $expiryDate, $returnDate, $fiscalYearId, $returnId, $childStatus, (int)$issue['lot_id'],
            ($returnCondition === 'damaged' ? 'รับคืนสภาพชำรุด รอตัดจำหน่าย' : 'รับคืนรอกักกันตรวจสอบคุณภาพ'),
            $expirySort,
        ]);
        $targetLotId = (int)$pdo->lastInsertId();
    }

    $insItem = $pdo->prepare(
        "INSERT INTO `stock_return_items` (return_id, requisition_issue_id, qty, return_condition, return_lot_id)
         VALUES (?, ?, ?, ?, ?)"
    );
    $insItem->execute([$returnId, $requisitionIssueId, $qty, $returnCondition, $targetLotId]);
    $itemId = (int)$pdo->lastInsertId();

    postLedger([
        'warehouse_id'   => $whId,
        'material_id'    => (int)$issue['material_id'],
        'lot_id'         => $targetLotId,
        'txn_type'       => 'return',
        'qty_change'     => $qty,
        'ref_type'       => 'stock_return',
        'ref_id'         => $returnId,
        'txn_date'       => $returnDate,
        'unit_cost'      => $issue['unit_cost'],
        'doc_no'         => $docNo,
        'user_id'        => $userId,
        'fiscal_year_id' => $fiscalYearId,
    ]);

    return $itemId;
}

/**
 * บันทึกใบคืนวัสดุ คืน id ของ stock_returns ที่สร้าง
 *
 * @param array{return_date: string, note?: ?string, fiscal_year_id?: ?int} $header
 * @param list<array{requisition_issue_id: int, qty: float|string}> $items
 *
 * โยน InvalidArgumentException เมื่อ input ไม่ถูกต้อง หรือ qty ที่ขอคืนเกินยอดที่คืนได้จริง
 * (ยังไม่แตะฐานข้อมูลเลยตอนโยน ยกเว้น query อ่านเพื่อตรวจสอบ) — ดูลำดับเต็มในคอมเมนต์หัวไฟล์
 * ห้ามสลับลำดับ
 */
function returnStock(array $header, array $items, ?int $userId = null): int
{
    global $pdo;

    // =================================================================
    // ข้อ 1: ตรวจก่อนแตะฐานข้อมูล — ทุกอย่างในหัวข้อนี้ต้องผ่านก่อนเรียก nextDocNo() เลย
    // (ดูคอมเมนต์หัวไฟล์ว่าทำไมลำดับนี้สำคัญที่สุด)
    // =================================================================
    if (!$items) {
        throw new InvalidArgumentException('ใบคืนวัสดุต้องมีอย่างน้อยหนึ่งรายการ — ใบคืนที่ไม่มีรายการไม่ควรมีอยู่');
    }

    $returnDate = trim((string)($header['return_date'] ?? ''));
    if (!_retIsValidYmd($returnDate)) {
        throw new InvalidArgumentException('กรุณาระบุวันที่คืน (return_date) ให้ถูกต้อง (รูปแบบ YYYY-MM-DD)');
    }

    $fiscalYearId = (isset($header['fiscal_year_id']) && $header['fiscal_year_id'] !== null && $header['fiscal_year_id'] !== '')
        ? (int)$header['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException(
            'ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อนคืนวัสดุ'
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

    // ตรวจทุกรายการให้ผ่านหมดก่อน — รวมยอดขอคืนสะสมต่อ requisition_issue_id ภายในคำขอเดียวกันด้วย
    // (กันการส่ง requisition_issue_id ซ้ำสองแถวในคำขอเดียวเพื่อคืนเกินยอดที่จ่ายไปจริง)
    $validated = [];
    $requestedByIssue = [];
    $resolvedWarehouseId = null;
    foreach ($items as $idx => $item) {
        $lineNo = $idx + 1;

        $requisitionIssueId = (int)($item['requisition_issue_id'] ?? 0);
        $issue = _returnIssueRow($requisitionIssueId);
        if ($issue === null) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: ไม่พบรายการที่จ่ายไปรหัส {$requisitionIssueId}");
        }

        $itemWhId = (int)($issue['warehouse_id'] ?? 1);
        if ($resolvedWarehouseId === null) {
            $resolvedWarehouseId = $itemWhId;
        } elseif ($resolvedWarehouseId !== $itemWhId) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: ไม่สามารถคืนวัสดุข้ามคลังในใบคืนฉบับเดียวกันได้");
        }

        $cond = isset($item['return_condition']) && $item['return_condition'] !== ''
            ? (string)$item['return_condition'] : 'good';
        if (!in_array($cond, ['good', 'quarantine', 'damaged'], true)) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: สภาพการคืน (return_condition) ไม่ถูกต้อง");
        }

        $qtyRaw = $item['qty'] ?? null;
        if (!_retIsStrictDecimal($qtyRaw)) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: qty ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง และไม่เป็นค่าว่าง");
        }
        $qty = bcadd(trim((string)$qtyRaw), '0', 3);
        if (bccomp($qty, '0', 3) <= 0) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: qty ต้องมากกว่า 0 (ได้รับ {$qty})");
        }

        $requestedByIssue[$requisitionIssueId] = bcadd(
            $requestedByIssue[$requisitionIssueId] ?? '0.000',
            $qty,
            3
        );

        // ตรวจล่วงหน้ากับยอดสะสม (รวมแถวก่อนหน้าในคำขอเดียวกันที่อ้าง issue เดียวกัน)
        $returnable = returnableQty($requisitionIssueId);
        if (bccomp($requestedByIssue[$requisitionIssueId], $returnable, 3) > 0) {
            throw new InvalidArgumentException(
                "รายการที่ {$lineNo}: คืนเกินกว่าที่เบิกไปจริง — ขอคืนสะสม {$requestedByIssue[$requisitionIssueId]} "
                . "แต่รายการที่จ่ายไปรหัส {$requisitionIssueId} คืนได้อีกเพียง {$returnable}"
            );
        }

        $validated[] = [
            'requisition_issue_id' => $requisitionIssueId,
            'qty'                  => $qty,
            'return_condition'     => $cond,
        ];
    }

    // =================================================================
    // ข้อ 2: ทำทั้งหมดในหนึ่งธุรกรรม — ล็อกแถว requisition_issues ด้วย FOR UPDATE
    //        และตรวจยอดคืนได้จริงซ้ำใต้ lock ก่อนจ่ายเลขที่เอกสาร (กัน concurrent over-return)
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockIssueStmt = $pdo->prepare("SELECT id, qty FROM `requisition_issues` WHERE id = ? FOR UPDATE");
        $sumRetStmt    = $pdo->prepare("SELECT COALESCE(SUM(`qty`), 0) FROM `stock_return_items` WHERE requisition_issue_id = ?");

        // เรียง id ก่อนล็อกป้องกัน deadlock เมื่อสองธุรกรรมคืนหลายรายการพร้อมกัน
        $issueIdsToLock = array_keys($requestedByIssue);
        sort($issueIdsToLock);
        foreach ($issueIdsToLock as $lockIssueId) {
            $lockIssueStmt->execute([$lockIssueId]);
            $lockedIssue = $lockIssueStmt->fetch(PDO::FETCH_ASSOC);
            if ($lockedIssue === false) {
                throw new InvalidArgumentException("ไม่พบรายการที่จ่ายไปรหัส {$lockIssueId}");
            }
            $sumRetStmt->execute([$lockIssueId]);
            $alreadyReturned = bcadd((string)$sumRetStmt->fetchColumn(), '0', 3);
            $lockedReturnable = bcsub(bcadd((string)$lockedIssue['qty'], '0', 3), $alreadyReturned, 3);

            if (bccomp($requestedByIssue[$lockIssueId], $lockedReturnable, 3) > 0) {
                throw new InvalidArgumentException(
                    "คืนเกินกว่าที่เบิกไปจริง — ขอคืน {$requestedByIssue[$lockIssueId]} แต่รายการที่จ่ายไปรหัส "
                    . "{$lockIssueId} คืนได้อีกเพียง {$lockedReturnable}"
                );
            }
        }

        // ---- ข้อ 3: จ่ายเลขที่เอกสาร — หลังตรวจทุกอย่างภายใต้ lock ผ่านหมดแล้ว ----
        $docNo = nextDocNo('ret', $fiscalYearId);

        $warehouseId = (!empty($header['warehouse_id'])) ? (int)$header['warehouse_id'] : ($resolvedWarehouseId ?? 1);

        // ---- ข้อ 4.1: สร้างแถวหัวเอกสาร ----
        $insHeader = $pdo->prepare(
            "INSERT INTO `stock_returns` (warehouse_id, doc_no, fiscal_year_id, return_date, note, created_by)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $insHeader->execute([$warehouseId, $docNo, $fiscalYearId, $returnDate, $note, $userId]);
        $returnId = (int)$pdo->lastInsertId();

        // ---- ข้อ 4.2: วนแต่ละรายการผ่าน _returnStockItem() ทีละรายการ ----
        foreach ($validated as $item) {
            _returnStockItem(
                $returnId,
                $item['requisition_issue_id'],
                $item['qty'],
                $returnDate,
                $fiscalYearId,
                $docNo,
                $userId,
                $item['return_condition']
            );
        }

        // ---- ข้อ 5: สำเร็จ ----
        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('stock_return', 'stock_returns', $returnId, "บันทึกใบคืนวัสดุ {$docNo} (" . count($validated) . " รายการ)");
        }

        return $returnId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * หัวใบคืนหนึ่งฉบับ พร้อมรายการย่อย (join กับ stock_return_items, requisition_issues,
 * material_lots, materials เพื่อคืนชื่อวัสดุ เลขล็อต และใบเบิกต้นทางที่คืนมาจาก) คืน null ถ้าไม่พบ
 */
function returnGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT sr.*, w.code AS warehouse_code, w.name_th AS warehouse_name, u.fullname AS creator_name
         FROM `stock_returns` sr
         LEFT JOIN `warehouses` w ON w.id = sr.warehouse_id
         LEFT JOIN `users` u ON u.id = sr.created_by
         WHERE sr.id = ?"
    );
    $stmt->execute([$id]);
    $header = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($header === false) {
        return null;
    }

    $itemStmt = $pdo->prepare(
        "SELECT sri.*,
                ri.requisition_item_id, ri.lot_id, ri.qty AS issued_qty,
                l.lot_no, l.expiry_date, l.material_id,
                m.code AS material_code, m.name AS material_name,
                reqi.requisition_id
         FROM `stock_return_items` sri
         JOIN `requisition_issues` ri ON ri.id = sri.requisition_issue_id
         JOIN `material_lots` l ON l.id = ri.lot_id
         JOIN `materials` m ON m.id = l.material_id
         JOIN `requisition_items` reqi ON reqi.id = ri.requisition_item_id
         WHERE sri.return_id = ?
         ORDER BY sri.id ASC"
    );
    $itemStmt->execute([$id]);
    $header['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    return $header;
}

/**
 * รายการใบคืนวัสดุ เรียงจากล่าสุดไปเก่าสุด พร้อมจำนวนรายการย่อยและชื่อผู้บันทึก
 */
function returnList(array $filter = []): array
{
    global $pdo;

    $fiscalYearId = (array_key_exists('fiscal_year_id', $filter) && $filter['fiscal_year_id'] !== null && $filter['fiscal_year_id'] !== '')
        ? (int)$filter['fiscal_year_id']
        : viewingFiscalYearId();

    $where = ['sr.fiscal_year_id = ?'];
    $vals  = [$fiscalYearId];

    if (!empty($filter['warehouse_id']) && (int)$filter['warehouse_id'] > 0) {
        $where[] = 'sr.warehouse_id = ?';
        $vals[]  = (int)$filter['warehouse_id'];
    }

    $limit = isset($filter['limit']) ? max(1, (int)$filter['limit']) : 50;

    $sql = "SELECT sr.*, u.fullname AS creator_name, w.code AS warehouse_code, w.name_th AS warehouse_name,
                   (SELECT COUNT(*) FROM `stock_return_items` sri WHERE sri.return_id = sr.id) AS item_count
            FROM `stock_returns` sr
            LEFT JOIN `users` u ON u.id = sr.created_by
            LEFT JOIN `warehouses` w ON w.id = sr.warehouse_id
            WHERE " . implode(' AND ', $where)
         . " ORDER BY sr.return_date DESC, sr.id DESC LIMIT {$limit}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
