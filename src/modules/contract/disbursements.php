<?php
/**
 * src/modules/contract/disbursements.php
 *
 * ตั้งเบิกจ่ายเงินตามงวดงานสัญญา (disbursements) — E04, แผนสุดท้ายของเฟส 4
 *
 * หนึ่งใบต่อหนึ่งงวดงานที่ส่งมอบแล้วเท่านั้น (contract_milestones.status='delivered') single-action
 * ไม่มีขั้นตอนอนุมัติในระบบนี้ — จ่ายเลขที่เอกสารตอนสร้างทันที เหมือน contracts (E01)/
 * contract_guarantees (E02) — ดูสูตรคำนวณเต็มในหัวแผน E04
 */
require_once __DIR__ . '/contracts.php';
require_once __DIR__ . '/../shared/doc_number.php';

function createDisbursement(array $data, ?int $userId = null): int
{
    global $pdo;

    $milestoneId = (int)($data['contract_milestone_id'] ?? 0);
    $disbursementDate = trim((string)($data['disbursement_date'] ?? ''));
    if ($disbursementDate === '' || strtotime($disbursementDate) === false) {
        throw new InvalidArgumentException('กรุณาระบุวันที่ตั้งเบิก (disbursement_date) ให้ถูกต้อง');
    }

    $note = (isset($data['note']) && trim((string)$data['note']) !== '') ? trim((string)$data['note']) : null;

    // =================================================================
    // ทำทั้งหมดในหนึ่งธุรกรรม — ล็อกแถว contract_milestones (FOR UPDATE) กันตั้งเบิกซ้ำพร้อมกัน
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $msStmt = $pdo->prepare(
            "SELECT cm.*, c.wht_rate, c.fiscal_year_id, c.status AS contract_status
             FROM `contract_milestones` cm
             JOIN `contracts` c ON c.id = cm.contract_id
             WHERE cm.id = ? FOR UPDATE"
        );
        $msStmt->execute([$milestoneId]);
        $milestone = $msStmt->fetch(PDO::FETCH_ASSOC);
        if ($milestone === false) {
            throw new InvalidArgumentException("ไม่พบงวดงานรหัส {$milestoneId}");
        }
        if ($milestone['contract_status'] !== 'active') {
            throw new InvalidArgumentException(
                "สัญญานี้มีสถานะ '{$milestone['contract_status']}' ไม่สามารถตั้งเบิกได้"
            );
        }
        if ($milestone['status'] !== 'delivered') {
            throw new InvalidArgumentException(
                "งวดงานรหัส {$milestoneId} ยังไม่ได้บันทึกวันที่ส่งมอบ (status ต้องเป็น delivered) ตั้งเบิกไม่ได้"
            );
        }
        if (!empty($milestone['delivered_date']) && strtotime($disbursementDate) < strtotime((string)$milestone['delivered_date'])) {
            throw new InvalidArgumentException('วันที่ตั้งเบิกต้องไม่ก่อนวันที่ส่งมอบงวดงาน');
        }

        $dupStmt = $pdo->prepare("SELECT id FROM `disbursements` WHERE contract_milestone_id = ?");
        $dupStmt->execute([$milestoneId]);
        if ($dupStmt->fetchColumn() !== false) {
            throw new RuntimeException("งวดงานรหัส {$milestoneId} ถูกตั้งเบิกไปแล้ว ตั้งเบิกซ้ำไม่ได้");
        }

        // ---- คำนวณตามสูตรที่กำหนดในหัวแผน E04 — ห้ามคำนวณค่าปรับเอง ใช้ที่ recordMilestoneDelivery()
        // คำนวณไว้แล้วเท่านั้น ----
        $amount = bcadd((string)$milestone['amount'], '0', 2);
        $whtAmount = bcdiv(bcmul($amount, (string)$milestone['wht_rate'], 4), '100', 2);
        $fineAmount = bcadd((string)($milestone['fine_amount'] ?? '0'), '0', 2);
        $netAmount = bcsub(bcsub($amount, $whtAmount, 2), $fineAmount, 2);

        if (bccomp($netAmount, '0', 2) < 0) {
            throw new InvalidArgumentException(
                "ยอดเบิกสุทธิ (net_amount) ติดลบ ({$netAmount}) — ค่าปรับ ({$fineAmount}) เกินยอดที่เบิกได้จริง "
                . "({$amount} - {$whtAmount}) กรุณาติดต่อผู้ดูแลระบบเพื่อดำเนินการเป็นกรณีพิเศษ ไม่สามารถตั้งเบิกผ่านหน้าจอนี้ได้"
            );
        }

        // ---- จ่ายเลขที่เอกสาร — หลังตรวจสอบทุกเงื่อนไขผ่านหมดแล้วเท่านั้น ----
        $docNo = nextDocNo('bill', (int)$milestone['fiscal_year_id']);

        $ins = $pdo->prepare(
            "INSERT INTO `disbursements`
                (doc_no, contract_id, contract_milestone_id, amount, wht_amount, fine_amount, net_amount,
                 disbursement_date, note, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([
            $docNo, $milestone['contract_id'], $milestoneId, $amount, $whtAmount, $fineAmount, $netAmount,
            $disbursementDate, $note, $userId,
        ]);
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

function disbursementGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT d.*, c.doc_no AS contract_doc_no, v.name AS vendor_name,
                cm.milestone_no, cm.percent AS milestone_percent,
                cm.due_date AS milestone_due_date, cm.delivered_date AS milestone_delivered_date
         FROM `disbursements` d
         LEFT JOIN `contracts` c ON c.id = d.contract_id
         LEFT JOIN `vendors` v ON v.id = c.vendor_id
         LEFT JOIN `contract_milestones` cm ON cm.id = d.contract_milestone_id
         WHERE d.id = ?"
    );
    $stmt->execute([$id]);
    $disbursement = $stmt->fetch(PDO::FETCH_ASSOC);

    return $disbursement === false ? null : $disbursement;
}

function disbursementList(array $filter = []): array
{
    global $pdo;

    $where = ['1=1'];
    $vals  = [];

    if (!empty($filter['contract_id'])) {
        $where[] = 'contract_id = ?';
        $vals[]  = (int)$filter['contract_id'];
    }

    $sql = "SELECT * FROM `disbursements` WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
