<?php
/**
 * src/modules/assets/loans.php
 *
 * ระบบยืม-คืนครุภัณฑ์ เครื่องสำรองระหว่างซ่อม และให้ยืมดูแลผู้ป่วยต่อเนื่องที่บ้าน (Module A2)
 * - จ่ายเลขที่เอกสาร 'aln' (ยอ.NNN/2569)
 * - รองรับ 3 รูปแบบ:
 *   1. inter_ward       : ยืม-คืนระหว่างหอผู้ป่วย/หน่วยงาน (เช่น ยืม Infusion Pump, เครื่องดูดเสมหะ)
 *   2. repair_backup    : จ่ายเครื่องสำรองจากศูนย์เครื่องมือแพทย์ให้หอผู้ป่วยใช้ระหว่างรอซ่อม (ผูก repairs.replacement_loan_id)
 *   3. patient_homeward : ให้ผู้ป่วยติดเตียง/Home-Ward ยืมไปใช้ที่บ้าน (เก็บเฉพาะ SHA-256 hash ของเลข 13 หลักตามหลัก PDPA)
 */
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';

const ASSET_LOAN_KINDS             = ['inter_ward', 'repair_backup', 'patient_homeward'];
const ASSET_LOAN_RETURN_CONDITIONS = ['good', 'needs_cleaning', 'damaged'];

/**
 * บันทึกการให้ยืมครุภัณฑ์ (จ่ายเลขที่เอกสาร ยอ. และปรับ assets.loan_status ทันที)
 */
