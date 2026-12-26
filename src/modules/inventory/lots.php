<?php
// src/modules/inventory/lots.php — ล็อตวัสดุ (material_lots)
//
// ไฟล์นี้มีเฉพาะฟังก์ชัน "อ่าน" ล็อต (lotGet, lotsForMaterial) โดยเจตนา — ไม่มี
// lotCreate()/lotUpdate() ในแผนนี้ เพราะการรับวัสดุเข้าคลัง (ซึ่งสร้างแถวล็อตใหม่
// พร้อมโพสต์รายการเข้า stock_ledger ในจังหวะเดียวกันแบบ transaction เดียว) เป็นงาน
// ของ postLedger() ที่จะสร้างในแผนถัดไป ล็อตกับรายการบัญชีต้องเกิดพร้อมกันเสมอ
// ไม่ใช่แยกกันสร้างจากสองโมดูล มิฉะนั้นจะมีทางที่ล็อตถูกสร้างแต่ไม่มีรายการในบัญชี
// (หรือกลับกัน) ซึ่งเป็นปัญหาเดิมที่ทั้งแผน B01 มีไว้แก้

/**
 * แถวล็อตเดียวตาม id หรือ null ถ้าไม่พบ — อ่านได้ไม่ว่าล็อตนั้นจะยังมีของเหลือ
 * (is_available = 1) หรือหมดแล้วก็ตาม เพราะรายการใน ledger อาจย้อนกลับไปอ้างอิง
 * ล็อตที่หมดแล้วเพื่อตรวจสอบย้อนหลัง
 */
function lotGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT * FROM `material_lots` WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * รายการล็อตของวัสดุหนึ่งชิ้น เรียงตามลำดับ FEFO (First-Expired, First-Out) เสมอ
 *
 * *** จุดที่พลาดง่ายที่สุดของฟังก์ชันนี้ ***
 * ห้ามเขียน "ORDER BY expiry_date, received_date, id" เฉย ๆ เพราะ MySQL/MariaDB
 * เรียง NULL มาก่อนค่าอื่นเสมอในทิศทาง ASC — ล็อตที่ไม่มีวันหมดอายุ (expiry_date
 * IS NULL) จะถูกเรียงไว้ต้นแถวและถูกจ่ายออกก่อนล็อตที่ใกล้หมดอายุจริง ซึ่งตรงข้าม
 * กับเจตนาของ FEFO ทุกประการ (ของหมดอายุจะค้างคลังอยู่เรื่อย ๆ เพราะไม่เคยถูกเลือก
 * จ่ายก่อน) เดิมแก้ด้วย "ORDER BY expiry_date IS NULL, expiry_date, ..." เพื่อดัน
 * แถวที่ไม่มีวันหมดอายุไปไว้ท้ายแถวเสมอ แต่วิธีนั้นทำให้ query ต้อง "Using filesort"
 * เสมอ (ยืนยันด้วย EXPLAIN FORMAT=JSON) เพราะนิพจน์แรกของ ORDER BY เป็นบูลีน
 * ("expiry_date IS NULL") ไม่ใช่การอ้างอิงคอลัมน์ตรง ๆ — index เดินต่อให้ได้แค่ถึง
 * (material_id, is_available) แล้วต้อง sort ผลลัพธ์ทั้งหมดในหน่วยความจำทุกครั้ง
 * ที่จ่ายของ (การเบิกวัสดุคือ write path ที่ถูกเรียกบ่อยที่สุดในระบบคลัง)
 *
 * จึงเปลี่ยนมาใช้คอลัมน์ expiry_sort (generated column: COALESCE(expiry_date,
 * '9999-12-31')) แทน — แปลง NULL ให้เป็นวันที่ในอนาคตไกล ๆ ครั้งเดียวตอนเขียนแถว
 * (STORED ไม่ใช่คำนวณทุกครั้งที่อ่าน) ทำให้ ORDER BY เรียงด้วยคอลัมน์ DATE ธรรมดา
 * ตัวเดียวได้ตรง ๆ ไม่ต้องมีนิพจน์ IS NULL นำหน้าอีก — MySQL/MariaDB มองว่านี่คือ
 * "การอ้างอิงคอลัมน์" เหมือนคอลัมน์ปกติทุกประการ จึงเดิน index ต่อได้ครบทั้ง 5 คอลัมน์
 * (ไม่มี Using filesort อีกต่อไป) นี่คือเหตุผลที่ generated column ใน ORDER BY เอาชนะ
 * นิพจน์สดในเรื่อง indexability: ดัชนีสร้างบนนิพจน์สดโดยตรงไม่ได้ แต่สร้างบนคอลัมน์
 * (แม้จะเป็น generated column ที่คำนวณจากนิพจน์เดียวกัน) ได้เสมอ
 *
 * ลำดับ tie-break ถัดไปคือ received_date (รับเข้าก่อนจ่ายก่อนเมื่อวันหมดอายุเท่ากัน)
 * แล้วจึง id (กันเสมอกันสนิทกรณีวันที่ซ้ำกันทั้งคู่ ให้ผลลัพธ์เสถียรทุกครั้งที่เรียก)
 *
 * ลำดับนี้ตรงกับ index ix_lot_fefo (material_id, is_available, expiry_sort,
 * received_date, id) ทุกประการ ไม่มีคอลัมน์ใดใน ORDER BY ที่ index เดินไม่ถึงอีกแล้ว
 *
 * @param bool $availableOnly true (ค่าเริ่มต้น) = คืนเฉพาะล็อตที่ยังมีของเหลือ
 *                             (is_available = 1) เหมาะกับตอนเลือกล็อตไปจ่ายจริง
 *                             false = คืนทุกล็อตของวัสดุนี้รวมล็อตที่หมดแล้ว
 *                             เหมาะกับหน้าประวัติ/ตรวจสอบย้อนหลัง
 */
