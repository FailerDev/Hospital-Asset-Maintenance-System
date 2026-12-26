<?php
// tools/verify_approval.php — ตรวจโมดูลอนุมัติกลาง (src/modules/shared/approval.php)
// Run: /c/xampp/php/php.exe tools/verify_approval.php
//
// ใช้ throw แทน exit(1) เมื่อเทสต์ล้ม เพราะ exit() ข้าม finally block ของ PHP ไปเลย
// (รูปแบบเดียวกับ tools/verify_attachments.php) — เทสต์ด้านล่างสร้างผู้ใช้ทดสอบชั่วคราว
// และแถวในตาราง approvals จริงในฐานข้อมูล ถ้าเทสต์ล้มกลางคันต้องให้ finally เก็บกวาดเสมอ

session_start();
require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/shared/approval.php';

class VerifyCheckFailed extends RuntimeException {}

$anyFail = false;

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

// =============================================================================
// เตรียมข้อมูลทดสอบ: ผู้ใช้ทดสอบ prefix __apvtest_ (ตรวจก่อนว่าไม่มีผู้ใช้จริงชื่อขึ้นต้นแบบนี้)
// entity ทดสอบหนึ่งตัว
// =============================================================================
$existingRealUser = (int)$pdo->query(
    "SELECT COUNT(*) FROM users WHERE username LIKE '\\_\\_apvtest\\_%'"
)->fetchColumn();
if ($existingRealUser > 0) {
    echo "FAIL - พบผู้ใช้ที่ชื่อขึ้นต้นด้วย __apvtest_ อยู่แล้วในฐานข้อมูล หยุดเพื่อความปลอดภัย ตรวจสอบด้วยตนเองก่อน\n";
    exit(1);
}

$testTag = '__apvtest_' . bin2hex(random_bytes(4));
$createdUserIds = []; // ลบตอนจบ (ถ้ายังไม่ถูกลบไปก่อนแล้วโดยเทสต์ข้อ 10)
$entityType = 'test_entity';
$entityId   = 950001;

