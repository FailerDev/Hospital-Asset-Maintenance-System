<?php
/**
 * src/modules/contract/guarantees.php
 *
 * หลักประกันสัญญา (contract_guarantees) — E02, แผนที่สองของเฟส 4
 *
 * สถานะเปลี่ยนแบบ state transition ธรรมดา (held -> returned หรือ held -> forfeited) ไม่ใช่
 * workflow อนุมัติ — จ่ายเลขที่เอกสารตอนสร้างทันที เหมือนคำสั่งแต่งตั้งคณะกรรมการของ D02
 */
require_once __DIR__ . '/../shared/doc_number.php';

function createGuarantee(array $data, ?int $userId = null): int
{
    global $pdo;

    // =================================================================
    // 1. ตรวจก่อนแตะฐานข้อมูล
    // =================================================================
    $contractId = (int)($data['contract_id'] ?? 0);
    $contractStmt = $pdo->prepare("SELECT fiscal_year_id, status FROM `contracts` WHERE id = ?");
    $contractStmt->execute([$contractId]);
    $contractRow = $contractStmt->fetch(PDO::FETCH_ASSOC);
    if ($contractRow === false) {
        throw new InvalidArgumentException("ไม่พบสัญญารหัส {$contractId}");
    }
    if ($contractRow['status'] !== 'active') {
        throw new InvalidArgumentException("สัญญารหัส {$contractId} มีสถานะ '{$contractRow['status']}' ไม่สามารถบันทึกหลักประกันใหม่ได้");
    }
    $fiscalYearId = (int)$contractRow['fiscal_year_id'];

    $guaranteeKind = (string)($data['guarantee_kind'] ?? '');
    if (!in_array($guaranteeKind, ['ซอง', 'สัญญา', 'ผลงาน'], true)) {
        throw new InvalidArgumentException(
            "guarantee_kind ไม่ถูกต้อง: \"{$guaranteeKind}\" ต้องเป็นหนึ่งใน ซอง, สัญญา, ผลงาน"
        );
    }

    $amountRaw = $data['amount'] ?? null;
    $amountStr = is_scalar($amountRaw) ? trim((string)$amountRaw) : '';
    if ($amountStr === '' || !preg_match('/^-?\d+(\.\d+)?$/', $amountStr)) {
        throw new InvalidArgumentException('กรุณาระบุมูลค่าหลักประกัน (amount) เป็นตัวเลข');
    }
    $amount = bcadd($amountStr, '0', 2);
    if (bccomp($amount, '0', 2) <= 0) {
        throw new InvalidArgumentException("มูลค่าหลักประกันต้องมากกว่า 0 (ได้รับ {$amount})");
    }

    $receivedDate = trim((string)($data['received_date'] ?? ''));
    if ($receivedDate === '' || strtotime($receivedDate) === false) {
        throw new InvalidArgumentException('กรุณาระบุวันที่รับหลักประกัน (received_date) ให้ถูกต้อง');
    }

    $expiryDate = trim((string)($data['expiry_date'] ?? ''));
    if ($expiryDate === '' || strtotime($expiryDate) === false) {
        throw new InvalidArgumentException('กรุณาระบุวันหมดอายุหลักประกัน (expiry_date) ให้ถูกต้อง');
    }
    if (strtotime($expiryDate) < strtotime($receivedDate)) {
        throw new InvalidArgumentException('วันหมดอายุ (expiry_date) ต้องไม่ก่อนวันที่รับหลักประกัน (received_date)');
    }

    $issuer = (isset($data['issuer']) && trim((string)$data['issuer']) !== '') ? trim((string)$data['issuer']) : null;
    $referenceNo = (isset($data['reference_no']) && trim((string)$data['reference_no']) !== '')
        ? trim((string)$data['reference_no']) : null;

    // =================================================================
    // 2. ทำทั้งหมดในหนึ่งธุรกรรม — เข้าร่วม transaction ของผู้เรียกถ้ามีอยู่แล้ว
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        // ---- จ่ายเลขที่เอกสาร — ต้องเป็นคำสั่งแรกในธุรกรรม หลังข้อ 1 ผ่านหมดแล้วเท่านั้น ----
        $docNo = nextDocNo('bond', (int)$fiscalYearId);

        $stmt = $pdo->prepare(
            "INSERT INTO `contract_guarantees`
                (doc_no, contract_id, guarantee_kind, amount, issuer, reference_no,
                 received_date, expiry_date, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'held', ?)"
        );
        $stmt->execute([
            $docNo, $contractId, $guaranteeKind, $amount, $issuer, $referenceNo,
            $receivedDate, $expiryDate, $userId,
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

function _guaranteeStatus(int $id): ?string
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT status FROM `contract_guarantees` WHERE id = ?");
    $stmt->execute([$id]);
    $status = $stmt->fetchColumn();

    return $status === false ? null : (string)$status;
}

/**
 * คืนหลักประกัน — ทำได้เฉพาะตอนสถานะเป็น held เท่านั้น
 */
function returnGuarantee(int $id, string $returnDate, ?int $userId = null): void
{
    global $pdo;

    $returnDate = trim($returnDate);
    if ($returnDate === '' || strtotime($returnDate) === false) {
        throw new InvalidArgumentException('กรุณาระบุวันที่คืนหลักประกัน (return_date) ให้ถูกต้อง');
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT status, received_date FROM `contract_guarantees` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$id]);
        $row = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new InvalidArgumentException("ไม่พบหลักประกันรหัส {$id}");
        }
        if ($row['status'] !== 'held') {
            throw new RuntimeException("หลักประกันรหัส {$id} มีสถานะ '{$row['status']}' อยู่แล้ว คืนซ้ำไม่ได้");
        }
        if (!empty($row['received_date']) && strtotime($returnDate) < strtotime((string)$row['received_date'])) {
            throw new InvalidArgumentException('วันที่คืนหลักประกันต้องไม่ก่อนวันที่รับหลักประกัน');
        }

        $stmt = $pdo->prepare("UPDATE `contract_guarantees` SET status = 'returned', return_date = ? WHERE id = ? AND status = 'held'");
        $stmt->execute([$returnDate, $id]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException("หลักประกันรหัส {$id} ถูกเปลี่ยนสถานะไปก่อนหน้าแล้ว");
        }

        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ริบหลักประกัน — ทำได้เฉพาะตอนสถานะเป็น held เท่านั้น ต้องระบุเหตุผลเสมอ
 */
function forfeitGuarantee(int $id, string $reason, ?int $userId = null): void
{
    global $pdo;

    $reason = trim($reason);
    if ($reason === '') {
        throw new InvalidArgumentException('กรุณาระบุเหตุผลการริบหลักประกัน (reason)');
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT status FROM `contract_guarantees` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$id]);
        $status = $lockStmt->fetchColumn();
        if ($status === false) {
            throw new InvalidArgumentException("ไม่พบหลักประกันรหัส {$id}");
        }
        if ((string)$status !== 'held') {
            throw new RuntimeException("หลักประกันรหัส {$id} มีสถานะ '{$status}' อยู่แล้ว ริบซ้ำไม่ได้");
        }

        $stmt = $pdo->prepare("UPDATE `contract_guarantees` SET status = 'forfeited', forfeit_reason = ? WHERE id = ? AND status = 'held'");
        $stmt->execute([$reason, $id]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException("หลักประกันรหัส {$id} ถูกเปลี่ยนสถานะไปก่อนหน้าแล้ว");
        }

        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function guaranteeGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT cg.*, c.doc_no AS contract_doc_no, v.name AS vendor_name
         FROM `contract_guarantees` cg
         LEFT JOIN `contracts` c ON c.id = cg.contract_id
         LEFT JOIN `vendors` v ON v.id = c.vendor_id
         WHERE cg.id = ?"
    );
    $stmt->execute([$id]);
    $guarantee = $stmt->fetch(PDO::FETCH_ASSOC);

    return $guarantee === false ? null : $guarantee;
}

function guaranteeList(array $filter = []): array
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

    $sql = "SELECT * FROM `contract_guarantees` WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
