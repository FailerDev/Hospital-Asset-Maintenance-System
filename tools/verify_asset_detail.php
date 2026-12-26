<?php
// tools/verify_asset_detail.php — verifies updateAssetExtendedInfo()/assetRepairCostSummary()/
// assetGetFull() ใน src/modules/assets/detail.php
// ครอบคลุม 11 กรณีตาม .superpowers/sdd/C04-task1-brief.md
//
// repairs เป็นตารางจริงของระบบแจ้งซ่อมเดิม (มีข้อมูลจริงหลายพันแถว) — แถวทดสอบในตารางนี้ผูกกับ
// asset_id ของครุภัณฑ์ทดสอบ (asset_code prefix __dtltest_) เท่านั้น ไม่มีคอลัมน์ prefix ของตัวเอง
// ต้องลบแถว repairs ทดสอบก่อนลบ assets ทดสอบเสมอ (fk_repairs_asset เป็น ON DELETE SET NULL —
// ถ้าลบ assets ก่อน แถว repairs ทดสอบจะกลายเป็น asset_id=NULL และหลุดจากการ cleanup ต่อไป)
//
// Run: /c/xampp/php/php.exe tools/verify_asset_detail.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/assets/detail.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const ASSET_CODE_PREFIX = '__dtltest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (asset_code ขึ้นต้น __dtltest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ: repairs ก่อนเสมอ (ผูกกับ asset_id ของครุภัณฑ์ทดสอบ) แล้วค่อยลบ assets เอง —
 * fk_repairs_asset เป็น ON DELETE SET NULL ไม่ใช่ CASCADE ถ้าลบ assets ก่อนแถว repairs ทดสอบจะ
 * เหลือค้างเป็น asset_id=NULL หลุดจากการ cleanup รอบถัดไปได้
 */
function cleanupAssetDetailTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `assets` WHERE asset_code LIKE ?");
    $stmt->execute([ASSET_CODE_PREFIX . '%']);
    $assetIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if ($assetIds) {
        $in = implode(',', array_fill(0, count($assetIds), '?'));
        $pdo->prepare("DELETE FROM `repairs` WHERE asset_id IN ({$in})")->execute($assetIds);
        $pdo->prepare("DELETE FROM `assets` WHERE id IN ({$in})")->execute($assetIds);
    }
}

/** สร้างครุภัณฑ์ทดสอบตรงด้วย SQL คืน id */
function makeDetailTestAsset(PDO $pdo, string $suffix, string $status = 'ใช้งานได้'): int {
    $stmt = $pdo->prepare(
        "INSERT INTO `assets` (asset_code, name, location, responsible_person, status, price, category, received_date, quantity, notes)
         VALUES (?, ?, 'ห้องทดสอบ ชั้น 1', 'นายทดสอบ ระบบ', ?, 12345.00, 'computer', '2024-01-15', 2, 'หมายเหตุทดสอบ')"
    );
    $stmt->execute([ASSET_CODE_PREFIX . $suffix, "ครุภัณฑ์ทดสอบรายละเอียด {$suffix}", $status]);
    return (int)$pdo->lastInsertId();
}

