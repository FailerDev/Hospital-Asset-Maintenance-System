<?php
// tools/verify_audit_checklist.php — verifies auditChecklistList()/createAuditChecklistItem()/
// setAuditChecklistItemActive()/recordAuditResult()/auditSummaryForYear() ใน
// src/modules/reports/audit_checklist.php ครอบคลุม 14 กรณีตาม
// Doc/superpowers/plans/2026-09-18-G01-audit-checklist-core.md (Task 2 Step 2)
//
// audit_checklist ไม่มี fixture ที่ต้องสร้างเองนอกจาก fiscal_years/users ที่มีอยู่แล้วจริงในฐาน
// dev (query หามาใช้ ไม่สร้างใหม่) ลบข้อมูลทดสอบทั้งก่อนและหลัง (code ขึ้นต้นด้วย prefix ทดสอบ
// __test_ กันชนกับข้อตรวจจริง 22 ข้อที่จะ seed ใน Task 3)
//
// Run: /c/xampp/php/php.exe tools/verify_audit_checklist.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/reports/audit_checklist.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const ITEM_PREFIX = '__test_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (code ขึ้นต้น __test_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลบ audit_checklist_results ก่อนเสมอ (FK RESTRICT ป้องกันลบ audit_checklist ถ้ายังมีผลตรวจค้างอยู่)
 * แล้วค่อยลบ audit_checklist
 */
function cleanupAuditTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `audit_checklist` WHERE code LIKE ?");
    $stmt->execute([ITEM_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM `audit_checklist_results` WHERE checklist_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `audit_checklist` WHERE id IN ({$in})")->execute($ids);
    }
}

