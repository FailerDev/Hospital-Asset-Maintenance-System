<?php
/**
 * src/modules/contract/inspections.php
 *
 * ตรวจรับพัสดุ (inspections / inspection_items / inspection_committee_signoffs) — E03,
 * แผนที่สามของเฟส 4
 *
 * รูปแบบ: draft -> เพิ่มรายการ (addInspectionItem) + กรรมการลงนามรับ/ไม่รับทีละคน
 * (recordInspectionSignoff) -> ปิดการตรวจรับ (finalizeInspection ในไฟล์ inspections_finalize.php
 * แยกต่างหาก เพราะเป็นจุดเสี่ยงสูงสุดของโครงการ) เมื่อกรรมการครบองค์ประชุมแล้วเท่านั้น — เหมือน
 * tor_documents (D05) ไม่ใช่รูปแบบสร้าง+อนุมัติของตารางกลาง approvals เพราะการตัดสินใจที่นี่เป็น
 * "กรรมการ N คนต้องลงนามครบ" ไม่ใช่ผู้อนุมัติคนเดียวตามลำดับขั้น (step_no) ที่ approvals
 * ออกแบบมารองรับ — ดูเหตุผลเต็มในหัวแผน E03
 */
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/fiscal_year.php';

function createInspection(array $data, ?int $userId = null): int
{
    global $pdo;

    // =================================================================
    // 1. ตรวจก่อนแตะฐานข้อมูล (นอกจาก query อ่านเพื่อตรวจสอบ)
    // =================================================================
    $committeeId = (int)($data['committee_id'] ?? 0);
    $committeeStmt = $pdo->prepare("SELECT status FROM `committees` WHERE id = ?");
    $committeeStmt->execute([$committeeId]);
    $committeeStatus = $committeeStmt->fetchColumn();
    if ($committeeStatus === false) {
        throw new InvalidArgumentException("ไม่พบคณะกรรมการรหัส {$committeeId}");
    }
    if ($committeeStatus !== 'active') {
        throw new InvalidArgumentException("คณะกรรมการรหัส {$committeeId} ถูกยุบไปแล้ว ใช้ตรวจรับไม่ได้");
    }

    $memberCountStmt = $pdo->prepare("SELECT COUNT(*) FROM `committee_members` WHERE committee_id = ?");
    $memberCountStmt->execute([$committeeId]);
    if ((int)$memberCountStmt->fetchColumn() === 0) {
        throw new InvalidArgumentException("คณะกรรมการรหัส {$committeeId} ไม่มีรายชื่อกรรมการ ใช้ตรวจรับไม่ได้");
    }

    $contractId = null;
    if (isset($data['contract_id']) && $data['contract_id'] !== null && $data['contract_id'] !== '') {
        $contractId = (int)$data['contract_id'];
        $contractStmt = $pdo->prepare("SELECT status FROM `contracts` WHERE id = ?");
        $contractStmt->execute([$contractId]);
        $contractStatus = $contractStmt->fetchColumn();
        if ($contractStatus === false) {
            throw new InvalidArgumentException("ไม่พบสัญญารหัส {$contractId}");
        }
        if ($contractStatus !== 'active') {
            throw new InvalidArgumentException("สัญญารหัส {$contractId} มีสถานะ '{$contractStatus}' ไม่สามารถผูกกับใบตรวจรับใหม่ได้");
        }
    }

    $inspectionDate = trim((string)($data['inspection_date'] ?? ''));
    if ($inspectionDate === '' || strtotime($inspectionDate) === false) {
        throw new InvalidArgumentException('กรุณาระบุวันที่ตรวจรับ (inspection_date) ให้ถูกต้อง');
    }

    $deliveryNoteNo = (isset($data['delivery_note_no']) && trim((string)$data['delivery_note_no']) !== '')
        ? trim((string)$data['delivery_note_no']) : null;
    $invoiceNo = (isset($data['invoice_no']) && trim((string)$data['invoice_no']) !== '')
        ? trim((string)$data['invoice_no']) : null;

    $fiscalYearId = (isset($data['fiscal_year_id']) && $data['fiscal_year_id'] !== null && $data['fiscal_year_id'] !== '')
        ? (int)$data['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อน');
    }

    // =================================================================
    // 2. เขียน — ไม่มีการจ่ายเลขที่เอกสารตอนนี้ (จ่ายตอน finalize เท่านั้น เหมือน tor_documents)
    // =================================================================
    $stmt = $pdo->prepare(
        "INSERT INTO `inspections`
            (fiscal_year_id, contract_id, committee_id, delivery_note_no, invoice_no,
             inspection_date, result, status, created_by)
         VALUES (?, ?, ?, ?, ?, ?, 'pending', 'draft', ?)"
    );
    $stmt->execute([$fiscalYearId, $contractId, $committeeId, $deliveryNoteNo, $invoiceNo, $inspectionDate, $userId]);

    return (int)$pdo->lastInsertId();
}

