<?php
// tools/verify_depreciation.php — verifies calculateAssetDepreciation()/assetDepreciationHistory()/
// assetBookValue() ใน src/modules/assets/depreciation.php ครอบคลุม 9 กรณีตาม
// .superpowers/sdd/C01-task2-brief.md
//
// หมายเหตุเรื่องวันที่ที่ใช้ทดสอบ: ระบบมีปีงบประมาณจริงแค่ 3 ปีในฐานข้อมูล dev นี้ —
// id=1 ปีงบ 2568 (ปิด, 2024-10-01 ถึง 2025-09-30), id=2 ปีงบ 2569 (เปิด/ปัจจุบัน, 2025-10-01 ถึง
// 2026-09-30), id=3 ปีงบ 2570 (เปิด, 2026-10-01 ถึง 2027-09-30) — calculateAssetDepreciation()
// บังคับว่าปีงบแรกที่คิดของครุภัณฑ์แต่ละชิ้นต้องเป็นปีงบที่ received_date ตกอยู่จริง สคริปต์นี้จึงตั้ง
// received_date ของครุภัณฑ์ทดสอบทุกชิ้นให้อยู่ในช่วงวันของ 3 ปีงบนี้เท่านั้น เช่น received_date =
// '2026-03-01' ตกอยู่ในปีงบ 2569 (id=2) พอดี แล้วปีถัดไปคือปีงบ 2570 (id=3)
//
// Run: /c/xampp/php/php.exe tools/verify_depreciation.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/assets/depreciation.php';
require_once __DIR__ . '/../src/modules/shared/fiscal_year.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE_PREFIX = '__deptest_';
const FY_2568 = 1; // ปิด
const FY_2569 = 2; // เปิด/ปัจจุบัน
const FY_2570 = 3; // เปิด

/**
 * ลบข้อมูลทดสอบทั้งหมด (ตาม asset_code ขึ้นต้น __deptest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ: asset_depreciation ก่อนเสมอ (FK ไปยัง assets) -> assets
 */
function cleanupDepreciationTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `assets` WHERE asset_code LIKE ?");
    $stmt->execute([CODE_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!$ids) {
        return;
    }
    $in = implode(',', array_fill(0, count($ids), '?'));

    $pdo->prepare("DELETE FROM `asset_depreciation` WHERE asset_id IN ({$in})")->execute($ids);
    $pdo->prepare("DELETE FROM `assets` WHERE id IN ({$in})")->execute($ids);
}

/**
 * สร้างครุภัณฑ์ทดสอบตรง ๆ ด้วย SQL (ไม่ผ่านฟอร์มของระบบเดิม เพื่อไม่พึ่งพาโมดูลอื่นในการตั้งค่าทดสอบ —
 * รูปแบบเดียวกับ tools/verify_monthly_summary.php และเพื่อนบ้านทุกไฟล์ในโปรเจกต์)
 */
