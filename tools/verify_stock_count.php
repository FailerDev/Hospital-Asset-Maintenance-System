<?php
// tools/verify_stock_count.php — verifies startStockCount()/recordCountResult()/
// finalizeStockCount()/stockCountGet() ใน src/modules/inventory/stock_counts.php
// ครอบคลุม 10 กรณีตาม .superpowers/sdd/B04-task2-brief.md
//
// ใช้ fixture 3 ชุดแยกกัน (คนละกลุ่มวัสดุ) เพื่อไม่ให้ผลของกรณีหนึ่งไปปนกับอีกกรณีหนึ่ง:
//   fixture 1 (คำนำหน้า _f1_) — คุณสมบัติพื้นฐานตอนยังเป็น draft (ข้อ 1-3) ไม่เคยปิดรอบ
//   fixture 2 (คำนำหน้า _f2_) — การปิดรอบและผลของ postLedger() ต่อล็อตแต่ละแบบ (ข้อ 4-9)
//   fixture 3 (คำนำหน้า _f3_) — ล้มกลางทางต้องไม่เหลือรอยแผล (ข้อ 10 — สำคัญที่สุด)
//
// ข้อ 10 บังคับให้การปรับล็อตที่ 2 ล้มเหลวโดยเรียก postLedger() ถูกต้องตามกติกา (ไม่แตะ
// material_lots.qty_remaining ตรง ๆ เด็ดขาด — ดู Global Constraints) จำลองสถานการณ์คนอื่นมา
// เบิกของออกจากล็อตนั้นระหว่างที่รอบตรวจนับยังเปิดอยู่ ทำให้ยอดจริง ณ ตอนปิดรอบเหลือไม่พอกับ
// ส่วนต่างที่ finalizeStockCount() คำนวณจากสแนปช็อตเดิม — postLedger() จึงปฏิเสธเองตามกติกาปกติ
// (ยอดคงเหลือไม่พอ) ไม่ใช่การปลอมแปลง lot_id หรือแก้ข้อมูลตรง ๆ
//
// Run: /c/xampp/php/php.exe tools/verify_stock_count.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/inventory/receiving.php';
require_once __DIR__ . '/../src/modules/inventory/stock_counts.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE_PREFIX = '__cnttest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (ตาม code ขึ้นต้น __cnttest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ (ต้องเรียงแบบนี้เพื่อไม่ชน FOREIGN KEY):
 *   1. stock_counts ที่เกี่ยวข้อง (พา stock_count_items ไปด้วยผ่าน ON DELETE CASCADE) — ต้องลบ
 *      ก่อน material_lots เสมอ เพราะ fk_countitem_lot เป็น ON DELETE RESTRICT
 *   2. stock_receipts (พา stock_receipt_items ไปด้วยผ่าน ON DELETE CASCADE) — fixture ผ่าน
 *      receiveStock() จริง จึงมีแถวนี้ผูกกับวัสดุกลุ่มนี้ด้วย fk_ritem_material เป็น ON DELETE
 *      RESTRICT ต้องลบก่อน materials
 *   3. stock_ledger ของวัสดุกลุ่มนี้ (ไม่มี FK แต่ต้องล้างเพื่อความสะอาด)
 *   4. material_lots ของวัสดุกลุ่มนี้ (fk_lot_material เป็น ON DELETE RESTRICT ต้องลบก่อน materials)
 *   5. materials
 */
function cleanupCountTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `materials` WHERE code LIKE ?");
    $stmt->execute([CODE_PREFIX . '%']);
    $matIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!$matIds) {
        return;
    }
    $in = implode(',', array_fill(0, count($matIds), '?'));

    $countIdStmt = $pdo->prepare("SELECT DISTINCT count_id FROM `stock_count_items` WHERE material_id IN ({$in})");
    $countIdStmt->execute($matIds);
    $countIds = $countIdStmt->fetchAll(PDO::FETCH_COLUMN);
    if ($countIds) {
        $inC = implode(',', array_fill(0, count($countIds), '?'));
        $pdo->prepare("DELETE FROM `stock_counts` WHERE id IN ({$inC})")->execute($countIds);
    }

    $rcStmt = $pdo->prepare("SELECT DISTINCT receipt_id FROM `stock_receipt_items` WHERE material_id IN ({$in})");
    $rcStmt->execute($matIds);
    $receiptIds = $rcStmt->fetchAll(PDO::FETCH_COLUMN);
    if ($receiptIds) {
        $inRc = implode(',', array_fill(0, count($receiptIds), '?'));
        $pdo->prepare("DELETE FROM `stock_receipts` WHERE id IN ({$inRc})")->execute($receiptIds);
    }

    $pdo->prepare("DELETE FROM `stock_ledger` WHERE material_id IN ({$in})")->execute($matIds);
    $pdo->prepare("DELETE FROM `material_lots` WHERE material_id IN ({$in})")->execute($matIds);
    $pdo->prepare("DELETE FROM `materials` WHERE id IN ({$in})")->execute($matIds);
}