/** อ่านค่าคอลัมน์เดิมของระบบแจ้งซ่อม (ที่ห้ามแตะ) */
function oldColumnsSnapshot(PDO $pdo, int $assetId): array {
    $stmt = $pdo->prepare(
        "SELECT name, location, status, price, category, received_date, quantity, notes, department_id
         FROM `assets` WHERE id = ?"
    );
    $stmt->execute([$assetId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/** อ่านค่าคอลัมน์ขยาย (ที่ C01 เพิ่ม) ทั้งหมดของครุภัณฑ์ */
function extendedColumnsSnapshot(PDO $pdo, int $assetId): array {
    $stmt = $pdo->prepare(
        "SELECT category_id, life_years, salvage_value, depreciation_method, funding_source_id,
                acquisition_type, brand, model, serial_number, warranty_expiry
         FROM `assets` WHERE id = ?"
    );
    $stmt->execute([$assetId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/** สร้างแถว repairs ทดสอบตรงด้วย SQL (ไม่ผ่านโมดูลแจ้งซ่อมเดิม) ผูกกับ asset_id ที่ระบุ */
function makeDetailTestRepair(PDO $pdo, int $assetId, string $status, string $cost, string $createdAt): int {
    $stmt = $pdo->prepare(
        "INSERT INTO `repairs`
            (asset_id, staff_name, repair_location, model, asset_category_label, serial_number,
             problem_description, status, estimated_cost, created_at)
         VALUES (?, 'นายทดสอบ แจ้งซ่อม', 'ห้องทดสอบ ชั้น 1', 'รุ่นทดสอบ', 'ครุภัณฑ์คอมพิวเตอร์', 'SN-DTLTEST',
                 'ทดสอบต้นทุนซ่อมสะสม', ?, ?, ?)"
    );
    $stmt->execute([$assetId, $status, $cost, $createdAt]);
    return (int)$pdo->lastInsertId();
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupAssetDetailTestData($pdo);

$anyFail = false;

try {
    $categoryRow = $pdo->query("SELECT id, name_th FROM `asset_categories` WHERE is_active = 1 ORDER BY sort_order LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('setup: มีหมวดครุภัณฑ์ active อย่างน้อย 1 แถว', $categoryRow !== false);
    $realCategoryId = (int)$categoryRow['id'];

    $fundingRow = $pdo->query("SELECT id, name_th FROM `funding_sources` WHERE is_active = 1 ORDER BY sort_order LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('setup: มีแหล่งเงิน active อย่างน้อย 1 แถว', $fundingRow !== false);
    $realFundingId = (int)$fundingRow['id'];

    $deptRow = $pdo->query("SELECT id, name FROM `departments` ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('setup: มีหน่วยงานอย่างน้อย 1 แถว', $deptRow !== false);
    $realDeptId = (int)$deptRow['id'];

    $bogusId = 999999999;

    // =====================================================================
    // ข้อ 1: updateAssetExtendedInfo() แก้ไขสำเร็จครบทุกฟิลด์
    // =====================================================================
    $assetA = makeDetailTestAsset($pdo, 'A');
    $oldColsBeforeA = oldColumnsSnapshot($pdo, $assetA); // ใช้ซ้ำในข้อ 8

    $data1 = [
        'category_id'         => $realCategoryId,
        'life_years'           => 5,
        'salvage_value'        => '1234.56',
        'depreciation_method'  => 'straight_line',
        'funding_source_id'    => $realFundingId,
        'acquisition_type'     => 'ซื้อ',
        'brand'                => 'ยี่ห้อทดสอบ',
        'model'                => 'รุ่นทดสอบ X',
        'serial_number'        => 'SN-TEST-001',
        'warranty_expiry'      => '2027-12-31',
    ];
    updateAssetExtendedInfo($assetA, $data1);

    $extA = extendedColumnsSnapshot($pdo, $assetA);
    check('1. category_id ถูกบันทึกตรงกับที่ส่งเข้าไป', (int)$extA['category_id'] === $realCategoryId);
    check('1. life_years ถูกบันทึกตรงกับที่ส่งเข้าไป', (int)$extA['life_years'] === 5);
    check('1. salvage_value ถูกบันทึกตรงกับที่ส่งเข้าไป', $extA['salvage_value'] === '1234.56');
    check('1. depreciation_method ถูกบันทึกตรงกับที่ส่งเข้าไป', $extA['depreciation_method'] === 'straight_line');
    check('1. funding_source_id ถูกบันทึกตรงกับที่ส่งเข้าไป', (int)$extA['funding_source_id'] === $realFundingId);
    check('1. acquisition_type ถูกบันทึกตรงกับที่ส่งเข้าไป', $extA['acquisition_type'] === 'ซื้อ');
    check('1. brand ถูกบันทึกตรงกับที่ส่งเข้าไป', $extA['brand'] === 'ยี่ห้อทดสอบ');
    check('1. model ถูกบันทึกตรงกับที่ส่งเข้าไป', $extA['model'] === 'รุ่นทดสอบ X');
    check('1. serial_number ถูกบันทึกตรงกับที่ส่งเข้าไป', $extA['serial_number'] === 'SN-TEST-001');
    check('1. warranty_expiry ถูกบันทึกตรงกับที่ส่งเข้าไป', $extA['warranty_expiry'] === '2027-12-31');

    // =====================================================================
    // ข้อ 8: ยืนยันว่าไม่แตะคอลัมน์เดิม — name/location/status/price/category(enum เดิม) ฯลฯ
    // ก่อน/หลังเรียกสำเร็จ (การเรียกในข้อ 1) ต้องเหมือนกันเป๊ะทุกตัวอักษร
    // =====================================================================
    $oldColsAfterA = oldColumnsSnapshot($pdo, $assetA);
    check('8. คอลัมน์เดิมของระบบแจ้งซ่อมเหมือนเดิมเป๊ะทุกตัวหลังแก้ไขสำเร็จ', $oldColsBeforeA === $oldColsAfterA);

    // =====================================================================
    // ข้อ 2: category_id ที่ไม่มีจริง → InvalidArgumentException "ไม่พบหมวดครุภัณฑ์"
    // =====================================================================
    $assetB = makeDetailTestAsset($pdo, 'B');
    $threw2 = false; $msg2 = '';
    try {
        updateAssetExtendedInfo($assetB, ['category_id' => $bogusId]);
    } catch (InvalidArgumentException $e) {
        $threw2 = true; $msg2 = $e->getMessage();
    }
    check('2. category_id ที่ไม่มีจริง throw InvalidArgumentException', $threw2);
    check('2. ข้อความ exception มีคำว่า "ไม่พบหมวดครุภัณฑ์"', strpos($msg2, 'ไม่พบหมวดครุภัณฑ์') !== false);
    echo "    -> ข้อความจริง: {$msg2}\n";

    // =====================================================================
    // ข้อ 3: funding_source_id ที่ไม่มีจริง → InvalidArgumentException "ไม่พบแหล่งเงิน"
    // =====================================================================
    $threw3 = false; $msg3 = '';
    try {
        updateAssetExtendedInfo($assetB, ['funding_source_id' => $bogusId]);
    } catch (InvalidArgumentException $e) {
        $threw3 = true; $msg3 = $e->getMessage();
    }
    check('3. funding_source_id ที่ไม่มีจริง throw InvalidArgumentException', $threw3);
    check('3. ข้อความ exception มีคำว่า "ไม่พบแหล่งเงิน"', strpos($msg3, 'ไม่พบแหล่งเงิน') !== false);
    echo "    -> ข้อความจริง: {$msg3}\n";

    // =====================================================================
    // ข้อ 4: life_years ติดลบ → InvalidArgumentException
    // =====================================================================
    $threw4 = false;
    try {
        updateAssetExtendedInfo($assetB, ['life_years' => -1]);
    } catch (InvalidArgumentException $e) {
        $threw4 = true;
    }
    check('4. life_years ติดลบ throw InvalidArgumentException', $threw4);

    // =====================================================================
    // ข้อ 5: salvage_value ที่ไม่ใช่ตัวเลข → InvalidArgumentException
    // =====================================================================
    $threw5 = false;
    try {
        updateAssetExtendedInfo($assetB, ['salvage_value' => 'ไม่ใช่ตัวเลข']);
    } catch (InvalidArgumentException $e) {
        $threw5 = true;
    }
    check('5. salvage_value ที่ไม่ใช่ตัวเลข throw InvalidArgumentException', $threw5);

    // =====================================================================
    // ข้อ 6: warranty_expiry รูปแบบวันที่ผิด → InvalidArgumentException
    // =====================================================================
    $threw6 = false;
    try {
        updateAssetExtendedInfo($assetB, ['warranty_expiry' => 'ไม่ใช่วันที่แน่นอน!!']);
    } catch (InvalidArgumentException $e) {
        $threw6 = true;
    }
    check('6. warranty_expiry รูปแบบวันที่ผิด throw InvalidArgumentException', $threw6);

    // =====================================================================
    // ข้อ 7: ครุภัณฑ์ status='จำหน่าย' → InvalidArgumentException "จำหน่ายไปแล้ว"
    // → ไม่มีคอลัมน์ใดถูกแก้ไข (ก่อน/หลังเหมือนเดิมเป๊ะ)
    // =====================================================================
    $assetC = makeDetailTestAsset($pdo, 'C', 'จำหน่าย');
    $extBeforeC = extendedColumnsSnapshot($pdo, $assetC);

    $threw7 = false; $msg7 = '';
    try {
        updateAssetExtendedInfo($assetC, $data1);
    } catch (InvalidArgumentException $e) {
        $threw7 = true; $msg7 = $e->getMessage();
    }
    check('7. ครุภัณฑ์ status=จำหน่าย throw InvalidArgumentException', $threw7);
    check('7. ข้อความ exception มีคำว่า "จำหน่ายไปแล้ว"', strpos($msg7, 'จำหน่ายไปแล้ว') !== false);
    echo "    -> ข้อความจริง: {$msg7}\n";

    $extAfterC = extendedColumnsSnapshot($pdo, $assetC);
    check('7. ไม่มีคอลัมน์ขยายใดถูกแก้ไขเลย (ก่อน/หลังเหมือนเดิมเป๊ะ)', $extBeforeC === $extAfterC);

    // =====================================================================
    // ข้อ 9: assetRepairCostSummary() นับรวมเฉพาะงานที่ status='ซ่อมเสร็จ'
    // =====================================================================
    $assetD = makeDetailTestAsset($pdo, 'D');
    makeDetailTestRepair($pdo, $assetD, 'ซ่อมเสร็จ', '1500.00', '2025-01-10 09:00:00');
    makeDetailTestRepair($pdo, $assetD, 'ซ่อมเสร็จ', '2500.00', '2025-02-15 09:00:00');
    makeDetailTestRepair($pdo, $assetD, 'กำลังซ่อม', '999.00', '2025-03-20 09:00:00');

    $summary9 = assetRepairCostSummary($assetD);
    check('9. completed_count = 2', $summary9['completed_count'] === 2);
    check('9. completed_total_cost = 4000.00', $summary9['completed_total_cost'] === '4000.00');
    check('9. pending_count = 1', $summary9['pending_count'] === 1);
    check('9. repairs มี 3 แถวรวมกัน (ครบทุกสถานะในลิสต์)', count($summary9['repairs']) === 3);

    // =====================================================================
    // ข้อ 10: assetGetFull() join ชื่อหมวด/แหล่งเงิน/หน่วยงานถูกต้อง
    // =====================================================================
    $assetE = makeDetailTestAsset($pdo, 'E');
    $updDept = $pdo->prepare("UPDATE `assets` SET department_id = ? WHERE id = ?");
    $updDept->execute([$realDeptId, $assetE]);
    updateAssetExtendedInfo($assetE, [
        'category_id'      => $realCategoryId,
        'funding_source_id' => $realFundingId,
    ]);

    $full10 = assetGetFull($assetE);
    check('10. assetGetFull คืนแถวไม่ null', $full10 !== null);
    check('10. category_name ตรงกับชื่อจริงในตาราง asset_categories', $full10['category_name'] === $categoryRow['name_th']);
    check('10. funding_source_name ตรงกับชื่อจริงในตาราง funding_sources', $full10['funding_source_name'] === $fundingRow['name_th']);
    check('10. department_name ตรงกับชื่อจริงในตาราง departments', $full10['department_name'] === $deptRow['name']);

    // =====================================================================
    // ข้อ 11: assetGetFull() คืน null สำหรับ id ที่ไม่มีจริง
    // =====================================================================
    check('11. assetGetFull() คืน null สำหรับ id ที่ไม่มีจริง', assetGetFull($bogusId) === null);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    cleanupAssetDetailTestData($pdo);

    try {
        $leftoverAssets = (int)$pdo->query(
            "SELECT COUNT(*) FROM `assets` WHERE asset_code LIKE '" . ASSET_CODE_PREFIX . "%'"
        )->fetchColumn();
        check('cleanup: ไม่เหลือครุภัณฑ์ทดสอบ (__dtltest_%) แม้แต่แถวเดียว', $leftoverAssets === 0);

        $leftoverRepairs = (int)$pdo->query(
            "SELECT COUNT(*) FROM `repairs` WHERE serial_number = 'SN-DTLTEST'"
        )->fetchColumn();
        check('cleanup: ไม่เหลือแถว repairs ทดสอบ (serial_number=SN-DTLTEST) แม้แต่แถวเดียว', $leftoverRepairs === 0);
    } catch (VerifyCheckFailed $e) {
        $anyFail = true;
    }
}

exit($anyFail ? 1 : 0);