/**
 * โหลดใบตรวจรับ + ตรวจว่ายังเป็น draft อยู่ (ยังแก้ไข/เพิ่มรายการ/ลงนามได้) โยน
 * InvalidArgumentException ถ้าไม่พบ, RuntimeException ถ้าปิดการตรวจรับไปแล้ว — ใช้ร่วมกันทั้งไฟล์นี้
 * และ inspections_finalize.php (Task 3) จึงต้องเป็นฟังก์ชันระดับไฟล์ ไม่ใช่ private/closure
 */
function _inspectionRequireDraft(int $inspectionId, bool $forUpdate = false): array
{
    global $pdo;

    $sql = "SELECT * FROM `inspections` WHERE id = ?" . ($forUpdate ? " FOR UPDATE" : "");
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$inspectionId]);
    $inspection = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($inspection === false) {
        throw new InvalidArgumentException("ไม่พบใบตรวจรับรหัส {$inspectionId}");
    }
    if ($inspection['status'] !== 'draft') {
        throw new RuntimeException("ใบตรวจรับรหัส {$inspectionId} ปิดการตรวจรับไปแล้ว แก้ไขเพิ่มเติมไม่ได้");
    }

    return $inspection;
}

function addInspectionItem(int $inspectionId, array $item, ?int $userId = null): int
{
    global $pdo;

    $targetType = (string)($item['target_type'] ?? '');
    if (!in_array($targetType, ['asset', 'material'], true)) {
        throw new InvalidArgumentException("target_type ไม่ถูกต้อง: \"{$targetType}\" ต้องเป็น asset หรือ material");
    }

    $qtyRaw = $item['qty'] ?? null;
    $qtyStr = is_scalar($qtyRaw) ? trim((string)$qtyRaw) : '';
    if ($qtyStr === '' || !preg_match('/^-?\d+(\.\d+)?$/', $qtyStr)) {
        throw new InvalidArgumentException('qty ต้องเป็นตัวเลข และไม่เป็นค่าว่าง');
    }
    $qty = bcadd($qtyStr, '0', 3);
    if (bccomp($qty, '0', 3) <= 0) {
        throw new InvalidArgumentException("qty ต้องมากกว่า 0 (ได้รับ {$qty})");
    }
    if ($targetType === 'asset' && (!preg_match('/^\d+(\.0+)?$/', $qtyStr) || bccomp($qty, '1', 3) < 0)) {
        throw new InvalidArgumentException('จำนวนครุภัณฑ์ (qty) ต้องเป็นจำนวนเต็มตั้งแต่ 1 ขึ้นไป');
    }

    $unitCostRaw = $item['unit_cost'] ?? null;
    $unitCostStr = is_scalar($unitCostRaw) ? trim((string)$unitCostRaw) : '';
    if ($unitCostStr === '' || !preg_match('/^-?\d+(\.\d+)?$/', $unitCostStr)) {
        throw new InvalidArgumentException('unit_cost ต้องเป็นตัวเลข และไม่เป็นค่าว่าง');
    }
    $unitCost = bcadd($unitCostStr, '0', 4);
    if (bccomp($unitCost, '0', 4) < 0) {
        throw new InvalidArgumentException("unit_cost ต้องไม่ติดลบ (ได้รับ {$unitCost})");
    }

    $materialId = null;
    $assetName = null;
    $assetCategoryId = null;

    if ($targetType === 'material') {
        $materialId = (int)($item['material_id'] ?? 0);
        $matStmt = $pdo->prepare("SELECT deleted_at FROM `materials` WHERE id = ?");
        $matStmt->execute([$materialId]);
        $deletedAt = $matStmt->fetchColumn();
        if ($deletedAt === false) {
            throw new InvalidArgumentException("ไม่พบวัสดุรหัส {$materialId}");
        }
        if ($deletedAt !== null) {
            throw new InvalidArgumentException("วัสดุรหัส {$materialId} ถูกปิดใช้งาน (soft delete) ไปแล้ว ตรวจรับเข้าไม่ได้");
        }
    } else {
        $assetName = trim((string)($item['asset_name'] ?? ''));
        if ($assetName === '') {
            throw new InvalidArgumentException('กรุณาระบุชื่อครุภัณฑ์ (asset_name)');
        }
        $assetCategoryId = (int)($item['asset_category_id'] ?? 0);
        $catStmt = $pdo->prepare("SELECT id FROM `asset_categories` WHERE id = ?");
        $catStmt->execute([$assetCategoryId]);
        if ($catStmt->fetchColumn() === false) {
            throw new InvalidArgumentException("ไม่พบหมวดครุภัณฑ์รหัส {$assetCategoryId}");
        }
    }

    $note = (isset($item['note']) && trim((string)$item['note']) !== '') ? trim((string)$item['note']) : null;

    // =================================================================
    // ทำทั้งหมดในหนึ่งธุรกรรม — ล็อกแถว inspections FOR UPDATE กันเพิ่มรายการพร้อม finalize
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        _inspectionRequireDraft($inspectionId, true);

        $noStmt = $pdo->prepare("SELECT COALESCE(MAX(item_no), 0) + 1 FROM `inspection_items` WHERE inspection_id = ?");
        $noStmt->execute([$inspectionId]);
        $itemNo = (int)$noStmt->fetchColumn();

        $ins = $pdo->prepare(
            "INSERT INTO `inspection_items`
                (inspection_id, item_no, target_type, material_id, asset_name, asset_category_id, qty, unit_cost, note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([$inspectionId, $itemNo, $targetType, $materialId, $assetName, $assetCategoryId, $qty, $unitCost, $note]);
        $id = (int)$pdo->lastInsertId();

        if ($owns) {
            $pdo->commit();
        }

        return $id;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * บันทึกลงนามของกรรมการหนึ่งคนสำหรับใบตรวจรับหนึ่งใบ — ผู้ใช้ลงนามได้เฉพาะในนามตัวเองเท่านั้น
 * ($userId ต้องเป็นสมาชิกของคณะกรรมการที่ผูกกับใบตรวจรับนี้จริง ค้นหาแถว committee_members เอง
 * ไม่รับ committee_member_id จากภายนอก) ป้องกันการลงนามแทนกัน — ดูเหตุผลในหัวแผน E03
 */
function recordInspectionSignoff(int $inspectionId, int $userId, string $decision, ?string $note = null): int
{
    global $pdo;

    if (!in_array($decision, ['accept', 'reject'], true)) {
        throw new InvalidArgumentException("decision ไม่ถูกต้อง: \"{$decision}\" ต้องเป็น accept หรือ reject");
    }

    $note = ($note !== null && trim($note) !== '') ? trim($note) : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $inspection = _inspectionRequireDraft($inspectionId, true);

        $memberStmt = $pdo->prepare(
            "SELECT id FROM `committee_members` WHERE committee_id = ? AND user_id = ?"
        );
        $memberStmt->execute([$inspection['committee_id'], $userId]);
        $committeeMemberId = $memberStmt->fetchColumn();
        if ($committeeMemberId === false) {
            throw new InvalidArgumentException('คุณไม่ได้เป็นกรรมการของคณะกรรมการที่ผูกกับใบตรวจรับนี้ ลงนามไม่ได้');
        }

        $dupStmt = $pdo->prepare(
            "SELECT id FROM `inspection_committee_signoffs` WHERE inspection_id = ? AND committee_member_id = ?"
        );
        $dupStmt->execute([$inspectionId, $committeeMemberId]);
        if ($dupStmt->fetchColumn() !== false) {
            throw new RuntimeException('คุณลงนามใบตรวจรับนี้ไปแล้ว ลงนามซ้ำไม่ได้');
        }

        $ins = $pdo->prepare(
            "INSERT INTO `inspection_committee_signoffs` (inspection_id, committee_member_id, decision, note)
             VALUES (?, ?, ?, ?)"
        );
        $ins->execute([$inspectionId, $committeeMemberId, $decision, $note]);
        $signoffId = (int)$pdo->lastInsertId();

        if ($owns) {
            $pdo->commit();
        }

        return $signoffId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * สถานะองค์ประชุมของใบตรวจรับหนึ่งใบ — ใช้ตัดสินว่าปิดการตรวจรับ (finalizeInspection) ได้หรือยัง
 * complete=true เมื่อกรรมการทุกคนของคณะกรรมการนั้นลงนามครบแล้ว (ไม่ใช่แค่ "เกินครึ่ง")
 *
 * @return array{total_members:int, signed:int, complete:bool, all_accepted:bool, any_rejected:bool}
 */
function inspectionQuorumStatus(int $inspectionId): array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT committee_id FROM `inspections` WHERE id = ?");
    $stmt->execute([$inspectionId]);
    $committeeId = $stmt->fetchColumn();
    if ($committeeId === false) {
        throw new InvalidArgumentException("ไม่พบใบตรวจรับรหัส {$inspectionId}");
    }

    $totalStmt = $pdo->prepare("SELECT COUNT(*) FROM `committee_members` WHERE committee_id = ?");
    $totalStmt->execute([$committeeId]);
    $total = (int)$totalStmt->fetchColumn();

    $signedStmt = $pdo->prepare(
        "SELECT COUNT(*) AS signed, SUM(decision = 'reject') AS rejected
         FROM `inspection_committee_signoffs` WHERE inspection_id = ?"
    );
    $signedStmt->execute([$inspectionId]);
    $row = $signedStmt->fetch(PDO::FETCH_ASSOC);
    $signed = (int)$row['signed'];
    $rejected = (int)$row['rejected'];

    return [
        'total_members' => $total,
        'signed'        => $signed,
        'complete'      => ($total > 0 && $signed >= $total),
        'all_accepted'  => ($signed > 0 && $rejected === 0 && $signed >= $total),
        'any_rejected'  => ($rejected > 0),
    ];
}

function inspectionGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT i.*, c.doc_no AS contract_doc_no, cm.committee_type, cm.doc_no AS committee_doc_no
         FROM `inspections` i
         LEFT JOIN `contracts` c ON c.id = i.contract_id
         LEFT JOIN `committees` cm ON cm.id = i.committee_id
         WHERE i.id = ?"
    );
    $stmt->execute([$id]);
    $inspection = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($inspection === false) {
        return null;
    }

    $itemStmt = $pdo->prepare(
        "SELECT ii.*, m.code AS material_code, m.name AS material_name, ac.name_th AS asset_category_name
         FROM `inspection_items` ii
         LEFT JOIN `materials` m ON m.id = ii.material_id
         LEFT JOIN `asset_categories` ac ON ac.id = ii.asset_category_id
         WHERE ii.inspection_id = ?
         ORDER BY ii.item_no ASC"
    );
    $itemStmt->execute([$id]);
    $inspection['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    $signoffStmt = $pdo->prepare(
        "SELECT s.*, cmem.role_in_committee, u.fullname, u.username
         FROM `inspection_committee_signoffs` s
         JOIN `committee_members` cmem ON cmem.id = s.committee_member_id
         JOIN `users` u ON u.id = cmem.user_id
         WHERE s.inspection_id = ?
         ORDER BY s.signed_at ASC"
    );
    $signoffStmt->execute([$id]);
    $inspection['signoffs'] = $signoffStmt->fetchAll(PDO::FETCH_ASSOC);

    $inspection['quorum'] = inspectionQuorumStatus($id);

    return $inspection;
}

function inspectionList(array $filter = []): array
{
    global $pdo;

    $where = ['1=1'];
    $vals  = [];

    if (!empty($filter['status'])) {
        $where[] = 'status = ?';
        $vals[]  = (string)$filter['status'];
    }
    if (!empty($filter['contract_id'])) {
        $where[] = 'contract_id = ?';
        $vals[]  = (int)$filter['contract_id'];
    }

    $sql = "SELECT * FROM `inspections` WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ตรวจว่าผู้ใช้เป็นสมาชิกคณะกรรมการที่ผูกกับใบตรวจรับนี้หรือไม่ (หรือคณะกรรมการใด ๆ ในระบบ)
 */
function isInspectionCommitteeMember(int $inspectionId, int $userId): bool
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT 1
         FROM `inspections` i
         JOIN `committee_members` cm ON cm.committee_id = i.committee_id
         WHERE i.id = ? AND cm.user_id = ?
         LIMIT 1"
    );
    $stmt->execute([$inspectionId, $userId]);

    return $stmt->fetchColumn() !== false;
}

