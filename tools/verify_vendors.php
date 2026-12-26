<?php
// tools/verify_vendors.php — verifies vendorCreate()/vendorUpdate()/vendorGet()/vendorList()/
// vendorSoftDelete()/recordVendorEvaluation()/vendorEvaluationsFor()/vendorAverageScore() ใน
// src/modules/procurement/vendors.php
// ครอบคลุม 13 กรณีตาม d01-task2-brief.md
//
// สร้างข้อมูลทดสอบด้วย vendor_code prefix __vendtest_ เท่านั้น ลบทั้งก่อนเริ่มและตอนจบ
// ลำดับการลบ: vendor_evaluations ก่อนเสมอ (fk_vendoreval_vendor เป็น ON DELETE RESTRICT — ลบ
// vendors ก่อนจะ fail ทันที) แล้วค่อยลบ vendors เอง
//
// Run: /c/xampp/php/php.exe tools/verify_vendors.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/procurement/vendors.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const VENDOR_CODE_PREFIX = '__vendtest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (vendor_code ขึ้นต้น __vendtest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ: vendor_evaluations ก่อนเสมอ (ผูกกับ vendor_id ของผู้ขายทดสอบ) แล้วค่อยลบ vendors เอง —
 * fk_vendoreval_vendor เป็น ON DELETE RESTRICT ถ้าลบ vendors ก่อนจะ fail ทันที
 */
function cleanupVendorTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `vendors` WHERE vendor_code LIKE ?");
    $stmt->execute([VENDOR_CODE_PREFIX . '%']);
    $vendorIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if ($vendorIds) {
        $in = implode(',', array_fill(0, count($vendorIds), '?'));
        $pdo->prepare("DELETE FROM `vendor_evaluations` WHERE vendor_id IN ({$in})")->execute($vendorIds);
        $pdo->prepare("DELETE FROM `vendors` WHERE id IN ({$in})")->execute($vendorIds);
    }
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupVendorTestData($pdo);

$anyFail = false;

