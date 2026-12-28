<?php
/**
 * src/modules/contract/contracts.php
 *
 * สัญญาและงวดงาน (contracts / contract_milestones) — E01, แผนแรกของเฟส 4
 *
 * *** ข้อสำคัญของไฟล์นี้ ***
 * สร้างสัญญา+งวดงานทั้งหมดพร้อมกันในธุรกรรมเดียว percent ของทุกงวดต้องรวมกันเป็น 100.00 พอดี
 * ไม่รองรับการเพิ่มงวดงานทีหลัง (สัญญาที่เซ็นแล้วมีจำนวนงวดคงที่ตามข้อตกลง) ค่าปรับคำนวณตอน
 * บันทึกวันที่ส่งมอบจริงเท่านั้น (recordMilestoneDelivery()) ไม่ใช่ตอนสร้างสัญญา
 */
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/signatories.php';

function createContract(array $header, array $milestones, ?int $userId = null): int
{
    global $pdo;

    // =================================================================
    // 1. ตรวจก่อนแตะฐานข้อมูล — ทุกอย่างต้องผ่านก่อนเรียก nextDocNo() เลย
    // =================================================================
    if (!$milestones) {
        throw new InvalidArgumentException('สัญญาต้องมีงวดงานอย่างน้อยหนึ่งงวด');
    }

    $vendorId = (int)($header['vendor_id'] ?? 0);
    $vendorChk = $pdo->prepare("SELECT is_active, deleted_at FROM `vendors` WHERE id = ?");
    $vendorChk->execute([$vendorId]);
    $vendorRow = $vendorChk->fetch(PDO::FETCH_ASSOC);
    if ($vendorRow === false) {
        throw new InvalidArgumentException("ไม่พบผู้ขายรหัส {$vendorId}");
    }
    if ($vendorRow['deleted_at'] !== null || (int)$vendorRow['is_active'] !== 1) {
        throw new InvalidArgumentException("ผู้ขายรหัส {$vendorId} ถูกปิดใช้งานอยู่ ไม่สามารถสร้างสัญญาใหม่ได้");
    }

    $contractType = trim((string)($header['contract_type'] ?? ''));
    if ($contractType === '') {
        throw new InvalidArgumentException('กรุณาระบุประเภทสัญญา (contract_type)');
    }

    $title = trim((string)($header['title'] ?? ''));
    if ($title === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อเรื่อง (title)');
    }

    $amountRaw = $header['amount'] ?? null;
    $amountStr = is_scalar($amountRaw) ? trim((string)$amountRaw) : '';
    if ($amountStr === '' || !preg_match('/^-?\d+(\.\d+)?$/', $amountStr)) {
        throw new InvalidArgumentException('กรุณาระบุมูลค่าสัญญา (amount) เป็นตัวเลข');
    }
    $amount = bcadd($amountStr, '0', 2);
    if (bccomp($amount, '0', 2) <= 0) {
        throw new InvalidArgumentException("มูลค่าสัญญาต้องมากกว่า 0 (ได้รับ {$amount})");
    }

    $deadlineDate = trim((string)($header['deadline_date'] ?? ''));
    if ($deadlineDate === '' || strtotime($deadlineDate) === false) {
        throw new InvalidArgumentException('กรุณาระบุวันครบกำหนดสัญญา (deadline_date) ให้ถูกต้อง');
    }

    $fiscalYearId = (isset($header['fiscal_year_id']) && $header['fiscal_year_id'] !== null && $header['fiscal_year_id'] !== '')
        ? (int)$header['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อน');
    }
    $fyChk = $pdo->prepare("SELECT COUNT(*) FROM `fiscal_years` WHERE id = ?");
    $fyChk->execute([$fiscalYearId]);
    if ((int)$fyChk->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    $procurementRequestId = null;
    if (isset($header['procurement_request_id']) && $header['procurement_request_id'] !== null && $header['procurement_request_id'] !== '') {
        $procurementRequestId = (int)$header['procurement_request_id'];
        $chk = $pdo->prepare("SELECT status FROM `procurement_requests` WHERE id = ?");
        $chk->execute([$procurementRequestId]);
        $prStatus = $chk->fetchColumn();
        if ($prStatus === false) {
            throw new InvalidArgumentException("ไม่พบรายงานขอซื้อขอจ้างรหัส {$procurementRequestId}");
        }
        if ($prStatus !== 'approved') {
            throw new InvalidArgumentException("รายงานขอซื้อขอจ้างรหัส {$procurementRequestId} ยังไม่ได้รับอนุมัติ (สถานะ: {$prStatus})");
        }
    }

    $whtRaw = is_scalar($header['wht_rate'] ?? null) ? trim((string)$header['wht_rate']) : '';
    if ($whtRaw === '') {
        $whtRaw = '0';
    }
    if (!preg_match('/^-?\d+(\.\d+)?$/', $whtRaw)) {
        throw new InvalidArgumentException('wht_rate ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง');
    }
    $whtRate = bcadd($whtRaw, '0', 2);
    if (bccomp($whtRate, '0', 2) < 0 || bccomp($whtRate, '100', 2) > 0) {
        throw new InvalidArgumentException('wht_rate ต้องอยู่ระหว่าง 0 ถึง 100');
    }
    $whtAmount = bcdiv(bcmul($amount, $whtRate, 4), '100', 2);

    $fineRaw = is_scalar($header['fine_rate'] ?? null) ? trim((string)$header['fine_rate']) : '';
    if ($fineRaw === '') {
        $fineRaw = '0';
    }
    if (!preg_match('/^-?\d+(\.\d+)?$/', $fineRaw)) {
        throw new InvalidArgumentException('fine_rate ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง');
    }
    $fineRate = bcadd($fineRaw, '0', 4);
    if (bccomp($fineRate, '0', 4) < 0) {
        throw new InvalidArgumentException('fine_rate ต้องไม่ติดลบ');
    }

    $warrantyMonths = (int)($header['warranty_months'] ?? 0);
    if ($warrantyMonths < 0) {
        throw new InvalidArgumentException('warranty_months ต้องไม่ติดลบ');
    }

    // ตรวจงวดงานทุกงวดให้ผ่านหมดก่อน — percent ต้องรวมกันเป็น 100.00 พอดี
    $validatedMilestones = [];
    $percentSum = '0.00';
    $milestoneAmountSum = '0.00';
    $totalMilestones = count($milestones);
    foreach (array_values($milestones) as $idx => $m) {
        $lineNo = $idx + 1;

        $percentRaw = $m['percent'] ?? null;
        $percentStr = is_scalar($percentRaw) ? trim((string)$percentRaw) : '';
        if ($percentStr === '' || !preg_match('/^-?\d+(\.\d+)?$/', $percentStr)) {
            throw new InvalidArgumentException("งวดที่ {$lineNo}: percent ต้องเป็นตัวเลข");
        }
        $percent = bcadd($percentStr, '0', 2);
        if (bccomp($percent, '0', 2) <= 0) {
            throw new InvalidArgumentException("งวดที่ {$lineNo}: percent ต้องมากกว่า 0");
        }
        $percentSum = bcadd($percentSum, $percent, 2);

        $dueDate = trim((string)($m['due_date'] ?? ''));
        if ($dueDate === '' || strtotime($dueDate) === false) {
            throw new InvalidArgumentException("งวดที่ {$lineNo}: กรุณาระบุ due_date ให้ถูกต้อง");
        }

        if ($lineNo === $totalMilestones) {
            // โยนเศษสตางค์จากการปัดทศนิยมไปงวดสุดท้าย เพื่อให้ผลรวมทุกงวดเท่ากับมูลค่าสัญญาเป๊ะ
            $milestoneAmount = bcsub($amount, $milestoneAmountSum, 2);
        } else {
            $milestoneAmount = bcdiv(bcmul($amount, $percent, 4), '100', 2);
            $milestoneAmountSum = bcadd($milestoneAmountSum, $milestoneAmount, 2);
        }

        $validatedMilestones[] = [
            'milestone_no' => $lineNo,
            'percent' => $percent,
            'amount' => $milestoneAmount,
            'due_date' => $dueDate,
        ];
    }

    if (bccomp($percentSum, '100', 2) !== 0) {
        throw new InvalidArgumentException(
            "percent ของทุกงวดงานต้องรวมกันเป็น 100.00 พอดี (รวมได้ {$percentSum})"
        );
    }

    // =================================================================
    // 2. ทำทั้งหมดในหนึ่งธุรกรรม — เข้าร่วม transaction ของผู้เรียกถ้ามีอยู่แล้ว
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        // ---- จ่ายเลขที่เอกสาร — ต้องเป็นคำสั่งแรกในธุรกรรม หลังข้อ 1 ผ่านหมดแล้วเท่านั้น ----
        $docNo = nextDocNo('cont', $fiscalYearId);

        $insHeader = $pdo->prepare(
            "INSERT INTO `contracts`
                (doc_no, fiscal_year_id, vendor_id, procurement_request_id, contract_type, title,
                 amount, wht_rate, wht_amount, fine_rate, deadline_date, warranty_months, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?)"
        );
        $insHeader->execute([
            $docNo, $fiscalYearId, $vendorId, $procurementRequestId, $contractType, $title,
            $amount, $whtRate, $whtAmount, $fineRate, $deadlineDate, $warrantyMonths, $userId,
        ]);
        $contractId = (int)$pdo->lastInsertId();

        $insMilestone = $pdo->prepare(
            "INSERT INTO `contract_milestones` (contract_id, milestone_no, percent, amount, due_date, status)
             VALUES (?, ?, ?, ?, ?, 'pending')"
        );
        foreach ($validatedMilestones as $m) {
            $insMilestone->execute([$contractId, $m['milestone_no'], $m['percent'], $m['amount'], $m['due_date']]);
        }

        if ($owns) {
            $pdo->commit();
        }

        return $contractId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * บันทึกวันที่ส่งมอบจริงของงวดงานหนึ่งงวด คำนวณค่าปรับอัตโนมัติถ้าส่งช้ากว่ากำหนด
 * (fine_days = จำนวนวันที่ล่าช้า ไม่ต่ำกว่า 0 · fine_amount = contracts.amount × fine_rate × fine_days)
 */
function recordMilestoneDelivery(int $contractId, int $milestoneId, string $deliveredDate): array
{
    global $pdo;

    if (trim($deliveredDate) === '' || strtotime($deliveredDate) === false) {
        throw new InvalidArgumentException('กรุณาระบุ delivered_date ให้ถูกต้อง');
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT cm.*, c.amount AS contract_amount, c.fine_rate, c.status AS contract_status
             FROM `contract_milestones` cm
             JOIN `contracts` c ON c.id = cm.contract_id
             WHERE cm.id = ? FOR UPDATE"
        );
        $stmt->execute([$milestoneId]);
        $milestone = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($milestone === false) {
            throw new InvalidArgumentException("ไม่พบงวดงานรหัส {$milestoneId}");
        }
        if ((int)$milestone['contract_id'] !== $contractId) {
            throw new InvalidArgumentException("งวดงานรหัส {$milestoneId} ไม่ใช่ของสัญญารหัส {$contractId}");
        }
        if ($milestone['contract_status'] !== 'active') {
            throw new RuntimeException("สัญญานี้มีสถานะ '{$milestone['contract_status']}' ไม่สามารถบันทึกส่งมอบงวดงานได้");
        }
        if ($milestone['status'] !== 'pending') {
            throw new RuntimeException("งวดงานรหัส {$milestoneId} บันทึกวันที่ส่งมอบไปแล้ว แก้ไขซ้ำไม่ได้");
        }

        $dueTs = strtotime($milestone['due_date']);
        $deliveredTs = strtotime($deliveredDate);
        $fineDays = max(0, (int)floor(($deliveredTs - $dueTs) / 86400));

        $fineAmount = '0.00';
        if ($fineDays > 0) {
            $fineAmount = bcmul(bcmul($milestone['contract_amount'], $milestone['fine_rate'], 6), (string)$fineDays, 2);
        }

        $upd = $pdo->prepare(
            "UPDATE `contract_milestones` SET delivered_date = ?, fine_days = ?, fine_amount = ?, status = 'delivered'
             WHERE id = ? AND status = 'pending'"
        );
        $upd->execute([$deliveredDate, $fineDays, $fineAmount, $milestoneId]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException("งวดงานรหัส {$milestoneId} ถูกบันทึกส่งมอบไปก่อนหน้าแล้ว");
        }

        if ($owns) {
            $pdo->commit();
        }

        return ['fine_days' => $fineDays, 'fine_amount' => $fineAmount];
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ปิดสัญญาเป็นเสร็จสิ้น (active -> completed) — ต้องส่งมอบครบทุกงวดงานแล้วเท่านั้น
 */
function completeContract(int $id, ?int $userId = null): void
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare("SELECT status FROM `contracts` WHERE id = ? FOR UPDATE");
        $stmt->execute([$id]);
        $status = $stmt->fetchColumn();
        if ($status === false) {
            throw new InvalidArgumentException("ไม่พบสัญญารหัส {$id}");
        }
        if ((string)$status !== 'active') {
            throw new RuntimeException("สัญญานี้มีสถานะ '{$status}' อยู่แล้ว ไม่สามารถปิดเป็นเสร็จสิ้นได้");
        }

        $pendingStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM `contract_milestones` WHERE contract_id = ? AND status <> 'delivered'"
        );
        $pendingStmt->execute([$id]);
        if ((int)$pendingStmt->fetchColumn() > 0) {
            throw new RuntimeException('ยังมีงวดงานที่รอส่งมอบอยู่ กรุณาบันทึกส่งมอบให้ครบทุกงวดก่อนปิดสัญญา');
        }

        $upd = $pdo->prepare("UPDATE `contracts` SET status = 'completed' WHERE id = ? AND status = 'active'");
        $upd->execute([$id]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException("สัญญารหัส {$id} ถูกเปลี่ยนสถานะไปก่อนหน้าแล้ว");
        }

        if (function_exists('logAudit')) {
            logAudit('contract_complete', 'contracts', $id, 'ปิดสัญญาเป็นเสร็จสิ้น');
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
 * ยกเลิกสัญญา (active -> terminated)
 */
function terminateContract(int $id, ?int $userId = null): void
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare("SELECT status FROM `contracts` WHERE id = ? FOR UPDATE");
        $stmt->execute([$id]);
        $status = $stmt->fetchColumn();
        if ($status === false) {
            throw new InvalidArgumentException("ไม่พบสัญญารหัส {$id}");
        }
        if ((string)$status !== 'active') {
            throw new RuntimeException("สัญญานี้มีสถานะ '{$status}' อยู่แล้ว ไม่สามารถยกเลิกได้");
        }

        $upd = $pdo->prepare("UPDATE `contracts` SET status = 'terminated' WHERE id = ? AND status = 'active'");
        $upd->execute([$id]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException("สัญญารหัส {$id} ถูกเปลี่ยนสถานะไปก่อนหน้าแล้ว");
        }

        if (function_exists('logAudit')) {
            logAudit('contract_terminate', 'contracts', $id, 'ยกเลิกสัญญา');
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

function contractGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT c.*, v.name AS vendor_name
         FROM `contracts` c
         LEFT JOIN `vendors` v ON v.id = c.vendor_id
         WHERE c.id = ?"
    );
    $stmt->execute([$id]);
    $contract = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($contract === false) {
        return null;
    }

    $msStmt = $pdo->prepare("SELECT * FROM `contract_milestones` WHERE contract_id = ? ORDER BY milestone_no");
    $msStmt->execute([$id]);
    $contract['milestones'] = $msStmt->fetchAll(PDO::FETCH_ASSOC);

    return $contract;
}

function contractList(array $filter = []): array
{
    global $pdo;

    $where = ['1=1'];
    $vals  = [];

    if (!empty($filter['status'])) {
        $where[] = 'status = ?';
        $vals[]  = (string)$filter['status'];
    }
    if (!empty($filter['vendor_id'])) {
        $where[] = 'vendor_id = ?';
        $vals[]  = (int)$filter['vendor_id'];
    }

    $sql = "SELECT * FROM `contracts` WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ข้อมูลสำหรับพิมพ์ "สัญญา" (doc_templates.code = 'contract_form') — F02
 */
function contractDocumentData(int $sourceId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT c.*, v.name AS vendor_name
         FROM `contracts` c
         LEFT JOIN `vendors` v ON v.id = c.vendor_id
         WHERE c.id = ?"
    );
    $stmt->execute([$sourceId]);
    $contract = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($contract === false) {
        throw new InvalidArgumentException("ไม่พบสัญญารหัส {$sourceId}");
    }

    $msStmt = $pdo->prepare(
        "SELECT milestone_no, percent, amount, due_date FROM `contract_milestones` WHERE contract_id = ? ORDER BY milestone_no ASC"
    );
    $msStmt->execute([$sourceId]);
    $milestones = [];
    foreach ($msStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $milestones[] = [
            'milestone_no' => (string)$row['milestone_no'],
            'percent'      => number_format((float)$row['percent'], 2),
            'amount'       => number_format((float)$row['amount'], 2),
            'due_date'     => thaiDate($row['due_date'], false),
        ];
    }

    $fineRatePercent = bcmul((string)$contract['fine_rate'], '100', 4);
    $fineRateDisplay = number_format((float)$fineRatePercent, 2);

    return array_merge(
        [
            'hospital_name'   => function_exists('getSetting') ? getSetting('hospital_name', defaultHospitalName()) : ($GLOBALS['hospitalName'] ?? defaultHospitalName()),
            'doc_no'          => (string)$contract['doc_no'],
            'contract_type'   => (string)$contract['contract_type'],
            'title'           => (string)$contract['title'],
            'vendor_name'     => (string)($contract['vendor_name'] ?? '-'),
            'amount'          => number_format((float)$contract['amount'], 2),
            'wht_rate'        => number_format((float)$contract['wht_rate'], 2),
            'wht_amount'      => number_format((float)$contract['wht_amount'], 2),
            'fine_rate'       => $fineRateDisplay,
            'deadline_date'   => thaiDate($contract['deadline_date'], false),
            'warranty_months' => (string)$contract['warranty_months'],
            'milestones'      => $milestones,
        ],
        signatoryFields('head_supply', 'signer_head_supply')
    );
}