function createAssetLoan(array $data, ?int $userId = null): int
{
    global $pdo;

    $loanKind = (string)($data['loan_kind'] ?? 'inter_ward');
    if (!in_array($loanKind, ASSET_LOAN_KINDS, true)) {
        throw new InvalidArgumentException('รูปแบบการยืมครุภัณฑ์ (loan_kind) ไม่ถูกต้อง');
    }

    $assetId = (int)($data['asset_id'] ?? 0);
    if ($assetId <= 0) {
        throw new InvalidArgumentException('กรุณาเลือกครุภัณฑ์ที่ต้องการให้ยืม');
    }

    $borrowerName = trim((string)($data['borrower_name'] ?? ''));
    if ($borrowerName === '' || mb_strlen($borrowerName) > 150) {
        throw new InvalidArgumentException('กรุณาระบุชื่อผู้ยืม/ผู้รับมอบ (ความยาวไม่เกิน 150 ตัวอักษร)');
    }

    $dueDate = trim((string)($data['due_date'] ?? ''));
    $dtDue   = DateTime::createFromFormat('Y-m-d', $dueDate);
    if ($dueDate === '' || !$dtDue || $dtDue->format('Y-m-d') !== $dueDate) {
        throw new InvalidArgumentException('กรุณาระบุวันครบกำหนดคืน (due_date) ในรูปแบบ YYYY-MM-DD ให้ถูกต้อง');
    }

    $loanDateRaw = trim((string)($data['loan_date'] ?? date('Y-m-d H:i:s')));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $loanDateRaw)) {
        $loanDate = $loanDateRaw . ' ' . date('H:i:s');
    } elseif (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $loanDateRaw)) {
        $loanDate = str_replace('T', ' ', $loanDateRaw);
        if (strlen($loanDate) === 16) {
            $loanDate .= ':00';
        }
    } else {
        throw new InvalidArgumentException('รูปแบบวันเวลาที่ยืม (loan_date) ไม่ถูกต้อง');
    }

    $borrowerDeptId  = !empty($data['borrower_department_id']) ? (int)$data['borrower_department_id'] : null;
    $borrowerUserId  = !empty($data['borrower_user_id']) ? (int)$data['borrower_user_id'] : null;
    $borrowerPhone   = isset($data['borrower_phone']) && trim((string)$data['borrower_phone']) !== ''
        ? mb_substr(trim((string)$data['borrower_phone']), 0, 30) : null;
    $patientHn       = isset($data['patient_hn']) && trim((string)$data['patient_hn']) !== ''
        ? mb_substr(trim((string)$data['patient_hn']), 0, 30) : null;
    $caregiverAddr   = isset($data['caregiver_address']) && trim((string)$data['caregiver_address']) !== ''
        ? mb_substr(trim((string)$data['caregiver_address']), 0, 500) : null;
    $linkedRepairId  = !empty($data['linked_repair_id']) ? (int)$data['linked_repair_id'] : null;
    $outCondition    = isset($data['out_condition']) && trim((string)$data['out_condition']) !== ''
        ? mb_substr(trim((string)$data['out_condition']), 0, 255) : 'พร้อมใช้งาน';
    $note            = isset($data['note']) && trim((string)$data['note']) !== ''
        ? mb_substr(trim((string)$data['note']), 0, 500) : null;

    if ($loanKind === 'patient_homeward' && $patientHn === null) {
        throw new InvalidArgumentException('การยืมดูแลผู้ป่วยที่บ้าน (Home-Ward) ต้องระบุ HN ผู้ป่วย');
    }

    // PDPA: เก็บเฉพาะ SHA-256 hex ของเลขบัตรประชาชน 13 หลัก (ไม่เก็บเลขดิบลงฐานข้อมูล)
    $patientCidHash = null;
    if (!empty($data['patient_cid'])) {
        $digits = preg_replace('/\D+/', '', (string)$data['patient_cid']);
        if (strlen($digits) !== 13) {
            throw new InvalidArgumentException('เลขประจำตัวประชาชนต้องเป็นตัวเลข 13 หลัก');
        }
        $patientCidHash = hash('sha256', $digits);
    } elseif (!empty($data['patient_cid_hash']) && preg_match('/^[a-f0-9]{64}$/i', (string)$data['patient_cid_hash'])) {
        $patientCidHash = strtolower((string)$data['patient_cid_hash']);
    }

    $fiscalYearId = !empty($data['fiscal_year_id']) ? (int)$data['fiscal_year_id'] : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน กรุณากำหนดปีงบประมาณก่อนบันทึกการยืม');
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare(
            "SELECT id, asset_code, name, department_id, status, loan_status, deleted_at
             FROM `assets` WHERE id = ? FOR UPDATE"
        );
        $lockStmt->execute([$assetId]);
        $asset = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($asset === false || $asset['deleted_at'] !== null) {
            throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$assetId}");
        }
        if ($asset['status'] !== 'ใช้งานได้') {
            throw new RuntimeException("ครุภัณฑ์นี้มีสถานะ '{$asset['status']}' ไม่พร้อมให้ยืมใช้งาน");
        }
        if (($asset['loan_status'] ?? 'none') !== 'none') {
            throw new RuntimeException('ครุภัณฑ์นี้อยู่ระหว่างถูกยืมใช้งานอยู่แล้ว ไม่สามารถให้ยืมซ้ำซ้อนได้');
        }

        if ($linkedRepairId !== null) {
            $rChk = $pdo->prepare("SELECT id, asset_id FROM `repairs` WHERE id = ? FOR UPDATE");
            $rChk->execute([$linkedRepairId]);
            $repRow = $rChk->fetch(PDO::FETCH_ASSOC);
            if ($repRow === false) {
                throw new InvalidArgumentException("ไม่พบใบแจ้งซ่อมรหัส {$linkedRepairId}");
            }
            if ((int)$repRow['asset_id'] === $assetId) {
                throw new InvalidArgumentException('เครื่องสำรองต้องเป็นคนละเครื่องกับครุภัณฑ์ที่กำลังส่งซ่อม');
            }
        }

        $docNo = nextDocNo('aln', $fiscalYearId);
        $fromDeptId = !empty($data['from_department_id'])
            ? (int)$data['from_department_id']
            : ($asset['department_id'] !== null ? (int)$asset['department_id'] : null);

        $ins = $pdo->prepare(
            "INSERT INTO `asset_loans`
                (doc_no, fiscal_year_id, loan_kind, asset_id, from_department_id, borrower_department_id,
                 borrower_user_id, borrower_name, borrower_phone, patient_hn, patient_cid_hash, caregiver_address,
                 linked_repair_id, loan_date, due_date, out_condition, status, note, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?)"
        );
        $ins->execute([
            $docNo, $fiscalYearId, $loanKind, $assetId, $fromDeptId, $borrowerDeptId,
            $borrowerUserId, $borrowerName, $borrowerPhone, $patientHn, $patientCidHash, $caregiverAddr,
            $linkedRepairId, $loanDate, $dueDate, $outCondition, $note, $userId,
        ]);
        $loanId = (int)$pdo->lastInsertId();

        $targetLoanStatus = [
            'inter_ward'       => 'loaned_ward',
            'repair_backup'    => 'backup_in_use',
            'patient_homeward' => 'loaned_patient',
        ][$loanKind];

        $pdo->prepare("UPDATE `assets` SET loan_status = ? WHERE id = ?")->execute([$targetLoanStatus, $assetId]);

        if ($linkedRepairId !== null) {
            $pdo->prepare("UPDATE `repairs` SET replacement_loan_id = ? WHERE id = ?")->execute([$loanId, $linkedRepairId]);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('create_asset_loan', 'asset_loan', $loanId, "บันทึกยืมครุภัณฑ์ เลขที่ {$docNo} ({$asset['name']}) ผู้ยืม {$borrowerName}");
        }

        return $loanId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * รับคืนครุภัณฑ์ที่ให้ยืม — ตรวจสภาพหลังคืน (good / needs_cleaning / damaged)
 * หากคืนในสภาพชำรุด (damaged) สามารถปรับสถานะครุภัณฑ์เป็น 'ชำรุด' ทันทีเพื่อป้องกันการจ่ายยืมต่อโดยไม่ปลอดภัย
 */