try {
    // ---- ผู้ใช้ทดสอบ ----
    $insUser = $pdo->prepare(
        "INSERT INTO users (username, password, fullname, position, department, status)
         VALUES (?, '-', ?, 'ทดสอบ', 'ทดสอบ', 'active')"
    );
    $insUser->execute([$testTag . '_approver', 'ผู้อนุมัติทดสอบ']);
    $approverId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $approverId;

    // =========================================================================
    // 1. บันทึกอนุมัติขั้น 1 แล้ว approvalTrail คืน 1 แถว พร้อมชื่อผู้อนุมัติ
    // =========================================================================
    $id1 = recordDecision($entityType, $entityId, 1, 'approve', 'เห็นชอบ', null, $approverId);
    check("1. recordDecision คืน id > 0", $id1 > 0);
    $trail1 = approvalTrail($entityType, $entityId);
    check("1. approvalTrail คืน 1 แถว", count($trail1) === 1);
    check("1. แถวมีชื่อผู้อนุมัติถูกต้อง", $trail1[0]['approver_name'] === 'ผู้อนุมัติทดสอบ');

    // =========================================================================
    // 2. isApproved(requiredSteps=1) คืนจริง
    // =========================================================================
    check("2. isApproved(1) คืนจริงหลังอนุมัติขั้น 1", isApproved($entityType, $entityId, 1) === true);

    // =========================================================================
    // 3. isApproved(requiredSteps=2) คืนเท็จ เพราะขั้น 2 ยังไม่มีการตัดสินใจ
    // =========================================================================
    check("3. isApproved(2) คืนเท็จ เพราะขั้น 2 ยังไม่มีการตัดสินใจ", isApproved($entityType, $entityId, 2) === false);

    // =========================================================================
    // 4. บันทึกไม่อนุมัติขั้น 1 (แถวใหม่ ไม่ทับแถวเดิม) แล้ว isApproved คืนเท็จ
    // =========================================================================
    $id2 = recordDecision($entityType, $entityId, 1, 'reject', 'ไม่ครบเอกสาร', null, $approverId);
    check("4. recordDecision (reject) คืน id > 0", $id2 > 0);
    check("4. isApproved(1) คืนเท็จ เพราะการตัดสินใจล่าสุดของขั้น 1 คือไม่อนุมัติ", isApproved($entityType, $entityId, 1) === false);

    // =========================================================================
    // 5. บันทึกอนุมัติขั้น 1 อีกครั้ง แล้ว isApproved กลับมาเป็นจริง และ trail มี 3 แถว ไม่ใช่ 1
    //    ข้อนี้สำคัญที่สุดข้อหนึ่ง: พิสูจน์ว่าร่องรอยเก็บครบทุกครั้ง ไม่ใช่เขียนทับ
    // =========================================================================
    $id3 = recordDecision($entityType, $entityId, 1, 'approve', 'แก้ไขครบแล้ว', null, $approverId);
    check("5. recordDecision (approve ครั้งที่สอง) คืน id > 0", $id3 > 0);
    check("5. isApproved(1) กลับมาเป็นจริง", isApproved($entityType, $entityId, 1) === true);
    $trail5 = approvalTrail($entityType, $entityId);
    check("5. approvalTrail มี 3 แถว ไม่ใช่ 1 (ร่องรอยเก็บครบทุกครั้ง ไม่เขียนทับ)", count($trail5) === 3);
    $decisions5 = array_column($trail5, 'decision');
    check("5. ลำดับการตัดสินใจในร่องรอยคือ approve, reject, approve ตามเวลาจริง",
        $decisions5 === ['approve', 'reject', 'approve']);

    // =========================================================================
    // 6. decision ที่ไม่ใช่ approve หรือ reject โยน InvalidArgumentException
    // =========================================================================
    $threw6 = false;
    try {
        recordDecision($entityType, $entityId, 1, 'maybe', null, null, $approverId);
    } catch (InvalidArgumentException $e) {
        $threw6 = true;
    }
    check("6. decision ที่ไม่ใช่ approve/reject โยน InvalidArgumentException", $threw6 === true);

    // =========================================================================
    // 7. step_no เป็น 0 หรือติดลบ โยน InvalidArgumentException
    // =========================================================================
    $threw7a = false;
    try {
        recordDecision($entityType, $entityId, 0, 'approve', null, null, $approverId);
    } catch (InvalidArgumentException $e) {
        $threw7a = true;
    }
    check("7. step_no = 0 โยน InvalidArgumentException", $threw7a === true);

    $threw7b = false;
    try {
        recordDecision($entityType, $entityId, -1, 'approve', null, null, $approverId);
    } catch (InvalidArgumentException $e) {
        $threw7b = true;
    }
    check("7. step_no ติดลบ โยน InvalidArgumentException", $threw7b === true);

    // =========================================================================
    // 8. อนุมัติครบขั้น 1 และ 2 แล้ว isApproved(2) คืนจริง
    // =========================================================================
    $id8 = recordDecision($entityType, $entityId, 2, 'approve', null, null, $approverId);
    check("8. recordDecision ขั้น 2 คืน id > 0", $id8 > 0);
    check("8. isApproved(2) คืนจริงเมื่อครบทั้งขั้น 1 และ 2", isApproved($entityType, $entityId, 2) === true);

    // =========================================================================
    // 9. อนุมัติเฉพาะขั้น 2 โดยข้ามขั้น 1 แล้ว isApproved(2) คืนเท็จ (entity ใหม่ ไม่ปนกับข้อ 8)
    // =========================================================================
    $entityId9 = 950002;
    $id9 = recordDecision($entityType, $entityId9, 2, 'approve', null, null, $approverId);
    check("9. recordDecision ขั้น 2 (ข้ามขั้น 1) คืน id > 0", $id9 > 0);
    check("9. isApproved(2) คืนเท็จ เพราะขั้น 1 ยังไม่มีการตัดสินใจเลย (ข้ามขั้นตอนไม่ได้)",
        isApproved($entityType, $entityId9, 2) === false);

    // =========================================================================
    // 10. ลบผู้ใช้ที่เป็นผู้อนุมัติ แล้ว approvalTrail ยังคืนแถวนั้นได้ ไม่ error
    //     และแสดงว่าผู้อนุมัติถูกลบแล้ว — ข้อนี้สำคัญที่สุดคู่กับข้อ 5
    // =========================================================================
    $countBefore10 = count(approvalTrail($entityType, $entityId));
    $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$approverId]);
    $createdUserIds = array_values(array_diff($createdUserIds, [$approverId])); // ลบไปแล้ว ไม่ต้องลบซ้ำใน finally

    $trail10 = approvalTrail($entityType, $entityId);
    check("10. approvalTrail ยังคืนจำนวนแถวเท่าเดิมหลังลบผู้ใช้ (ไม่มีแถวหายไปจาก JOIN)",
        count($trail10) === $countBefore10);
    $allDeletedMarked = true;
    foreach ($trail10 as $row) {
        if ($row['approver_id'] !== null || $row['approver_name'] !== 'ผู้อนุมัติถูกลบแล้ว') {
            $allDeletedMarked = false;
        }
    }
    check("10. ทุกแถวแสดง approver_id เป็น null และ approver_name บอกว่าผู้อนุมัติถูกลบแล้ว", $allDeletedMarked === true);

    $lastAfterDelete = lastDecision($entityType, $entityId);
    check("10. lastDecision ยังทำงานได้ปกติไม่ error หลังผู้อนุมัติถูกลบ", $lastAfterDelete !== null);
    check("10. lastDecision แสดงว่าผู้อนุมัติถูกลบแล้วเช่นกัน", $lastAfterDelete['approver_name'] === 'ผู้อนุมัติถูกลบแล้ว');

    echo "ALL PASS\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
    echo "หยุดที่: {$e->getMessage()}\n";
} finally {
    // ---- เก็บกวาดทุกเส้นทางออก: แถวใน approvals ของ entity ทดสอบทั้งสองตัว ----
    $pdo->prepare("DELETE FROM approvals WHERE entity_type = ? AND entity_id IN (?, ?)")
        ->execute([$entityType, $entityId, $entityId9 ?? 0]);
    // ---- ผู้ใช้ทดสอบที่เหลือ (ข้อ 10 ลบ approverId ไปแล้วเองตรง ๆ) ----
    if ($createdUserIds) {
        $in = implode(',', array_fill(0, count($createdUserIds), '?'));
        $pdo->prepare("DELETE FROM users WHERE id IN ({$in})")->execute($createdUserIds);
    }
}

exit(!empty($anyFail) ? 1 : 0);
