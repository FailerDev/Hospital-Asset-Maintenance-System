<?php
/**
 * src/modules/procurement/plans.php
 *
 * แผนจัดซื้อจัดจ้างประจำปี (procurement_plans) — D03
 *
 * รูปแบบสร้าง+อนุมัติยึดตาม createRequisition()/decideRequisition() ของ B03 เป๊ะ — จ่ายเลขที่
 * เอกสารตอนสร้างทันที ใช้ approvals ตารางกลาง canApprove() เป็นจุดเดียวที่ตรวจสิทธิ์อนุมัติ
 */
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/approval.php';
require_once __DIR__ . '/../shared/permission.php';

function procurementPlanCreate(array $data, ?int $userId = null): int
{
    global $pdo;

    // =================================================================
    // 1. ตรวจก่อนแตะฐานข้อมูล
    // =================================================================
    $itemName = trim((string)($data['item_name'] ?? ''));
    if ($itemName === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อรายการที่วางแผนจะจัดซื้อ/จ้าง (item_name)');
    }

    $budgetRaw = $data['budget_amount'] ?? null;
    $budgetStr = is_scalar($budgetRaw) ? trim((string)$budgetRaw) : '';
    if ($budgetStr === '' || !preg_match('/^-?\d+(\.\d+)?$/', $budgetStr)) {
        throw new InvalidArgumentException('กรุณาระบุวงเงินงบประมาณ (budget_amount) เป็นตัวเลข');
    }
    $budgetAmount = bcadd($budgetStr, '0', 2);
    if (bccomp($budgetAmount, '0', 2) <= 0) {
        throw new InvalidArgumentException("วงเงินงบประมาณต้องมากกว่า 0 (ได้รับ {$budgetAmount})");
    }

    $fiscalYearId = (isset($data['fiscal_year_id']) && $data['fiscal_year_id'] !== null && $data['fiscal_year_id'] !== '')
        ? (int)$data['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อน');
    }
    $fyChk = $pdo->prepare("SELECT COUNT(*) FROM `fiscal_years` WHERE id = ?");
    $fyChk->execute([$fiscalYearId]);
    if ((int)$fyChk->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    $fundingSourceId = null;
    if (isset($data['funding_source_id']) && $data['funding_source_id'] !== null && $data['funding_source_id'] !== '') {
        $fundingSourceId = (int)$data['funding_source_id'];
        $chk = $pdo->prepare("SELECT COUNT(*) FROM `funding_sources` WHERE id = ?");
        $chk->execute([$fundingSourceId]);
        if ((int)$chk->fetchColumn() === 0) {
            throw new InvalidArgumentException("ไม่พบแหล่งเงินรหัส {$fundingSourceId}");
        }
    }

    $departmentId = null;
    if (isset($data['responsible_department_id']) && $data['responsible_department_id'] !== null && $data['responsible_department_id'] !== '') {
        $departmentId = (int)$data['responsible_department_id'];
        $chk = $pdo->prepare("SELECT COUNT(*) FROM `departments` WHERE id = ?");
        $chk->execute([$departmentId]);
        if ((int)$chk->fetchColumn() === 0) {
            throw new InvalidArgumentException("ไม่พบหน่วยงานรหัส {$departmentId}");
        }
    }

    $plannedMonth = null;
    if (isset($data['planned_month']) && $data['planned_month'] !== null && $data['planned_month'] !== '') {
        $plannedMonth = (int)$data['planned_month'];
        if ($plannedMonth < 1 || $plannedMonth > 12) {
            throw new InvalidArgumentException("planned_month ต้องอยู่ระหว่าง 1-12 (ได้รับ {$plannedMonth})");
        }
    }

    $procurementMethod = (isset($data['procurement_method']) && trim((string)$data['procurement_method']) !== '')
        ? trim((string)$data['procurement_method']) : null;

    // =================================================================
    // 2. ทำทั้งหมดในหนึ่งธุรกรรม — เข้าร่วม transaction ของผู้เรียกถ้ามีอยู่แล้ว
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        // ---- จ่ายเลขที่เอกสาร — ต้องเป็นคำสั่งแรกในธุรกรรม หลังข้อ 1 ผ่านหมดแล้วเท่านั้น ----
        $docNo = nextDocNo('plan', $fiscalYearId);

        $stmt = $pdo->prepare(
            "INSERT INTO `procurement_plans`
                (doc_no, fiscal_year_id, item_name, budget_amount, funding_source_id,
                 procurement_method, planned_month, responsible_department_id, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        $stmt->execute([
            $docNo, $fiscalYearId, $itemName, $budgetAmount, $fundingSourceId,
            $procurementMethod, $plannedMonth, $departmentId, $userId,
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

function decideProcurementPlan(int $id, string $decision, ?string $comment, ?int $userId = null): void
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT id, status, created_by FROM `procurement_plans` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$id]);
        $plan = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($plan === false) {
            throw new InvalidArgumentException("ไม่พบแผนจัดซื้อจัดจ้างรหัส {$id}");
        }
        if ($plan['status'] !== 'pending') {
            throw new RuntimeException("แผนจัดซื้อจัดจ้างนี้มีสถานะ '{$plan['status']}' อยู่แล้ว ตัดสินใจซ้ำไม่ได้");
        }
        if (!canApprove('procurement.plan.approve', $plan['created_by'] !== null ? (int)$plan['created_by'] : null, $userId)) {
            throw new RuntimeException(
                'ไม่สามารถตัดสินใจแผนจัดซื้อจัดจ้างนี้ได้ — คุณอาจไม่มีสิทธิ์อนุมัติแผนจัดซื้อจัดจ้าง '
                . '(procurement.plan.approve) หรือเป็นผู้สร้างแผนฉบับนี้เอง'
            );
        }

        recordDecision('procurement_plan', $id, 1, $decision, $comment, null, $userId);

        $newStatus = ($decision === 'approve') ? 'approved' : 'rejected';
        $stmt = $pdo->prepare("UPDATE `procurement_plans` SET status = ? WHERE id = ? AND status = 'pending'");
        $stmt->execute([$newStatus, $id]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException("แผนจัดซื้อจัดจ้างรหัส {$id} ถูกเปลี่ยนสถานะไปก่อนหน้าแล้ว");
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

function procurementPlanGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT pp.*, fs.name_th AS funding_source_name, d.name AS department_name
         FROM `procurement_plans` pp
         LEFT JOIN `funding_sources` fs ON fs.id = pp.funding_source_id
         LEFT JOIN `departments` d ON d.id = pp.responsible_department_id
         WHERE pp.id = ?"
    );
    $stmt->execute([$id]);
    $plan = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($plan === false) {
        return null;
    }

    $plan['approvals'] = approvalTrail('procurement_plan', $id);

    return $plan;
}

function procurementPlanList(array $filter = []): array
{
    global $pdo;

    $where = ['1=1'];
    $vals  = [];

    if (!empty($filter['fiscal_year_id'])) {
        $where[] = 'fiscal_year_id = ?';
        $vals[]  = (int)$filter['fiscal_year_id'];
    }
    if (!empty($filter['status'])) {
        $where[] = 'status = ?';
        $vals[]  = (string)$filter['status'];
    }

    $sql = "SELECT * FROM `procurement_plans` WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
