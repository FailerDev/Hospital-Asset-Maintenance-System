<?php
// src/modules/shared/approval.php — ตารางอนุมัติกลาง (approvals) ของ KNHRE
//
// ใช้ร่วมกันได้ทุกโมดูลที่ต้องมีขั้นตอนอนุมัติ (ใบขอซื้อขอจ้าง ใบเบิกพัสดุ การตรวจรับ ฯลฯ)
// ตาราง approvals คือ "ร่องรอยการตัดสินใจ" (audit trail) ไม่ใช่ "สถานะปัจจุบัน" —
// ทุกครั้งที่มีการอนุมัติหรือไม่อนุมัติจะถูกบันทึกเป็นแถวใหม่เสมอ ไม่มีการ UPDATE ทับแถวเดิม
// เพราะเอกสารที่ถูกไม่อนุมัติแล้วแก้ไขส่งใหม่ต้องมีหลักฐานครบทั้งสองครั้งให้ สตง. ตรวจย้อนหลังได้
//
// การตรวจว่าขั้นหนึ่ง ๆ "อนุมัติแล้ว" หรือไม่ ใช้การตัดสินใจล่าสุดของขั้นนั้นเท่านั้น
// (เรียงตาม decided_at แล้ว id เป็นตัวตัดสินเมื่อเวลาเท่ากัน) ไม่ใช่การมีแถวอยู่ในตาราง

/**
 * บันทึกการตัดสินใจอนุมัติ/ไม่อนุมัติหนึ่งครั้งลงร่องรอย (เพิ่มแถวใหม่เสมอ ไม่เคย UPDATE ทับ)
 *
 * **โมดูลนี้ไม่ตรวจสิทธิ์เอง** — การตรวจว่าผู้ใช้คนนี้อนุมัติเอกสารฉบับนี้ได้หรือไม่
 * (รวมถึงกฎห้ามอนุมัติเอกสารที่ตนเองสร้าง) เป็นหน้าที่ของ canApprove() ใน permission.php
 * หน้าเว็บทุกหน้าต้องเรียก canApprove() ก่อนเรียก recordDecision() เสมอ ห้ามข้าม
 *
 * @param string      $entityType ชนิดของเอกสาร เช่น 'procurement_request'
 * @param int         $entityId   id ของเอกสารนั้น
 * @param int         $stepNo     ลำดับขั้นการอนุมัติ ต้องมากกว่า 0
 * @param string      $decision   'approve' หรือ 'reject' เท่านั้น
 * @param ?string     $comment    หมายเหตุประกอบการตัดสินใจ (ถ้ามี)
 * @param ?string     $contentHash hash ของเนื้อหาเอกสาร ณ เวลาที่อนุมัติ (ถ้ามี ใช้พิสูจน์ภายหลังว่าเอกสารไม่ถูกแก้ไขหลังอนุมัติ)
 * @param ?int        $userId     ผู้อนุมัติ — null เมื่อไม่ระบุจะใช้ผู้ใช้จาก session
 *
 * @return int id ของแถวที่สร้างในตาราง approvals
 * @throws InvalidArgumentException เมื่อ decision ไม่ใช่ approve/reject, step_no <= 0,
 *                                  หรือ approver ที่ระบุไม่มีอยู่จริงในตาราง users
 */
function recordDecision(
    string $entityType,
    int $entityId,
    int $stepNo,
    string $decision,
    ?string $comment = null,
    ?string $contentHash = null,
    ?int $userId = null
): int {
    global $pdo;

    if (!in_array($decision, ['approve', 'reject'], true)) {
        throw new InvalidArgumentException("decision ต้องเป็น 'approve' หรือ 'reject' เท่านั้น ได้รับ: '{$decision}'");
    }
    if ($stepNo <= 0) {
        throw new InvalidArgumentException("step_no ต้องมากกว่า 0 ได้รับ: {$stepNo}");
    }

    $approverId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0);
    $checkUser = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id = ?");
    $checkUser->execute([$approverId]);
    if ((int)$checkUser->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบผู้ใช้ id {$approverId} ในตาราง users — ระบุ approver ที่มีอยู่จริง หรือ login ก่อนเรียกฟังก์ชันนี้");
    }

    // ip เก็บ null เมื่อไม่มีค่า ไม่ใช่สตริงว่าง — สคริปต์ CLI/ทดสอบไม่มี REMOTE_ADDR
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    if ($ip === '') {
        $ip = null;
    }

    $stmt = $pdo->prepare(
        "INSERT INTO approvals (entity_type, entity_id, step_no, approver_id, decision, comment, content_hash, ip)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$entityType, $entityId, $stepNo, $approverId, $decision, $comment, $contentHash, $ip]);

    return (int)$pdo->lastInsertId();
}

