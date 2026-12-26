<?php
// tools/verify_asset_count.php — verifies startAssetCount()/recordAssetCountResult()/
// finalizeAssetCount()/assetCountGet() ใน src/modules/assets/counts.php
// ครอบคลุม 13 กรณีตาม .superpowers/sdd/C02-task2-brief.md
//
// ต่างจาก tools/verify_stock_count.php ตรงที่การตรวจนับครุภัณฑ์ไม่มีการปรับยอดใด ๆ และไม่เรียก
// postLedger() เลย — เป็นแค่รายงานสถานภาพ (audit finding) เทียบกับทะเบียนเดิม ข้อ 13 จึงเป็นข้อ
// ที่สำคัญที่สุดของไฟล์นี้: ต้องพิสูจน์ว่าไม่มีจุดใดในโมดูล UPDATE ตาราง `assets` จริงเลย
//
// Run: /c/xampp/php/php.exe tools/verify_asset_count.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/assets/counts.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const ASSET_CODE_PREFIX = '__acnttest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (asset_code ขึ้นต้น __acnttest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ (เรียงแบบนี้เพื่อไม่ชน FOREIGN KEY):
 *   1. asset_counts ที่เกี่ยวข้อง (พา asset_count_items ไปด้วยผ่าน ON DELETE CASCADE) — ต้องลบ
 *      ก่อน assets เสมอ เพราะ fk_assetcountitem_asset เป็น ON DELETE RESTRICT
 *   2. assets ที่มี asset_code ขึ้นต้นด้วย prefix ทดสอบ
 */
function cleanupAssetCountTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `assets` WHERE asset_code LIKE ?");
    $stmt->execute([ASSET_CODE_PREFIX . '%']);
    $assetIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if ($assetIds) {
        $in = implode(',', array_fill(0, count($assetIds), '?'));

        $countIdStmt = $pdo->prepare("SELECT DISTINCT count_id FROM `asset_count_items` WHERE asset_id IN ({$in})");
        $countIdStmt->execute($assetIds);
        $countIds = $countIdStmt->fetchAll(PDO::FETCH_COLUMN);
        if ($countIds) {
            $inC = implode(',', array_fill(0, count($countIds), '?'));
            $pdo->prepare("DELETE FROM `asset_counts` WHERE id IN ({$inC})")->execute($countIds);
        }

        $pdo->prepare("DELETE FROM `assets` WHERE id IN ({$in})")->execute($assetIds);
    }
}

/** สร้างครุภัณฑ์ทดสอบตรงด้วย SQL คืน id */
function makeAssetCountTestAsset(PDO $pdo, string $suffix, string $location, ?int $deptId, string $responsiblePerson): int {
    $stmt = $pdo->prepare(
        "INSERT INTO `assets` (asset_code, name, location, department_id, responsible_person, status)
         VALUES (?, ?, ?, ?, ?, 'ใช้งานได้')"
    );
    $stmt->execute([ASSET_CODE_PREFIX . $suffix, "ครุภัณฑ์ทดสอบตรวจนับ {$suffix}", $location, $deptId, $responsiblePerson]);
    return (int)$pdo->lastInsertId();
}