try {
    // =====================================================================
    // ข้อ 1: vendorCreate() สร้างสำเร็จ พร้อมค่าเริ่มต้น is_active=1, deleted_at IS NULL
    // =====================================================================
    $id1 = vendorCreate([
        'vendor_code' => VENDOR_CODE_PREFIX . '001',
        'name'        => 'บริษัท ทดสอบ จำกัด',
    ]);
    check('1. vendorCreate() คืน id > 0', $id1 > 0);

    $v1 = vendorGet($id1);
    check('1. vendorGet() หลังสร้างคืนแถวไม่ null', $v1 !== null);
    check('1. is_active เริ่มต้นเป็น 1', (int)$v1['is_active'] === 1);
    check('1. deleted_at เริ่มต้นเป็น null', $v1['deleted_at'] === null);

    // =====================================================================
    // ข้อ 2: vendorCreate() รหัสผู้ขายซ้ำ → throw RuntimeException
    // =====================================================================
    $threw2 = false;
    try {
        vendorCreate([
            'vendor_code' => VENDOR_CODE_PREFIX . '001',
            'name'        => 'บริษัท ทดสอบซ้ำ จำกัด',
        ]);
    } catch (RuntimeException $e) {
        $threw2 = true;
    }
    check('2. vendorCreate() รหัสผู้ขายซ้ำ throw RuntimeException', $threw2);

    // =====================================================================
    // ข้อ 3: vendorCreate() ไม่ระบุชื่อ → throw InvalidArgumentException
    // =====================================================================
    $threw3 = false;
    try {
        vendorCreate([
            'vendor_code' => VENDOR_CODE_PREFIX . '002',
            'name'        => '',
        ]);
    } catch (InvalidArgumentException $e) {
        $threw3 = true;
    }
    check('3. vendorCreate() ไม่ระบุชื่อ throw InvalidArgumentException', $threw3);

    // =====================================================================
    // ข้อ 4: vendorUpdate() แก้ไขสำเร็จเฉพาะคอลัมน์ที่ส่งมา คอลัมน์อื่นไม่เปลี่ยน
    // =====================================================================
    $id4 = vendorCreate([
        'vendor_code'    => VENDOR_CODE_PREFIX . '004',
        'name'           => 'บริษัท ก่อนแก้ไข จำกัด',
        'phone'          => '0812345678',
        'contact_person' => 'นายทดสอบ ก่อนแก้',
    ]);
    $ok4 = vendorUpdate($id4, ['phone' => '0898765432']);
    check('4. vendorUpdate() คืน true', $ok4 === true);

    $v4 = vendorGet($id4);
    check('4. phone ถูกแก้ไขตรงกับค่าใหม่', $v4['phone'] === '0898765432');
    check('4. name ไม่ถูกแตะ (คอลัมน์ที่ไม่ได้ส่งมา)', $v4['name'] === 'บริษัท ก่อนแก้ไข จำกัด');
    check('4. contact_person ไม่ถูกแตะ (คอลัมน์ที่ไม่ได้ส่งมา)', $v4['contact_person'] === 'นายทดสอบ ก่อนแก้');

    // =====================================================================
    // ข้อ 5: vendorUpdate() id ที่ไม่มีจริง → คืน false (ไม่ throw)
    // =====================================================================
    $bogusId = 999999999;
    $ok5 = vendorUpdate($bogusId, ['name' => 'ไม่มีจริง']);
    check('5. vendorUpdate() id ที่ไม่มีจริงคืน false', $ok5 === false);

    // =====================================================================
    // ข้อ 6: vendorGet() คืนแถวได้แม้ถูก soft delete ไปแล้ว
    // =====================================================================
    $id6 = vendorCreate([
        'vendor_code' => VENDOR_CODE_PREFIX . '006',
        'name'        => 'บริษัท จะถูกลบ จำกัด',
    ]);
    vendorSoftDelete($id6);
    $v6 = vendorGet($id6);
    check('6. vendorGet() คืนแถวได้แม้ถูก soft delete แล้ว', $v6 !== null);
    check('6. deleted_at ไม่เป็น null หลัง soft delete', $v6['deleted_at'] !== null);

    // =====================================================================
    // ข้อ 7: vendorList(['active_only'=>true]) ไม่คืนผู้ขายที่ is_active=0 หรือถูกลบไปแล้ว
    // =====================================================================
    $id7a = vendorCreate([
        'vendor_code' => VENDOR_CODE_PREFIX . '007a',
        'name'        => 'บริษัท active จำกัด',
    ]);
    $id7b = vendorCreate([
        'vendor_code' => VENDOR_CODE_PREFIX . '007b',
        'name'        => 'บริษัท inactive จำกัด',
        'is_active'   => 0,
    ]);
    // $id6 ถูก soft delete ไปแล้วในข้อ 6 (is_active ก็ถูกตั้งเป็น 0 ด้วย)

    $activeList = vendorList(['active_only' => true]);
    $activeIds = array_map(fn($r) => (int)$r['id'], $activeList);
    check('7. vendorList(active_only) มี id7a (active, ไม่ถูกลบ)', in_array($id7a, $activeIds, true));
    check('7. vendorList(active_only) ไม่มี id7b (is_active=0)', !in_array($id7b, $activeIds, true));
    check('7. vendorList(active_only) ไม่มี id6 (ถูก soft delete)', !in_array($id6, $activeIds, true));

    // =====================================================================
    // ข้อ 8: vendorList(['search'=>...]) ค้นเจอทั้งจาก vendor_code/name/tax_id
    // =====================================================================
    $id8 = vendorCreate([
        'vendor_code' => VENDOR_CODE_PREFIX . '008uniquecode',
        'name'        => 'ห้างหุ้นส่วนจำกัด เอกลักษณ์เฉพาะ',
        'tax_id'      => '1234567890123',
    ]);

    $bySearchCode = vendorList(['search' => VENDOR_CODE_PREFIX . '008uniquecode']);
    check('8. ค้นด้วย vendor_code เจอผู้ขาย id8', in_array($id8, array_map(fn($r) => (int)$r['id'], $bySearchCode), true));

    $bySearchName = vendorList(['search' => 'เอกลักษณ์เฉพาะ']);
    check('8. ค้นด้วย name เจอผู้ขาย id8', in_array($id8, array_map(fn($r) => (int)$r['id'], $bySearchName), true));

    $bySearchTax = vendorList(['search' => '1234567890123']);
    check('8. ค้นด้วย tax_id เจอผู้ขาย id8', in_array($id8, array_map(fn($r) => (int)$r['id'], $bySearchTax), true));

    // =====================================================================
    // ข้อ 9: vendorSoftDelete() สำเร็จ → deleted_at/is_active เปลี่ยนถูกต้อง คืน true →
    // เรียกซ้ำคืน false
    // =====================================================================
    $id9 = vendorCreate([
        'vendor_code' => VENDOR_CODE_PREFIX . '009',
        'name'        => 'บริษัท ทดสอบลบ จำกัด',
    ]);
    $del9a = vendorSoftDelete($id9);
    check('9. vendorSoftDelete() ครั้งแรกคืน true', $del9a === true);

    $v9 = vendorGet($id9);
    check('9. deleted_at ไม่เป็น null หลัง soft delete', $v9['deleted_at'] !== null);
    check('9. is_active เป็น 0 หลัง soft delete', (int)$v9['is_active'] === 0);

    $del9b = vendorSoftDelete($id9);
    check('9. vendorSoftDelete() เรียกซ้ำคืน false', $del9b === false);

    // =====================================================================
    // ข้อ 10: recordVendorEvaluation() สร้างสำเร็จ, คะแนนเกิน 100 หรือติดลบ →
    // throw InvalidArgumentException ทั้งคู่
    // =====================================================================
    $id10 = vendorCreate([
        'vendor_code' => VENDOR_CODE_PREFIX . '010',
        'name'        => 'บริษัท ทดสอบประเมิน จำกัด',
    ]);
    $evalId10 = recordVendorEvaluation([
        'vendor_id'      => $id10,
        'score'          => 75,
        'evaluated_date' => '2026-01-15',
        'criteria_note'  => 'ทดสอบบันทึกคะแนนปกติ',
    ]);
    check('10. recordVendorEvaluation() สร้างสำเร็จคืน id > 0', $evalId10 > 0);

    $threw10a = false;
    try {
        recordVendorEvaluation([
            'vendor_id'      => $id10,
            'score'          => 150,
            'evaluated_date' => '2026-01-15',
        ]);
    } catch (InvalidArgumentException $e) {
        $threw10a = true;
    }
    check('10. คะแนนเกิน 100 throw InvalidArgumentException', $threw10a);

    $threw10b = false;
    try {
        recordVendorEvaluation([
            'vendor_id'      => $id10,
            'score'          => -5,
            'evaluated_date' => '2026-01-15',
        ]);
    } catch (InvalidArgumentException $e) {
        $threw10b = true;
    }
    check('10. คะแนนติดลบ throw InvalidArgumentException', $threw10b);

    // =====================================================================
    // ข้อ 11: recordVendorEvaluation() ด้วย vendor_id ที่ไม่มีจริง →
    // throw InvalidArgumentException
    // =====================================================================
    $threw11 = false;
    try {
        recordVendorEvaluation([
            'vendor_id'      => $bogusId,
            'score'          => 80,
            'evaluated_date' => '2026-01-15',
        ]);
    } catch (InvalidArgumentException $e) {
        $threw11 = true;
    }
    check('11. vendor_id ที่ไม่มีจริง throw InvalidArgumentException', $threw11);

    // =====================================================================
    // ข้อ 12: vendorEvaluationsFor() คืนครบทุกแถวเรียงวันที่ล่าสุดก่อน
    // =====================================================================
    $id12 = vendorCreate([
        'vendor_code' => VENDOR_CODE_PREFIX . '012',
        'name'        => 'บริษัท ทดสอบประวัติประเมิน จำกัด',
    ]);
    $eval12a = recordVendorEvaluation(['vendor_id' => $id12, 'score' => 60, 'evaluated_date' => '2026-01-01']);
    $eval12b = recordVendorEvaluation(['vendor_id' => $id12, 'score' => 70, 'evaluated_date' => '2026-03-01']);
    $eval12c = recordVendorEvaluation(['vendor_id' => $id12, 'score' => 65, 'evaluated_date' => '2026-02-01']);

    $history12 = vendorEvaluationsFor($id12);
    check('12. vendorEvaluationsFor() คืนครบ 3 แถว', count($history12) === 3);
    check('12. เรียงวันที่ล่าสุดก่อน (แถวแรกคือ eval12b วันที่ 2026-03-01)', (int)$history12[0]['id'] === $eval12b);
    check('12. แถวที่สองคือ eval12c วันที่ 2026-02-01', (int)$history12[1]['id'] === $eval12c);
    check('12. แถวสุดท้ายคือ eval12a วันที่ 2026-01-01', (int)$history12[2]['id'] === $eval12a);

    // =====================================================================
    // ข้อ 13: vendorAverageScore() คำนวณถูกต้อง (2 แถว 80, 90 → เฉลี่ย 85.00) และคืน null
    // สำหรับผู้ขายที่ไม่เคยมีการประเมินเลย
    // =====================================================================
    $id13 = vendorCreate([
        'vendor_code' => VENDOR_CODE_PREFIX . '013',
        'name'        => 'บริษัท ทดสอบคะแนนเฉลี่ย จำกัด',
    ]);
    recordVendorEvaluation(['vendor_id' => $id13, 'score' => 80, 'evaluated_date' => '2026-01-01']);
    recordVendorEvaluation(['vendor_id' => $id13, 'score' => 90, 'evaluated_date' => '2026-02-01']);

    $avg13 = vendorAverageScore($id13);
    check('13. vendorAverageScore() เฉลี่ย 80 กับ 90 ได้ 85.00', $avg13 === '85.00');

    $id13b = vendorCreate([
        'vendor_code' => VENDOR_CODE_PREFIX . '013b',
        'name'        => 'บริษัท ไม่เคยประเมิน จำกัด',
    ]);
    $avg13b = vendorAverageScore($id13b);
    check('13. vendorAverageScore() คืน null สำหรับผู้ขายที่ไม่เคยมีการประเมินเลย', $avg13b === null);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    cleanupVendorTestData($pdo);

    try {
        $leftoverVendors = (int)$pdo->query(
            "SELECT COUNT(*) FROM `vendors` WHERE vendor_code LIKE '" . VENDOR_CODE_PREFIX . "%'"
        )->fetchColumn();
        check('cleanup: ไม่เหลือผู้ขายทดสอบ (__vendtest_%) แม้แต่แถวเดียว', $leftoverVendors === 0);

        $leftoverEvals = (int)$pdo->query(
            "SELECT COUNT(*) FROM `vendor_evaluations` ve
             LEFT JOIN `vendors` v ON v.id = ve.vendor_id
             WHERE v.id IS NULL AND ve.vendor_id >= 1"
        )->fetchColumn();
        // หมายเหตุ: vendor_evaluations ผูกกับ vendor_id ด้วย FK ON DELETE RESTRICT เท่านั้น
        // (ไม่มี ON DELETE CASCADE) การลบ vendors ทดสอบสำเร็จจึงหมายความว่า vendor_evaluations
        // ทดสอบทั้งหมดถูกลบไปพร้อมกันแล้วโดย cleanupVendorTestData() (ลบ evaluations ก่อน vendors เสมอ)
        check('cleanup: ไม่เหลือแถว vendor_evaluations กำพร้า (vendor_id ที่ไม่มีอยู่จริง)', $leftoverEvals === 0);
    } catch (VerifyCheckFailed $e) {
        $anyFail = true;
    }
}

exit($anyFail ? 1 : 0);
