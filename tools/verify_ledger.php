<?php
// tools/verify_ledger.php — verifies src/modules/inventory/ledger.php (postLedger() และ
// เพื่อนบ้าน) กับฐานข้อมูลจริง ครอบคลุม 15 กรณีตาม .superpowers/sdd/B01-task2-brief.md
// ข้อ 4, 5, 12, 14 คือข้อที่พิสูจน์ว่าออกแบบถูก (ไม่ใช่แค่เขียนถูก) — ดูคอมเมนต์ที่แต่ละข้อ
//
// การพิสูจน์เรื่องล็อกแถว (Step 4 ของ brief) แยกไปที่ tools/verify_ledger_lock.php ต่างหาก
// เพราะต้องถอด/ใส่ FOR UPDATE กลับด้วยมือระหว่างรัน ไม่ใช่ automated check ที่รันซ้ำได้เฉย ๆ
//
// Run: /c/xampp/php/php.exe tools/verify_ledger.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/inventory/ledger.php';
require_once __DIR__ . '/../src/modules/shared/fiscal_year.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE_PREFIX = '__ledtest_';

/** ลบวัสดุ/ล็อต/แถว ledger ของทดสอบทั้งหมด (ตาม code ขึ้นต้น __ledtest_) — เรียกทั้งก่อนเริ่มและตอนจบ */
function cleanupLedgerTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `materials` WHERE code LIKE ?");
    $stmt->execute([CODE_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM `stock_ledger` WHERE material_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `material_lots` WHERE material_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `materials` WHERE id IN ({$in})")->execute($ids);
    }
}

/** สร้างวัสดุทดสอบตรง ๆ ด้วย SQL (ไม่ผ่าน materialCreate เพื่อไม่พึ่งพาโมดูลอื่นในการตั้งค่าทดสอบ) */
function makeTestMaterial(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare("INSERT INTO `materials` (code, name) VALUES (?, ?)");
    $stmt->execute([CODE_PREFIX . $suffix, "วัสดุทดสอบ ledger {$suffix}"]);
    return (int)$pdo->lastInsertId();
}

/**
 * สร้างแถวล็อตทดสอบตรง ๆ ด้วย SQL โดยตั้งใจ — โมดูล lots.php มีเฉพาะฟังก์ชันอ่าน (lotGet,
 * lotsForMaterial) ตามที่ออกแบบไว้ตั้งแต่ B01 Task 1 การสร้างแถวล็อตจริงเป็นงานของโมดูลรับเข้า
 * (ยังไม่มีในแผนนี้) ซึ่งจะสร้างแถวล็อตแล้วเรียก postLedger() ในธุรกรรมเดียวกัน — สคริปต์นี้
 * จำลองขั้นตอนนั้นด้วย SQL ตรง ๆ แทนตัวโมดูลรับเข้าที่ยังไม่ถูกสร้าง
 */
function makeTestLot(PDO $pdo, int $materialId, int $fyId): int {
    $stmt = $pdo->prepare(
        "INSERT INTO `material_lots`
            (material_id, lot_no, qty_received, qty_remaining, unit_cost, expiry_date, received_date, fiscal_year_id)
         VALUES (?, ?, 0, 0, 0, NULL, CURDATE(), ?)"
    );
    $stmt->execute([$materialId, CODE_PREFIX . 'lot', $fyId]);
    return (int)$pdo->lastInsertId();
}