/** อ่านค่า location/department_id/responsible_person/status ปัจจุบันของครุภัณฑ์ */
function assetSnapshot(PDO $pdo, int $assetId): array {
    $stmt = $pdo->prepare("SELECT location, department_id, responsible_person, status FROM `assets` WHERE id = ?");
    $stmt->execute([$assetId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/** หา item id ของแถว asset_count_items จาก count_id + asset_id */
function assetItemIdFor(PDO $pdo, int $countId, int $assetId): int {
    $stmt = $pdo->prepare("SELECT id FROM `asset_count_items` WHERE count_id = ? AND asset_id = ?");
    $stmt->execute([$countId, $assetId]);
    return (int)$stmt->fetchColumn();
}

function assetCountsRowCountFor(PDO $pdo, int $countId): int {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `asset_counts` WHERE id = ?");
    $stmt->execute([$countId]);
    return (int)$stmt->fetchColumn();
}

function assetCountItemsRowCountFor(PDO $pdo, int $countId): int {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `asset_count_items` WHERE count_id = ?");
    $stmt->execute([$countId]);
    return (int)$stmt->fetchColumn();
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupAssetCountTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $annuType = docTypeByCode('annu');
    check('setup: doc_types มีชนิดเอกสาร annu', $annuType !== null);
    $docNoPattern = '/^' . preg_quote($annuType['prefix'], '/') . '\d{3}\/\d{4}$/u';

    $deptRow = $pdo->query("SELECT id FROM `departments` ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $deptId1 = $deptRow ? (int)$deptRow['id'] : null;
    $deptRow2 = $pdo->query("SELECT id FROM `departments` ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $deptId2 = $deptRow2 ? (int)$deptRow2['id'] : null;

    $today = date('Y-m-d');

    // =====================================================================
    // ข้อ 1: startAssetCount() สร้างรอบสำเร็จพร้อมสแนปช็อตค่าถูกต้อง
    // =====================================================================
    $assetA = makeAssetCountTestAsset($pdo, 'A', 'ห้อง IT ชั้น 1', $deptId1, 'นายเอ ทดสอบ');
    $assetB = makeAssetCountTestAsset($pdo, 'B', 'ห้องพัสดุ ชั้น 2', $deptId2, 'นางบี ทดสอบ');

    $countId1 = startAssetCount(
        ['count_date' => $today, 'fiscal_year_id' => $fyId, 'note' => 'ทดสอบข้อ 1'],
        [$assetA, $assetB]
    );
    check('1. startAssetCount คืน id ของ asset_counts ที่สร้าง', $countId1 > 0);

    $count1 = assetCountGet($countId1);
    check('1. assetCountGet พบรอบที่เพิ่งสร้าง', $count1 !== null);
    check('1. asset_count_items มี 2 แถวตรงกับจำนวนครุภัณฑ์ที่ระบุ', count($count1['items']) === 2);

    $item1a = null; $item1b = null;
    foreach ($count1['items'] as $it) {
        if ((int)$it['asset_id'] === $assetA) $item1a = $it;
        if ((int)$it['asset_id'] === $assetB) $item1b = $it;
    }
    check('1. expected_location ของครุภัณฑ์ A ตรงกับ location จริง', $item1a['expected_location'] === 'ห้อง IT ชั้น 1');
    check('1. expected_department_id ของครุภัณฑ์ A ตรงกับ department_id จริง', (int)$item1a['expected_department_id'] === $deptId1);
    check('1. expected_responsible_person ของครุภัณฑ์ A ตรงกับค่าจริง', $item1a['expected_responsible_person'] === 'นายเอ ทดสอบ');
    check('1. expected_location ของครุภัณฑ์ B ตรงกับ location จริง', $item1b['expected_location'] === 'ห้องพัสดุ ชั้น 2');
    check('1. expected_department_id ของครุภัณฑ์ B ตรงกับ department_id จริง', (int)$item1b['expected_department_id'] === $deptId2);
    check('1. expected_responsible_person ของครุภัณฑ์ B ตรงกับค่าจริง', $item1b['expected_responsible_person'] === 'นางบี ทดสอบ');
    check('1. found_status ของทั้งสองแถวเป็น pending', $item1a['found_status'] === 'pending' && $item1b['found_status'] === 'pending');

    $itemId1a = (int)$item1a['id'];
    $itemId1b = (int)$item1b['id'];

    // =====================================================================
    // ข้อ 2: startAssetCount([]) (ไม่มีครุภัณฑ์เลย) → InvalidArgumentException
    // =====================================================================
    $threw2 = false;
    try {
        startAssetCount(['count_date' => $today, 'fiscal_year_id' => $fyId], []);
    } catch (InvalidArgumentException $e) {
        $threw2 = true;
    }
    check('2. startAssetCount([]) throw InvalidArgumentException', $threw2);

    // =====================================================================
    // ข้อ 3: startAssetCount() ด้วย asset_id ที่ไม่มีจริง → InvalidArgumentException
    // มีคำว่า "ไม่พบครุภัณฑ์"
    // =====================================================================
    $bogusAssetId = 999999999;
    $threw3 = false;
    $exMsg3 = '';
    try {
        startAssetCount(['count_date' => $today, 'fiscal_year_id' => $fyId], [$bogusAssetId]);
    } catch (InvalidArgumentException $e) {
        $threw3 = true;
        $exMsg3 = $e->getMessage();
    }
    check('3. startAssetCount() ด้วย asset_id ที่ไม่มีจริง throw InvalidArgumentException', $threw3);
    check('3. ข้อความ exception มีคำว่า "ไม่พบครุภัณฑ์"', strpos($exMsg3, 'ไม่พบครุภัณฑ์') !== false);
    echo "    -> ข้อความจริง: {$exMsg3}\n";

    // =====================================================================
    // ข้อ 4: recordAssetCountResult() บันทึกผลสำเร็จ (found_status='found')
    // =====================================================================
    recordAssetCountResult($countId1, $itemId1a, 'found');
    $countAfter4 = assetCountGet($countId1);
    $itemAfter4 = array_values(array_filter($countAfter4['items'], fn($i) => (int)$i['id'] === $itemId1a))[0];
    check('4. recordAssetCountResult บันทึก found_status=found เข้าไปจริง', $itemAfter4['found_status'] === 'found');

    // =====================================================================
    // ข้อ 5: recordAssetCountResult() ด้วย found_status='moved' พร้อม actual_location
    // → ค่าถูกบันทึกครบทั้งสองฟิลด์
    // =====================================================================
    recordAssetCountResult($countId1, $itemId1b, 'moved', 'ย้ายไปห้องประชุมชั้น 3', 'พบว่าย้ายที่แล้ว');
    $countAfter5 = assetCountGet($countId1);
    $itemAfter5 = array_values(array_filter($countAfter5['items'], fn($i) => (int)$i['id'] === $itemId1b))[0];
    check('5. found_status ถูกบันทึกเป็น moved', $itemAfter5['found_status'] === 'moved');
    check('5. actual_location ถูกบันทึกครบ', $itemAfter5['actual_location'] === 'ย้ายไปห้องประชุมชั้น 3');
    check('5. note ถูกบันทึกครบ', $itemAfter5['note'] === 'พบว่าย้ายที่แล้ว');

    // =====================================================================
    // ข้อ 6: recordAssetCountResult() ด้วย found_status ที่ไม่รองรับ → InvalidArgumentException
    // =====================================================================
    $threw6a = false;
    try {
        recordAssetCountResult($countId1, $itemId1a, 'pending');
    } catch (InvalidArgumentException $e) {
        $threw6a = true;
    }
    check("6. recordAssetCountResult() ด้วย found_status='pending' เอง throw InvalidArgumentException", $threw6a);

    $threw6b = false;
    try {
        recordAssetCountResult($countId1, $itemId1a, 'some_random_status');
    } catch (InvalidArgumentException $e) {
        $threw6b = true;
    }
    check("6. recordAssetCountResult() ด้วยค่าสุ่มที่ไม่รองรับ throw InvalidArgumentException", $threw6b);

    // =====================================================================
    // ข้อ 7: recordAssetCountResult() กับ itemId ที่ไม่ใช่ของ countId ที่ระบุ
    // → InvalidArgumentException
    // =====================================================================
    $assetC = makeAssetCountTestAsset($pdo, 'C', 'ห้อง C', $deptId1, 'นายซี ทดสอบ');
    $countId7 = startAssetCount(['count_date' => $today, 'fiscal_year_id' => $fyId], [$assetC]);
    $itemId7c = assetItemIdFor($pdo, $countId7, $assetC);

    $threw7 = false;
    try {
        // itemId7c เป็นของ countId7 ไม่ใช่ของ countId1
        recordAssetCountResult($countId1, $itemId7c, 'found');
    } catch (InvalidArgumentException $e) {
        $threw7 = true;
    }
    check('7. recordAssetCountResult() ด้วย itemId ที่ไม่ใช่ของ countId ที่ระบุ throw InvalidArgumentException', $threw7);

    // =====================================================================
    // ข้อ 8: finalizeAssetCount() ล้มเหลวเมื่อยังมีรายการ pending ค้างอยู่
    // → RuntimeException มีคำว่า "ยังไม่ได้กรอกผลตรวจนับ" และ status ยังเป็น draft
    // =====================================================================
    // countId1 มี 2 แถว: item1a=found (ข้อ4), item1b=moved (ข้อ5) — กรอกครบแล้วจริง ๆ
    // ใช้ countId7 (มี 1 แถว ยังไม่กรอกผลเลย) แทนสำหรับข้อ 8
    $threw8 = false;
    $exMsg8 = '';
    try {
        finalizeAssetCount($countId7);
    } catch (RuntimeException $e) {
        $threw8 = true;
        $exMsg8 = $e->getMessage();
    }
    check('8. finalizeAssetCount() ล้มเหลวเมื่อยังมีรายการ pending ค้างอยู่ throw RuntimeException', $threw8);
    check('8. ข้อความ exception มีคำว่า "ยังไม่ได้กรอกผลตรวจนับ"', strpos($exMsg8, 'ยังไม่ได้กรอกผลตรวจนับ') !== false);
    check('8. asset_counts.status ยังเป็น draft (ไม่มีอะไรถูกเขียนทิ้งไว้)', assetCountGet($countId7)['status'] === 'draft');
    echo "    -> ข้อความจริง: {$exMsg8}\n";

    // =====================================================================
    // ข้อ 9: บันทึกผลครบทุกชิ้นแล้ว finalizeAssetCount() สำเร็จ
    // → status='finalized', doc_no ไม่เป็น NULL (ขึ้นต้นด้วย ตน.), finalized_at ไม่เป็น NULL
    // =====================================================================
    $result9 = finalizeAssetCount($countId1);
    $count1AfterFinalize = assetCountGet($countId1);
    check('9. finalizeAssetCount สำเร็จเมื่อกรอกครบทุกชิ้นแล้ว', is_array($result9));
    check('9. status เปลี่ยนเป็น finalized', $count1AfterFinalize['status'] === 'finalized');
    check('9. doc_no ไม่เป็น NULL', $count1AfterFinalize['doc_no'] !== null);
    check('9. doc_no ตรงรูปแบบ ' . $annuType['prefix'] . 'xxx/ปีงบ', preg_match($docNoPattern, $count1AfterFinalize['doc_no']) === 1);
    check('9. finalized_at ไม่เป็น NULL', $count1AfterFinalize['finalized_at'] !== null);
    echo "    -> doc_no ที่ได้จริง: {$count1AfterFinalize['doc_no']}\n";

    // =====================================================================
    // ข้อ 10: finalizeAssetCount() ปิดซ้ำรอบเดียวกัน → RuntimeException มีคำว่า "ปิดไปแล้ว"
    // =====================================================================
    $threw10 = false;
    $exMsg10 = '';
    try {
        finalizeAssetCount($countId1);
    } catch (RuntimeException $e) {
        $threw10 = true;
        $exMsg10 = $e->getMessage();
    }
    check('10. finalizeAssetCount() ปิดซ้ำรอบเดียวกัน throw RuntimeException', $threw10);
    check('10. ข้อความ exception มีคำว่า "ปิดไปแล้ว"', strpos($exMsg10, 'ปิดไปแล้ว') !== false);
    echo "    -> ข้อความจริง: {$exMsg10}\n";

    // =====================================================================
    // ข้อ 11: recordAssetCountResult() หลังปิดรอบไปแล้ว → RuntimeException มีคำว่า "แก้ไขผลนับเพิ่มไม่ได้"
    // =====================================================================
    $threw11 = false;
    $exMsg11 = '';
    try {
        recordAssetCountResult($countId1, $itemId1a, 'damaged');
    } catch (RuntimeException $e) {
        $threw11 = true;
        $exMsg11 = $e->getMessage();
    }
    check('11. recordAssetCountResult() หลังปิดรอบไปแล้ว throw RuntimeException', $threw11);
    check('11. ข้อความ exception มีคำว่า "แก้ไขผลนับเพิ่มไม่ได้"', strpos($exMsg11, 'แก้ไขผลนับเพิ่มไม่ได้') !== false);
    echo "    -> ข้อความจริง: {$exMsg11}\n";

    // =====================================================================
    // ข้อ 12: zero-trace บนความล้มเหลวกลางทาง — เรียก startAssetCount() ภายใน transaction
    // ที่ผู้เรียกเปิดเองแล้วสั่ง rollBack() ทันทีหลังเรียกสำเร็จ → ไม่มีแถวของรอบนั้นเหลืออยู่เลย
    // =====================================================================
    $assetD = makeAssetCountTestAsset($pdo, 'D', 'ห้อง D', $deptId1, 'นายดี ทดสอบ');

    $pdo->beginTransaction();
    $countId12 = startAssetCount(['count_date' => $today, 'fiscal_year_id' => $fyId], [$assetD]);
    check('12. startAssetCount() ภายใน transaction ของผู้เรียกสำเร็จ (คืน id > 0)', $countId12 > 0);
    $pdo->rollBack();

    check('12. asset_counts ไม่มีแถวของรอบที่ rollback เหลืออยู่เลย', assetCountsRowCountFor($pdo, $countId12) === 0);
    check('12. asset_count_items ไม่มีแถวของรอบที่ rollback เหลืออยู่เลย', assetCountItemsRowCountFor($pdo, $countId12) === 0);

    // =====================================================================
    // ข้อ 13 (สำคัญที่สุด): ยืนยันว่าไม่มีจุดใดแก้ตาราง `assets` จริง
    // บันทึกค่า location/department_id/responsible_person/status ก่อน/หลังทำครบทุกขั้นตอน
    // (start → record ทุกแบบ found_status → finalize) ต้องเหมือนกันเป๊ะทุกตัวอักษร
    // =====================================================================
    $assetE = makeAssetCountTestAsset($pdo, 'E', 'ห้อง E ชั้น 4', $deptId1, 'นายอี ทดสอบ');
    $assetF = makeAssetCountTestAsset($pdo, 'F', 'ห้อง F ชั้น 5', $deptId2, 'นายเอฟ ทดสอบ');
    $assetG = makeAssetCountTestAsset($pdo, 'G', 'ห้อง G ชั้น 6', $deptId1, 'นายจี ทดสอบ');
    $assetH = makeAssetCountTestAsset($pdo, 'H', 'ห้อง H ชั้น 7', $deptId2, 'นายเอช ทดสอบ');

    $snapBeforeE = assetSnapshot($pdo, $assetE);
    $snapBeforeF = assetSnapshot($pdo, $assetF);
    $snapBeforeG = assetSnapshot($pdo, $assetG);
    $snapBeforeH = assetSnapshot($pdo, $assetH);

    $countId13 = startAssetCount(
        ['count_date' => $today, 'fiscal_year_id' => $fyId, 'note' => 'ทดสอบข้อ 13'],
        [$assetE, $assetF, $assetG, $assetH]
    );
    $itemId13e = assetItemIdFor($pdo, $countId13, $assetE);
    $itemId13f = assetItemIdFor($pdo, $countId13, $assetF);
    $itemId13g = assetItemIdFor($pdo, $countId13, $assetG);
    $itemId13h = assetItemIdFor($pdo, $countId13, $assetH);

    // ครอบคลุมทุกแบบของ found_status ที่รองรับ
    recordAssetCountResult($countId13, $itemId13e, 'found');
    recordAssetCountResult($countId13, $itemId13f, 'not_found');
    recordAssetCountResult($countId13, $itemId13g, 'moved', 'ย้ายไปอีกห้องหนึ่ง');
    recordAssetCountResult($countId13, $itemId13h, 'damaged', null, 'จอแตก');

    finalizeAssetCount($countId13);

    $snapAfterE = assetSnapshot($pdo, $assetE);
    $snapAfterF = assetSnapshot($pdo, $assetF);
    $snapAfterG = assetSnapshot($pdo, $assetG);
    $snapAfterH = assetSnapshot($pdo, $assetH);

    check('13. ครุภัณฑ์ E (found): location/department_id/responsible_person/status เหมือนเดิมเป๊ะ',
        $snapBeforeE === $snapAfterE);
    check('13. ครุภัณฑ์ F (not_found): location/department_id/responsible_person/status เหมือนเดิมเป๊ะ',
        $snapBeforeF === $snapAfterF);
    check('13. ครุภัณฑ์ G (moved): location/department_id/responsible_person/status เหมือนเดิมเป๊ะ (assets.location ไม่ถูกแก้แม้ actual_location ต่างไป)',
        $snapBeforeG === $snapAfterG);
    check('13. ครุภัณฑ์ H (damaged): location/department_id/responsible_person/status เหมือนเดิมเป๊ะ (assets.status ไม่ถูกแก้เป็น "ชำรุด" อัตโนมัติ)',
        $snapBeforeH === $snapAfterH);
    echo "    -> snapshot ก่อน/หลัง ของ H: " . json_encode($snapBeforeH, JSON_UNESCAPED_UNICODE) . ' / '
        . json_encode($snapAfterH, JSON_UNESCAPED_UNICODE) . "\n";

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupAssetCountTestData($pdo);

    try {
        $leftoverAssets = (int)$pdo->query(
            "SELECT COUNT(*) FROM `assets` WHERE asset_code LIKE '" . ASSET_CODE_PREFIX . "%'"
        )->fetchColumn();
        check('cleanup: ไม่เหลือครุภัณฑ์ทดสอบ (__acnttest_%) แม้แต่แถวเดียว', $leftoverAssets === 0);
    } catch (VerifyCheckFailed $e) {
        $anyFail = true;
    }
}

exit($anyFail ? 1 : 0);
