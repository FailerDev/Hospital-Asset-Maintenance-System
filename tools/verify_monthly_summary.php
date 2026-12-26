<?php
// tools/verify_monthly_summary.php — verifies periodYmFromDate()/nextPeriodYm()/periodBounds()/
// latestClosedPeriod()/isPeriodClosed()/monthlySummaryGet()/monthlySummaryPreview()/
// closeMonthlyPeriod()/reopenMonthlyPeriod() ใน src/modules/inventory/monthly_summary.php
// ครอบคลุม 10 กรณีตาม .superpowers/sdd/B05-task2-brief.md
//
// หมายเหตุเรื่องตัวเลขงวดที่ใช้: brief ต้นฉบับยกตัวอย่างด้วยงวด 2026-06/07/08/09 แต่ ณ วันที่รันจริง
// (2026-09-13) เดือน 2026-09 ยังไม่สิ้นสุด (closeMonthlyPeriod ตรวจ "เดือนสิ้นสุดแล้วหรือยัง" ก่อนตรวจ
// "เรียงลำดับหรือไม่" เสมอ) ถ้าใช้เลขงวดเดิมตรง ๆ ข้อ 4 (ทดสอบปิดข้ามลำดับ) จะไปชนข้อความ "ยังไม่สิ้นสุด"
// แทนที่จะชน "เรียงตามลำดับ" ตามที่ต้องพิสูจน์ สคริปต์นี้จึงเลื่อนงวดที่ใช้ทดสอบทั้งหมดไปเป็น
// 2026-01 / 2026-02 / 2026-04 (เดือนที่สิ้นสุดไปแล้วจริงทั้งหมด ณ วันที่รัน) แทน โดยยังคงลำดับ/
// ความสัมพันธ์ระหว่างกรณีทดสอบทั้ง 10 ข้อไว้ครบตามเจตนาเดิมทุกประการ ส่วนข้อ 6 (ปิดเดือนปัจจุบันต้องถูก
// ปฏิเสธ) ยังคงใช้ periodYmFromDate(date('Y-m-d')) ตามเดิม เพื่อพิสูจน์กับเดือนปัจจุบันจริงเสมอไม่ว่าจะ
// รันวันไหน — stock_ledger ในฐานข้อมูล dev นี้ว่างเปล่าอยู่ก่อนแล้ว (ยืนยันแล้วก่อนเขียนสคริปต์นี้) จึงไม่มี
// วัสดุจริงอื่นใดมาปนกับการปิดงวดในเดือนที่เลือกทดสอบ
//
// Run: /c/xampp/php/php.exe tools/verify_monthly_summary.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/inventory/ledger.php';
require_once __DIR__ . '/../src/modules/inventory/monthly_summary.php';
require_once __DIR__ . '/../src/modules/shared/fiscal_year.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE_PREFIX = 'TESTB05';

/**
 * ลบข้อมูลทดสอบทั้งหมด (ตาม code ขึ้นต้น TESTB05) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ: stock_monthly_summary ก่อน (fk_sms_material เป็น ON DELETE RESTRICT ต้องลบก่อน
 * materials เสมอ) -> stock_ledger (ไม่มี FK แต่ต้องล้างเพื่อความสะอาด) -> material_lots (ไม่ได้สร้าง
 * ในสคริปต์นี้ แต่ล้างไว้เผื่อ) -> materials
 */
function cleanupSummaryTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `materials` WHERE code LIKE ?");
    $stmt->execute([CODE_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!$ids) {
        return;
    }
    $in = implode(',', array_fill(0, count($ids), '?'));

    $pdo->prepare("DELETE FROM `stock_monthly_summary` WHERE material_id IN ({$in})")->execute($ids);
    $pdo->prepare("DELETE FROM `stock_ledger` WHERE material_id IN ({$in})")->execute($ids);
    $pdo->prepare("DELETE FROM `material_lots` WHERE material_id IN ({$in})")->execute($ids);
    $pdo->prepare("DELETE FROM `materials` WHERE id IN ({$in})")->execute($ids);
}

/**
 * สร้างวัสดุทดสอบตรง ๆ ด้วย SQL (ไม่ผ่าน materialCreate เพื่อไม่พึ่งพาโมดูลอื่นในการตั้งค่าทดสอบ —
 * รูปแบบเดียวกับ tools/verify_ledger.php และเพื่อนบ้านทุกไฟล์ในโปรเจกต์)
 */