/**
 * ร่องรอยการอนุมัติทั้งหมดของเอกสารหนึ่งฉบับ เรียงตาม step_no แล้ว decided_at (เก่าไปใหม่)
 *
 * ใช้ LEFT JOIN กับ users เสมอ (ห้าม INNER JOIN) เพราะผู้อนุมัติอาจถูกลบบัญชีไปแล้ว
 * (fk_apv_user ตั้ง ON DELETE SET NULL ไว้) แต่แถวร่องรอยยังต้องอ่านได้เสมอ — นี่คือหลักฐาน
 * ที่ สตง. ตรวจ การใช้ INNER JOIN จะทำให้แถวเหล่านี้หายไปจากผลลัพธ์อย่างเงียบ ๆ ซึ่งยอมรับไม่ได้
 *
 * แต่ละแถวมีคีย์ approver_name เป็นชื่อจริงถ้าบัญชียังอยู่ หรือข้อความบอกว่าถูกลบแล้วถ้าไม่อยู่
 *
 * @return array<int,array>
 */
function approvalTrail(string $entityType, int $entityId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT a.*, u.fullname
         FROM approvals a
         LEFT JOIN users u ON u.id = a.approver_id
         WHERE a.entity_type = ? AND a.entity_id = ?
         ORDER BY a.step_no ASC, a.decided_at ASC, a.id ASC"
    );
    $stmt->execute([$entityType, $entityId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$row) {
        if ($row['approver_id'] === null) {
            $row['approver_name'] = 'ผู้อนุมัติถูกลบแล้ว';
        } else {
            $row['approver_name'] = $row['fullname'];
        }
    }
    unset($row);

    return $rows;
}

/**
 * การตัดสินใจล่าสุด (ไม่จำกัดขั้น) ของเอกสารหนึ่งฉบับ หรือ null ถ้ายังไม่เคยมีการตัดสินใจเลย
 */
function lastDecision(string $entityType, int $entityId): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT a.*, u.fullname
         FROM approvals a
         LEFT JOIN users u ON u.id = a.approver_id
         WHERE a.entity_type = ? AND a.entity_id = ?
         ORDER BY a.decided_at DESC, a.id DESC
         LIMIT 1"
    );
    $stmt->execute([$entityType, $entityId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    $row['approver_name'] = $row['approver_id'] === null ? 'ผู้อนุมัติถูกลบแล้ว' : $row['fullname'];
    return $row;
}

/**
 * เอกสารนี้ผ่านการอนุมัติครบทุกขั้นตั้งแต่ 1 ถึง $requiredSteps แล้วหรือยัง
 *
 * คืนจริงก็ต่อเมื่อทุกขั้น 1..$requiredSteps มีการตัดสินใจ "ล่าสุด" ของขั้นนั้นเป็น approve
 * ขั้นใดขั้นหนึ่งที่ยังไม่มีการตัดสินใจเลย ("ข้าม" ไปอนุมัติขั้นถัดไปก่อน) ถือว่าไม่อนุมัติ
 * เช่นเดียวกับขั้นที่การตัดสินใจล่าสุดคือ reject — ทั้งสองกรณีนี้ต้องคืนเท็จเหมือนกัน
 * มิฉะนั้นจะเปิดช่องให้ข้ามขั้นตอนแล้วดูเหมือนอนุมัติครบ
 */
function isApproved(string $entityType, int $entityId, int $requiredSteps = 1): bool
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT decision FROM approvals
         WHERE entity_type = ? AND entity_id = ? AND step_no = ?
         ORDER BY decided_at DESC, id DESC
         LIMIT 1"
    );

    for ($step = 1; $step <= $requiredSteps; $step++) {
        $stmt->execute([$entityType, $entityId, $step]);
        $decision = $stmt->fetchColumn();
        // false = ไม่มีแถวเลยสำหรับขั้นนี้ (ไม่ใช่การตัดสินใจ), 'reject' = ตัดสินใจแล้วแต่ไม่อนุมัติ
        // ทั้งสองกรณีถือว่าขั้นนี้ยังไม่อนุมัติเหมือนกัน
        if ($decision !== 'approve') {
            return false;
        }
    }

    return true;
}
