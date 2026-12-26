<?php
// tools/verify_receiving.php — verifies receiveStock()/receiptGet()/receiptList() ใน
// src/modules/inventory/receiving.php ครอบคลุม 10 กรณีตาม .superpowers/sdd/B02-task1-brief.md
//
// ข้อ 9 (ล้มกลางทาง) คือข้อที่สำคัญที่สุด — พิสูจน์ว่าธุรกรรมครอบคลุมทั้งหัวเอกสาร รายการย่อย
// ล็อต และ ledger จริง ไม่ใช่แค่ครอบ postLedger() อย่างเดียวแล้วปล่อยส่วนอื่นค้าง เรียก
// _receiveStockItem() (ฟังก์ชันภายในที่ receiveStock() ใช้ประมวลผลทีละรายการ) ตรงๆ สำหรับ
// รายการที่ 1 และ 2 (ให้ "สำเร็จ" จริงในธุรกรรม) แล้วป้อน material_id ปลอมให้รายการที่ 3
// แทนการพยายามหลอกผ่านการตรวจสอบด่านหน้าของ receiveStock() ซึ่งเป็นไปไม่ได้โดยเจตนา —
// requirement 1 ของ receiveStock() ตรวจ material_id ของ "ทุก" รายการให้ผ่านหมดก่อนเปิด
// transaction เสมอ material_id ปลอมจะถูกปฏิเสธตั้งแต่ก่อนแตะฐานข้อมูลเลย ไม่มีทางไปถึงกลาง
// ลูปได้ถ้าเรียกผ่าน receiveStock() ตรงๆ (ดูคอมเมนต์หัวไฟล์ receiving.php ว่าทำไม
// _receiveStockItem() แยกออกมาต่างหากเพื่อให้ทดสอบกรณีนี้ได้)
//
// ข้อ 10 (เลขที่เอกสารไม่ถูกใช้ซ้ำ) มีรายละเอียดที่ต้องอธิบาย: nextDocNo() ถูกเรียก "ภายใน"
// transaction ของ receiveStock() เอง (ไม่ใช่ก่อนเปิด) ตามที่ requirement 3 ของ brief กำหนด
// ผลคือเมื่อ transaction ทั้งก้อน rollback (ข้อ 9) การ UPDATE doc_counters ของ nextDocNo()
// ก็ถูก rollback ไปด้วย — ตัวนับจึงถอยกลับไปที่ค่าเดิมก่อนเรียก ไม่ใช่ค้างเดินหน้าไปทิ้งช่องว่าง
// นี่คือพฤติกรรมที่ถูกต้องตามคอมเมนต์ในตัว nextDocNo() เอง ("เพื่อให้เลขที่จ่ายกับตัวเอกสารถูก
// บันทึกหรือถูกยกเลิกไปด้วยกัน ไม่เกิดเลขหายเมื่อการบันทึกล้มเหลว") ข้อ 10 จึงพิสูจน์ว่า
// เลขที่เอกสารเดียวกับที่ใบซึ่งล้มเหลวเคยได้ไปชั่วคราว ถูกนำกลับมาออกให้ใบถัดไปที่บันทึกสำเร็จ
// จริงได้อย่างถูกต้อง (ไม่มีช่องว่าง ไม่มีเลขค้าง ไม่มีการชนกันของ UNIQUE KEY บนสองใบที่ถูก
// บันทึกจริงพร้อมกัน) ไม่ใช่ตีความว่า "ห้ามมีเลขนี้โผล่มาอีกเด็ดขาด" ซึ่งขัดกับเจตนาการออกแบบ
// ของ nextDocNo() เอง — ดูรายละเอียดเพิ่มเติมใน B02-task1-report.md หัวข้อ "สิ่งที่พบเกินคาด"
//
// Run: /c/xampp/php/php.exe tools/verify_receiving.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/inventory/receiving.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE_PREFIX = '__rcvtest_';