function _lotWarehouseBlocksExpired(?int $warehouseId): bool
{
    global $pdo;
    if ($warehouseId === null || $warehouseId <= 0) {
        return false;
    }
    try {
        $stmt = $pdo->prepare("SELECT block_expired_issue FROM `warehouses` WHERE id = ?");
        $stmt->execute([$warehouseId]);
        $val = $stmt->fetchColumn();
        return $val !== false && (int)$val === 1;
    } catch (PDOException $e) {
        return false;
    }
}

function lotsForMaterial(
    int $materialId,
    bool $availableOnly = true,
    ?int $warehouseId = null,
    ?string $asOfDate = null
): array {
    global $pdo;

    $vals = [];
    if ($warehouseId !== null && $warehouseId > 0) {
        $sql = "SELECT * FROM `material_lots` WHERE warehouse_id = ? AND material_id = ?";
        $vals[] = $warehouseId;
        $vals[] = $materialId;
    } else {
        $sql = "SELECT * FROM `material_lots` WHERE material_id = ?";
        $vals[] = $materialId;
    }

    if ($availableOnly) {
        $sql .= " AND is_available = 1";
        $blockExpired = ($asOfDate !== null) || _lotWarehouseBlocksExpired($warehouseId);
        if ($blockExpired) {
            $checkDate = ($asOfDate !== null && $asOfDate !== '') ? $asOfDate : date('Y-m-d');
            $sql .= " AND lot_status = 'available'"
                  . " AND (COALESCE(in_use_expiry_date, expiry_date) IS NULL OR COALESCE(in_use_expiry_date, expiry_date) >= ?)";
            $vals[] = $checkDate;
        }
    }
    $sql .= " ORDER BY expiry_sort ASC, received_date ASC, id ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * คำนวณแผนการตัดล็อตแบบ FEFO (First-Expired, First-Out) สำหรับวัสดุหนึ่งชิ้น
 * โดยไม่แก้ข้อมูลใด ๆ ในฐานข้อมูลเลยแม้แต่บรรทัดเดียว — เป็นการคำนวณอย่างเดียว
 * (อ่านอย่างเดียว) เพื่อให้หน้าจอเรียกดู "ถ้าเบิกจำนวนนี้จะตัดล็อตไหนบ้าง" ก่อนผู้ใช้
 * กดยืนยันได้ โดยไม่ทำให้ของถูกจองไปก่อน — เรียกซ้ำกี่ครั้งก็ได้ผลลัพธ์เดิมเสมอถ้า
 * ไม่มีรายการอื่นมาตัดสต็อกแทรกระหว่างนั้น (ดูการพิสูจน์ข้อนี้ใน tools/verify_fefo.php)
 *
 * ลำดับการเลือกล็อตใช้ lotsForMaterial() ตรง ๆ (ORDER BY expiry_sort, received_date,
 * id ตาม index ix_lot_fefo) ไม่เขียน query เอง — ล็อตที่
 * ไม่มีวันหมดอายุต้องอยู่ท้ายสุดเสมอตามเจตนาของ FEFO (ดูคอมเมนต์ยาวที่ lotsForMaterial())
 * ตัดจากล็อตแรกจนหมด (qty_remaining ของล็อตนั้น) แล้วค่อยไปล็อตถัดไป จนกว่าจะครบจำนวน
 * ที่ขอ — lotsForMaterial() กรอง is_available = 1 (สร้างจาก qty_remaining > 0) มาให้แล้ว
 * จึงไม่มีล็อตที่ของหมดหลุดเข้ามาในแผนนี้ตั้งแต่ต้น
 *
 * โยน RuntimeException พร้อมทั้งจำนวนที่ขอและจำนวนที่มีจริง ถ้าของรวมทุกล็อตไม่พอ —
 * ห้ามคืนแผนที่ตัดได้ไม่ครบจำนวนเด็ดขาด เพราะจะทำให้ผู้เรียก (เช่น issueFefo()) จ่ายของ
 * น้อยกว่าที่หน้าจอเคยแสดงให้ผู้ใช้เห็นตอนขอดูตัวอย่างแบบเงียบ ๆ ซึ่งเป็นปัญหาข้อมูล
 * ไม่ตรงกัน ไม่ใช่แค่ความไม่สะดวก
 *
 * @return array<int, array{lot_id: int, qty: string, unit_cost: string}> เรียงตามลำดับ
 *         FEFO เดียวกับที่จะตัดจริง — ผลรวมของ qty ทุกแถวเท่ากับ $qty ที่ขอเป๊ะ
 */
/** ตรวจสตริงตัวเลขทศนิยมอย่างเคร่งครัด (ปฏิเสธ scientific notation เช่น 1e5) */
function _lotsIsStrictDecimal($value): bool
{
    if ($value === null) {
        return false;
    }
    $s = trim((string)$value);
    return $s !== '' && (bool)preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $s);
}