function makeSummaryTestMaterial(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare("INSERT INTO `materials` (code, name) VALUES (?, ?)");
    $stmt->execute([CODE_PREFIX . '_' . $suffix, "วัสดุทดสอบสรุปยอดรายเดือน {$suffix}"]);
    return (int)$pdo->lastInsertId();
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupSummaryTestData($pdo);

$anyFail = false;
$matA = 0;
$matB = 0;
$matPost = 0;
$matNever = 0;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $matA = makeSummaryTestMaterial($pdo, 'A');
    $matB = makeSummaryTestMaterial($pdo, 'B');
    check('setup: สร้างวัสดุทดสอบ A, B สำเร็จ', $matA > 0 && $matB > 0);

    // =====================================================================
    // ข้อ 1: ปิดงวดแรก (2026-01) ของ matA — รับเข้า 100
    // =====================================================================
    postLedger([
        'material_id' => $matA, 'txn_type' => 'receive', 'qty_change' => '100',
        'ref_type' => 'test_b05', 'ref_id' => 1, 'txn_date' => '2026-01-15',
    ]);

    $result1 = closeMonthlyPeriod('2026-01');
    check('1. closeMonthlyPeriod(2026-01) คืน period_ym ตรงกัน', $result1['period_ym'] === '2026-01');
    check('1. closeMonthlyPeriod(2026-01) นับวัสดุที่ปิดได้ 1 ตัว (matA)', $result1['material_count'] === 1);

    $rows1 = monthlySummaryGet('2026-01');
    $row1A = null;
    foreach ($rows1 as $r) { if ((int)$r['material_id'] === $matA) $row1A = $r; }
    check('1. monthlySummaryGet(2026-01) มี 1 แถวของวัสดุนี้', count($rows1) === 1 && $row1A !== null);
    check('1. opening_qty=0.000', bccomp($row1A['opening_qty'], '0', 3) === 0);
    check('1. received_qty=100.000', bccomp($row1A['received_qty'], '100', 3) === 0);
    check('1. issued_qty=0.000', bccomp($row1A['issued_qty'], '0', 3) === 0);
    check('1. adjusted_qty=0.000', bccomp($row1A['adjusted_qty'], '0', 3) === 0);
    check('1. closing_qty=100.000', bccomp($row1A['closing_qty'], '100', 3) === 0);

    // =====================================================================
    // ข้อ 2: ปิดงวดถัดไป (2026-02) — matA: รับเข้า 50, เบิกออก 30, คืนเข้า 5; matB: รับเข้า 40
    // (matB เพิ่มเข้ามาเพื่อให้งวดนี้มีวัสดุ >= 2 ตัว ใช้พิสูจน์ข้อ 9 ต่อไป) พิสูจน์สูตร
    // opening+received-issued+adjusted=closing
    // =====================================================================
    postLedger([
        'material_id' => $matA, 'txn_type' => 'receive', 'qty_change' => '50',
        'ref_type' => 'test_b05', 'ref_id' => 2, 'txn_date' => '2026-02-05',
    ]);
    postLedger([
        'material_id' => $matA, 'txn_type' => 'issue', 'qty_change' => '-30',
        'ref_type' => 'test_b05', 'ref_id' => 3, 'txn_date' => '2026-02-10',
    ]);
    postLedger([
        'material_id' => $matA, 'txn_type' => 'return', 'qty_change' => '5',
        'ref_type' => 'test_b05', 'ref_id' => 4, 'txn_date' => '2026-02-15',
    ]);
    postLedger([
        'material_id' => $matB, 'txn_type' => 'receive', 'qty_change' => '40',
        'ref_type' => 'test_b05', 'ref_id' => 5, 'txn_date' => '2026-02-08',
    ]);

    $result2 = closeMonthlyPeriod('2026-02');
    check('2. closeMonthlyPeriod(2026-02) นับวัสดุที่ปิดได้ 2 ตัว (matA, matB)', $result2['material_count'] === 2);

    $rows2 = monthlySummaryGet('2026-02');
    $row2A = null;
    foreach ($rows2 as $r) { if ((int)$r['material_id'] === $matA) $row2A = $r; }
    check('2. opening_qty=100.000 (ยกมาจาก closing ของ 2026-01)', bccomp($row2A['opening_qty'], '100', 3) === 0);
    check('2. received_qty=50.000', bccomp($row2A['received_qty'], '50', 3) === 0);
    check('2. issued_qty=30.000', bccomp($row2A['issued_qty'], '30', 3) === 0);
    check('2. adjusted_qty=5.000 (return)', bccomp($row2A['adjusted_qty'], '5', 3) === 0);
    check('2. closing_qty=125.000 (opening+received-issued+adjusted)', bccomp($row2A['closing_qty'], '125', 3) === 0);

    // =====================================================================
    // ข้อ 3: พิสูจน์ตรงกับความจริง — closing_qty ของ matA ในงวด 2026-02 ต้องเท่ากับ ledgerBalance(matA)
    // เป๊ะ (ยอดจริงสะสมทั้งหมดจาก stock_ledger ไม่ใช่แค่ตรงกับสูตรภายในของตัวเอง)
    // =====================================================================
    $ledgerBal3 = ledgerBalance($matA);
    check('3. ledgerBalance(matA) เท่ากับ closing_qty ของงวด 2026-02 เป๊ะ',
        bccomp($ledgerBal3, $row2A['closing_qty'], 3) === 0);
    echo "    -> ledgerBalance(matA)={$ledgerBal3} | closing_qty(2026-02)={$row2A['closing_qty']}\n";

    // =====================================================================
    // ข้อ 4: ปิดข้ามลำดับต้องถูกปฏิเสธ — งวดล่าสุดที่ปิดคือ 2026-02 ข้าม 2026-03 ไปปิด 2026-04 เลย
    // (2026-04 สิ้นสุดไปแล้วจริง ณ วันที่รันสคริปต์นี้ จึงชนกฎ "เรียงตามลำดับ" ไม่ใช่กฎ "ยังไม่สิ้นสุด")
    // =====================================================================
    $threw4 = false; $exMsg4 = '';
    try {
        closeMonthlyPeriod('2026-04');
    } catch (RuntimeException $e) { $threw4 = true; $exMsg4 = $e->getMessage(); }
    check('4. ปิดข้ามลำดับ (2026-04 ทั้งที่ 2026-03 ยังไม่ปิด) ถูกปฏิเสธด้วย RuntimeException', $threw4);
    check('4. ข้อความมีคำว่า "เรียงตามลำดับ"', strpos($exMsg4, 'เรียงตามลำดับ') !== false);
    check('4. isPeriodClosed(2026-04) === false (ไม่มีร่องรอยเขียน)', isPeriodClosed('2026-04') === false);
    echo "    -> ข้อความจริง: {$exMsg4}\n";

    // =====================================================================
    // ข้อ 5: ปิดซ้ำต้องถูกปฏิเสธ
    // =====================================================================
    $threw5 = false; $exMsg5 = '';
    try {
        closeMonthlyPeriod('2026-02');
    } catch (RuntimeException $e) { $threw5 = true; $exMsg5 = $e->getMessage(); }
    check('5. ปิดงวด 2026-02 ซ้ำ ถูกปฏิเสธด้วย RuntimeException', $threw5);
    check('5. ข้อความมีคำว่า "ปิดไปแล้ว"', strpos($exMsg5, 'ปิดไปแล้ว') !== false);
    echo "    -> ข้อความจริง: {$exMsg5}\n";

    // =====================================================================
    // ข้อ 6: ปิดเดือนที่ยังไม่จบ (เดือนปัจจุบันจริง ไม่ว่ารันวันไหน) ต้องถูกปฏิเสธ
    // =====================================================================
    $currentPeriod = periodYmFromDate(date('Y-m-d'));
    $threw6 = false; $exMsg6 = '';
    try {
        closeMonthlyPeriod($currentPeriod);
    } catch (InvalidArgumentException $e) { $threw6 = true; $exMsg6 = $e->getMessage(); }
    check('6. ปิดเดือนปัจจุบัน (' . $currentPeriod . ') ถูกปฏิเสธด้วย InvalidArgumentException', $threw6);
    check('6. ข้อความมีคำว่า "ยังไม่สิ้นสุด"', strpos($exMsg6, 'ยังไม่สิ้นสุด') !== false);
    echo "    -> ข้อความจริง: {$exMsg6}\n";

    // =====================================================================
    // ข้อ 7: เปิดงวดที่ไม่ใช่ล่าสุด (2026-01) ต้องถูกปฏิเสธ ในขณะที่ 2026-02 ปิดล่าสุดอยู่
    // =====================================================================
    $threw7 = false; $exMsg7 = '';
    try {
        reopenMonthlyPeriod('2026-01');
    } catch (RuntimeException $e) { $threw7 = true; $exMsg7 = $e->getMessage(); }
    check('7. เปิดงวด 2026-01 คืน (ไม่ใช่งวดล่าสุด) ถูกปฏิเสธด้วย RuntimeException', $threw7);
    check('7. ข้อความมีคำว่า "ไม่ใช่งวดล่าสุด"', strpos($exMsg7, 'ไม่ใช่งวดล่าสุด') !== false);
    check('7. isPeriodClosed(2026-01) === true ยังคงอยู่ (ไม่มีอะไรถูกลบ)', isPeriodClosed('2026-01') === true);
    echo "    -> ข้อความจริง: {$exMsg7}\n";

    // =====================================================================
    // ข้อ 8: เปิดงวดล่าสุด (2026-02) คืนสำเร็จ
    // =====================================================================
    reopenMonthlyPeriod('2026-02');
    check('8. isPeriodClosed(2026-02) === false หลังเปิดคืน', isPeriodClosed('2026-02') === false);
    check('8. latestClosedPeriod() === "2026-01" หลังเปิดคืน 2026-02', latestClosedPeriod() === '2026-01');

    // =====================================================================
    // ข้อ 9 (สำคัญที่สุด): zero-trace บนความล้มเหลวกลางทาง — ปิดงวด 2026-02 อีกครั้ง (ถูกต้องตามลำดับ
    // เพราะงวดล่าสุดตอนนี้คือ 2026-01) ภายใน transaction ที่สคริปต์นี้เปิดเอง แล้วสั่ง rollBack ทันที
    // หลังปิดสำเร็จ (วิธี "ตรงไปตรงมา" ตามที่ brief อนุญาตให้ใช้แทนการจำลอง error กลางทางจริง) งวดนี้มี
    // วัสดุทดสอบ 2 ตัว (matA, matB) — ต้องไม่เหลือแม้แต่แถวเดียวหลัง rollback
    // =====================================================================
    $pdo->beginTransaction();
    $result9 = closeMonthlyPeriod('2026-02');
    check('9. closeMonthlyPeriod(2026-02) ภายใน transaction ของผู้เรียก สำเร็จก่อน rollback (2 วัสดุ)',
        $result9['material_count'] === 2);
    $pdo->rollBack();

    $cnt9 = $pdo->prepare("SELECT COUNT(*) FROM stock_monthly_summary WHERE period_ym = ?");
    $cnt9->execute(['2026-02']);
    check('9. หลัง rollback ไม่มีแถวของงวด 2026-02 เหลืออยู่เลยแม้แต่แถวเดียว',
        (int)$cnt9->fetchColumn() === 0);
    check('9. isPeriodClosed(2026-02) === false หลัง rollback', isPeriodClosed('2026-02') === false);
    check('9. latestClosedPeriod() === "2026-01" เหมือนเดิมหลัง rollback', latestClosedPeriod() === '2026-01');

    // =====================================================================
    // ข้อ 10: nextPeriodYm ข้ามปีถูกต้อง
    // =====================================================================
    check('10. nextPeriodYm(2026-12) === 2027-01', nextPeriodYm('2026-12') === '2027-01');

    // =====================================================================
    // ข้อ 11-15 (B05 Task 3): postLedger() ต้องปฏิเสธการลงรายการย้อนหลังเข้างวดที่ปิดแล้ว
    //
    // ห้ามฮาร์ดโค้ดเลขงวดตรงนี้ — ณ จุดนี้ latestClosedPeriod() คือ '2026-01' (ยืนยันแล้วในข้อ 8/9
    // ข้างบน) จึงคำนวณงวดเป้าหมายแบบไดนามิกด้วย nextPeriodYm() เสมอ งวดที่คำนวณได้ (คาดว่าจะเป็น
    // 2026-02) จะไปกวาดเอาแถว stock_ledger ของ matA/matB ที่ยังหลงเหลืออยู่จริงเข้าไปปิดด้วยโดย
    // อัตโนมัติ (reopenMonthlyPeriod ข้อ 8 ลบแค่แถวสรุป ไม่ลบแถว ledger) — ดังนั้นเทสต์ชุดนี้จึง assert
    // เฉพาะพฤติกรรมของวัสดุทดสอบ TESTB05_POST/TESTB05_NEVERCLOSED เท่านั้น ไม่ assert จำนวนวัสดุที่ถูก
    // ปิดพร้อมกันในงวดนั้น
    // =====================================================================
    $closePeriod = nextPeriodYm(latestClosedPeriod());
    $nextOpenPeriod = nextPeriodYm($closePeriod);

    $matPost = makeSummaryTestMaterial($pdo, 'POST');
    check('11. สร้างวัสดุทดสอบ TESTB05_POST สำเร็จ', $matPost > 0);

    // 11a. รับเข้า 20 หน่วยที่ txn_date อยู่ในงวดที่กำลังจะปิด แล้วปิดงวดนั้น
    postLedger([
        'material_id' => $matPost, 'txn_type' => 'receive', 'qty_change' => '20',
        'ref_type' => 'test_b05', 'ref_id' => 21, 'txn_date' => "{$closePeriod}-15",
    ]);
    closeMonthlyPeriod($closePeriod);
    check('11. isPeriodClosed(' . $closePeriod . ') === true หลังปิดงวด', isPeriodClosed($closePeriod) === true);

    $rowsPost = monthlySummaryGet($closePeriod);
    $rowPost = null;
    foreach ($rowsPost as $r) { if ((int)$r['material_id'] === $matPost) $rowPost = $r; }
    check('11. monthlySummaryGet(' . $closePeriod . ') มีแถวของ TESTB05_POST', $rowPost !== null);
    check('11. closing_qty ของ TESTB05_POST = 20.000', $rowPost !== null && bccomp($rowPost['closing_qty'], '20', 3) === 0);

    // 11b. จับยอดก่อนพยายามลงรายการที่จะถูกปฏิเสธ — ใช้พิสูจน์ข้อ 13 ว่าไม่มีร่องรอยใด ๆ หลงเหลือ
    $balBefore13 = ledgerBalance($matPost);
    $qtyBefore13 = materialGet($matPost)['qty_on_hand'];

    // =====================================================================
    // ข้อ 12: พยายามลงรายการย้อนหลังเข้างวดที่เพิ่งปิดไป (ระบุ txn_date ชัดเจนอยู่ในงวดนั้น
    // ไม่ใช้ default เป็นวันนี้) ต้องถูกปฏิเสธด้วย InvalidArgumentException ข้อความมีคำว่า "ปิดไปแล้ว"
    // =====================================================================
    $threw12 = false; $exMsg12 = '';
    try {
        postLedger([
            'material_id' => $matPost, 'txn_type' => 'receive', 'qty_change' => '5',
            'ref_type' => 'test_b05', 'ref_id' => 22, 'txn_date' => "{$closePeriod}-20",
        ]);
    } catch (InvalidArgumentException $e) { $threw12 = true; $exMsg12 = $e->getMessage(); }
    check('12. ลงรายการย้อนหลังเข้างวด ' . $closePeriod . ' ที่ปิดแล้ว ถูกปฏิเสธด้วย InvalidArgumentException', $threw12);
    check('12. ข้อความมีคำว่า "ปิดไปแล้ว"', strpos($exMsg12, 'ปิดไปแล้ว') !== false);
    echo "    -> ข้อความจริง: {$exMsg12}\n";

    // =====================================================================
    // ข้อ 13: การถูกปฏิเสธในข้อ 12 ต้องไม่ทิ้งร่องรอยใด ๆ เลย — ledgerBalance() และ
    // materials.qty_on_hand ต้องเท่ากับก่อนพยายามลงรายการเป๊ะ (แม้การเช็คจะเกิดก่อนเปิด transaction
    // ก็ตาม)
    // =====================================================================
    $balAfter13 = ledgerBalance($matPost);
    $qtyAfter13 = materialGet($matPost)['qty_on_hand'];
    check('13. ledgerBalance(TESTB05_POST) ไม่เปลี่ยนแปลงหลังถูกปฏิเสธ', bccomp($balBefore13, $balAfter13, 3) === 0);
    check('13. materials.qty_on_hand ของ TESTB05_POST ไม่เปลี่ยนแปลงหลังถูกปฏิเสธ',
        bccomp((string)$qtyBefore13, (string)$qtyAfter13, 3) === 0);
    echo "    -> ก่อน: balance={$balBefore13} qty_on_hand={$qtyBefore13} | หลัง: balance={$balAfter13} qty_on_hand={$qtyAfter13}\n";

    // =====================================================================
    // ข้อ 14: ลงรายการในงวดถัดไป (ยังไม่ปิด) ของวัสดุเดียวกัน ต้องสำเร็จตามปกติ — พิสูจน์ว่าการเช็ค
    // นี้ไม่กระทบเดือนที่เปิดอยู่
    // =====================================================================
    $ledgerIdPost14 = postLedger([
        'material_id' => $matPost, 'txn_type' => 'receive', 'qty_change' => '10',
        'ref_type' => 'test_b05', 'ref_id' => 23, 'txn_date' => "{$nextOpenPeriod}-05",
    ]);
    check('14. postLedger เข้างวด ' . $nextOpenPeriod . ' (ยังไม่ปิด) ของ TESTB05_POST สำเร็จ', $ledgerIdPost14 > 0);
    check('14. ledgerBalance(TESTB05_POST) เพิ่มขึ้น 10 หน่วยตามที่ลงรายการ',
        bccomp(ledgerBalance($matPost), bcadd($balAfter13, '10', 3), 3) === 0);

    // =====================================================================
    // ข้อ 15: วัสดุที่ไม่เคยถูกปิดงวดเลยสักครั้ง ลงรายการเข้างวดใดก็ได้ (แม้แต่งวดที่ปิดไปแล้วสำหรับ
    // วัสดุอื่น) ต้องสำเร็จตามปกติ — พิสูจน์ว่าเงื่อนไขกรองด้วย material_id จริง ไม่ได้บล็อกทั้งงวด
    // =====================================================================
    $matNever = makeSummaryTestMaterial($pdo, 'NEVERCLOSED');
    check('15. สร้างวัสดุทดสอบ TESTB05_NEVERCLOSED สำเร็จ', $matNever > 0);

    $ledgerIdNever15 = postLedger([
        'material_id' => $matNever, 'txn_type' => 'receive', 'qty_change' => '15',
        'ref_type' => 'test_b05', 'ref_id' => 24, 'txn_date' => "{$closePeriod}-10",
    ]);
    check('15. postLedger เข้างวด ' . $closePeriod . ' (ปิดแล้วสำหรับวัสดุอื่น) ของ TESTB05_NEVERCLOSED สำเร็จ',
        $ledgerIdNever15 > 0);
    check('15. ledgerBalance(TESTB05_NEVERCLOSED) = 15.000', bccomp(ledgerBalance($matNever), '15', 3) === 0);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว) —
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // เก็บ id วัสดุทดสอบไว้ตรวจซ้ำหลัง cleanup (brief กำหนดให้ตรวจว่า stock_monthly_summary ของวัสดุ
    // ทดสอบเท่ากับ 0 แถวหลังลบทิ้งหมดแล้ว)
    $matIdsCheck = [];
    if ($matA > 0) { $matIdsCheck[] = $matA; }
    if ($matB > 0) { $matIdsCheck[] = $matB; }
    if ($matPost > 0) { $matIdsCheck[] = $matPost; }
    if ($matNever > 0) { $matIdsCheck[] = $matNever; }

    cleanupSummaryTestData($pdo);

    $stmtChk = $pdo->prepare("SELECT COUNT(*) FROM materials WHERE code LIKE ?");
    $stmtChk->execute([CODE_PREFIX . '%']);
    $leftoverMaterials = (int)$stmtChk->fetchColumn();
    echo ($leftoverMaterials === 0 ? "PASS" : "FAIL")
        . " - cleanup: ไม่มีวัสดุทดสอบ (" . CODE_PREFIX . "*) เหลืออยู่ในตาราง materials\n";
    if ($leftoverMaterials !== 0) { $anyFail = true; }

    if ($matIdsCheck) {
        $in = implode(',', array_fill(0, count($matIdsCheck), '?'));
        $stmtChk2 = $pdo->prepare("SELECT COUNT(*) FROM stock_monthly_summary WHERE material_id IN ({$in})");
        $stmtChk2->execute($matIdsCheck);
        $leftoverSummary = (int)$stmtChk2->fetchColumn();
        echo ($leftoverSummary === 0 ? "PASS" : "FAIL")
            . " - cleanup: ไม่มีแถว stock_monthly_summary ของวัสดุทดสอบเหลืออยู่เลย (material_id ใน "
            . implode(',', $matIdsCheck) . ")\n";
        if ($leftoverSummary !== 0) { $anyFail = true; }
    }
}

exit($anyFail ? 1 : 0);