/**
 * ผู้ใช้เป็นสมาชิกคณะกรรมการตรวจรับอย่างน้อยหนึ่งใบหรือไม่
 */
function userHasAssignedInspections(int $userId): bool
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT 1
         FROM `inspections` i
         JOIN `committee_members` cm ON cm.committee_id = i.committee_id
         WHERE cm.user_id = ?
         LIMIT 1"
    );
    $stmt->execute([$userId]);

    return $stmt->fetchColumn() !== false;
}

/**
 * รายการใบตรวจรับเฉพาะที่ผู้ใช้ได้รับแต่งตั้งเป็นกรรมการ (สำหรับกรรมการที่ไม่มีสิทธิ์ contract.inspection.perform)
 */
function inspectionListForMember(int $userId, array $filter = []): array
{
    global $pdo;

    $where = ['cm.user_id = ?'];
    $vals  = [$userId];

    if (!empty($filter['status'])) {
        $where[] = 'i.status = ?';
        $vals[]  = (string)$filter['status'];
    }
    if (!empty($filter['contract_id'])) {
        $where[] = 'i.contract_id = ?';
        $vals[]  = (int)$filter['contract_id'];
    }

    $sql = "SELECT DISTINCT i.*
            FROM `inspections` i
            JOIN `committee_members` cm ON cm.committee_id = i.committee_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY i.created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