/** คำนวณแผนตัดล็อตแบบ FEFO จากรายการล็อตที่โหลดมาแล้ว (ใช้ร่วมกันทั้ง preview และ issueFefo ที่ล็อกแถวแล้ว) */
function _buildFefoPlanFromLots(int $materialId, array $lots, string $qtyNeeded): array
{
    $plan      = [];
    $remaining = $qtyNeeded;

    foreach ($lots as $lot) {
        if (bccomp($remaining, '0', 3) <= 0) {
            break;
        }

        $lotQty = bcadd((string)$lot['qty_remaining'], '0', 3);
        if (bccomp($lotQty, '0', 3) <= 0) {
            continue;
        }

        $take = (bccomp($lotQty, $remaining, 3) < 0) ? $lotQty : $remaining;

        $plan[] = [
            'lot_id'    => (int)$lot['id'],
            'qty'       => $take,
            'unit_cost' => bcadd((string)$lot['unit_cost'], '0', 4),
        ];
        $remaining = bcsub($remaining, $take, 3);
    }

    if (bccomp($remaining, '0', 3) > 0) {
        $totalAvailable = '0.000';
        foreach ($lots as $lot) {
            $totalAvailable = bcadd($totalAvailable, bcadd((string)$lot['qty_remaining'], '0', 3), 3);
        }

        throw new RuntimeException(
            "วัสดุรหัส {$materialId}: ของไม่พอตัดจ่ายแบบ FEFO ขอเบิก {$qtyNeeded} "
            . "แต่มีของพร้อมจ่ายรวมทุกล็อตอยู่ {$totalAvailable}"
        );
    }

    return $plan;
}