function fetchChecklistRow(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare("SELECT * FROM `audit_checklist` WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function fetchResultRow(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare("SELECT * FROM `audit_checklist_results` WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupAuditTestData($pdo);

$anyFail = false;

try {
    // -----------------------------------------------------------
    // setup: fixture จากข้อมูลจริงที่มีอยู่แล้ว (users, fiscal_years)
    // -----------------------------------------------------------
    $userRow = $pdo->query("SELECT id FROM `users` ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('setup: มีผู้ใช้จริงอย่างน้อย 1 คน', $userRow !== false);
    $userA = (int)$userRow['id'];

    $userStmt2 = $pdo->prepare("SELECT id FROM `users` WHERE id <> ? ORDER BY id LIMIT 1");
    $userStmt2->execute([$userA]);
    $userRow2 = $userStmt2->fetch(PDO::FETCH_ASSOC);
    $userB = $userRow2 !== false ? (int)$userRow2['id'] : $userA;
    echo "    -> ใช้ผู้ใช้จริงทดสอบ: userA={$userA}, userB={$userB}\n";

    $fyRows = $pdo->query("SELECT id FROM `fiscal_years` ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
    check('setup: มีปีงบประมาณจริงอย่างน้อย 2 ปี', count($fyRows) >= 2);
    $fyA = (int)$fyRows[0];
    $fyB = (int)$fyRows[1];
    echo "    -> ใช้ปีงบประมาณจริงทดสอบ: fyA={$fyA}, fyB={$fyB}\n";

    $bogusChecklistId  = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 999 FROM `audit_checklist`")->fetchColumn();
    $bogusFiscalYearId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 999 FROM `fiscal_years`")->fetchColumn();

    // -----------------------------------------------------------
    // ข้อ 1: createAuditChecklistItem() สร้างสำเร็จ is_active=1, sort_order เรียงอัตโนมัติ
    // (เพิ่ม 3 ข้อ ยืนยัน sort_order เรียงขึ้น)
    // -----------------------------------------------------------
    $item1Id = createAuditChecklistItem([
        'category'    => ITEM_PREFIX . 'หมวดหนึ่ง',
        'code'        => ITEM_PREFIX . '1.1',
        'question_th' => ITEM_PREFIX . 'คำถามทดสอบข้อหนึ่ง',
    ]);
    check('1. createAuditChecklistItem คืน id ที่สร้าง (item1)', $item1Id > 0);

    $row1 = fetchChecklistRow($pdo, $item1Id);
    check('1. item1 พบในฐานข้อมูล', $row1 !== null);
    check('1. item1 is_active = 1', (int)$row1['is_active'] === 1);

    $item2Id = createAuditChecklistItem([
        'category'    => ITEM_PREFIX . 'หมวดหนึ่ง',
        'code'        => ITEM_PREFIX . '1.2',
        'question_th' => ITEM_PREFIX . 'คำถามทดสอบข้อสอง',
    ]);
    $row2 = fetchChecklistRow($pdo, $item2Id);
    check('1. item2 sort_order มากกว่า item1 (เรียงอัตโนมัติ)', (int)$row2['sort_order'] > (int)$row1['sort_order']);

    $item3Id = createAuditChecklistItem([
        'category'    => ITEM_PREFIX . 'หมวดหนึ่ง',
        'code'        => ITEM_PREFIX . '1.3',
        'question_th' => ITEM_PREFIX . 'คำถามทดสอบข้อสาม',
    ]);
    $row3 = fetchChecklistRow($pdo, $item3Id);
    check('1. item3 sort_order มากกว่า item2 (เรียงอัตโนมัติ)', (int)$row3['sort_order'] > (int)$row2['sort_order']);

    // -----------------------------------------------------------
    // ข้อ 2: createAuditChecklistItem() ด้วย code ซ้ำ -> throw InvalidArgumentException
    // -----------------------------------------------------------
    $threw2 = false;
    try {
        createAuditChecklistItem([
            'category'    => ITEM_PREFIX . 'หมวดหนึ่ง',
            'code'        => ITEM_PREFIX . '1.1', // ซ้ำกับ item1
            'question_th' => ITEM_PREFIX . 'คำถามซ้ำรหัส',
        ]);
    } catch (InvalidArgumentException $e) {
        $threw2 = true;
    }
    check('2. createAuditChecklistItem code ซ้ำ throw InvalidArgumentException', $threw2);

    // -----------------------------------------------------------
    // ข้อ 3: createAuditChecklistItem() ไม่ระบุ category/code/question_th (ทดสอบทีละฟิลด์)
    // -----------------------------------------------------------
    $threw3a = false;
    try {
        createAuditChecklistItem(['code' => ITEM_PREFIX . '3a', 'question_th' => ITEM_PREFIX . 'คำถาม 3a']);
    } catch (InvalidArgumentException $e) {
        $threw3a = true;
    }
    check('3a. createAuditChecklistItem ไม่ระบุ category throw InvalidArgumentException', $threw3a);

    $threw3b = false;
    try {
        createAuditChecklistItem(['category' => ITEM_PREFIX . 'หมวดสาม', 'question_th' => ITEM_PREFIX . 'คำถาม 3b']);
    } catch (InvalidArgumentException $e) {
        $threw3b = true;
    }
    check('3b. createAuditChecklistItem ไม่ระบุ code throw InvalidArgumentException', $threw3b);

    $threw3c = false;
    try {
        createAuditChecklistItem(['category' => ITEM_PREFIX . 'หมวดสาม', 'code' => ITEM_PREFIX . '3c']);
    } catch (InvalidArgumentException $e) {
        $threw3c = true;
    }
    check('3c. createAuditChecklistItem ไม่ระบุ question_th throw InvalidArgumentException', $threw3c);

    // -----------------------------------------------------------
    // ข้อ 4: setAuditChecklistItemActive() สำเร็จทั้งสองทิศทาง (ปิด->เปิด->ปิด), รหัสไม่มีจริง -> throw
    // -----------------------------------------------------------
    setAuditChecklistItemActive($item1Id, false);
    $row1b = fetchChecklistRow($pdo, $item1Id);
    check('4. setAuditChecklistItemActive ปิดสำเร็จ (is_active=0)', (int)$row1b['is_active'] === 0);

    setAuditChecklistItemActive($item1Id, true);
    $row1c = fetchChecklistRow($pdo, $item1Id);
    check('4. setAuditChecklistItemActive เปิดสำเร็จ (is_active=1)', (int)$row1c['is_active'] === 1);

    setAuditChecklistItemActive($item1Id, false);
    $row1d = fetchChecklistRow($pdo, $item1Id);
    check('4. setAuditChecklistItemActive ปิดสำเร็จอีกครั้ง (is_active=0)', (int)$row1d['is_active'] === 0);

    // เปิดกลับไว้ใช้ในข้อถัดไป (ข้อ 6-8 และ auditSummaryForYear ข้อ 12 ต้องการ is_active=1)
    setAuditChecklistItemActive($item1Id, true);

    $threw4 = false;
    try {
        setAuditChecklistItemActive($bogusChecklistId, true);
    } catch (InvalidArgumentException $e) {
        $threw4 = true;
    }
    check('4. setAuditChecklistItemActive รหัสไม่มีจริง throw InvalidArgumentException', $threw4);

    // -----------------------------------------------------------
    // ข้อ 5: auditChecklistList() กรองตาม category/is_active ถูกต้อง
    // -----------------------------------------------------------
    $item4Id = createAuditChecklistItem([
        'category'    => ITEM_PREFIX . 'หมวดสอง',
        'code'        => ITEM_PREFIX . '2.1',
        'question_th' => ITEM_PREFIX . 'คำถามหมวดสอง',
    ]);

    $listCat1 = auditChecklistList(['category' => ITEM_PREFIX . 'หมวดหนึ่ง']);
    $idsCat1  = array_column($listCat1, 'id');
    check(
        '5. auditChecklistList กรอง category หมวดหนึ่ง มี item1/item2/item3',
        in_array($item1Id, $idsCat1, true) && in_array($item2Id, $idsCat1, true) && in_array($item3Id, $idsCat1, true)
    );
    check('5. auditChecklistList กรอง category หมวดหนึ่ง ไม่มี item4 (หมวดสอง)', !in_array($item4Id, $idsCat1, true));

    setAuditChecklistItemActive($item2Id, false);
    $listActive = auditChecklistList(['is_active' => 1]);
    $idsActive  = array_column($listActive, 'id');
    check('5. auditChecklistList กรอง is_active=1 ไม่มี item2 (ปิดใช้งาน)', !in_array($item2Id, $idsActive, true));
    check('5. auditChecklistList กรอง is_active=1 มี item1', in_array($item1Id, $idsActive, true));

    $listInactive = auditChecklistList(['is_active' => 0]);
    $idsInactive  = array_column($listInactive, 'id');
    check('5. auditChecklistList กรอง is_active=0 มี item2', in_array($item2Id, $idsInactive, true));

    // เปิดกลับไว้ใช้ในข้อถัดไป
    setAuditChecklistItemActive($item2Id, true);

    // -----------------------------------------------------------
    // ข้อ 6: recordAuditResult() สร้างผลตรวจใหม่สำเร็จ (ปีงบ A) -> result/note/checked_by ถูกต้อง
    // -----------------------------------------------------------
    $result6Id = recordAuditResult($item1Id, $fyA, [
        'result' => 'ผ่าน',
        'note'   => ITEM_PREFIX . 'บันทึกครั้งแรก',
    ], $userA);
    check('6. recordAuditResult คืน id ผลตรวจที่สร้าง', $result6Id > 0);

    $res6 = fetchResultRow($pdo, $result6Id);
    check('6. result บันทึกถูกต้อง', $res6['result'] === 'ผ่าน');
    check('6. note บันทึกถูกต้อง', $res6['note'] === ITEM_PREFIX . 'บันทึกครั้งแรก');
    check('6. checked_by บันทึกถูกต้อง', (int)$res6['checked_by'] === $userA);

    // -----------------------------------------------------------
    // ข้อ 7: recordAuditResult() เรียกซ้ำข้อเดิม+ปีงบเดิมด้วยผลใหม่ -> UPSERT เขียนทับ
    // (ยืนยัน COUNT ยังเป็น 1 แถว ไม่ใช่ 2, result/checked_at เปลี่ยนเป็นค่าล่าสุด)
    // -----------------------------------------------------------
    sleep(1); // กัน checked_at (ความละเอียดวินาที) ตรงกันเป๊ะระหว่างบันทึกครั้งแรกกับครั้งที่สอง

    $result7Id = recordAuditResult($item1Id, $fyA, [
        'result' => 'ไม่ผ่าน',
        'note'   => ITEM_PREFIX . 'บันทึกครั้งที่สอง',
    ], $userB);
    check('7. recordAuditResult เรียกซ้ำ (ข้อเดิม+ปีงบเดิม) คืน id เดิม', $result7Id === $result6Id);

    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM `audit_checklist_results` WHERE checklist_id = ? AND fiscal_year_id = ?");
    $cntStmt->execute([$item1Id, $fyA]);
    check('7. ยังคงมีแค่ 1 แถว (UPSERT ไม่สร้างแถวใหม่)', (int)$cntStmt->fetchColumn() === 1);

    $res7 = fetchResultRow($pdo, $result7Id);
    check('7. result เขียนทับเป็นค่าล่าสุด', $res7['result'] === 'ไม่ผ่าน');
    check('7. note เขียนทับเป็นค่าล่าสุด', $res7['note'] === ITEM_PREFIX . 'บันทึกครั้งที่สอง');
    check('7. checked_by เขียนทับเป็นค่าล่าสุด', (int)$res7['checked_by'] === $userB);
    check('7. checked_at เปลี่ยนเป็นค่าล่าสุด', $res7['checked_at'] !== $res6['checked_at']);

    // -----------------------------------------------------------
    // ข้อ 8: recordAuditResult() ข้อเดิมแต่คนละปีงบ (ปีงบ B) -> สร้างแถวใหม่แยกต่างหาก
    // (ยืนยัน 2 แถวรวมสำหรับข้อนั้น คนละปีงบ)
    // -----------------------------------------------------------
    $result8Id = recordAuditResult($item1Id, $fyB, [
        'result' => 'ไม่เกี่ยวข้อง',
    ], $userA);
    check('8. recordAuditResult ข้อเดิมคนละปีงบ สร้างแถวใหม่แยกต่างหาก (id ต่างจากข้อ 7)', $result8Id !== $result7Id);

    $cntAllStmt = $pdo->prepare("SELECT COUNT(*) FROM `audit_checklist_results` WHERE checklist_id = ?");
    $cntAllStmt->execute([$item1Id]);
    check('8. รวมมี 2 แถวสำหรับข้อเดียวกัน คนละปีงบ', (int)$cntAllStmt->fetchColumn() === 2);

    // -----------------------------------------------------------
    // ข้อ 9: recordAuditResult() ด้วย checklist_id ไม่มีจริง -> throw InvalidArgumentException
    // -----------------------------------------------------------
    $threw9 = false;
    try {
        recordAuditResult($bogusChecklistId, $fyA, ['result' => 'ผ่าน']);
    } catch (InvalidArgumentException $e) {
        $threw9 = true;
    }
    check('9. recordAuditResult checklist_id ไม่มีจริง throw InvalidArgumentException', $threw9);

    // -----------------------------------------------------------
    // ข้อ 10: recordAuditResult() ด้วย fiscal_year_id ไม่มีจริง -> throw InvalidArgumentException
    // -----------------------------------------------------------
    $threw10 = false;
    try {
        recordAuditResult($item1Id, $bogusFiscalYearId, ['result' => 'ผ่าน']);
    } catch (InvalidArgumentException $e) {
        $threw10 = true;
    }
    check('10. recordAuditResult fiscal_year_id ไม่มีจริง throw InvalidArgumentException', $threw10);

    // -----------------------------------------------------------
    // ข้อ 11: recordAuditResult() ด้วย result ไม่ถูกต้อง -> throw InvalidArgumentException
    // -----------------------------------------------------------
    $threw11 = false;
    try {
        recordAuditResult($item1Id, $fyA, ['result' => 'สถานะไม่ถูกต้อง']);
    } catch (InvalidArgumentException $e) {
        $threw11 = true;
    }
    check('11. recordAuditResult result ไม่ถูกต้อง throw InvalidArgumentException', $threw11);

    // -----------------------------------------------------------
    // ข้อ 12: auditSummaryForYear() จัดกลุ่มตาม category ถูกต้อง, นับ pass/fail/na/unchecked ถูกต้อง
    // (fixture 2 หมวด หมวดละ 2 ข้อ ตรวจผลครบทุกสถานะรวม unchecked)
    // -----------------------------------------------------------
    $item12aId = createAuditChecklistItem(['category' => ITEM_PREFIX . 'สรุปเอ', 'code' => ITEM_PREFIX . '12a', 'question_th' => ITEM_PREFIX . 'คำถาม 12a']);
    $item12bId = createAuditChecklistItem(['category' => ITEM_PREFIX . 'สรุปเอ', 'code' => ITEM_PREFIX . '12b', 'question_th' => ITEM_PREFIX . 'คำถาม 12b']);
    $item12cId = createAuditChecklistItem(['category' => ITEM_PREFIX . 'สรุปบี', 'code' => ITEM_PREFIX . '12c', 'question_th' => ITEM_PREFIX . 'คำถาม 12c']);
    $item12dId = createAuditChecklistItem(['category' => ITEM_PREFIX . 'สรุปบี', 'code' => ITEM_PREFIX . '12d', 'question_th' => ITEM_PREFIX . 'คำถาม 12d']);

    recordAuditResult($item12aId, $fyA, ['result' => 'ผ่าน'], $userA);
    recordAuditResult($item12bId, $fyA, ['result' => 'ไม่ผ่าน'], $userA);
    recordAuditResult($item12cId, $fyA, ['result' => 'ไม่เกี่ยวข้อง'], $userA);
    // item12d ไม่บันทึกผลตรวจเลย -> ต้องนับเป็น unchecked

    $summary12 = auditSummaryForYear($fyA);
    check('12. auditSummaryForYear มีหมวด สรุปเอ', isset($summary12[ITEM_PREFIX . 'สรุปเอ']));
    check('12. auditSummaryForYear มีหมวด สรุปบี', isset($summary12[ITEM_PREFIX . 'สรุปบี']));

    $sumA = $summary12[ITEM_PREFIX . 'สรุปเอ'];
    check('12. หมวดสรุปเอ pass_count = 1', $sumA['pass_count'] === 1);
    check('12. หมวดสรุปเอ fail_count = 1', $sumA['fail_count'] === 1);
    check('12. หมวดสรุปเอ na_count = 0', $sumA['na_count'] === 0);
    check('12. หมวดสรุปเอ unchecked_count = 0', $sumA['unchecked_count'] === 0);
    check('12. หมวดสรุปเอ มี 2 ข้อ', count($sumA['items']) === 2);

    $sumB = $summary12[ITEM_PREFIX . 'สรุปบี'];
    check('12. หมวดสรุปบี pass_count = 0', $sumB['pass_count'] === 0);
    check('12. หมวดสรุปบี fail_count = 0', $sumB['fail_count'] === 0);
    check('12. หมวดสรุปบี na_count = 1', $sumB['na_count'] === 1);
    check('12. หมวดสรุปบี unchecked_count = 1', $sumB['unchecked_count'] === 1);
    check('12. หมวดสรุปบี มี 2 ข้อ', count($sumB['items']) === 2);

    // -----------------------------------------------------------
    // ข้อ 13: auditSummaryForYear() ไม่รวมข้อที่ is_active=0
    // -----------------------------------------------------------
    setAuditChecklistItemActive($item12dId, false);
    $summary13 = auditSummaryForYear($fyA);
    $sumB13    = $summary13[ITEM_PREFIX . 'สรุปบี'] ?? null;
    check('13. หมวดสรุปบี เหลือ 1 ข้อหลังปิดใช้งาน item12d', $sumB13 !== null && count($sumB13['items']) === 1);
    $idsInSumB13 = $sumB13 !== null ? array_column($sumB13['items'], 'id') : [];
    check('13. item12d (is_active=0) ไม่อยู่ใน items ของหมวดสรุปบี', !in_array($item12dId, $idsInSumB13, true));

    // -----------------------------------------------------------
    // ข้อ 14: zero-trace บนความล้มเหลวกลางทาง — เรียก recordAuditResult() ภายใน
    // transaction ที่ผู้เรียกเปิดเองแล้วสั่ง rollBack() ทันทีหลังเรียกสำเร็จ
    // -----------------------------------------------------------
    $pdo->beginTransaction();
    $item14Id = createAuditChecklistItem([
        'category'    => ITEM_PREFIX . 'หมวดยกเลิก',
        'code'        => ITEM_PREFIX . '14',
        'question_th' => ITEM_PREFIX . 'คำถามที่จะถูกยกเลิกด้วย rollback',
    ]);
    $result14Id = recordAuditResult($item14Id, $fyA, ['result' => 'ผ่าน'], $userA);
    check('14. recordAuditResult ภายใน transaction ที่ผู้เรียกเปิดเองสำเร็จ (ก่อน rollback)', $result14Id > 0);
    $pdo->rollBack();

    $leftResult14 = fetchResultRow($pdo, $result14Id);
    check('14. zero-trace: ไม่มีแถวใน audit_checklist_results เหลือหลัง rollback', $leftResult14 === null);

    $leftItem14 = fetchChecklistRow($pdo, $item14Id);
    check('14. zero-trace: ไม่มีแถวใน audit_checklist เหลือหลัง rollback', $leftItem14 === null);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} catch (Throwable $e) {
    $anyFail = true;
    echo "FAIL - unexpected exception: " . get_class($e) . ": " . $e->getMessage() . "\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    cleanupAuditTestData($pdo);

    $leftChecklist = (int)$pdo->query(
        "SELECT COUNT(*) FROM `audit_checklist` WHERE code LIKE '" . ITEM_PREFIX . "%'"
    )->fetchColumn();
    $leftResultsOrphan = (int)$pdo->query(
        "SELECT COUNT(*) FROM `audit_checklist_results` r
         WHERE NOT EXISTS (SELECT 1 FROM `audit_checklist` ac WHERE ac.id = r.checklist_id)"
    )->fetchColumn();
    echo "cleanup: audit_checklist (__test_*) เหลือ {$leftChecklist} แถว (ต้องเป็น 0)\n";
    echo "cleanup: audit_checklist_results กำพร้าเหลือ {$leftResultsOrphan} แถว (ต้องเป็น 0)\n";
    if ($leftChecklist !== 0 || $leftResultsOrphan !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