/**
 * ลบวัสดุ/ล็อต/ใบรับเข้า/รายการย่อย/แถว ledger ของทดสอบทั้งหมด (ตาม code ขึ้นต้น __rcvtest_)
 * เรียกทั้งก่อนเริ่มและตอนจบ — หา receipt ที่เกี่ยวข้องจาก material_id ของรายการย่อยแทนการจด id
 * เพื่อให้ cleanup ทำงานถูกต้องไม่ว่าสคริปต์จะตายกลางคันที่จุดไหนก็ตาม
 */
function cleanupReceivingTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `materials` WHERE code LIKE ?");
    $stmt->execute([CODE_PREFIX . '%']);
    $matIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!$matIds) {
        return;
    }
    $in = implode(',', array_fill(0, count($matIds), '?'));

    // ต้องลบ stock_receipts (ซึ่งพา stock_receipt_items ไปด้วยผ่าน ON DELETE CASCADE) ก่อน
    // จะลบ materials ได้ เพราะ fk_ritem_material เป็น ON DELETE RESTRICT
    $rcStmt = $pdo->prepare("SELECT DISTINCT receipt_id FROM `stock_receipt_items` WHERE material_id IN ({$in})");
    $rcStmt->execute($matIds);
    $receiptIds = $rcStmt->fetchAll(PDO::FETCH_COLUMN);

    $pdo->prepare("DELETE FROM `stock_ledger` WHERE material_id IN ({$in})")->execute($matIds);
    $pdo->prepare("DELETE FROM `material_lots` WHERE material_id IN ({$in})")->execute($matIds);

    if ($receiptIds) {
        $inR = implode(',', array_fill(0, count($receiptIds), '?'));
        $pdo->prepare("DELETE FROM `stock_receipts` WHERE id IN ({$inR})")->execute($receiptIds);
    }

    $pdo->prepare("DELETE FROM `materials` WHERE id IN ({$in})")->execute($matIds);
}

/** สร้างวัสดุทดสอบตรงๆ ด้วย SQL (ไม่ผ่าน materialCreate เพื่อไม่พึ่งพาโมดูลอื่นในการตั้งค่าทดสอบ) */
function makeReceivingTestMaterial(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare("INSERT INTO `materials` (code, name) VALUES (?, ?)");
    $stmt->execute([CODE_PREFIX . $suffix, "วัสดุทดสอบรับเข้า {$suffix}"]);
    return (int)$pdo->lastInsertId();
}

