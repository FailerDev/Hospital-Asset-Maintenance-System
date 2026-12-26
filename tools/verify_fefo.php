<?php
// tools/verify_fefo.php — verifies allocateFefo()/issueFefo() ใน
// src/modules/inventory/lots.php ครอบคลุม 8 กรณีตาม .superpowers/sdd/B01-task3-brief.md
//
// ข้อ 3 (ล็อตไม่มีวันหมดอายุต้องถูกเลือกหลังล็อตที่มีวันหมดอายุเสมอ) คือข้อที่พลาดง่ายที่สุด
// เพราะ NULL เรียงมาก่อนค่าอื่นใน MySQL/MariaDB ตามธรรมชาติ — ข้อมูลทดสอบตั้งใจให้ล็อตที่ไม่มี
// วันหมดอายุมี received_date เร็วกว่าล็อตอื่นด้วยซ้ำ เพื่อพิสูจน์ว่า "IS NULL" ต้องมาก่อน
// received_date เสมอในการเรียง ไม่ใช่ปล่อยให้ received_date ตัดสินแทน
//
// ข้อ 7 (issueFefo ล้มกลางทาง) บังคับความล้มเหลวที่ล็อตที่สองแบบ deterministic ไม่ใช้จังหวะ
// เวลา/หลายโปรเซสแบบ verify_ledger_lock.php — ทำได้โดยตั้งใจทำให้ materials.qty_on_hand (cache)
// ผิดไปจากผลรวมจริงของล็อตด้วย SQL ตรง ๆ (ไม่ผ่าน postLedger) ก่อนเรียก issueFefo() ทำให้
// postLedger() ของล็อตที่สองพบว่ายอดระดับวัสดุจะติดลบและโยน RuntimeException ออกมาแน่นอนทุกครั้ง
// ที่รัน แม้ยอดระดับล็อตที่สองเองจะยังพอก็ตาม — วิธีนี้ไม่ต้องพึ่ง process คู่ขนานหรือจับเวลาเลย
//
// ข้อ 8 (EXPLAIN) พบสิ่งที่เกินคาด — ดูคอมเมนต์ยาวที่ check 8 ด้านล่าง
//
// Run: /c/xampp/php/php.exe tools/verify_fefo.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/inventory/lots.php';
require_once __DIR__ . '/../src/modules/inventory/ledger.php';
require_once __DIR__ . '/../src/modules/shared/fiscal_year.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