function allocateFefo(int $materialId, $qty, ?int $warehouseId = null, ?string $asOfDate = null): array
{
    if (!_lotsIsStrictDecimal($qty)) {
        throw new InvalidArgumentException('จำนวนที่ต้องการเบิกต้องเป็นตัวเลขทศนิยมที่ถูกต้อง');
    }
    $qtyNeeded = bcadd(trim((string)$qty), '0', 3);
    if (bccomp($qtyNeeded, '0', 3) <= 0) {
        throw new InvalidArgumentException('จำนวนที่ต้องการเบิกต้องมากกว่าศูนย์');
    }

    // availableOnly = true (ค่าเริ่มต้น) → คืนเฉพาะล็อตที่ qty_remaining > 0 และพร้อมจ่าย (is_available = 1)
    // กรองตามคลังและห้ามจ่ายของหมดอายุเมื่อคลังเปิด block_expired_issue
    $lots = lotsForMaterial($materialId, true, $warehouseId, $asOfDate);

    return _buildFefoPlanFromLots($materialId, $lots, $qtyNeeded);
}

/**
 * จ่ายวัสดุจริงตามแผน FEFO ที่ allocateFefo() คำนวณไว้ — ต่างจาก allocateFefo() ตรงที่
 * ฟังก์ชันนี้ "เขียน" จริง โดยเรียก postLedger() หนึ่งครั้งต่อหนึ่งล็อตในแผน (ไม่ใช่ครั้ง
 * เดียวรวมยอด) เพราะบัญชีเดินสะพัดต้องบอกได้ว่าจ่ายจากล็อตไหนไปเท่าไรกันแน่ นี่คือสิ่งที่
 * ทำให้การเลือกล็อตแบบ FEFO ตรวจสอบย้อนหลังได้จริง — ถ้ารวมยอดจ่ายครั้งเดียวโดยไม่ระบุ
 * lot_id ต่อรายการ จะไม่มีทางรู้ย้อนหลังได้เลยว่าของล็อตไหนถูกจ่ายออกไปจริง
 *
 * เข้าร่วม transaction ของผู้เรียกถ้ามีอยู่แล้ว (ตรวจด้วย inTransaction()) เหมือน
 * postLedger() ทุกประการ — ถ้าไม่มี จะเปิด/ปิด transaction ของตัวเอง ครอบทุกล็อตในแผนไว้
 * ในธุรกรรมเดียว ถ้าล็อตใดล้มเหลว (เช่น postLedger() โยน RuntimeException เพราะยอดไม่พอ
 * ณ ตอนที่เขียนจริง ซึ่งอาจต่างจากตอนวางแผนถ้ามีรายการอื่นมาตัดสต็อกแทรกระหว่างนั้น)
 * ต้อง rollback ทั้งหมดกลับไปเป็นศูนย์ผลกระทบ ไม่ใช่จ่ายไปครึ่งหนึ่งแล้วหยุด
 *
 * @param array{
 *   material_id: int,
 *   qty: float|string,
 *   ref_type: string,
 *   ref_id: int,
 *   txn_type?: string,
 *   txn_date?: string,
 *   doc_no?: ?string,
 *   department_id?: ?int,
 *   user_id?: ?int,
 *   note?: ?string,
 *   fiscal_year_id?: ?int
 * } $entry ฟิลด์เดียวกับ postLedger() ยกเว้น "qty" (จำนวนรวมที่จะเบิก ก่อนถูกแบ่งเป็น
 *          รายล็อตในแต่ละ postLedger() call) แทนที่ qty_change/lot_id ซึ่งฟังก์ชันนี้
 *          คำนวณเองจากแผนของ allocateFefo() ทีละล็อต ไม่รับจากผู้เรียกตรง ๆ
 *
 * @return array<int, array{lot_id: int, qty: string, unit_cost: string, ledger_id: int}>
 *         รายการที่ตัดไปจริงต่อล็อต เรียงตามลำดับ FEFO เดียวกับแผน
 */
