<?php
// tools/verify_monthly_report.php — ทดสอบ monthlySummaryWithValue() ใน
// src/modules/inventory/monthly_summary.php (H01 Task 1)
//
// ครอบคลุม 7 กรณีตามแผน Doc/superpowers/plans/2026-09-19-H01-monthly-report.md Task 1 Step 2:
//   1. งวดยังไม่ปิด (closed=false) — received_value คำนวณถูกต้องจาก receiveStock() จริง
//   2. issued_value เป็นค่าบวกเสมอแม้ qty_change ของ issue เป็นค่าลบใน stock_ledger
//   3. total_received_value/total_issued_value รวมตรงกับผลรวมของทุกแถวใน rows
//   4. วัสดุที่ไม่มีความเคลื่อนไหวในเดือนนี้ (แต่มี opening_qty ยกมา) -> value เป็น 0.00 ไม่ error
//   5. รูปแบบงวดผิด -> throw InvalidArgumentException
//   6. material_code/material_name ตรงกับวัสดุจริง (join สำเร็จ)
//   7. closed=true บนงวดที่ไม่เคยปิดจริง -> ไม่ error, rows ว่าง, total ทั้งสองเป็น '0.00'
//
// ไม่เรียก closeMonthlyPeriod() จริงเลยในสคริปต์นี้ (กฎเรียงลำดับเดือนซับซ้อน กระทบข้อมูลจริงถ้าทำผิด
// ลำดับ) — กรณีที่ 4 ต้องการวัสดุที่มี opening_qty ยกมาจากงวดก่อนหน้าโดยไม่มีความเคลื่อนไหวในงวดที่
// ทดสอบ จึงจำลองด้วยการ INSERT ตรงเข้า stock_monthly_summary สำหรับ "งวดก่อนหน้า" เท่านั้น (ไม่ใช่งวด
// ที่ใช้ทดสอบจริง) แทนการเรียก closeMonthlyPeriod() — งวดที่ใช้ทดสอบจริงยังคง "ไม่เคยปิด" เสมอ
//
// รับเข้าจริงผ่าน receiveStock() (ยืนยันชื่อฟังก์ชันจาก src/modules/inventory/receiving.php แล้ว)
// ส่วนเบิกจ่ายใช้ postLedger() ตรง ๆ ด้วย txn_type='issue' (ยืนยันแล้วว่าเบิกจ่ายจริงผ่าน
// createRequisition()+decideRequisition()+issueRequisition() เป็นขั้นตอนหลายชั้น ซับซ้อนเกินไปสำหรับ
// แค่ทดสอบมูลค่า — monthlySummaryWithValue() อ่านจาก stock_ledger ตรง ๆ ไม่สนใจว่าธุรกรรมมาจาก
// workflow ไหน)
//
// Run: /c/xampp/php/php.exe tools/verify_monthly_report.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/inventory/monthly_summary.php';
require_once __DIR__ . '/../src/modules/inventory/materials.php';
require_once __DIR__ . '/../src/modules/inventory/receiving.php';
require_once __DIR__ . '/../src/modules/shared/fiscal_year.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE_PREFIX = '__test_mrpt_';
const RECEIPT_NOTE_MARKER = '__test_mrpt_receipt_marker__';

// งวดที่ใช้ทดสอบจริง (ไม่เคยปิด ตลอดทั้งสคริปต์) และงวดก่อนหน้า (ใช้จำลอง opening_qty ยกมาเท่านั้น
// ผ่าน INSERT ตรง ไม่เรียก closeMonthlyPeriod())
const TEST_PERIOD = '2026-04';
const PREV_PERIOD = '2026-03';

/**
 * ลบข้อมูลทดสอบทั้งหมด (ตาม code ขึ้นต้น CODE_PREFIX) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับ: stock_receipt_items/stock_receipts (marker เฉพาะ) -> material_lots -> stock_monthly_summary
 * -> stock_ledger -> materials (materials มี FK RESTRICT จาก material_lots/stock_monthly_summary/
 * stock_receipt_items ต้องลบก่อนเสมอ)
 */
function cleanupTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `materials` WHERE code LIKE ?");
    $stmt->execute([CODE_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $pdo->prepare("DELETE FROM `stock_receipt_items` WHERE receipt_id IN (SELECT id FROM (SELECT id FROM `stock_receipts` WHERE note = ?) t)")
        ->execute([RECEIPT_NOTE_MARKER]);
    $pdo->prepare("DELETE FROM `stock_receipts` WHERE note = ?")->execute([RECEIPT_NOTE_MARKER]);

    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM `stock_receipt_items` WHERE material_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `material_lots` WHERE material_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `stock_monthly_summary` WHERE material_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `stock_ledger` WHERE material_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `materials` WHERE id IN ({$in})")->execute($ids);
    }
}

/** สร้างวัสดุทดสอบตรง ๆ ด้วย SQL (รูปแบบเดียวกับ tools/verify_monthly_summary.php) */
function makeTestMaterial(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare("INSERT INTO `materials` (code, name) VALUES (?, ?)");
    $stmt->execute([CODE_PREFIX . $suffix, "วัสดุทดสอบรายงานรายเดือน {$suffix}"]);
    return (int)$pdo->lastInsertId();
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupTestData($pdo);

$anyFail = false;
$matRecv = 0;
$matIssue = 0;
$matDormant = 0;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    // =====================================================================
    // ข้อ 1: งวดยังไม่ปิด (closed=false) — รับเข้าจริงผ่าน receiveStock() 2 หน่วย @ 100 บาท/หน่วย
    // -> received_value ของแถวนี้ต้อง = 200.00 พอดี
    // =====================================================================
    $matRecv = makeTestMaterial($pdo, 'recv');
    check('setup: สร้างวัสดุทดสอบ recv สำเร็จ', $matRecv > 0);

    $receiptId1 = receiveStock(
        ['receipt_date' => TEST_PERIOD . '-05', 'note' => RECEIPT_NOTE_MARKER],
        [['material_id' => $matRecv, 'qty' => '2', 'unit_cost' => '100']]
    );
    check('setup: receiveStock() คืน receipt id > 0', $receiptId1 > 0);

    $summary1 = monthlySummaryWithValue(TEST_PERIOD, false);
    $row1 = null;
    foreach ($summary1['rows'] as $r) { if ((int)$r['material_id'] === $matRecv) $row1 = $r; }
    check('1. monthlySummaryWithValue(closed=false) มีแถวของวัสดุ recv', $row1 !== null);
    check('1. received_value = 200.00 พอดี (2 หน่วย x 100 บาท)',
        $row1 !== null && bccomp($row1['received_value'], '200.00', 2) === 0);
    echo "    -> received_value={$row1['received_value']}\n";

    // =====================================================================
    // ข้อ 2: issued_value ต้องเป็นค่าบวกเสมอ แม้ qty_change ของ issue เป็นค่าลบใน stock_ledger
    // รับเข้าก่อน 10 หน่วย @ 20 บาท แล้วเบิกออก 4 หน่วย @ 20 บาท (ผ่าน postLedger ตรง ๆ ตามที่แผน
    // อนุญาต) -> issued_value ต้อง = 80.00 (ค่าบวก) แม้ qty_change ในฐานข้อมูลเป็น -4
    // =====================================================================
    $matIssue = makeTestMaterial($pdo, 'issue');
    check('setup: สร้างวัสดุทดสอบ issue สำเร็จ', $matIssue > 0);

    $receiptId2 = receiveStock(
        ['receipt_date' => TEST_PERIOD . '-03', 'note' => RECEIPT_NOTE_MARKER],
        [['material_id' => $matIssue, 'qty' => '10', 'unit_cost' => '20']]
    );
    check('setup: receiveStock() ของวัสดุ issue คืน receipt id > 0', $receiptId2 > 0);

    $issueLedgerId = postLedger([
        'material_id' => $matIssue, 'txn_type' => 'issue', 'qty_change' => '-4',
        'unit_cost' => '20', 'ref_type' => 'test_h01', 'ref_id' => 1,
        'txn_date' => TEST_PERIOD . '-10',
    ]);
    check('setup: postLedger(issue) สำเร็จ', $issueLedgerId > 0);

    $rawQtyChange = $pdo->query(
        "SELECT qty_change FROM stock_ledger WHERE id = " . (int)$issueLedgerId
    )->fetchColumn();
    check('2. qty_change ของ issue ที่เก็บจริงใน stock_ledger เป็นค่าลบ (-4.000)',
        bccomp((string)$rawQtyChange, '-4', 3) === 0);

    $summary2 = monthlySummaryWithValue(TEST_PERIOD, false);
    $row2 = null;
    foreach ($summary2['rows'] as $r) { if ((int)$r['material_id'] === $matIssue) $row2 = $r; }
    check('2. monthlySummaryWithValue(closed=false) มีแถวของวัสดุ issue', $row2 !== null);
    check('2. issued_value = 80.00 (ค่าบวก แม้ qty_change ในฐานข้อมูลติดลบ)',
        $row2 !== null && bccomp($row2['issued_value'], '80.00', 2) === 0);
    check('2. issued_value ไม่ติดลบ (ตรวจซ้ำด้วย bccomp >= 0)',
        $row2 !== null && bccomp($row2['issued_value'], '0', 2) >= 0);
    echo "    -> issued_value={$row2['issued_value']}\n";

    // =====================================================================
    // ข้อ 4: วัสดุที่ไม่มีความเคลื่อนไหวเลยในงวดทดสอบ แต่ปรากฏใน monthlySummaryPreview() เพราะมี
    // opening_qty ยกมาจากงวดก่อนหน้า (จำลองด้วย INSERT ตรงเข้า stock_monthly_summary ของ PREV_PERIOD
    // เท่านั้น — ไม่เรียก closeMonthlyPeriod() และไม่แตะงวดทดสอบจริง TEST_PERIOD เลย)
    // -> received_value/issued_value ต้องเป็น 0.00 ไม่ error
    // =====================================================================
    $matDormant = makeTestMaterial($pdo, 'dormant');
    check('setup: สร้างวัสดุทดสอบ dormant สำเร็จ', $matDormant > 0);

    $insPrev = $pdo->prepare(
        "INSERT INTO `stock_monthly_summary`
            (period_ym, material_id, fiscal_year_id, opening_qty, received_qty,
             issued_qty, adjusted_qty, closing_qty, closed_at, closed_by)
         VALUES (?, ?, ?, '0.000', '0.000', '0.000', '0.000', '50.000', NOW(), NULL)"
    );
    $insPrev->execute([PREV_PERIOD, $matDormant, $fyId]);

    check('setup: PREV_PERIOD (' . PREV_PERIOD . ') ของวัสดุ dormant "ปิด" อยู่ (จำลอง)',
        isPeriodClosed(PREV_PERIOD));
    check('setup: TEST_PERIOD (' . TEST_PERIOD . ') ยังไม่เคยปิดจริง', !isPeriodClosed(TEST_PERIOD));

    $summary4 = monthlySummaryWithValue(TEST_PERIOD, false);
    $row4 = null;
    foreach ($summary4['rows'] as $r) { if ((int)$r['material_id'] === $matDormant) $row4 = $r; }
    check('4. วัสดุ dormant ปรากฏในผลลัพธ์เพราะมี opening_qty ยกมา', $row4 !== null);
    check('4. opening_qty ของ dormant = 50.000 (ยกมาจาก PREV_PERIOD)',
        $row4 !== null && bccomp($row4['opening_qty'], '50', 3) === 0);
    check('4. received_qty ของ dormant = 0 (ไม่มีความเคลื่อนไหวในงวดนี้)',
        $row4 !== null && bccomp($row4['received_qty'], '0', 3) === 0);
    check('4. received_value = 0.00 ไม่ error', $row4 !== null && bccomp($row4['received_value'], '0.00', 2) === 0);
    check('4. issued_value = 0.00 ไม่ error', $row4 !== null && bccomp($row4['issued_value'], '0.00', 2) === 0);

    // =====================================================================
    // ข้อ 3: total_received_value/total_issued_value รวมถูกต้องตรงกับผลรวมของทุกแถวใน rows
    // (ใช้ผลลัพธ์ล่าสุด summary4 ซึ่งตอนนี้มีครบทั้ง 3 วัสดุ: recv, issue, dormant)
    // =====================================================================
    $sumReceived = '0.00';
    $sumIssued   = '0.00';
    foreach ($summary4['rows'] as $r) {
        $sumReceived = bcadd($sumReceived, $r['received_value'], 2);
        $sumIssued   = bcadd($sumIssued, $r['issued_value'], 2);
    }
    check('3. total_received_value ตรงกับผลรวมของทุกแถวใน rows',
        bccomp($summary4['total_received_value'], $sumReceived, 2) === 0);
    check('3. total_issued_value ตรงกับผลรวมของทุกแถวใน rows',
        bccomp($summary4['total_issued_value'], $sumIssued, 2) === 0);
    echo "    -> total_received_value={$summary4['total_received_value']} (sum={$sumReceived}), "
        . "total_issued_value={$summary4['total_issued_value']} (sum={$sumIssued})\n";

    // ต้องมีอย่างน้อย 3 แถว (recv, issue, dormant) เพื่อให้ข้อ 3 มีความหมายจริง ไม่ใช่แค่ 0=0
    check('3. summary4 มีอย่างน้อย 3 แถว (พิสูจน์ว่าผลรวมไม่ใช่แค่กรณีว่าง)',
        count($summary4['rows']) >= 3);

    // =====================================================================
    // ข้อ 5: งวดที่รูปแบบไม่ถูกต้อง (ไม่ใช่ YYYY-MM) -> throw InvalidArgumentException
    // =====================================================================
    $threw5 = false; $exMsg5 = '';
    try {
        monthlySummaryWithValue('2026-13', false);
    } catch (InvalidArgumentException $e) { $threw5 = true; $exMsg5 = $e->getMessage(); }
    check('5. งวดรูปแบบผิด (2026-13) ถูกปฏิเสธด้วย InvalidArgumentException', $threw5);
    check('5. ข้อความมีคำว่า "รูปแบบงวดไม่ถูกต้อง"', strpos($exMsg5, 'รูปแบบงวดไม่ถูกต้อง') !== false);
    echo "    -> ข้อความจริง: {$exMsg5}\n";

    $threw5b = false;
    try {
        monthlySummaryWithValue('not-a-period', true);
    } catch (InvalidArgumentException $e) { $threw5b = true; }
    check('5. งวดรูปแบบผิด ("not-a-period") ถูกปฏิเสธด้วย InvalidArgumentException เช่นกัน (closed=true)', $threw5b);

    // =====================================================================
    // ข้อ 6: material_code/material_name ถูกต้องตรงกับวัสดุจริง (join สำเร็จ)
    // =====================================================================
    check('6. material_code ของแถว recv ตรงกับ code จริง',
        $row1 !== null && $row1['material_code'] === CODE_PREFIX . 'recv');
    check('6. material_name ของแถว recv ตรงกับ name จริง',
        $row1 !== null && $row1['material_name'] === 'วัสดุทดสอบรายงานรายเดือน recv');
    check('6. material_code ของแถว issue ตรงกับ code จริง',
        $row2 !== null && $row2['material_code'] === CODE_PREFIX . 'issue');
    check('6. material_name ของแถว issue ตรงกับ name จริง',
        $row2 !== null && $row2['material_name'] === 'วัสดุทดสอบรายงานรายเดือน issue');

    // =====================================================================
    // ข้อ 7: closed=true บนงวดที่ไม่เคยปิดจริง (TEST_PERIOD ไม่เคยเขียนลง stock_monthly_summary
    // เลยตลอดสคริปต์นี้ — มีแต่ PREV_PERIOD ที่ถูกจำลองไว้สำหรับข้อ 4 เท่านั้น) ต้องไม่ error
    // และคืน rows ว่าง + total ทั้งสองเป็น '0.00'
    // =====================================================================
    $closedRows = monthlySummaryGet(TEST_PERIOD);
    check('7. monthlySummaryGet(TEST_PERIOD) คืน array ว่าง (ไม่เคยปิดงวดนี้จริง)', $closedRows === []);

    $summary7 = monthlySummaryWithValue(TEST_PERIOD, true);
    check('7. monthlySummaryWithValue(closed=true) ไม่ throw และคืน rows ว่างเปล่า',
        is_array($summary7['rows']) && count($summary7['rows']) === 0);
    check('7. total_received_value = "0.00"', $summary7['total_received_value'] === '0.00');
    check('7. total_issued_value = "0.00"', $summary7['total_issued_value'] === '0.00');

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $matIdsCheck = [];
    if ($matRecv > 0) { $matIdsCheck[] = $matRecv; }
    if ($matIssue > 0) { $matIdsCheck[] = $matIssue; }
    if ($matDormant > 0) { $matIdsCheck[] = $matDormant; }

    cleanupTestData($pdo);

    $stmtChk = $pdo->prepare("SELECT COUNT(*) FROM materials WHERE code LIKE ?");
    $stmtChk->execute([CODE_PREFIX . '%']);
    $leftoverMaterials = (int)$stmtChk->fetchColumn();
    echo ($leftoverMaterials === 0 ? "PASS" : "FAIL")
        . " - cleanup: ไม่มีวัสดุทดสอบ (" . CODE_PREFIX . "*) เหลืออยู่ในตาราง materials\n";
    if ($leftoverMaterials !== 0) { $anyFail = true; }

    if ($matIdsCheck) {
        $in = implode(',', array_fill(0, count($matIdsCheck), '?'));

        $stmtChk2 = $pdo->prepare("SELECT COUNT(*) FROM stock_ledger WHERE material_id IN ({$in})");
        $stmtChk2->execute($matIdsCheck);
        $leftoverLedger = (int)$stmtChk2->fetchColumn();
        echo ($leftoverLedger === 0 ? "PASS" : "FAIL")
            . " - cleanup: ไม่มีแถว stock_ledger ของวัสดุทดสอบเหลืออยู่เลย\n";
        if ($leftoverLedger !== 0) { $anyFail = true; }

        $stmtChk3 = $pdo->prepare("SELECT COUNT(*) FROM material_lots WHERE material_id IN ({$in})");
        $stmtChk3->execute($matIdsCheck);
        $leftoverLots = (int)$stmtChk3->fetchColumn();
        echo ($leftoverLots === 0 ? "PASS" : "FAIL")
            . " - cleanup: ไม่มีแถว material_lots ของวัสดุทดสอบเหลืออยู่เลย\n";
        if ($leftoverLots !== 0) { $anyFail = true; }

        $stmtChk4 = $pdo->prepare("SELECT COUNT(*) FROM stock_monthly_summary WHERE material_id IN ({$in})");
        $stmtChk4->execute($matIdsCheck);
        $leftoverSummary = (int)$stmtChk4->fetchColumn();
        echo ($leftoverSummary === 0 ? "PASS" : "FAIL")
            . " - cleanup: ไม่มีแถว stock_monthly_summary ของวัสดุทดสอบเหลืออยู่เลย\n";
        if ($leftoverSummary !== 0) { $anyFail = true; }

        $stmtChk5 = $pdo->prepare("SELECT COUNT(*) FROM stock_receipt_items WHERE material_id IN ({$in})");
        $stmtChk5->execute($matIdsCheck);
        $leftoverItems = (int)$stmtChk5->fetchColumn();
        echo ($leftoverItems === 0 ? "PASS" : "FAIL")
            . " - cleanup: ไม่มีแถว stock_receipt_items ของวัสดุทดสอบเหลืออยู่เลย\n";
        if ($leftoverItems !== 0) { $anyFail = true; }
    }

    $stmtChk6 = $pdo->prepare("SELECT COUNT(*) FROM stock_receipts WHERE note = ?");
    $stmtChk6->execute([RECEIPT_NOTE_MARKER]);
    $leftoverReceipts = (int)$stmtChk6->fetchColumn();
    echo ($leftoverReceipts === 0 ? "PASS" : "FAIL")
        . " - cleanup: ไม่มีแถว stock_receipts ของการทดสอบนี้เหลืออยู่เลย\n";
    if ($leftoverReceipts !== 0) { $anyFail = true; }
}

exit($anyFail ? 1 : 0);