function currentDocCounterNo(PDO $pdo, int $fyId, string $code): int {
    $stmt = $pdo->prepare("SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$fyId, $code]);
    $v = $stmt->fetchColumn();
    return $v === false ? 0 : (int)$v;
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupReceivingTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $rcvType = docTypeByCode('rcv');
    check('setup: doc_types มีชนิดเอกสาร rcv', $rcvType !== null);
    // \d{3,} ไม่ใช่ \d{3} เพราะ formatDocNo() (doc_number.php) ใช้ str_pad() แบบ "เติม 0 อย่างน้อย
    // 3 หลัก" ไม่ใช่ "ตัดให้เหลือ 3 หลักเป๊ะ" — ตัวนับที่เกิน 999 (เกิดขึ้นจริงหลังทดสอบสะสมมามาก)
    // ยังคงเป็นรูปแบบเอกสารที่ถูกต้อง ไม่ใช่บั๊ก
    $docNoPattern = '/^' . preg_quote($rcvType['prefix'], '/') . '\d{3,}\/\d{4}$/u';

    // -----------------------------------------------------------
    // ข้อ 1: รับเข้า 1 รายการสำเร็จ ได้เลขที่เอกสารรูปแบบ รว.xxx/ปีงบ
    // -----------------------------------------------------------
    $matA = makeReceivingTestMaterial($pdo, 'A');
    check('setup: สร้างวัสดุทดสอบ A สำเร็จ', $matA > 0);

    $receiptId1 = receiveStock(
        ['receipt_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'source' => 'ผู้ขายทดสอบ'],
        [['material_id' => $matA, 'qty' => 50, 'unit_cost' => 12.5]]
    );
    check('1. receiveStock คืน id ของ stock_receipts ที่สร้าง', $receiptId1 > 0);

    $receipt1 = receiptGet($receiptId1);
    check('1. receiptGet พบใบที่เพิ่งสร้าง', $receipt1 !== null);
    echo "    -> doc_no ที่ได้จริง: {$receipt1['doc_no']}\n";
    check('1. doc_no ตรงรูปแบบ ' . $rcvType['prefix'] . 'xxx/ปีงบ', preg_match($docNoPattern, $receipt1['doc_no']) === 1);

    // -----------------------------------------------------------
    // ข้อ 2: รับเข้า 3 รายการในใบเดียว ได้ล็อต 3 ล็อต และ ledger 3 แถว คนละ lot_id
    // -----------------------------------------------------------
    $matB1 = makeReceivingTestMaterial($pdo, 'B1');
    $matB2 = makeReceivingTestMaterial($pdo, 'B2');
    $matB3 = makeReceivingTestMaterial($pdo, 'B3');
    check('setup: สร้างวัสดุทดสอบ B1-B3 สำเร็จ', $matB1 > 0 && $matB2 > 0 && $matB3 > 0);

    $futureExpiry = date('Y-m-d', strtotime('+180 days'));
    $receiptId2 = receiveStock(
        ['receipt_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId],
        [
            ['material_id' => $matB1, 'qty' => 10, 'unit_cost' => 1.0, 'lot_no' => CODE_PREFIX . 'B1LOT'],
            ['material_id' => $matB2, 'qty' => 20, 'unit_cost' => 2.0, 'expiry_date' => $futureExpiry],
            ['material_id' => $matB3, 'qty' => 30, 'unit_cost' => 3.0],
        ]
    );
    check('2. receiveStock (3 รายการ) คืน id สำเร็จ', $receiptId2 > 0);

    $itemsStmt = $pdo->prepare("SELECT * FROM `stock_receipt_items` WHERE receipt_id = ? ORDER BY id ASC");
    $itemsStmt->execute([$receiptId2]);
    $items2 = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
    check('2. stock_receipt_items มี 3 แถว', count($items2) === 3);
    $lotIds2 = array_map(fn($r) => (int)$r['lot_id'], $items2);
    check('2. ทุกแถวมี lot_id ไม่ว่าง (ถูกเติมหลังสร้างล็อตสำเร็จ)', !in_array(0, $lotIds2, true) && !in_array(null, array_map(fn($r) => $r['lot_id'], $items2), true));
    check('2. lot_id ของทั้ง 3 รายการไม่ซ้ำกันเลย (คนละล็อต)', count(array_unique($lotIds2)) === 3);

    $ledgerStmt = $pdo->prepare("SELECT * FROM `stock_ledger` WHERE ref_type = 'stock_receipt' AND ref_id = ? ORDER BY id ASC");
    $ledgerStmt->execute([$receiptId2]);
    $ledger2 = $ledgerStmt->fetchAll(PDO::FETCH_ASSOC);
    check('2. stock_ledger มี 3 แถวสำหรับใบนี้', count($ledger2) === 3);
    $ledgerLotIds2 = array_map(fn($r) => (int)$r['lot_id'], $ledger2);
    check('2. lot_id ของทั้ง 3 แถว ledger ตรงกับ lot_id ของรายการย่อย คนละใบ', array_diff($lotIds2, $ledgerLotIds2) === [] && count(array_unique($ledgerLotIds2)) === 3);
    check('2. ทุกแถว ledger เป็น txn_type=receive', count(array_filter($ledger2, fn($r) => $r['txn_type'] === 'receive')) === 3);

    // -----------------------------------------------------------
    // ข้อ 3: หลังรับเข้า qty_on_hand ของแต่ละวัสดุเพิ่มขึ้นตรงกับที่รับ
    // -----------------------------------------------------------
    check('3. qty_on_hand ของวัสดุ A = 50 (ตรงกับที่รับในข้อ 1)',
        bccomp(materialGet($matA)['qty_on_hand'], '50', 3) === 0);
    check('3. qty_on_hand ของวัสดุ B1 = 10, B2 = 20, B3 = 30 (ตรงกับที่รับในข้อ 2)',
        bccomp(materialGet($matB1)['qty_on_hand'], '10', 3) === 0
        && bccomp(materialGet($matB2)['qty_on_hand'], '20', 3) === 0
        && bccomp(materialGet($matB3)['qty_on_hand'], '30', 3) === 0);

    // -----------------------------------------------------------
    // ข้อ 4: receiptGet คืนรายการย่อยพร้อมชื่อวัสดุ ไม่ใช่แค่ id
    // -----------------------------------------------------------
    $receipt2 = receiptGet($receiptId2);
    check('4. receiptGet คืน items 3 รายการ', $receipt2 !== null && count($receipt2['items']) === 3);
    $namesOk = true;
    $codesOk = true;
    foreach ($receipt2['items'] as $it) {
        $mat = materialGet((int)$it['material_id']);
        if ($it['material_name'] !== $mat['name']) { $namesOk = false; }
        if ($it['material_code'] !== $mat['code']) { $codesOk = false; }
    }
    check('4. แต่ละรายการมี material_name ตรงกับชื่อวัสดุจริง (ไม่ใช่แค่ id)', $namesOk);
    check('4. แต่ละรายการมี material_code ตรงกับรหัสวัสดุจริง', $codesOk);
    $lotNoRow = array_values(array_filter($receipt2['items'], fn($it) => (int)$it['material_id'] === $matB1))[0] ?? null;
    check('4. lot_no ที่ระบุตอนรับเข้า (B1) ถูกเก็บและคืนกลับมาถูกต้อง',
        $lotNoRow !== null && $lotNoRow['lot_no'] === CODE_PREFIX . 'B1LOT');

    // -----------------------------------------------------------
    // การตรวจสอบก่อนบันทึก (ข้อ 5-8): ต้องไม่มีเลขที่เอกสารถูกจ่ายออกไปเลยในทุกกรณีนี้
    // -----------------------------------------------------------

    // ข้อ 5: items ว่างเปล่า ถูกปฏิเสธ ไม่มีเลขที่เอกสารถูกจ่ายออกไป
    $counterBefore5 = currentDocCounterNo($pdo, $fyId, 'rcv');
    $threw5 = false;
    $exMsg5 = '';
    try {
        receiveStock(['receipt_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId], []);
    } catch (InvalidArgumentException $e) { $threw5 = true; $exMsg5 = $e->getMessage(); }
    $counterAfter5 = currentDocCounterNo($pdo, $fyId, 'rcv');
    check('5. items ว่างเปล่า ถูกปฏิเสธด้วย InvalidArgumentException', $threw5);
    check('5. current_no ของ doc_counters (rcv) ไม่ขยับเลย', $counterAfter5 === $counterBefore5);
    echo "    -> ข้อความจริง: {$exMsg5} | current_no ก่อน={$counterBefore5} หลัง={$counterAfter5}\n";

    // ข้อ 6: qty เป็น 0 หรือติดลบ ถูกปฏิเสธ
    $matC = makeReceivingTestMaterial($pdo, 'C');
    $counterBefore6 = currentDocCounterNo($pdo, $fyId, 'rcv');

    $threw6a = false;
    try {
        receiveStock(['receipt_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId],
            [['material_id' => $matC, 'qty' => 0, 'unit_cost' => 1]]);
    } catch (InvalidArgumentException $e) { $threw6a = true; }
    check('6a. qty = 0 ถูกปฏิเสธด้วย InvalidArgumentException', $threw6a);

    $threw6b = false;
    try {
        receiveStock(['receipt_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId],
            [['material_id' => $matC, 'qty' => -5, 'unit_cost' => 1]]);
    } catch (InvalidArgumentException $e) { $threw6b = true; }
    check('6b. qty ติดลบ ถูกปฏิเสธด้วย InvalidArgumentException', $threw6b);

    $counterAfter6 = currentDocCounterNo($pdo, $fyId, 'rcv');
    check('6. current_no ของ doc_counters (rcv) ไม่ขยับเลยหลังทั้งสองกรณี', $counterAfter6 === $counterBefore6);

    // ข้อ 7: material_id ที่ไม่มีอยู่จริง ถูกปฏิเสธ
    $counterBefore7 = currentDocCounterNo($pdo, $fyId, 'rcv');
    $bogusMaterialId = 900000000; // ไม่มีจริงแน่นอน
    $threw7 = false;
    $exMsg7 = '';
    try {
        receiveStock(['receipt_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId],
            [['material_id' => $bogusMaterialId, 'qty' => 5, 'unit_cost' => 1]]);
    } catch (InvalidArgumentException $e) { $threw7 = true; $exMsg7 = $e->getMessage(); }
    $counterAfter7 = currentDocCounterNo($pdo, $fyId, 'rcv');
    check('7. material_id ที่ไม่มีอยู่จริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw7);
    check('7. current_no ของ doc_counters (rcv) ไม่ขยับเลย', $counterAfter7 === $counterBefore7);
    echo "    -> ข้อความจริง: {$exMsg7}\n";

    // ข้อ 8: expiry_date เป็นวันที่ผ่านมาแล้ว ถูกปฏิเสธ
    $matD = makeReceivingTestMaterial($pdo, 'D');
    $counterBefore8 = currentDocCounterNo($pdo, $fyId, 'rcv');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $threw8 = false;
    $exMsg8 = '';
    try {
        receiveStock(['receipt_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId],
            [['material_id' => $matD, 'qty' => 5, 'unit_cost' => 1, 'expiry_date' => $yesterday]]);
    } catch (InvalidArgumentException $e) { $threw8 = true; $exMsg8 = $e->getMessage(); }
    $counterAfter8 = currentDocCounterNo($pdo, $fyId, 'rcv');
    check('8. expiry_date เป็นวันที่ผ่านมาแล้ว ถูกปฏิเสธด้วย InvalidArgumentException', $threw8);
    check('8. current_no ของ doc_counters (rcv) ไม่ขยับเลย', $counterAfter8 === $counterBefore8);
    echo "    -> ข้อความจริง: {$exMsg8}\n";

    // -----------------------------------------------------------
    // ข้อ 9: ล้มกลางทาง — ข้อที่สำคัญที่สุด ต้องไม่เหลือรอยแผลแม้แต่จุดเดียว
    // -----------------------------------------------------------
    $matE1 = makeReceivingTestMaterial($pdo, 'E1');
    $matE2 = makeReceivingTestMaterial($pdo, 'E2');
    check('setup ข้อ 9: สร้างวัสดุทดสอบ E1, E2 สำเร็จ', $matE1 > 0 && $matE2 > 0);

    $counterBefore9 = currentDocCounterNo($pdo, $fyId, 'rcv');
    $today = date('Y-m-d');
    $bogusMaterialId9 = 900000001; // ไม่มีจริงแน่นอน — ใช้แทนรายการที่ 3

    $threw9 = false;
    $exMsg9 = '';
    $docNo9 = null;
    $receiptId9 = null;

    // จำลองสิ่งที่ receiveStock() ทำภายในธุรกรรมเดียวกันทุกขั้นตอน แต่เรียก _receiveStockItem()
    // ตรงๆ ทีละรายการ เพื่อบังคับให้รายการที่ 3 ล้มเหลว "หลัง" รายการที่ 1, 2 เขียนสำเร็จไปแล้ว
    // จริงในธุรกรรม — สิ่งที่ receiveStock() เองทำไม่ได้เพราะ front validation (requirement 1)
    // จะปฏิเสธ material_id ปลอมนี้ตั้งแต่ก่อนเปิด transaction เสมอ (ดูคอมเมนต์หัวไฟล์)
    $pdo->beginTransaction();
    try {
        $docNo9 = nextDocNo('rcv', $fyId);

        $insHeader9 = $pdo->prepare(
            "INSERT INTO `stock_receipts` (doc_no, fiscal_year_id, receipt_date) VALUES (?, ?, ?)"
        );
        $insHeader9->execute([$docNo9, $fyId, $today]);
        $receiptId9 = (int)$pdo->lastInsertId();

        // รายการที่ 1 และ 2 — "สำเร็จ" จริงในธุรกรรมนี้ (สร้างล็อต + ลง ledger จริง)
        _receiveStockItem($receiptId9, $matE1, '10.000', '5.0000', null, null, $today, $fyId, $docNo9, null);
        _receiveStockItem($receiptId9, $matE2, '20.000', '6.0000', null, null, $today, $fyId, $docNo9, null);

        // รายการที่ 3 — material_id ปลอมแทรกกลางทาง (ไม่มีอยู่จริง) ทำให้ FK ของ
        // stock_receipt_items ปฏิเสธ INSERT ทันที (PDOException) กลางลูป
        _receiveStockItem($receiptId9, $bogusMaterialId9, '5.000', '1.0000', null, null, $today, $fyId, $docNo9, null);

        $pdo->commit();
    } catch (Throwable $e) {
        $threw9 = true;
        $exMsg9 = get_class($e) . ': ' . $e->getMessage();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    check('9. รายการที่ 3 (material_id ปลอม) ทำให้เกิด exception จริงกลางธุรกรรม', $threw9);
    echo "    -> ข้อความจริง: {$exMsg9}\n";
    echo "    -> doc_no ที่ nextDocNo() จ่ายให้ใบนี้ (ก่อนล้ม): {$docNo9}\n";

    $rcCount9 = $pdo->prepare("SELECT COUNT(*) FROM `stock_receipts` WHERE id = ?");
    $rcCount9->execute([$receiptId9]);
    check('9. ไม่มีแถวใน stock_receipts เหลืออยู่เลย (rollback ทั้งหัวเอกสาร)', (int)$rcCount9->fetchColumn() === 0);

    $riCount9 = $pdo->prepare("SELECT COUNT(*) FROM `stock_receipt_items` WHERE receipt_id = ?");
    $riCount9->execute([$receiptId9]);
    check('9. ไม่มีแถวใน stock_receipt_items เหลืออยู่เลย (รวมรายการ 1,2 ที่ "สำเร็จ" ไปแล้วก่อนรายการ 3 ล้ม)',
        (int)$riCount9->fetchColumn() === 0);

    $lotCount9 = $pdo->prepare("SELECT COUNT(*) FROM `material_lots` WHERE material_id IN (?, ?)");
    $lotCount9->execute([$matE1, $matE2]);
    check('9. ไม่มีแถวใน material_lots เหลืออยู่เลย (ล็อตของรายการ 1,2 ถูกยกเลิกด้วย)',
        (int)$lotCount9->fetchColumn() === 0);

    $ledCount9 = $pdo->prepare("SELECT COUNT(*) FROM `stock_ledger` WHERE material_id IN (?, ?)");
    $ledCount9->execute([$matE1, $matE2]);
    check('9. ไม่มีแถวใน stock_ledger เหลืออยู่เลย', (int)$ledCount9->fetchColumn() === 0);

    check('9. qty_on_hand ของวัสดุ E1, E2 ยังเป็น 0 (ไม่เปลี่ยนแม้รายการ 1,2 เขียนสำเร็จชั่วคราวก่อนล้ม)',
        bccomp(materialGet($matE1)['qty_on_hand'], '0', 3) === 0
        && bccomp(materialGet($matE2)['qty_on_hand'], '0', 3) === 0);

    // -----------------------------------------------------------
    // ข้อ 10: หลัง rollback เลขที่เอกสารที่เคยจ่ายออกไปสำหรับใบนั้น ไม่ถูกใช้ซ้ำ (ในความหมายว่า
    // ไม่มีการชนกันของ UNIQUE KEY / ไม่มีเลขหายกลายเป็นช่องว่างถาวร) ในการบันทึกครั้งถัดไป
    // -----------------------------------------------------------
    $counterAfterRollback9 = currentDocCounterNo($pdo, $fyId, 'rcv');
    check('10. current_no ของ doc_counters (rcv) กลับไปเท่ากับก่อนเรียกข้อ 9 พอดี (nextDocNo() '
        . 'อยู่ในธุรกรรมเดียวกับข้อ 9 ทั้งหมด rollback จึงยกเลิกการกินเลขไปด้วย — ไม่มีเลขหายทิ้ง)',
        $counterAfterRollback9 === $counterBefore9);

    $matF = makeReceivingTestMaterial($pdo, 'F');
    $receiptId10 = receiveStock(
        ['receipt_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId],
        [['material_id' => $matF, 'qty' => 15, 'unit_cost' => 2.5]]
    );
    $receipt10 = receiptGet($receiptId10);
    check('10. การบันทึกครั้งถัดไปสำเร็จโดยไม่มี error ชนกันของเลขที่เอกสาร', $receipt10 !== null);
    echo "    -> doc_no ของใบที่ล้มเหลว (ข้อ 9, ไม่เคยถูกบันทึกจริง): {$docNo9}\n";
    echo "    -> doc_no ของใบถัดไปที่บันทึกสำเร็จจริง (ข้อ 10): {$receipt10['doc_no']}\n";
    check('10. เลขที่เอกสารที่ล้มเหลวไปถูกนำกลับมาออกให้ใบถัดไปที่สำเร็จจริงอย่างถูกต้อง '
        . '(ไม่มีเลขค้างหายไปเป็นช่องว่างถาวร ไม่มีใบอื่นแอบใช้เลขนี้ไปก่อน)',
        $receipt10['doc_no'] === $docNo9);

    $dupChk10 = $pdo->prepare("SELECT COUNT(*) FROM `stock_receipts` WHERE doc_no = ?");
    $dupChk10->execute([$receipt10['doc_no']]);
    check('10. มีแถว stock_receipts ที่ใช้เลขนี้อยู่จริงเพียงแถวเดียวเท่านั้น (ไม่มีการชนกัน)',
        (int)$dupChk10->fetchColumn() === 1);

    // -----------------------------------------------------------
    // receiptList(): ตัวกรอง fiscal_year_id / date_from / date_to
    // -----------------------------------------------------------
    $listAll = receiptList(['fiscal_year_id' => $fyId]);
    $ourReceiptIds = [$receiptId1, $receiptId2, $receiptId10];
    $listedIds = array_map(fn($r) => (int)$r['id'], $listAll);
    $foundAll = true;
    foreach ($ourReceiptIds as $rid) {
        if (!in_array($rid, $listedIds, true)) { $foundAll = false; }
    }
    check('เพิ่มเติม: receiptList(fiscal_year_id) คืนใบรับเข้าทั้งหมดของปีงบนั้น รวมใบที่สร้างในชุดทดสอบนี้', $foundAll);

    $listNone = receiptList(['fiscal_year_id' => $fyId, 'date_from' => date('Y-m-d', strtotime('+5 days'))]);
    $listNoneIds = array_map(fn($r) => (int)$r['id'], $listNone);
    check('เพิ่มเติม: receiptList กรอง date_from ในอนาคต ไม่คืนใบทดสอบที่รับวันนี้เลย',
        array_intersect($ourReceiptIds, $listNoneIds) === []);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupReceivingTestData($pdo);
}

exit($anyFail ? 1 : 0);