function issueFefo(array $entry): array
{
    global $pdo;

    // ต้องมี postLedger() ให้เรียกได้ — require แบบ lazy ในนี้แทนการ require ที่หัวไฟล์
    // เพื่อเลี่ยงปัญหา require แบบวนกลับไปกลับมากับ ledger.php (ไฟล์นั้น require lots.php
    // อยู่แล้ว) ให้ชัดเจนไม่ต้องพึ่งลำดับการโหลดของผู้เรียก
    require_once __DIR__ . '/ledger.php';

    $materialId = (int)($entry['material_id'] ?? 0);

    $qtyRaw = $entry['qty'] ?? null;
    if (!_lotsIsStrictDecimal($qtyRaw)) {
        throw new InvalidArgumentException('qty ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง และไม่เป็นค่าว่าง');
    }
    $qtyNeeded = bcadd(trim((string)$qtyRaw), '0', 3);
    if (bccomp($qtyNeeded, '0', 3) <= 0) {
        throw new InvalidArgumentException('จำนวนที่ต้องการเบิกต้องมากกว่าศูนย์');
    }

    $txnType = (string)($entry['txn_type'] ?? 'issue');
    $txnDate = isset($entry['txn_date']) && trim((string)$entry['txn_date']) !== ''
        ? trim((string)$entry['txn_date'])
        : date('Y-m-d');
    $warehouseId = (isset($entry['warehouse_id']) && (int)$entry['warehouse_id'] > 0)
        ? (int)$entry['warehouse_id']
        : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        // ล็อกล็อตที่พร้อมจ่ายทั้งหมดของวัสดุนี้ (ในคลังที่ระบุถ้ามี) ภายใน transaction ด้วย FOR UPDATE ก่อนจัดสรรแผน FEFO
        $lockVals = [];
        if ($warehouseId !== null) {
            $lockSql = "SELECT * FROM `material_lots` WHERE warehouse_id = ? AND material_id = ? AND is_available = 1";
            $lockVals[] = $warehouseId;
            $lockVals[] = $materialId;
        } else {
            $lockSql = "SELECT * FROM `material_lots` WHERE material_id = ? AND is_available = 1";
            $lockVals[] = $materialId;
        }
        $blockExpired = !empty($entry['exclude_expired']) || _lotWarehouseBlocksExpired($warehouseId);
        if ($blockExpired) {
            $lockSql .= " AND lot_status = 'available'"
                      . " AND (COALESCE(in_use_expiry_date, expiry_date) IS NULL OR COALESCE(in_use_expiry_date, expiry_date) >= ?)";
            $lockVals[] = $txnDate;
        }
        $lockSql .= " ORDER BY expiry_sort ASC, received_date ASC, id ASC FOR UPDATE";

        $lockStmt = $pdo->prepare($lockSql);
        $lockStmt->execute($lockVals);
        $lockedLots = $lockStmt->fetchAll(PDO::FETCH_ASSOC);

        $plan = _buildFefoPlanFromLots($materialId, $lockedLots, $qtyNeeded);
        $lotWhMap = [];
        foreach ($lockedLots as $ll) {
            $lotWhMap[(int)$ll['id']] = (int)($ll['warehouse_id'] ?? 1);
        }

        $issued = [];
        foreach ($plan as $alloc) {
            $effWhId = $warehouseId ?? ($lotWhMap[$alloc['lot_id']] ?? 1);
            $ledgerId = postLedger([
                'warehouse_id'   => $effWhId,
                'material_id'    => $materialId,
                'lot_id'         => $alloc['lot_id'],
                'txn_type'       => $txnType,
                'qty_change'     => '-' . $alloc['qty'],
                'ref_type'       => (string)($entry['ref_type'] ?? ''),
                'ref_id'         => (int)($entry['ref_id'] ?? 0),
                'txn_date'       => $txnDate,
                'unit_cost'      => $alloc['unit_cost'],
                'doc_no'         => $entry['doc_no'] ?? null,
                'department_id'  => $entry['department_id'] ?? null,
                'user_id'        => $entry['user_id'] ?? null,
                'note'           => $entry['note'] ?? null,
                'fiscal_year_id' => $entry['fiscal_year_id'] ?? null,
            ]);

            $issued[] = [
                'lot_id'       => $alloc['lot_id'],
                'warehouse_id' => $effWhId,
                'qty'          => $alloc['qty'],
                'unit_cost'    => $alloc['unit_cost'],
                'ledger_id'    => $ledgerId,
            ];
        }

        if ($owns) {
            $pdo->commit();
        }

        return $issued;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ตัดจ่ายวัสดุจากล็อตที่ผู้ปฏิบัติงานระบุเอง (FEFO Override พร้อมตรวจสอบความพร้อมจ่ายและห้ามจ่ายของหมดอายุ)
 * @param array $entry พารามิเตอร์เดียวกับ issueFefo()
 * @param list<array{lot_id:int, qty:string|float}> $lotAllocations
 */
function issueSpecificLots(array $entry, array $lotAllocations): array
{
    global $pdo;
    require_once __DIR__ . '/ledger.php';

    if (!$lotAllocations) {
        throw new InvalidArgumentException('กรุณาระบุล็อตที่ต้องการตัดจ่ายอย่างน้อย 1 ล็อต');
    }

    $materialId = (int)($entry['material_id'] ?? 0);
    $txnType = (string)($entry['txn_type'] ?? 'issue');
    $txnDate = isset($entry['txn_date']) && trim((string)$entry['txn_date']) !== ''
        ? trim((string)$entry['txn_date'])
        : date('Y-m-d');
    $warehouseId = (isset($entry['warehouse_id']) && (int)$entry['warehouse_id'] > 0)
        ? (int)$entry['warehouse_id']
        : null;
    $blockExpired = !empty($entry['exclude_expired']) || _lotWarehouseBlocksExpired($warehouseId);

    $cleaned = [];
    foreach ($lotAllocations as $idx => $alloc) {
        $lid = (int)($alloc['lot_id'] ?? 0);
        if ($lid <= 0 || !_lotsIsStrictDecimal($alloc['qty'] ?? null)) {
            throw new InvalidArgumentException('ข้อมูลล็อตหรือจำนวนที่ระบุเองไม่ถูกต้อง');
        }
        $q = bcadd(trim((string)$alloc['qty']), '0', 3);
        if (bccomp($q, '0', 3) <= 0) {
            continue;
        }
        $cleaned[$lid] = bcadd($cleaned[$lid] ?? '0.000', $q, 3);
    }
    if (!$cleaned) {
        throw new InvalidArgumentException('จำนวนที่ตัดจ่ายจากล็อตต้องมากกว่า 0');
    }

    ksort($cleaned); // ล็อกเรียงตาม lot_id ป้องกัน deadlock

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $lockStmt = $pdo->prepare("SELECT * FROM `material_lots` WHERE id = ? FOR UPDATE");
        $issued = [];

        foreach ($cleaned as $lid => $takeQty) {
            $lockStmt->execute([$lid]);
            $lot = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if ($lot === false) {
                throw new InvalidArgumentException("ไม่พบล็อตรหัส {$lid}");
            }
            if ((int)$lot['material_id'] !== $materialId) {
                throw new InvalidArgumentException("ล็อต #{$lid} ไม่ใช่ของวัสดุรหัส {$materialId}");
            }
            $lotWh = (int)($lot['warehouse_id'] ?? 1);
            if ($warehouseId !== null && $lotWh !== $warehouseId) {
                throw new InvalidArgumentException("ล็อต #{$lid} ไม่ได้อยู่ในคลังรหัส {$warehouseId}");
            }
            if (($lot['lot_status'] ?? 'available') !== 'available') {
                throw new RuntimeException("ล็อต #{$lid} มีสถานะ '{$lot['lot_status']}' (กักกัน/ระงับ) ไม่สามารถนำมาตัดจ่ายได้");
            }
            $effExpiry = $lot['in_use_expiry_date'] ?? $lot['expiry_date'];
            if ($blockExpired && $effExpiry !== null && $effExpiry < $txnDate) {
                throw new RuntimeException("ล็อต #{$lid} หมดอายุแล้ว ({$effExpiry}) ห้ามตัดจ่ายออกนอกคลัง");
            }

            $ledgerId = postLedger([
                'warehouse_id'   => $lotWh,
                'material_id'    => $materialId,
                'lot_id'         => $lid,
                'txn_type'       => $txnType,
                'qty_change'     => '-' . $takeQty,
                'ref_type'       => (string)($entry['ref_type'] ?? ''),
                'ref_id'         => (int)($entry['ref_id'] ?? 0),
                'txn_date'       => $txnDate,
                'unit_cost'      => bcadd((string)$lot['unit_cost'], '0', 4),
                'doc_no'         => $entry['doc_no'] ?? null,
                'department_id'  => $entry['department_id'] ?? null,
                'user_id'        => $entry['user_id'] ?? null,
                'note'           => $entry['note'] ?? null,
                'fiscal_year_id' => $entry['fiscal_year_id'] ?? null,
            ]);

            $issued[] = [
                'lot_id'       => $lid,
                'warehouse_id' => $lotWh,
                'qty'          => $takeQty,
                'unit_cost'    => bcadd((string)$lot['unit_cost'], '0', 4),
                'ledger_id'    => $ledgerId,
            ];
        }

        if ($owns) {
            $pdo->commit();
        }
        return $issued;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