function ledgerSumForLot(PDO $pdo, int $lotId): string {
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(qty_change), 0) FROM `stock_ledger` WHERE lot_id = ?");
    $stmt->execute([$lotId]);
    return bcadd((string)$stmt->fetchColumn(), '0', 3);
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupLedgerTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $matA = makeTestMaterial($pdo, 'A');
    check('setup: สร้างวัสดุทดสอบ A สำเร็จ', $matA > 0);

    // -----------------------------------------------------------
    // การทำงานพื้นฐาน
    // -----------------------------------------------------------
    $id1 = postLedger([
        'material_id' => $matA, 'txn_type' => 'receive', 'qty_change' => 100,
        'ref_type' => 'test', 'ref_id' => 1,
    ]);
    $matRow = materialGet($matA);
    $ledger1 = $pdo->query("SELECT * FROM stock_ledger WHERE id = {$id1}")->fetch(PDO::FETCH_ASSOC);

    check('1. รับเข้า 100 หน่วย แล้ว qty_on_hand เป็น 100',
        bccomp($matRow['qty_on_hand'], '100', 3) === 0);
    check('1. balance_after ของแถวนั้นเป็น 100',
        bccomp($ledger1['balance_after'], '100', 3) === 0);

    $id2 = postLedger([
        'material_id' => $matA, 'txn_type' => 'issue', 'qty_change' => -30,
        'ref_type' => 'test', 'ref_id' => 2,
    ]);
    $matRow = materialGet($matA);
    $ledger2 = $pdo->query("SELECT * FROM stock_ledger WHERE id = {$id2}")->fetch(PDO::FETCH_ASSOC);

    check('2. จ่ายออก 30 แล้ว qty_on_hand เป็น 70',
        bccomp($matRow['qty_on_hand'], '70', 3) === 0);
    check('2. balance_after เป็น 70',
        bccomp($ledger2['balance_after'], '70', 3) === 0);

    $rowsA = ledgerForMaterial($matA);
    check('3. ledgerForMaterial คืนสองแถว', count($rowsA) === 2);
    check('3. เรียงตามเวลา (แถวแรก id เดิม, แถวสอง id ถัดมา)',
        count($rowsA) === 2 && (int)$rowsA[0]['id'] === $id1 && (int)$rowsA[1]['id'] === $id2);

    // -----------------------------------------------------------
    // invariant ที่เป็นหัวใจ — ข้อ 4: ทำ 20 รายการสลับรับ/จ่าย แล้วต้อง SUM = qty_on_hand เป๊ะ
    // นี่คือข้อที่พิสูจน์ว่า "ออกแบบ" ถูก ไม่ใช่แค่เขียนถูก: ถ้า balance_after หรือ cache
    // เพี้ยนแม้แต่รายการเดียวใน 20 รายการ ผลรวมจะไม่ตรงทันที
    // -----------------------------------------------------------
    mt_srand(20260912); // deterministic ให้รันซ้ำได้ผลเดิมทุกครั้ง
    $expected = ledgerBalance($matA); // เริ่มจาก 70 (ผลจากข้อ 1-2)
    for ($i = 0; $i < 20; $i++) {
        if ($i % 2 === 0) {
            $amt = (string)mt_rand(10, 100);
            postLedger([
                'material_id' => $matA, 'txn_type' => 'receive', 'qty_change' => $amt,
                'ref_type' => 'test_mix', 'ref_id' => 100 + $i,
            ]);
            $expected = bcadd($expected, $amt, 3);
        } else {
            $maxIssue = max(1, (int)floor((float)$expected / 2));
            $amt = (string)mt_rand(1, $maxIssue);
            postLedger([
                'material_id' => $matA, 'txn_type' => 'issue', 'qty_change' => '-' . $amt,
                'ref_type' => 'test_mix', 'ref_id' => 100 + $i,
            ]);
            $expected = bcsub($expected, $amt, 3);
        }
    }
    $actualLedgerSum = ledgerBalance($matA);
    $actualCache     = materialGet($matA)['qty_on_hand'];
    check('4. SUM(qty_change) ของวัสดุ = qty_on_hand หลังทำ 20 รายการสลับรับ/จ่าย',
        bccomp($actualLedgerSum, $expected, 3) === 0 && bccomp($actualCache, $expected, 3) === 0);
    echo "    -> คาดหวัง {$expected} | SUM(ledger)={$actualLedgerSum} | materials.qty_on_hand={$actualCache}\n";

    // -----------------------------------------------------------
    // ข้อ 5: invariant เดียวกันแต่ระดับล็อต
    // -----------------------------------------------------------
    $lotA = makeTestLot($pdo, $matA, $fyId);
    postLedger([
        'material_id' => $matA, 'lot_id' => $lotA, 'txn_type' => 'receive', 'qty_change' => 80,
        'ref_type' => 'test_lot', 'ref_id' => 200,
    ]);
    postLedger([
        'material_id' => $matA, 'lot_id' => $lotA, 'txn_type' => 'issue', 'qty_change' => -30,
        'ref_type' => 'test_lot', 'ref_id' => 201,
    ]);
    $lotRow = lotGet($lotA);
    $lotLedgerSum = ledgerSumForLot($pdo, $lotA);
    check('5. SUM(qty_change) ของล็อต = qty_remaining ของล็อตนั้น (คาดหวัง 50)',
        bccomp($lotLedgerSum, '50', 3) === 0 && bccomp($lotRow['qty_remaining'], '50', 3) === 0);
    echo "    -> SUM(ledger ของล็อต)={$lotLedgerSum} | material_lots.qty_remaining={$lotRow['qty_remaining']}\n";

    // -----------------------------------------------------------
    // การปฏิเสธที่ต้องเกิดขึ้น
    // -----------------------------------------------------------
    $threw = false;
    try {
        postLedger(['material_id' => $matA, 'txn_type' => 'receive', 'qty_change' => 0, 'ref_type' => 't', 'ref_id' => 1]);
    } catch (InvalidArgumentException $e) { $threw = true; }
    check('6. qty_change เป็นศูนย์ ถูกปฏิเสธ (InvalidArgumentException)', $threw);

    $threw = false;
    try {
        postLedger(['material_id' => $matA, 'txn_type' => 'receive', 'qty_change' => 5, 'ref_type' => '', 'ref_id' => 1]);
    } catch (InvalidArgumentException $e) { $threw = true; }
    check('7a. ref_type ว่าง ถูกปฏิเสธ', $threw);

    $threw = false;
    try {
        postLedger(['material_id' => $matA, 'txn_type' => 'receive', 'qty_change' => 5, 'ref_type' => 't', 'ref_id' => 0]);
    } catch (InvalidArgumentException $e) { $threw = true; }
    check('7b. ref_id เป็น 0 ถูกปฏิเสธ', $threw);

    $threw = false;
    $bogusMaterialId = 900000000; // ไม่มีจริงแน่นอน
    try {
        postLedger(['material_id' => $bogusMaterialId, 'txn_type' => 'receive', 'qty_change' => 5, 'ref_type' => 't', 'ref_id' => 1]);
    } catch (InvalidArgumentException $e) { $threw = true; }
    check('8. material_id ที่ไม่มีอยู่จริง ถูกปฏิเสธ', $threw);

    $matB = makeTestMaterial($pdo, 'B');
    $lotB = makeTestLot($pdo, $matB, $fyId); // ล็อตนี้เป็นของวัสดุ B ไม่ใช่ A
    $threw = false;
    try {
        postLedger([
            'material_id' => $matA, 'lot_id' => $lotB, 'txn_type' => 'receive', 'qty_change' => 5,
            'ref_type' => 't', 'ref_id' => 1,
        ]);
    } catch (InvalidArgumentException $e) { $threw = true; }
    check('9. lot_id ที่เป็นของวัสดุตัวอื่น ถูกปฏิเสธ', $threw);

    $threw = false;
    try {
        postLedger(['material_id' => $matA, 'txn_type' => 'bogus_type', 'qty_change' => 5, 'ref_type' => 't', 'ref_id' => 1]);
    } catch (InvalidArgumentException $e) { $threw = true; }
    check('10. txn_type นอกเหนือจาก enum ถูกปฏิเสธ', $threw);

    // -----------------------------------------------------------
    // การกันยอดติดลบ — ข้อที่สำคัญที่สุด (11, 12)
    // -----------------------------------------------------------
    $balBefore   = materialGet($matA)['qty_on_hand'];
    $countBefore = (int)$pdo->query("SELECT COUNT(*) FROM stock_ledger")->fetchColumn();

    $threw = false;
    $exMsg = '';
    try {
        postLedger([
            'material_id' => $matA, 'txn_type' => 'issue', 'qty_change' => -999999,
            'ref_type' => 'test_over', 'ref_id' => 999,
        ]);
    } catch (RuntimeException $e) { $threw = true; $exMsg = $e->getMessage(); }
    check('11. จ่ายเกินยอดคงเหลือ ถูกปฏิเสธ (RuntimeException)', $threw);
    check('11. ข้อความบอกทั้งจำนวนที่ขอและจำนวนที่มี',
        strpos($exMsg, '999999') !== false && strpos($exMsg, $balBefore) !== false);
    echo "    -> ข้อความจริง: {$exMsg}\n";

    $balAfter   = materialGet($matA)['qty_on_hand'];
    $countAfter = (int)$pdo->query("SELECT COUNT(*) FROM stock_ledger")->fetchColumn();
    check('12. หลังถูกปฏิเสธ ไม่มีแถวใหม่ใน stock_ledger (จำนวนแถวเท่าเดิม)',
        $countAfter === $countBefore);
    check('12. หลังถูกปฏิเสธ qty_on_hand ไม่เปลี่ยนแม้แต่หน่วยเดียว (byte-for-byte)',
        $balAfter === $balBefore);
    echo "    -> ก่อน: count={$countBefore} qty_on_hand={$balBefore} | หลัง: count={$countAfter} qty_on_hand={$balAfter}\n";

    // ข้อ 13: ยอดรวมของวัสดุพอ (qty_on_hand ตอนนี้ราวหลักร้อย) แต่ล็อตมีแค่ 50 (จากข้อ 5)
    $lotBalBefore = lotGet($lotA)['qty_remaining'];
    $matBalBefore = materialGet($matA)['qty_on_hand'];
    check('setup ข้อ 13: ยอดวัสดุรวมมากกว่ายอดล็อตมาก (พอจ่าย 55 ระดับวัสดุ แต่ไม่พอระดับล็อต)',
        bccomp($matBalBefore, '55', 3) >= 0 && bccomp($lotBalBefore, '55', 3) < 0);

    $threw = false;
    $exMsg13 = '';
    try {
        postLedger([
            'material_id' => $matA, 'lot_id' => $lotA, 'txn_type' => 'issue', 'qty_change' => -55,
            'ref_type' => 'test_lot_over', 'ref_id' => 998,
        ]);
    } catch (RuntimeException $e) { $threw = true; $exMsg13 = $e->getMessage(); }
    check('13. จ่ายเกินยอดของล็อตที่ระบุ ถูกปฏิเสธ แม้ยอดรวมของวัสดุจะพอ', $threw);
    echo "    -> ข้อความจริง: {$exMsg13}\n";
    check('13. หลังถูกปฏิเสธ ยอดล็อตและยอดวัสดุไม่เปลี่ยน',
        lotGet($lotA)['qty_remaining'] === $lotBalBefore && materialGet($matA)['qty_on_hand'] === $matBalBefore);

    // -----------------------------------------------------------
    // การเคารพ transaction ของผู้เรียก (14, 15)
    // -----------------------------------------------------------
    $balBeforeTxn   = materialGet($matA)['qty_on_hand'];
    $countBeforeTxn = (int)$pdo->query("SELECT COUNT(*) FROM stock_ledger")->fetchColumn();

    $pdo->beginTransaction();
    postLedger(['material_id' => $matA, 'txn_type' => 'receive', 'qty_change' => 10, 'ref_type' => 'test_txn', 'ref_id' => 301]);
    postLedger(['material_id' => $matA, 'txn_type' => 'receive', 'qty_change' => 20, 'ref_type' => 'test_txn', 'ref_id' => 302]);
    $pdo->rollBack();

    $balAfterTxn   = materialGet($matA)['qty_on_hand'];
    $countAfterTxn = (int)$pdo->query("SELECT COUNT(*) FROM stock_ledger")->fetchColumn();
    check('14. ผู้เรียกเปิด transaction เอง เรียก postLedger สองครั้งแล้ว rollBack — ไม่มีแถวใดเหลือ',
        $countAfterTxn === $countBeforeTxn);
    check('14. rollBack แล้ว qty_on_hand กลับค่าเดิม',
        $balAfterTxn === $balBeforeTxn);
    echo "    -> ก่อนเปิด txn: count={$countBeforeTxn} qty={$balBeforeTxn} | หลัง rollBack: count={$countAfterTxn} qty={$balAfterTxn}\n";

    $pdo->beginTransaction();
    $id14a = postLedger(['material_id' => $matA, 'txn_type' => 'receive', 'qty_change' => 10, 'ref_type' => 'test_txn2', 'ref_id' => 401]);
    $id14b = postLedger(['material_id' => $matA, 'txn_type' => 'receive', 'qty_change' => 20, 'ref_type' => 'test_txn2', 'ref_id' => 402]);
    $pdo->commit();

    $balAfterCommit   = materialGet($matA)['qty_on_hand'];
    $countAfterCommit = (int)$pdo->query("SELECT COUNT(*) FROM stock_ledger")->fetchColumn();
    check('15. ผู้เรียกเปิด transaction เอง เรียก postLedger แล้ว commit — แถวครบ',
        $countAfterCommit === $countBeforeTxn + 2
        && $pdo->query("SELECT COUNT(*) FROM stock_ledger WHERE id IN ({$id14a},{$id14b})")->fetchColumn() == 2);
    check('15. commit แล้ว qty_on_hand เพิ่มครบ (+30 จากเดิม)',
        bccomp($balAfterCommit, bcadd($balBeforeTxn, '30', 3), 3) === 0);
    echo "    -> หลัง commit: count={$countAfterCommit} qty_on_hand={$balAfterCommit}\n";

    echo "ALL PASS\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception ระหว่างข้อ 14/15) —
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้าง
    // อยู่นั้นไปด้วย แล้วถูก rollback ตามไปด้วยถ้าสลับลำดับ
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupLedgerTestData($pdo);
}

exit($anyFail ? 1 : 0);