function note(string $label): void {
    echo "NOTE - {$label}\n";
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE_PREFIX = '__fefotest_';

/** ลบวัสดุ/ล็อต/แถว ledger ของทดสอบทั้งหมด (ตาม code ขึ้นต้น __fefotest_) — เรียกทั้งก่อนเริ่มและตอนจบ */
function cleanupFefoTestData(PDO $pdo): void {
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
function makeFefoTestMaterial(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare("INSERT INTO `materials` (code, name) VALUES (?, ?)");
    $stmt->execute([CODE_PREFIX . $suffix, "วัสดุทดสอบ FEFO {$suffix}"]);
    return (int)$pdo->lastInsertId();
}

/**
 * สร้างแถวล็อตทดสอบตรง ๆ ด้วย SQL โดยตั้งใจ (เหตุผลเดียวกับ makeTestLot() ใน
 * verify_ledger.php — lots.php มีเฉพาะฟังก์ชันอ่าน ไม่มี lotCreate() ในแผนนี้)
 */
function makeFefoTestLot(
    PDO $pdo, int $materialId, int $fyId, string $qtyRemaining,
    ?string $expiryDate, string $receivedDate, string $unitCost, string $lotNoSuffix
): int {
    $isAvailable = bccomp($qtyRemaining, '0', 3) > 0 ? 1 : 0;
    $expirySort  = ($expiryDate !== null && $expiryDate !== '') ? $expiryDate : '9999-12-31';
    $stmt = $pdo->prepare(
        "INSERT INTO `material_lots`
            (material_id, lot_no, qty_received, qty_remaining, unit_cost, expiry_date, received_date, fiscal_year_id, is_available, expiry_sort)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([
        $materialId, CODE_PREFIX . $lotNoSuffix, $qtyRemaining, $qtyRemaining, $unitCost,
        $expiryDate, $receivedDate, $fyId, $isAvailable, $expirySort,
    ]);
    return (int)$pdo->lastInsertId();
}

function planLotIds(array $plan): array {
    return array_map(fn($p) => $p['lot_id'], $plan);
}

function planQtySum(array $plan): string {
    $sum = '0.000';
    foreach ($plan as $p) {
        $sum = bcadd($sum, $p['qty'], 3);
    }
    return $sum;
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupFefoTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    // =================================================================
    // ข้อมูลทดสอบสำหรับ allocateFefo() (ข้อ 1-5): วัสดุ A มี 4 ล็อต
    //   lot4: expiry เร็วที่สุด (2026-01-05) แต่ qty_remaining = 0 → ต้องไม่ถูกเลือกเด็ดขาด (ข้อ 4)
    //   lot1: expiry 2026-01-10 (เร็วที่สุดในบรรดาล็อตที่มีของ) received 2025-12-01 qty 20
    //   lot2: expiry 2026-03-15 received 2025-12-01 qty 30
    //   lot3: expiry NULL received 2025-11-01 (เร็วกว่า lot1/lot2 มาก) qty 100
    //     — ตั้งใจให้ received_date ของ lot3 เร็วที่สุด เพื่อพิสูจน์ว่า "IS NULL" ต้องมาก่อน
    //       received_date ในการเรียงเสมอ ไม่งั้น lot3 จะถูกเลือกก่อน lot1/lot2 ผิดเจตนา FEFO
    // =================================================================
    $matA = makeFefoTestMaterial($pdo, 'A');
    check('setup: สร้างวัสดุทดสอบ A สำเร็จ', $matA > 0);

    $lot4 = makeFefoTestLot($pdo, $matA, $fyId, '0', '2026-01-05', '2025-12-01', '1.0000', 'A4_zero');
    $lot1 = makeFefoTestLot($pdo, $matA, $fyId, '20', '2026-01-10', '2025-12-01', '5.0000', 'A1_first');
    $lot2 = makeFefoTestLot($pdo, $matA, $fyId, '30', '2026-03-15', '2025-12-01', '6.0000', 'A2_second');
    $lot3 = makeFefoTestLot($pdo, $matA, $fyId, '100', null, '2025-11-01', '7.0000', 'A3_nullexpiry');
    check('setup: สร้างล็อตทดสอบ A ครบ 4 ล็อต', $lot1 > 0 && $lot2 > 0 && $lot3 > 0 && $lot4 > 0);

    // -----------------------------------------------------------
    // ข้อ 1: ขอจำนวนที่พอดีล็อตแรก ต้องได้ล็อตที่หมดอายุเร็วที่สุดเท่านั้น (lot1 ไม่ใช่ lot4
    // ที่หมดอายุเร็วกว่าแต่ของหมด)
    // -----------------------------------------------------------
    $plan1 = allocateFefo($matA, 20);
    check('1. ขอ 20 (พอดีล็อตแรก) ได้แค่ล็อตเดียว', count($plan1) === 1);
    check('1. ล็อตที่ได้คือ lot1 (หมดอายุเร็วที่สุดในบรรดาล็อตที่มีของ) ไม่ใช่ lot4 (ของหมด)',
        count($plan1) === 1 && $plan1[0]['lot_id'] === $lot1);
    check('1. จำนวนที่ได้ตรงกับที่ขอเป๊ะ (20)', count($plan1) === 1 && bccomp($plan1[0]['qty'], '20', 3) === 0);

    // เรียกซ้ำเพื่อพิสูจน์ว่า allocateFefo() ไม่แก้ข้อมูลใด ๆ — เรียกกี่ครั้งก็ได้แผนเดิม
    // (ถ้าเรียกครั้งแรกไปตัด qty_remaining จริง ครั้งที่สองจะได้ผลต่างออกไปทันที)
    $plan1b = allocateFefo($matA, 20);
    check('1. เรียกซ้ำครั้งที่สองได้แผนเดิมทุกประการ (พิสูจน์ว่าไม่ได้แก้ข้อมูลใด ๆ)',
        $plan1 == $plan1b);
    check('1. ล็อต A1 ยัง qty_remaining = 20 เท่าเดิมหลังเรียก allocateFefo สองครั้ง (ไม่ถูกตัดจริง)',
        bccomp(lotGet($lot1)['qty_remaining'], '20', 3) === 0);

    // -----------------------------------------------------------
    // ข้อ 2: ขอจำนวนที่ต้องตัดข้ามสองล็อต (lot1 เต็ม 20 + lot2 บางส่วน 15 = 35)
    // -----------------------------------------------------------
    $plan2 = allocateFefo($matA, 35);
    check('2. ขอ 35 (ข้ามสองล็อต) ได้สองรายการ', count($plan2) === 2);
    check('2. เรียงตามวันหมดอายุ: lot1 มาก่อน lot2',
        count($plan2) === 2 && $plan2[0]['lot_id'] === $lot1 && $plan2[1]['lot_id'] === $lot2);
    check('2. lot1 เต็มจำนวน 20, lot2 ส่วนที่เหลือ 15',
        count($plan2) === 2
        && bccomp($plan2[0]['qty'], '20', 3) === 0
        && bccomp($plan2[1]['qty'], '15', 3) === 0);
    check('2. ผลรวมของทั้งสองรายการเท่ากับ 35 ที่ขอพอดี',
        bccomp(planQtySum($plan2), '35', 3) === 0);

    // -----------------------------------------------------------
    // ข้อ 3: ล็อตที่ไม่มีวันหมดอายุ (lot3) ต้องถูกเลือกหลัง lot1 และ lot2 เสมอ แม้ received_date
    // ของ lot3 จะเร็วกว่ามาก — ขอจำนวนที่กินทั้ง lot1(20) + lot2(30) + lot3 บางส่วน(50) = 100
    // -----------------------------------------------------------
    $plan3 = allocateFefo($matA, 100);
    check('3. ขอ 100 ได้สามรายการ (lot1 เต็ม + lot2 เต็ม + lot3 บางส่วน)', count($plan3) === 3);
    check('3. ลำดับคือ lot1, lot2 แล้วจึง lot3 (ล็อตไม่มีวันหมดอายุอยู่ท้ายสุดเสมอ แม้ received_date เร็วกว่า)',
        count($plan3) === 3
        && $plan3[0]['lot_id'] === $lot1
        && $plan3[1]['lot_id'] === $lot2
        && $plan3[2]['lot_id'] === $lot3);
    check('3. จำนวนถูกต้องแต่ละล็อต (20, 30, 50)',
        count($plan3) === 3
        && bccomp($plan3[0]['qty'], '20', 3) === 0
        && bccomp($plan3[1]['qty'], '30', 3) === 0
        && bccomp($plan3[2]['qty'], '50', 3) === 0);

    // -----------------------------------------------------------
    // ข้อ 4: lot4 (qty_remaining = 0) ต้องไม่ถูกเลือกในกรณีใดเลย แม้จะหมดอายุเร็วที่สุด
    // -----------------------------------------------------------
    $allSelectedLotIds = array_merge(planLotIds($plan1), planLotIds($plan2), planLotIds($plan3));
    check('4. lot4 (qty_remaining = 0) ไม่ปรากฏในแผนใดเลยจากข้อ 1-3', !in_array($lot4, $allSelectedLotIds, true));

    // ทดสอบตรง ๆ อีกครั้ง: ขอจำนวนน้อยมาก (1) ก็ต้องไม่ได้ lot4 แม้จะหมดอายุเร็วสุด
    $plan4 = allocateFefo($matA, 1);
    check('4. ขอจำนวนน้อย (1) ก็ยังได้ lot1 ไม่ใช่ lot4 ที่หมดอายุเร็วกว่าแต่ของหมด',
        count($plan4) === 1 && $plan4[0]['lot_id'] === $lot1);

    // -----------------------------------------------------------
    // ข้อ 5: ของไม่พอ (รวมทุกล็อต = 20+30+100 = 150) ขอ 151 ต้องโยน RuntimeException
    // พร้อมบอกทั้งจำนวนที่ขอและจำนวนที่มี ไม่ใช่คืนรายการไม่ครบ
    // -----------------------------------------------------------
    $threw = false;
    $exMsg5 = '';
    try {
        allocateFefo($matA, 151);
    } catch (RuntimeException $e) { $threw = true; $exMsg5 = $e->getMessage(); }
    check('5. ขอเกินยอดรวมทุกล็อต (151 > 150) ถูกปฏิเสธด้วย RuntimeException', $threw);
    check('5. ข้อความบอกทั้งจำนวนที่ขอ (151) และจำนวนที่มี (150)',
        strpos($exMsg5, '151') !== false && strpos($exMsg5, '150') !== false);
    echo "    -> ข้อความจริง: {$exMsg5}\n";

    // -----------------------------------------------------------
    // ข้อ 6: issueFefo ตัดข้ามสองล็อต ต้องเห็น ledger สองแถว แต่ละแถวมี lot_id ของตัวเอง
    // -----------------------------------------------------------
    $matB  = makeFefoTestMaterial($pdo, 'B');
    $lotB1 = makeFefoTestLot($pdo, $matB, $fyId, '10', '2026-02-01', '2025-12-01', '2.0000', 'B1_first');
    $lotB2 = makeFefoTestLot($pdo, $matB, $fyId, '10', '2026-05-01', '2025-12-01', '3.0000', 'B2_second');
    // sync cache ระดับวัสดุให้ตรงกับผลรวมล็อตจริง (20) ด้วย SQL ตรง ๆ เพราะสร้างล็อตทดสอบผ่าน
    // SQL ตรง ๆ ข้างต้น ไม่ได้ผ่าน postLedger() ที่ปกติจะอัปเดต cache นี้ให้พร้อมกันเสมอ (ดูคอมเมนต์
    // ที่ makeFefoTestLot() — โมดูลรับเข้าจริงที่ทำสองอย่างในธุรกรรมเดียวยังไม่ถูกสร้างในแผนนี้)
    $pdo->prepare("UPDATE materials SET qty_on_hand = '20.000' WHERE id = ?")->execute([$matB]);

    $issued6 = issueFefo([
        'material_id' => $matB, 'qty' => 15,
        'ref_type' => 'test_fefo_issue', 'ref_id' => 601,
    ]);
    check('6. issueFefo คืนสองรายการ (ตัดข้ามสองล็อต)', count($issued6) === 2);
    check('6. รายการแรกคือ lotB1 เต็ม 10, รายการสองคือ lotB2 บางส่วน 5',
        count($issued6) === 2
        && $issued6[0]['lot_id'] === $lotB1 && bccomp($issued6[0]['qty'], '10', 3) === 0
        && $issued6[1]['lot_id'] === $lotB2 && bccomp($issued6[1]['qty'], '5', 3) === 0);

    $ledgerRowsB = $pdo->prepare("SELECT * FROM stock_ledger WHERE ref_type = ? AND ref_id = ? ORDER BY id ASC");
    $ledgerRowsB->execute(['test_fefo_issue', 601]);
    $ledgerRowsB = $ledgerRowsB->fetchAll(PDO::FETCH_ASSOC);

    check('6. stock_ledger มีสองแถวสำหรับเอกสารนี้', count($ledgerRowsB) === 2);
    check('6. แต่ละแถวมี lot_id เป็นของตัวเอง ตรงกับล็อตที่ตัดจริง',
        count($ledgerRowsB) === 2
        && (int)$ledgerRowsB[0]['lot_id'] === $lotB1 && bccomp($ledgerRowsB[0]['qty_change'], '-10', 3) === 0
        && (int)$ledgerRowsB[1]['lot_id'] === $lotB2 && bccomp($ledgerRowsB[1]['qty_change'], '-5', 3) === 0);

    check('6. qty_remaining ของ lotB1 เหลือ 0 และ lotB2 เหลือ 5 หลังตัด',
        bccomp(lotGet($lotB1)['qty_remaining'], '0', 3) === 0
        && bccomp(lotGet($lotB2)['qty_remaining'], '5', 3) === 0);
    check('6. qty_on_hand ของวัสดุ B เหลือ 5 (20 - 15)',
        bccomp(materialGet($matB)['qty_on_hand'], '5', 3) === 0);

    // -----------------------------------------------------------
    // ข้อ 7: issueFefo ที่ล้มกลางทาง (ล้มที่ล็อตที่สองจากสองล็อต) ต้องไม่มีแถวใดเหลือและ
    // ยอดไม่เปลี่ยนแม้แต่ล็อตแรกที่ postLedger() เขียนสำเร็จไปแล้วก็ตาม (rollback ทั้งชุด)
    //
    // วิธีบังคับความล้มเหลวแบบ deterministic (ไม่ใช้จังหวะเวลา/หลายโปรเซส): ตั้งใจทำให้
    // materials.qty_on_hand (cache) ผิดไปจากผลรวมจริงของล็อตด้วย SQL ตรง ๆ ก่อนเรียก
    // issueFefo() — lotC1(10) + lotC2(10) = 20 ตามล็อตจริง แต่ตั้ง qty_on_hand ไว้แค่ 12
    // ขอเบิก 15 (lotC1 เต็ม 10 + lotC2 บางส่วน 5): เขียน lotC1 สำเร็จก่อน (12-10=2 ยังไม่ติดลบ)
    // แล้วเขียน lotC2 (2-5=-3 ติดลบ) postLedger() จะโยน RuntimeException แน่นอนทุกครั้งที่รัน
    // เพราะระดับ "วัสดุ" (ไม่ใช่ระดับล็อต) ไม่พอ แม้ lotC2 เองจะยังมีของเหลือพอก็ตาม
    // -----------------------------------------------------------
    $matC  = makeFefoTestMaterial($pdo, 'C');
    $lotC1 = makeFefoTestLot($pdo, $matC, $fyId, '10', '2026-02-01', '2025-12-01', '4.0000', 'C1_first');
    $lotC2 = makeFefoTestLot($pdo, $matC, $fyId, '10', '2026-05-01', '2025-12-01', '4.5000', 'C2_second');
    // จงใจทำให้ cache ระดับวัสดุผิดจากผลรวมล็อตจริง (12 แทนที่จะเป็น 20) เพื่อบังคับให้ postLedger()
    // ของล็อตที่สองล้มเหลวแบบยืนยันได้ทุกครั้ง — ไม่ผ่าน postLedger()/materialUpdate() โดยตั้งใจ
    // (เทคนิคทดสอบเท่านั้น ไม่ใช่รูปแบบที่โค้ดจริงทำ)
    $pdo->prepare("UPDATE materials SET qty_on_hand = '12.000' WHERE id = ?")->execute([$matC]);

    $matCQtyBefore  = materialGet($matC)['qty_on_hand'];
    $lotC1QtyBefore = lotGet($lotC1)['qty_remaining'];
    $lotC2QtyBefore = lotGet($lotC2)['qty_remaining'];
    check('setup ข้อ 7: qty_on_hand ของ C ถูกทำให้ผิดเจตนา (12) ต่ำกว่าผลรวมล็อตจริง (20)',
        bccomp($matCQtyBefore, '12', 3) === 0);

    $threw7 = false;
    $exMsg7 = '';
    try {
        issueFefo([
            'material_id' => $matC, 'qty' => 15,
            'ref_type' => 'test_fefo_fail', 'ref_id' => 701,
        ]);
    } catch (RuntimeException $e) { $threw7 = true; $exMsg7 = $e->getMessage(); }
    check('7. issueFefo ล้มเหลวที่ล็อตที่สอง โยน RuntimeException ออกมาให้ผู้เรียกเห็น', $threw7);
    echo "    -> ข้อความจริง: {$exMsg7}\n";

    $ledgerCountStmtC = $pdo->prepare("SELECT COUNT(*) FROM stock_ledger WHERE material_id = ?");
    $ledgerCountStmtC->execute([$matC]);
    $ledgerCountC = (int)$ledgerCountStmtC->fetchColumn();

    check('7. ไม่มีแถวใดถูกเขียนลง stock_ledger เลย (รวมล็อตแรกที่เคยเขียนสำเร็จก่อนล้ม)',
        $ledgerCountC === 0);
    check('7. qty_on_hand ของวัสดุ C ไม่เปลี่ยนเลย (ยังเป็นค่าที่ตั้งใจทำผิดไว้ก่อนเรียก 12)',
        materialGet($matC)['qty_on_hand'] === $matCQtyBefore);
    check('7. qty_remaining ของ lotC1 ไม่เปลี่ยน (ล็อตแรกที่ postLedger() เขียนสำเร็จก็ถูกยกเลิกด้วย)',
        lotGet($lotC1)['qty_remaining'] === $lotC1QtyBefore);
    check('7. qty_remaining ของ lotC2 ไม่เปลี่ยน',
        lotGet($lotC2)['qty_remaining'] === $lotC2QtyBefore);
    echo "    -> ก่อน/หลัง (ต้องเท่ากันทุกค่า): qty_on_hand={$matCQtyBefore} lotC1={$lotC1QtyBefore} lotC2={$lotC2QtyBefore} | ledger rows={$ledgerCountC}\n";

    // -----------------------------------------------------------
    // ข้อ 8: EXPLAIN ของ query เลือกล็อต (ตัวเดียวกับใน lotsForMaterial()) ต้องใช้ index
    // ix_lot_fefo และต้องไม่มี "Using filesort" เลย — เดิม query นี้เรียงด้วย
    // "expiry_date IS NULL, expiry_date, ..." ซึ่งเป็นนิพจน์บูลีนนำหน้า ทำให้ MariaDB
    // เดิน index ได้แค่ (material_id, is_available) แล้วต้อง filesort ต่อเสมอ (ดูของเดิม
    // ใน B01-task3-report.md) หลังเปลี่ยนมาใช้คอลัมน์ expiry_sort (generated column,
    // COALESCE(expiry_date, '9999-12-31')) แทนนิพจน์นั้น ต้องไม่มี filesort อีกต่อไปจริง ๆ —
    // ใช้ EXPLAIN FORMAT=JSON แทน EXPLAIN ธรรมดา เพราะบางเวอร์ชันของ MariaDB โชว์ Extra
    // ของ EXPLAIN ธรรมดาดูสะอาดได้ทั้งที่ยัง filesort อยู่จริงใน plan (JSON ระบุ used_key_parts
    // และ key "filesort" ตรง ๆ ไม่กำกวม)
    // -----------------------------------------------------------
    $explainStmt = $pdo->prepare(
        "EXPLAIN SELECT * FROM `material_lots` WHERE material_id = ? AND is_available = 1
         ORDER BY expiry_sort ASC, received_date ASC, id ASC"
    );
    $explainStmt->execute([$matA]);
    $explainRow = $explainStmt->fetch(PDO::FETCH_ASSOC);
    $explainKey   = $explainRow['key'] ?? '';
    $explainExtra = $explainRow['Extra'] ?? '';
    echo "    -> EXPLAIN: key={$explainKey} | Extra={$explainExtra}\n";

    check('8. query ของ lotsForMaterial() ใช้ index ix_lot_fefo (ไม่ scan เต็มตาราง)',
        $explainKey === 'ix_lot_fefo');

    $explainJsonStmt = $pdo->prepare(
        "EXPLAIN FORMAT=JSON SELECT * FROM `material_lots` WHERE material_id = ? AND is_available = 1
         ORDER BY expiry_sort ASC, received_date ASC, id ASC"
    );
    $explainJsonStmt->execute([$matA]);
    $explainJson = $explainJsonStmt->fetchColumn();
    echo "    -> EXPLAIN FORMAT=JSON:\n{$explainJson}\n";

    $hasFilesort = (stripos($explainExtra, 'filesort') !== false)
        || (stripos((string)$explainJson, 'filesort') !== false);
    check('8. ไม่มี "Using filesort" ใน EXPLAIN (ธรรมดาและ FORMAT=JSON) หลังเปลี่ยนมาเรียงด้วย '
        . 'expiry_sort — index ix_lot_fefo เดินได้ครบทุกคอลัมน์ของ ORDER BY แล้ว',
        !$hasFilesort);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันของข้อ 7)
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupFefoTestData($pdo);
}

exit($anyFail ? 1 : 0);