function returnAssetLoan(int $loanId, array $returnData = [], ?int $userId = null): void
{
    global $pdo;

    $returnCondition = (string)($returnData['return_condition'] ?? 'good');
    if (!in_array($returnCondition, ASSET_LOAN_RETURN_CONDITIONS, true)) {
        throw new InvalidArgumentException('สภาพเมื่อรับคืน (return_condition) ไม่ถูกต้อง');
    }

    $returnedAtRaw = trim((string)($returnData['returned_at'] ?? date('Y-m-d H:i:s')));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $returnedAtRaw)) {
        $returnedAt = $returnedAtRaw . ' ' . date('H:i:s');
    } else {
        $returnedAt = str_replace('T', ' ', $returnedAtRaw);
        if (strlen($returnedAt) === 16) {
            $returnedAt .= ':00';
        }
    }

    $returnNote = isset($returnData['note']) && trim((string)$returnData['note']) !== ''
        ? trim((string)$returnData['note'])
        : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT * FROM `asset_loans` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$loanId]);
        $loan = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($loan === false) {
            throw new InvalidArgumentException("ไม่พบรายการยืมครุภัณฑ์รหัส {$loanId}");
        }
        if ($loan['status'] !== 'active') {
            throw new RuntimeException("รายการยืมนี้มีสถานะ '{$loan['status']}' อยู่แล้ว รับคืนซ้ำไม่ได้");
        }

        $mergedNote = $loan['note'];
        if ($returnNote !== null) {
            $mergedNote = mb_substr(($mergedNote ? $mergedNote . ' | คืน: ' : 'คืน: ') . $returnNote, 0, 500);
        }

        $actorId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);

        $upd = $pdo->prepare(
            "UPDATE `asset_loans`
             SET status = 'returned', returned_at = ?, returned_to_user_id = ?, return_condition = ?, note = ?
             WHERE id = ? AND status = 'active'"
        );
        $upd->execute([$returnedAt, $actorId, $returnCondition, $mergedNote, $loanId]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException('รายการยืมนี้ถูกรับคืนไปแล้วโดยคำขออื่น');
        }

        if ($returnCondition === 'damaged') {
            $pdo->prepare("UPDATE `assets` SET loan_status = 'none', status = 'ชำรุด' WHERE id = ?")
                ->execute([(int)$loan['asset_id']]);
        } else {
            $pdo->prepare("UPDATE `assets` SET loan_status = 'none' WHERE id = ?")
                ->execute([(int)$loan['asset_id']]);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('return_asset_loan', 'asset_loan', $loanId, "รับคืนครุภัณฑ์ ใบยืมเลขที่ {$loan['doc_no']} (สภาพ: {$returnCondition})");
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ยกเลิกใบยืมครุภัณฑ์ที่ยังไม่ได้ส่งมอบจริง และปลดสถานะ loan_status ของครุภัณฑ์กลับเป็น 'none'
 */
function cancelAssetLoan(int $loanId, ?string $reason = null, ?int $userId = null): void
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT * FROM `asset_loans` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$loanId]);
        $loan = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($loan === false) {
            throw new InvalidArgumentException("ไม่พบรายการยืมครุภัณฑ์รหัส {$loanId}");
        }
        if ($loan['status'] !== 'active') {
            throw new RuntimeException("ยกเลิกได้เฉพาะรายการยืมที่ยัง active เท่านั้น (สถานะปัจจุบัน: {$loan['status']})");
        }

        $mergedNote = $loan['note'];
        if ($reason !== null && trim($reason) !== '') {
            $mergedNote = mb_substr(($mergedNote ? $mergedNote . ' | ยกเลิก: ' : 'ยกเลิก: ') . trim($reason), 0, 500);
        }

        $pdo->prepare("UPDATE `asset_loans` SET status = 'cancelled', note = ? WHERE id = ?")
            ->execute([$mergedNote, $loanId]);
        $pdo->prepare("UPDATE `assets` SET loan_status = 'none' WHERE id = ?")
            ->execute([(int)$loan['asset_id']]);
        if (!empty($loan['linked_repair_id'])) {
            $pdo->prepare("UPDATE `repairs` SET replacement_loan_id = NULL WHERE id = ? AND replacement_loan_id = ?")
                ->execute([(int)$loan['linked_repair_id'], $loanId]);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('cancel_asset_loan', 'asset_loan', $loanId, "ยกเลิกใบยืมครุภัณฑ์ เลขที่ {$loan['doc_no']}");
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ดึงข้อมูลใบยืมครุภัณฑ์ 1 ฉบับ
 */
function assetLoanGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT al.*,
                a.asset_code, a.name AS asset_name, a.serial_number, a.category,
                fd.name AS from_department_name,
                bd.name AS borrower_department_name,
                cu.fullname AS creator_name,
                ru.fullname AS returned_to_name,
                r.doc_no AS linked_repair_doc_no,
                DATEDIFF(al.due_date, CURDATE()) AS days_until_due
         FROM `asset_loans` al
         JOIN `assets` a ON a.id = al.asset_id
         LEFT JOIN `departments` fd ON fd.id = al.from_department_id
         LEFT JOIN `departments` bd ON bd.id = al.borrower_department_id
         LEFT JOIN `users` cu ON cu.id = al.created_by
         LEFT JOIN `users` ru ON ru.id = al.returned_to_user_id
         LEFT JOIN `repairs` r ON r.id = al.linked_repair_id
         WHERE al.id = ?"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/**
 * รายการใบยืม-คืนครุภัณฑ์ทั้งหมด พร้อมตัวกรอง status, loan_kind, overdue_only, search
 */
function assetLoanList(array $filters = []): array
{
    global $pdo;

    $where  = ['1=1'];
    $params = [];

    if (!empty($filters['status'])) {
        $where[]  = 'al.status = ?';
        $params[] = (string)$filters['status'];
    }
    if (!empty($filters['loan_kind'])) {
        $where[]  = 'al.loan_kind = ?';
        $params[] = (string)$filters['loan_kind'];
    }
    if (!empty($filters['overdue_only'])) {
        $where[] = "al.status = 'active' AND al.due_date < CURDATE()";
    }
    if (!empty($filters['department_id'])) {
        $deptId   = (int)$filters['department_id'];
        $where[]  = '(al.from_department_id = ? OR al.borrower_department_id = ?)';
        $params[] = $deptId;
        $params[] = $deptId;
    }
    if (!empty($filters['search'])) {
        $kw       = '%' . trim((string)$filters['search']) . '%';
        $where[]  = '(al.doc_no LIKE ? OR al.borrower_name LIKE ? OR al.patient_hn LIKE ? OR a.asset_code LIKE ? OR a.name LIKE ?)';
        $params[] = $kw;
        $params[] = $kw;
        $params[] = $kw;
        $params[] = $kw;
        $params[] = $kw;
    }

    $stmt = $pdo->prepare(
        "SELECT al.*,
                a.asset_code, a.name AS asset_name, a.serial_number,
                fd.name AS from_department_name,
                bd.name AS borrower_department_name,
                r.doc_no AS linked_repair_doc_no,
                DATEDIFF(al.due_date, CURDATE()) AS days_until_due
         FROM `asset_loans` al
         JOIN `assets` a ON a.id = al.asset_id
         LEFT JOIN `departments` fd ON fd.id = al.from_department_id
         LEFT JOIN `departments` bd ON bd.id = al.borrower_department_id
         LEFT JOIN `repairs` r ON r.id = al.linked_repair_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY FIELD(al.status, 'active', 'returned', 'cancelled'), al.due_date ASC, al.id DESC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ประวัติการยืม-คืนของครุภัณฑ์ 1 ชิ้น
 */
function assetLoanHistoryForAsset(int $assetId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT al.*,
                fd.name AS from_department_name,
                bd.name AS borrower_department_name,
                r.doc_no AS linked_repair_doc_no
         FROM `asset_loans` al
         LEFT JOIN `departments` fd ON fd.id = al.from_department_id
         LEFT JOIN `departments` bd ON bd.id = al.borrower_department_id
         LEFT JOIN `repairs` r ON r.id = al.linked_repair_id
         WHERE al.asset_id = ?
         ORDER BY al.loan_date DESC, al.id DESC"
    );
    $stmt->execute([$assetId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * สรุปตัวเลข KPI ของระบบยืม-คืนครุภัณฑ์ (กำลังยืมทั้งหมด, เกินกำหนดคืน, เครื่องสำรองระหว่างซ่อม, ผู้ป่วย Home-Ward)
 */
function assetLoanMetrics(): array
{
    global $pdo;

    $row = $pdo->query(
        "SELECT
            SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_total,
            SUM(CASE WHEN status = 'active' AND due_date < CURDATE() THEN 1 ELSE 0 END) AS overdue_count,
            SUM(CASE WHEN status = 'active' AND loan_kind = 'inter_ward' THEN 1 ELSE 0 END) AS active_inter_ward,
            SUM(CASE WHEN status = 'active' AND loan_kind = 'repair_backup' THEN 1 ELSE 0 END) AS active_repair_backup,
            SUM(CASE WHEN status = 'active' AND loan_kind = 'patient_homeward' THEN 1 ELSE 0 END) AS active_homeward,
            SUM(CASE WHEN status = 'returned' THEN 1 ELSE 0 END) AS returned_total
         FROM `asset_loans`"
    )->fetch(PDO::FETCH_ASSOC);

    return [
        'active_total'         => (int)($row['active_total'] ?? 0),
        'overdue_count'        => (int)($row['overdue_count'] ?? 0),
        'active_inter_ward'    => (int)($row['active_inter_ward'] ?? 0),
        'active_repair_backup' => (int)($row['active_repair_backup'] ?? 0),
        'active_homeward'      => (int)($row['active_homeward'] ?? 0),
        'returned_total'       => (int)($row['returned_total'] ?? 0),
    ];
}