function makeDepreciationTestAsset(
    PDO $pdo,
    string $suffix,
    string $price,
    string $salvageValue,
    int $lifeYears,
    string $receivedDate,
    string $status = 'ใช้งานได้'
): int {
    $stmt = $pdo->prepare(
        "INSERT INTO `assets`
            (asset_code, name, category, responsible_person, status, received_date, price, life_years, salvage_value)
         VALUES (?, ?, 'other', ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([
        CODE_PREFIX . $suffix,
        "ครุภัณฑ์ทดสอบค่าเสื่อมราคา {$suffix}",
        'ผู้ทดสอบระบบ',
        $status,
        $receivedDate,
        $price,
        $lifeYears,
        $salvageValue,
    ]);
    return (int)$pdo->lastInsertId();
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupDepreciationTestData($pdo);

$anyFail = false;
$assetIdsCheck = [];

try {
    // =====================================================================
    // ข้อ 1: life_years = 0 ไม่คิดค่าเสื่อม — throw InvalidArgumentException ข้อความมีคำว่า
    // "ไม่คิดค่าเสื่อม"
    // =====================================================================
    $assetZero = makeDepreciationTestAsset($pdo, 'zero', '50000.00', '0.00', 0, '2026-03-01');
    $assetIdsCheck[] = $assetZero;
    check('setup: สร้างครุภัณฑ์ทดสอบ life_years=0 สำเร็จ', $assetZero > 0);

    $threw1 = false; $exMsg1 = '';
    try {
        calculateAssetDepreciation($assetZero, FY_2569);
    } catch (InvalidArgumentException $e) { $threw1 = true; $exMsg1 = $e->getMessage(); }
    check('1. life_years=0 ถูกปฏิเสธด้วย InvalidArgumentException', $threw1);
    check('1. ข้อความมีคำว่า "ไม่คิดค่าเสื่อม"', strpos($exMsg1, 'ไม่คิดค่าเสื่อม') !== false);
    echo "    -> ข้อความจริง: {$exMsg1}\n";

    // =====================================================================
    // ข้อ 2: ปีแรกคิดตามสัดส่วนเดือนถูกต้อง — price=120000, salvage_value=0, life_years=5
    // (annual = 24000/ปี), received_date = 2026-03-01 (ปีงบ 2569 = id 2 พอดี)
    // เดือน มี.ค.(3) < 10 -> fyMonthIndex = 3+3 = 6, monthsRemaining = 12-6+1 = 7
    // depreciation_amount คาดว่า = 24000 * 7 / 12 = 14000.00 พอดี
    // =====================================================================
    $asset2 = makeDepreciationTestAsset($pdo, 'prorate', '120000.00', '0.00', 5, '2026-03-01');
    $assetIdsCheck[] = $asset2;
    check('setup: สร้างครุภัณฑ์ทดสอบข้อ 2/3 สำเร็จ', $asset2 > 0);

    $result2 = calculateAssetDepreciation($asset2, FY_2569);
    check('2. asset_id ตรงกัน', $result2['asset_id'] === $asset2);
    check('2. fiscal_year_id = 2 (ปีงบ 2569 ที่รับเข้า)', $result2['fiscal_year_id'] === FY_2569);
    check('2. opening_book_value = 120000.00 (= price)', bccomp($result2['opening_book_value'], '120000.00', 2) === 0);
    check('2. depreciation_amount = 14000.00 (สัดส่วน 7/12 เดือน)', bccomp($result2['depreciation_amount'], '14000.00', 2) === 0);
    check('2. closing_book_value = 106000.00', bccomp($result2['closing_book_value'], '106000.00', 2) === 0);
    echo "    -> {$result2['opening_book_value']} -> ค่าเสื่อม {$result2['depreciation_amount']} -> {$result2['closing_book_value']}\n";

    // =====================================================================
    // ข้อ 3: ปีถัดไปคิดเต็มปี — เรียกปีงบ 2570 (id 3) ถัดจากปีงบ 2569 (id 2) ที่คิดไปแล้วในข้อ 2
    // คาดว่า depreciation_amount = 24000.00 เต็ม, opening_book_value = closing ของปีก่อนหน้าพอดี
    // =====================================================================
    $result3 = calculateAssetDepreciation($asset2, FY_2570);
    check('3. fiscal_year_id = 3 (ปีงบ 2570 ถัดไป)', $result3['fiscal_year_id'] === FY_2570);
    check('3. opening_book_value = 106000.00 (= closing ของปีงบ 2569 พอดี)', bccomp($result3['opening_book_value'], '106000.00', 2) === 0);
    check('3. depreciation_amount = 24000.00 เต็มปี (ไม่สัดส่วนแล้ว)', bccomp($result3['depreciation_amount'], '24000.00', 2) === 0);
    check('3. closing_book_value = 82000.00', bccomp($result3['closing_book_value'], '82000.00', 2) === 0);
    echo "    -> {$result3['opening_book_value']} -> ค่าเสื่อม {$result3['depreciation_amount']} -> {$result3['closing_book_value']}\n";

    // =====================================================================
    // ข้อ 4: ไม่ต่ำกว่าราคาซาก — price=10000, salvage_value=1000, life_years=5 (annual = 1800/ปี)
    // ตั้งแถวปีงบก่อนหน้า (fiscal 2569) ด้วยมือให้ closing_book_value=1500.00 (ใกล้ salvage_value)
    // แล้วคิดปีถัดไป (fiscal 2570) — ปกติจะเป็น 1500-1800=-300 ต่ำกว่า salvage_value=1000
    // -> ต้องปรับให้ closing_book_value = salvage_value = 1000.00 เป๊ะ ไม่ต่ำกว่า
    // =====================================================================
    $asset4c = makeDepreciationTestAsset($pdo, 'floor', '10000.00', '1000.00', 5, '2025-10-15');
    $assetIdsCheck[] = $asset4c;
    check('setup: สร้างครุภัณฑ์ทดสอบข้อ 4 สำเร็จ', $asset4c > 0);

    $seedStmt = $pdo->prepare(
        "INSERT INTO asset_depreciation
            (asset_id, fiscal_year_id, opening_book_value, depreciation_amount, closing_book_value, calculated_at, calculated_by)
         VALUES (?, ?, '3300.00', '1800.00', '1500.00', NOW(), NULL)"
    );
    $seedStmt->execute([$asset4c, FY_2569]);

    $result4 = calculateAssetDepreciation($asset4c, FY_2570);
    check('4. opening_book_value = 1500.00 (closing ของปีก่อนหน้าที่ตั้งไว้)', bccomp($result4['opening_book_value'], '1500.00', 2) === 0);
    check('4. depreciation_amount ถูกปรับเหลือ 500.00 (ไม่ใช่ 1800.00 เต็มปี)', bccomp($result4['depreciation_amount'], '500.00', 2) === 0);
    check('4. closing_book_value = 1000.00 เท่ากับ salvage_value เป๊ะ ไม่ต่ำกว่า', bccomp($result4['closing_book_value'], '1000.00', 2) === 0);
    echo "    -> {$result4['opening_book_value']} -> ค่าเสื่อม {$result4['depreciation_amount']} -> {$result4['closing_book_value']} (salvage=1000.00)\n";

    // =====================================================================
    // ข้อ 5, 6, 8: ครุภัณฑ์ทดสอบใหม่ — ทดสอบปีงบข้ามลำดับถูกปฏิเสธ, คิดซ้ำถูกปฏิเสธ,
    // และ assetBookValue() ถูกต้องทั้งก่อนและหลังคิดค่าเสื่อม
    // received_date = 2026-03-01 -> ปีงบแรกที่คิดได้ต้องเป็นปีงบ 2569 (id 2) เท่านั้น
    // =====================================================================
    $asset5 = makeDepreciationTestAsset($pdo, 'sequence', '5000.00', '0.00', 5, '2026-03-01');
    $assetIdsCheck[] = $asset5;
    check('setup: สร้างครุภัณฑ์ทดสอบข้อ 5/6/8 สำเร็จ', $asset5 > 0);

    // ข้อ 8 (ก่อน): assetBookValue() ก่อนเคยคิดค่าเสื่อมเลยต้องเท่ากับ price พอดี
    check('8a. assetBookValue() ก่อนคิดค่าเสื่อมเลย = 5000.00 (= price)', bccomp(assetBookValue($asset5), '5000.00', 2) === 0);

    // ข้อ 5: เรียกด้วยปีงบที่ไม่ใช่ปีงบที่รับเข้า (2570 = id 3 แทนที่จะเป็น 2569 = id 2) ต้องถูกปฏิเสธ
    $threw5 = false; $exMsg5 = '';
    try {
        calculateAssetDepreciation($asset5, FY_2570);
    } catch (RuntimeException $e) { $threw5 = true; $exMsg5 = $e->getMessage(); }
    check('5. ปีงบข้ามลำดับ (2570 ทั้งที่รับเข้าปีงบ 2569) ถูกปฏิเสธด้วย RuntimeException', $threw5);
    check('5. ข้อความมีคำว่า "ต้องคิดค่าเสื่อมปีงบที่รับเข้า"', strpos($exMsg5, 'ต้องคิดค่าเสื่อมปีงบที่รับเข้า') !== false);
    echo "    -> ข้อความจริง: {$exMsg5}\n";

    // การถูกปฏิเสธข้อ 5 ต้องไม่มีร่องรอย — assetBookValue() ยังคงเท่ากับ price เหมือนเดิม
    check('5. หลังถูกปฏิเสธ assetBookValue() ยังคงเท่ากับ 5000.00 (ไม่มีร่องรอย)', bccomp(assetBookValue($asset5), '5000.00', 2) === 0);

    // คิดปีงบที่ถูกต้อง (2569 = id 2) สำเร็จ — annual = 1000.00/ปี, receivedMonth=3 -> monthsRemaining=7
    // depreciation_amount = 1000 * 7 / 12 = 583.33
    $result6 = calculateAssetDepreciation($asset5, FY_2569);
    check('6. คิดค่าเสื่อมปีงบที่รับเข้า (2569) สำเร็จ', $result6['fiscal_year_id'] === FY_2569);

    // ข้อ 8 (หลัง): assetBookValue() หลังคิดแล้วต้องเท่ากับ closing_book_value ล่าสุด
    check('8b. assetBookValue() หลังคิดค่าเสื่อมแล้ว = closing_book_value ล่าสุดพอดี',
        bccomp(assetBookValue($asset5), $result6['closing_book_value'], 2) === 0);

    // ข้อ 6: คิดซ้ำปีงบเดิม (2569) ที่คิดไปแล้ว ต้องถูกปฏิเสธ
    $threw6 = false; $exMsg6 = '';
    try {
        calculateAssetDepreciation($asset5, FY_2569);
    } catch (RuntimeException $e) { $threw6 = true; $exMsg6 = $e->getMessage(); }
    check('6. คิดซ้ำปีงบเดิม (2569) ถูกปฏิเสธด้วย RuntimeException', $threw6);
    check('6. ข้อความมีคำว่า "คิดซ้ำไม่ได้"', strpos($exMsg6, 'คิดซ้ำไม่ได้') !== false);
    echo "    -> ข้อความจริง: {$exMsg6}\n";

    // ยืนยันอีกครั้งว่าการถูกปฏิเสธในข้อ 6 ไม่ทิ้งร่องรอยใด ๆ — assetBookValue() ไม่เปลี่ยน
    check('6. หลังถูกปฏิเสธ assetBookValue() ยังคงเท่ากับ closing เดิม (ไม่มีร่องรอยซ้ำ)',
        bccomp(assetBookValue($asset5), $result6['closing_book_value'], 2) === 0);

    // ประวัติของครุภัณฑ์ชิ้นนี้ต้องมีแค่ 1 แถวเท่านั้น (ปีงบ 2569)
    $history5 = assetDepreciationHistory($asset5);
    check('8c. assetDepreciationHistory() มีแถวเดียว (ปีงบ 2569 เท่านั้น)', count($history5) === 1);
    check('8c. แถวในประวัติเรียงตาม fiscal_year_id และตรงกับผลคำนวณข้อ 6', (int)$history5[0]['fiscal_year_id'] === FY_2569);

    // =====================================================================
    // ข้อ 7: ครุภัณฑ์ที่จำหน่ายแล้วคิดค่าเสื่อมไม่ได้ — status='จำหน่าย'
    // =====================================================================
    $asset7 = makeDepreciationTestAsset($pdo, 'disposed', '8000.00', '0.00', 4, '2026-03-01', 'จำหน่าย');
    $assetIdsCheck[] = $asset7;
    check('setup: สร้างครุภัณฑ์ทดสอบข้อ 7 (จำหน่ายแล้ว) สำเร็จ', $asset7 > 0);

    $threw7 = false; $exMsg7 = '';
    try {
        calculateAssetDepreciation($asset7, FY_2569);
    } catch (InvalidArgumentException $e) { $threw7 = true; $exMsg7 = $e->getMessage(); }
    check('7. ครุภัณฑ์ที่จำหน่ายแล้ว ถูกปฏิเสธด้วย InvalidArgumentException', $threw7);
    check('7. ข้อความมีคำว่า "จำหน่ายไปแล้ว"', strpos($exMsg7, 'จำหน่ายไปแล้ว') !== false);
    echo "    -> ข้อความจริง: {$exMsg7}\n";

    // =====================================================================
    // ข้อ 9 (สำคัญที่สุด): zero-trace บนความล้มเหลวกลางทาง — คิดค่าเสื่อมปีงบที่รับเข้าสำเร็จ
    // ภายใน transaction ที่สคริปต์นี้เปิดเอง แล้วสั่ง rollBack ทันทีหลังคิดสำเร็จ ต้องไม่เหลือแม้แต่
    // แถวเดียวใน asset_depreciation ของครุภัณฑ์ทดสอบนั้น
    // =====================================================================
    $asset9 = makeDepreciationTestAsset($pdo, 'rollback', '8000.00', '0.00', 4, '2026-03-01');
    $assetIdsCheck[] = $asset9;
    check('setup: สร้างครุภัณฑ์ทดสอบข้อ 9 สำเร็จ', $asset9 > 0);

    $pdo->beginTransaction();
    $result9 = calculateAssetDepreciation($asset9, FY_2569);
    check('9. calculateAssetDepreciation() ภายใน transaction ของผู้เรียก สำเร็จก่อน rollback',
        $result9['fiscal_year_id'] === FY_2569);
    $pdo->rollBack();

    $cnt9 = $pdo->prepare("SELECT COUNT(*) FROM asset_depreciation WHERE asset_id = ?");
    $cnt9->execute([$asset9]);
    check('9. หลัง rollback ไม่มีแถวของครุภัณฑ์ทดสอบนี้เหลืออยู่เลยแม้แต่แถวเดียว',
        (int)$cnt9->fetchColumn() === 0);
    check('9. assetBookValue() หลัง rollback กลับไปเท่ากับ price (= 8000.00) เหมือนไม่เคยคิดเลย',
        bccomp(assetBookValue($asset9), '8000.00', 2) === 0);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว) —
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    cleanupDepreciationTestData($pdo);

    $stmtChk = $pdo->prepare("SELECT COUNT(*) FROM assets WHERE asset_code LIKE ?");
    $stmtChk->execute([CODE_PREFIX . '%']);
    $leftoverAssets = (int)$stmtChk->fetchColumn();
    echo ($leftoverAssets === 0 ? "PASS" : "FAIL")
        . " - cleanup: ไม่มีครุภัณฑ์ทดสอบ (" . CODE_PREFIX . "*) เหลืออยู่ในตาราง assets\n";
    if ($leftoverAssets !== 0) { $anyFail = true; }

    if ($assetIdsCheck) {
        $in = implode(',', array_fill(0, count($assetIdsCheck), '?'));
        $stmtChk2 = $pdo->prepare("SELECT COUNT(*) FROM asset_depreciation WHERE asset_id IN ({$in})");
        $stmtChk2->execute($assetIdsCheck);
        $leftoverDep = (int)$stmtChk2->fetchColumn();
        echo ($leftoverDep === 0 ? "PASS" : "FAIL")
            . " - cleanup: ไม่มีแถว asset_depreciation ของครุภัณฑ์ทดสอบเหลืออยู่เลย (asset_id ใน "
            . implode(',', $assetIdsCheck) . ")\n";
        if ($leftoverDep !== 0) { $anyFail = true; }
    }
}

exit($anyFail ? 1 : 0);