/** สร้างวัสดุทดสอบตรง ๆ ด้วย SQL (ไม่ผ่านโมดูล materials เพื่อไม่พึ่งพาโมดูลอื่นในการตั้งค่าทดสอบ) */
function makeCountTestMaterial(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare("INSERT INTO `materials` (code, name) VALUES (?, ?)");
    $stmt->execute([CODE_PREFIX . $suffix, "วัสดุทดสอบตรวจนับ {$suffix}"]);
    return (int)$pdo->lastInsertId();
}

/** สร้างวัสดุ + รับเข้าคลังจริงผ่าน receiveStock() คืน [materialId, lotId] */
function makeCountTestLot(PDO $pdo, int $fyId, string $suffix, string $qty): array {
    $matId = makeCountTestMaterial($pdo, $suffix);
    receiveStock(
        ['receipt_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId],
        [['material_id' => $matId, 'qty' => $qty, 'unit_cost' => 3.5]]
    );
    $lotStmt = $pdo->prepare("SELECT id FROM `material_lots` WHERE material_id = ?");
    $lotStmt->execute([$matId]);
    return [$matId, (int)$lotStmt->fetchColumn()];
}

/** หา item id ของแถว stock_count_items จาก count_id + lot_id */
function itemIdFor(PDO $pdo, int $countId, int $lotId): int {
    $stmt = $pdo->prepare("SELECT id FROM `stock_count_items` WHERE count_id = ? AND lot_id = ?");
    $stmt->execute([$countId, $lotId]);
    return (int)$stmt->fetchColumn();
}

function currentDocCounterNo(PDO $pdo, int $fyId, string $code): int {
    $stmt = $pdo->prepare("SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$fyId, $code]);
    $v = $stmt->fetchColumn();
    return $v === false ? 0 : (int)$v;
}

function ledgerCountForRef(PDO $pdo, string $refType, int $refId): int {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `stock_ledger` WHERE ref_type = ? AND ref_id = ?");
    $stmt->execute([$refType, $refId]);
    return (int)$stmt->fetchColumn();
}

function ledgerRowForRefLot(PDO $pdo, string $refType, int $refId, int $lotId): ?array {
    $stmt = $pdo->prepare("SELECT * FROM `stock_ledger` WHERE ref_type = ? AND ref_id = ? AND lot_id = ?");
    $stmt->execute([$refType, $refId, $lotId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupCountTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $mcntType = docTypeByCode('mcnt');
    check('setup: doc_types มีชนิดเอกสาร mcnt', $mcntType !== null);
    $docNoPattern = '/^' . preg_quote($mcntType['prefix'], '/') . '\d{3}\/\d{4}$/u';

    $today = date('Y-m-d');

    // =====================================================================
    // FIXTURE 1 — ข้อ 1-3: คุณสมบัติพื้นฐานตอนยังเป็น draft (ไม่เคยปิดรอบ)
    // =====================================================================
    [$matF1a, $lotF1a] = makeCountTestLot($pdo, $fyId, 'F1A', '100');
    [$matF1b, $lotF1b] = makeCountTestLot($pdo, $fyId, 'F1B', '50');

    $countId1 = startStockCount(
        ['count_date' => $today, 'fiscal_year_id' => $fyId, 'note' => 'ทดสอบข้อ 1-3'],
        [$lotF1a, $lotF1b]
    );
    check('1. startStockCount คืน id ของ stock_counts ที่สร้าง', $countId1 > 0);

    $count1 = stockCountGet($countId1);
    check('1. stockCountGet พบรอบที่เพิ่งสร้าง', $count1 !== null);
    check('1. status ของรอบเป็น draft ทันทีหลังเริ่ม', $count1['status'] === 'draft');
    check('1. doc_no เป็น NULL ทันทีหลังเริ่ม (ยังไม่จ่ายเลขที่เอกสาร)', $count1['doc_no'] === null);
    check('1. stock_count_items มี 2 แถวตรงกับจำนวนล็อตที่ระบุ', count($count1['items']) === 2);

    $item1a = null; $item1b = null;
    foreach ($count1['items'] as $it) {
        if ((int)$it['lot_id'] === $lotF1a) $item1a = $it;
        if ((int)$it['lot_id'] === $lotF1b) $item1b = $it;
    }
    check('1. qty_system ของล็อต F1A ตรงกับ qty_remaining ปัจจุบัน (100)', bccomp($item1a['qty_system'], '100', 3) === 0);
    check('1. qty_system ของล็อต F1B ตรงกับ qty_remaining ปัจจุบัน (50)', bccomp($item1b['qty_system'], '50', 3) === 0);
    check('1. qty_actual ทั้งสองแถวยังเป็น NULL ก่อนกรอกผลนับ',
        $item1a['qty_actual'] === null && $item1b['qty_actual'] === null);

    $itemId1a = (int)$item1a['id'];
    $itemId1b = (int)$item1b['id'];

    // ---- ข้อ 2: กรอกผลนับได้ และแก้ไขซ้ำได้ตราบใดที่ยังเป็น draft ----
    recordCountResult($countId1, $itemId1a, '99');
    $countAfterRecord2a = stockCountGet($countId1);
    $itemAfter2a = array_values(array_filter($countAfterRecord2a['items'], fn($i) => (int)$i['id'] === $itemId1a))[0];
    check('2. บันทึกผลนับครั้งแรก (99) เข้าไปจริง', bccomp($itemAfter2a['qty_actual'], '99', 3) === 0);

    recordCountResult($countId1, $itemId1a, '97');
    $countAfterRecord2b = stockCountGet($countId1);
    $itemAfter2b = array_values(array_filter($countAfterRecord2b['items'], fn($i) => (int)$i['id'] === $itemId1a))[0];
    check('2. แก้ไขผลนับซ้ำ (97) ทับค่าเดิมได้ตราบใดที่ยังเป็น draft', bccomp($itemAfter2b['qty_actual'], '97', 3) === 0);

    // ---- ข้อ 3: กรอกผลนับซ้ำในรอบเดียวกันสองครั้ง ค่าล่าสุดถูกใช้ ไม่ใช่ค่าแรก ----
    recordCountResult($countId1, $itemId1b, '50');
    recordCountResult($countId1, $itemId1b, '48');
    $countAfterRecord3 = stockCountGet($countId1);
    $itemAfter3 = array_values(array_filter($countAfterRecord3['items'], fn($i) => (int)$i['id'] === $itemId1b))[0];
    check('3. กรอกผลนับซ้ำสองครั้ง (50 แล้ว 48) ค่าที่เก็บไว้คือค่าล่าสุด (48) ไม่ใช่ค่าแรก (50)',
        bccomp($itemAfter3['qty_actual'], '48', 3) === 0);
    echo "    -> qty_actual ที่เก็บจริงหลังกรอกซ้ำ: {$itemAfter3['qty_actual']}\n";

    check('setup fixture 1: doc_no ยังเป็น NULL อยู่ตลอด (startStockCount/recordCountResult ไม่จ่ายเลขที่เอกสาร)',
        stockCountGet($countId1)['doc_no'] === null);

    // =====================================================================
    // FIXTURE 2 — ข้อ 4-9: การปิดรอบและผลของ postLedger() ต่อล็อตแต่ละแบบ
    // =====================================================================
    [$matF2e, $lotF2e] = makeCountTestLot($pdo, $fyId, 'F2E', '60'); // จะนับตรงเป๊ะ (exact)
    [$matF2o, $lotF2o] = makeCountTestLot($pdo, $fyId, 'F2O', '40'); // จะนับได้มากกว่า (over)
    [$matF2u, $lotF2u] = makeCountTestLot($pdo, $fyId, 'F2U', '30'); // จะนับได้น้อยกว่า (under)

    $countId2 = startStockCount(
        ['count_date' => $today, 'fiscal_year_id' => $fyId, 'note' => 'ทดสอบข้อ 4-9'],
        [$lotF2e, $lotF2o, $lotF2u]
    );
    $itemId2e = itemIdFor($pdo, $countId2, $lotF2e);
    $itemId2o = itemIdFor($pdo, $countId2, $lotF2o);
    $itemId2u = itemIdFor($pdo, $countId2, $lotF2u);

    // ---- ข้อ 4: ปิดรอบที่ยังกรอกผลไม่ครบทุกล็อต ถูกปฏิเสธ พร้อมบอกจำนวนล็อตที่ยังขาด ----
    recordCountResult($countId2, $itemId2e, '60'); // กรอกแค่ 1 ใน 3 ล็อต — เหลือ 2 ล็อตที่ยังไม่ได้กรอก
    $counterBefore4 = currentDocCounterNo($pdo, $fyId, 'mcnt');
    $threw4 = false;
    $exMsg4 = '';
    try {
        finalizeStockCount($countId2);
    } catch (RuntimeException $e) { $threw4 = true; $exMsg4 = $e->getMessage(); }
    $counterAfter4 = currentDocCounterNo($pdo, $fyId, 'mcnt');
    check('4. ปิดรอบที่กรอกผลไม่ครบ (เหลือ 2 ล็อต) ถูกปฏิเสธด้วย RuntimeException', $threw4);
    check('4. ข้อความ exception บอกจำนวนล็อตที่ยังขาด (2) ไว้จริง', strpos($exMsg4, '2') !== false);
    check('4. current_no ของ doc_counters (mcnt) ไม่ขยับเลย (ตรวจครบก่อนเรียก nextDocNo() เสมอ)',
        $counterAfter4 === $counterBefore4);
    check('4. status ของรอบยังเป็น draft อยู่ (ไม่ได้ถูกปิดบางส่วน)', stockCountGet($countId2)['status'] === 'draft');
    echo "    -> ข้อความจริง: {$exMsg4} | current_no ก่อน={$counterBefore4} หลัง={$counterAfter4}\n";

    // กรอกผลนับให้ครบทั้ง 3 ล็อต: F2E เท่าเดิม (60 เป๊ะ), F2O มากกว่า (48 = 40+8), F2U น้อยกว่า (25 = 30-5)
    recordCountResult($countId2, $itemId2o, '48');
    recordCountResult($countId2, $itemId2u, '25');

    // ---- ข้อ 5: ปิดรอบที่กรอกครบแล้ว ได้เลขที่เอกสารรูปแบบ ตว.xxx/ปีงบ status เปลี่ยนเป็น finalized ----
    $adjusted5 = finalizeStockCount($countId2);
    $count2AfterFinalize = stockCountGet($countId2);
    check('5. finalizeStockCount สำเร็จเมื่อกรอกครบทุกล็อตแล้ว', is_array($adjusted5));
    check('5. status เปลี่ยนเป็น finalized', $count2AfterFinalize['status'] === 'finalized');
    check('5. doc_no ตรงรูปแบบ ' . $mcntType['prefix'] . 'xxx/ปีงบ', preg_match($docNoPattern, $count2AfterFinalize['doc_no']) === 1);
    echo "    -> doc_no ที่ได้จริง: {$count2AfterFinalize['doc_no']}\n";

    // ---- ข้อ 6: ล็อตที่ qty_actual เท่ากับ qty_system เป๊ะ ไม่มีรายการ ledger เกิดขึ้น ----
    $ledgerRowE = ledgerRowForRefLot($pdo, 'stock_count', $countId2, $lotF2e);
    check('6. ล็อต F2E (นับตรง 60 เป๊ะ) ไม่มีรายการ stock_ledger เกิดขึ้นเลย (qty_change เป็น 0 ถูกข้าม)',
        $ledgerRowE === null);
    $adjustedItemIds5 = array_map(fn($a) => $a['lot_id'], $adjusted5);
    check('6. ล็อต F2E ไม่อยู่ในรายการที่ finalizeStockCount() คืนมาว่าถูกปรับ',
        !in_array($lotF2e, $adjustedItemIds5, true));

    // ---- ข้อ 7: ล็อตที่ qty_actual มากกว่า qty_system ได้รายการ ledger qty_change เป็นบวก ----
    $ledgerRowO = ledgerRowForRefLot($pdo, 'stock_count', $countId2, $lotF2o);
    check('7. ล็อต F2O (นับได้ 48 มากกว่าระบบ 40) มีรายการ stock_ledger เกิดขึ้น', $ledgerRowO !== null);
    check('7. txn_type ของรายการคือ adjust', $ledgerRowO['txn_type'] === 'adjust');
    check('7. qty_change เป็นบวก (+8)', bccomp($ledgerRowO['qty_change'], '8', 3) === 0);
    $lotF2oAfter = lotGet($lotF2o);
    check('7. qty_remaining ของล็อต F2O เพิ่มขึ้นตรงกับผลต่าง (40 + 8 = 48)',
        bccomp($lotF2oAfter['qty_remaining'], '48', 3) === 0);

    // ---- ข้อ 8: ล็อตที่ qty_actual น้อยกว่า qty_system ได้รายการ ledger qty_change เป็นลบ (ของหาย) ----
    $ledgerRowU = ledgerRowForRefLot($pdo, 'stock_count', $countId2, $lotF2u);
    check('8. ล็อต F2U (นับได้ 25 น้อยกว่าระบบ 30) มีรายการ stock_ledger เกิดขึ้น', $ledgerRowU !== null);
    check('8. qty_change เป็นลบ (-5)', bccomp($ledgerRowU['qty_change'], '-5', 3) === 0);
    $lotF2uAfter = lotGet($lotF2u);
    check('8. qty_remaining ของล็อต F2U ลดลงตรงกับผลต่าง (30 - 5 = 25)',
        bccomp($lotF2uAfter['qty_remaining'], '25', 3) === 0);

    // ---- ข้อ 9: ปิดรอบที่ finalized ไปแล้วซ้ำอีกครั้ง ถูกปฏิเสธ ----
    $threw9 = false;
    $exMsg9 = '';
    try {
        finalizeStockCount($countId2);
    } catch (RuntimeException $e) { $threw9 = true; $exMsg9 = $e->getMessage(); }
    check('9. ปิดรอบที่ finalized ไปแล้วซ้ำอีกครั้ง ถูกปฏิเสธด้วย RuntimeException', $threw9);
    echo "    -> ข้อความจริง: {$exMsg9}\n";

    // =====================================================================
    // FIXTURE 3 — ข้อ 10 (สำคัญที่สุด): ล้มกลางทางต้องไม่เหลือรอยแผล
    // รอบมี 2 ล็อตต้องปรับยอดทั้งคู่ — บังคับให้การปรับล็อตที่ 2 ล้มเหลวโดยมีคนอื่นมาเบิกของออก
    // จากล็อตนั้นถูกต้องตามกติกาผ่าน postLedger() เองระหว่างที่รอบตรวจนับยังเปิดอยู่ (ไม่ใช่ปลอมแปลง
    // lot_id หรือแก้ material_lots.qty_remaining ตรง ๆ — ดู Global Constraints)
    // =====================================================================
    [$matF3a, $lotF3a] = makeCountTestLot($pdo, $fyId, 'F3A', '100'); // จะถูกปรับสำเร็จก่อน (+5)
    [$matF3b, $lotF3b] = makeCountTestLot($pdo, $fyId, 'F3B', '50');  // จะทำให้การปรับล็อตนี้ล้มเหลว

    $countId3 = startStockCount(
        ['count_date' => $today, 'fiscal_year_id' => $fyId, 'note' => 'ทดสอบข้อ 10'],
        [$lotF3a, $lotF3b]
    );
    $itemId3a = itemIdFor($pdo, $countId3, $lotF3a);
    $itemId3b = itemIdFor($pdo, $countId3, $lotF3b);

    recordCountResult($countId3, $itemId3a, '105'); // เกิน 5 — ปรับสำเร็จได้ปกติ
    recordCountResult($countId3, $itemId3b, '20');  // ขาด 30 (50 -> 20) ตามที่สแนปช็อตไว้

    // จำลองคนอื่นมาเบิกของออกจากล็อต F3B ไป 25 หน่วยระหว่างที่รอบตรวจนับยังเปิดอยู่ (ผ่าน
    // postLedger() ถูกต้องตามกติกา) ทำให้ยอดจริงเหลือ 25 — ไม่พอกับส่วนต่าง -30 ที่ finalize
    // จะพยายามปรับตามสแนปช็อตเดิม (50 -> 20)
    postLedger([
        'material_id' => $matF3b,
        'lot_id'      => $lotF3b,
        'txn_type'    => 'issue',
        'qty_change'  => '-25',
        'ref_type'    => '__cnttest_setup',
        'ref_id'      => 1,
        'txn_date'    => $today,
    ]);
    $lotF3bAfterIssue = lotGet($lotF3b)['qty_remaining'];
    check('setup ข้อ 10: ล็อต F3B เหลือ 25 หลังมีคนอื่นมาเบิกออกไป 25 ระหว่างรอบตรวจนับยังเปิดอยู่',
        bccomp($lotF3bAfterIssue, '25', 3) === 0);

    $lotF3aQtyBefore10 = lotGet($lotF3a)['qty_remaining'];
    check('setup ข้อ 10: ล็อต F3A ยังเป็น 100 เท่าเดิมก่อนพยายามปิดรอบ', bccomp($lotF3aQtyBefore10, '100', 3) === 0);

    $counterBefore10 = currentDocCounterNo($pdo, $fyId, 'mcnt');

    $threw10 = false;
    $exMsg10 = '';
    try {
        finalizeStockCount($countId3);
    } catch (Throwable $e) {
        $threw10 = true;
        $exMsg10 = get_class($e) . ': ' . $e->getMessage();
    }
    check('10. การปรับล็อตที่ 2 (F3B) ล้มเหลวจริงกลางธุรกรรม (ยอดคงเหลือไม่พอ)', $threw10);
    echo "    -> ข้อความจริงตอนล้มกลางทาง: {$exMsg10}\n";

    $count3AfterFail = stockCountGet($countId3);
    check('10. status ยังเป็น draft (ไม่ได้ถูกปิดบางส่วน)', $count3AfterFail['status'] === 'draft');
    check('10. doc_no ยังเป็น NULL (ไม่มีเลขที่เอกสารหลุดออกไปทั้งที่ปิดรอบไม่สำเร็จ)', $count3AfterFail['doc_no'] === null);

    $ledgerCount10 = ledgerCountForRef($pdo, 'stock_count', $countId3);
    check('10. ไม่มีรายการ stock_ledger (ref_type=stock_count) เหลืออยู่เลยทั้งสองล็อต '
        . '(รวมล็อตที่ 1 ที่ "ปรับสำเร็จ" ไปแล้วก่อนล็อตที่ 2 ล้ม)', $ledgerCount10 === 0);

    $lotF3aQtyAfter10 = lotGet($lotF3a)['qty_remaining'];
    check('10. qty_remaining ของล็อต F3A ("ปรับสำเร็จ" เป็น 105 ไปแล้วก่อนหน้า) กลับเป็นค่าเดิม (100) เป๊ะ',
        bccomp($lotF3aQtyAfter10, '100', 3) === 0);
    echo "    -> lot F3A qty_remaining ก่อน finalize={$lotF3aQtyBefore10} หลัง rollback={$lotF3aQtyAfter10}\n";

    $counterAfterRollback10 = currentDocCounterNo($pdo, $fyId, 'mcnt');
    check('10. current_no ของ doc_counters (mcnt) กลับไปเท่ากับก่อนพยายามปิดรอบพอดี '
        . '(nextDocNo() อยู่ในธุรกรรมเดียวกับการปิดรอบทั้งหมด rollback จึงยกเลิกการกินเลขไปด้วย)',
        $counterAfterRollback10 === $counterBefore10);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupCountTestData($pdo);
}

exit($anyFail ? 1 : 0);
