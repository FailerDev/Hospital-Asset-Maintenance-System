<?php
// tools/verify_procurement_plans.php — verifies procurementPlanCreate()/decideProcurementPlan()/
// procurementPlanGet()/procurementPlanList() ใน src/modules/procurement/plans.php ครอบคลุม
// 11 กรณีตาม .superpowers/sdd/D03-task2-brief.md
//
// ใช้ผู้ใช้จริง 2 คน (userA ผู้สร้างแผน, userB ผู้อนุมัติ) — เทียบ current_no ของ
// doc_counters (plan) ก่อน/หลังการเรียกที่คาดว่าจะถูกปฏิเสธ เหมือนวิธีที่
// tools/verify_asset_disposal.php ทำกับ disp
//
// Run: /c/xampp/php/php.exe tools/verify_procurement_plans.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/procurement/plans.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const ITEM_PREFIX = '__plantest_';

/**
 * ลบร่องรอยอนุมัติ/แผนจัดซื้อจัดจ้างทดสอบทั้งหมด (ตาม item_name ขึ้นต้น __plantest_)
 * เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ (ต้องเรียงแบบนี้เพื่อไม่ชน FOREIGN KEY แม้ approvals จะไม่มี FK ผูกกับ
 * procurement_plans ก็ตาม — ต้องจับ id ไว้ก่อนที่จะลบ procurement_plans ทิ้ง):
 *   1. approvals (entity_type='procurement_plan', entity_id IN รายการที่เจอ)
 *   2. procurement_plans
 */
function cleanupPlanTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `procurement_plans` WHERE item_name LIKE ?");
    $stmt->execute([ITEM_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'procurement_plan' AND entity_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `procurement_plans` WHERE id IN ({$in})")->execute($ids);
    }
}

function currentDocCounterNo(PDO $pdo, int $fyId, string $code): int {
    $stmt = $pdo->prepare("SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$fyId, $code]);
    $v = $stmt->fetchColumn();
    return $v === false ? 0 : (int)$v;
}

/**
 * หาผู้ใช้จริงอย่างน้อยสองคนที่มีสิทธิ์ทั้ง procurement.plan.view และ procurement.plan.approve
 * พร้อมกัน — ใช้ผู้ใช้จริงแทนการสร้างผู้ใช้ทดสอบใหม่ (recordDecision() ตรวจว่า approver_id
 * มีอยู่จริงในตาราง users)
 *
 * @return array{0:int,1:int} [userIdA, userIdB]
 */
function findTwoApproverUserIds(PDO $pdo): array {
    $stmt = $pdo->query(
        "SELECT DISTINCT u.id
         FROM `users` u
         JOIN `user_roles` ur ON ur.user_id = u.id
         JOIN `role_permissions` rp ON rp.role_id = ur.role_id
         JOIN `permissions` p ON p.id = rp.permission_id
         WHERE p.code IN ('procurement.plan.view','procurement.plan.approve')
         GROUP BY u.id
         HAVING COUNT(DISTINCT p.code) = 2
         ORDER BY u.id ASC
         LIMIT 2"
    );
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) < 2) {
        throw new RuntimeException(
            'ต้องมีผู้ใช้จริงอย่างน้อย 2 คนที่มีสิทธิ์ procurement.plan.view/procurement.plan.approve '
            . 'ครบทั้งสองสิทธิ์ เพื่อทดสอบกฎห้ามอนุมัติเอกสารของตนเอง (พบ ' . count($ids) . ' คน)'
        );
    }
    return [(int)$ids[0], (int)$ids[1]];
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupPlanTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $planType = docTypeByCode('plan');
    check('setup: doc_types มีชนิดเอกสาร plan', $planType !== null);
    $docNoPattern = '/^' . preg_quote($planType['prefix'], '/') . '\d{3}\/\d{4}$/u';

    [$userA, $userB] = findTwoApproverUserIds($pdo);
    echo "    -> ใช้ผู้ใช้จริงสองคนทดสอบ: userA={$userA} (ผู้สร้างแผน) userB={$userB} (ผู้อนุมัติ)\n";

    $fundingSourceId = (int)$pdo->query("SELECT MIN(id) FROM `funding_sources`")->fetchColumn();
    check('setup: มีแหล่งเงินจริงอย่างน้อย 1 แถวในระบบ', $fundingSourceId > 0);
    $fundingSourceName = $pdo->query("SELECT name_th FROM `funding_sources` WHERE id = {$fundingSourceId}")->fetchColumn();

    $departmentId = (int)$pdo->query("SELECT MIN(id) FROM `departments`")->fetchColumn();
    check('setup: มีหน่วยงานจริงอย่างน้อย 1 แถวในระบบ', $departmentId > 0);
    $departmentName = $pdo->query("SELECT name FROM `departments` WHERE id = {$departmentId}")->fetchColumn();

    // ใช้ id ที่ไม่มีอยู่จริงแน่ๆ สำหรับกรณีทดสอบ 4
    $bogusFundingSourceId = (int)$pdo->query("SELECT MAX(id) + 999999 FROM `funding_sources`")->fetchColumn();
    $bogusDepartmentId    = (int)$pdo->query("SELECT MAX(id) + 999999 FROM `departments`")->fetchColumn();

    // -----------------------------------------------------------
    // ข้อ 1: procurementPlanCreate() สร้างสำเร็จพร้อมจ่ายเลขที่เอกสารทันที
    // -----------------------------------------------------------
    $plan1Id = procurementPlanCreate(
        [
            'item_name'                  => ITEM_PREFIX . '1 เครื่องปรับอากาศ',
            'budget_amount'               => '150000.50',
            'fiscal_year_id'              => $fyId,
            'funding_source_id'           => $fundingSourceId,
            'responsible_department_id'   => $departmentId,
            'procurement_method'          => 'วิธีเฉพาะเจาะจง',
            'planned_month'               => 6,
        ],
        $userA
    );
    check('1. procurementPlanCreate คืน id ของ procurement_plans ที่สร้าง', $plan1Id > 0);

    $plan1 = procurementPlanGet($plan1Id);
    check('1. procurementPlanGet พบแผนที่เพิ่งสร้าง', $plan1 !== null);
    echo "    -> doc_no ที่ได้จริง: {$plan1['doc_no']}\n";
    check('1. doc_no ไม่เป็น NULL และตรงรูปแบบ ' . $planType['prefix'] . 'xxx/ปีงบ',
        $plan1['doc_no'] !== null && preg_match($docNoPattern, $plan1['doc_no']) === 1);
    check('1. status = pending', $plan1['status'] === 'pending');

    // -----------------------------------------------------------
    // ข้อ 2: ไม่ระบุ item_name ถูกปฏิเสธ ไม่กินเลขที่เอกสาร
    // -----------------------------------------------------------
    $counterBefore2 = currentDocCounterNo($pdo, $fyId, 'plan');
    $threw2 = false;
    $exMsg2 = '';
    try {
        procurementPlanCreate(
            ['item_name' => '', 'budget_amount' => '1000', 'fiscal_year_id' => $fyId],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw2 = true; $exMsg2 = $e->getMessage(); }
    $counterAfter2 = currentDocCounterNo($pdo, $fyId, 'plan');
    check('2. ไม่ระบุ item_name ถูกปฏิเสธด้วย InvalidArgumentException', $threw2);
    check('2. current_no ของ doc_counters (plan) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter2 === $counterBefore2);
    echo "    -> ข้อความจริง: {$exMsg2} | current_no ก่อน={$counterBefore2} หลัง={$counterAfter2}\n";

    // -----------------------------------------------------------
    // ข้อ 3: budget_amount เป็น 0 หรือติดลบ ถูกปฏิเสธทั้งคู่ ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore3 = currentDocCounterNo($pdo, $fyId, 'plan');
    $threw3a = false;
    try {
        procurementPlanCreate(
            ['item_name' => ITEM_PREFIX . '3a', 'budget_amount' => '0', 'fiscal_year_id' => $fyId],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw3a = true; }
    check('3a. budget_amount = 0 ถูกปฏิเสธด้วย InvalidArgumentException', $threw3a);

    $threw3b = false;
    try {
        procurementPlanCreate(
            ['item_name' => ITEM_PREFIX . '3b', 'budget_amount' => '-500', 'fiscal_year_id' => $fyId],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw3b = true; }
    check('3b. budget_amount ติดลบ ถูกปฏิเสธด้วย InvalidArgumentException', $threw3b);

    $counterAfter3 = currentDocCounterNo($pdo, $fyId, 'plan');
    check('3. current_no ของ doc_counters (plan) ไม่ขยับเลยจากทั้งสองกรณี', $counterAfter3 === $counterBefore3);
    echo "    -> current_no ก่อน={$counterBefore3} หลัง={$counterAfter3}\n";

    // -----------------------------------------------------------
    // ข้อ 4: funding_source_id/responsible_department_id ที่ไม่มีจริง ถูกปฏิเสธทั้งคู่
    // -----------------------------------------------------------
    $threw4a = false;
    $exMsg4a = '';
    try {
        procurementPlanCreate(
            [
                'item_name' => ITEM_PREFIX . '4a', 'budget_amount' => '1000',
                'fiscal_year_id' => $fyId, 'funding_source_id' => $bogusFundingSourceId,
            ],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw4a = true; $exMsg4a = $e->getMessage(); }
    check('4a. funding_source_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw4a);
    echo "    -> ข้อความจริง (4a): {$exMsg4a}\n";

    $threw4b = false;
    $exMsg4b = '';
    try {
        procurementPlanCreate(
            [
                'item_name' => ITEM_PREFIX . '4b', 'budget_amount' => '1000',
                'fiscal_year_id' => $fyId, 'responsible_department_id' => $bogusDepartmentId,
            ],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw4b = true; $exMsg4b = $e->getMessage(); }
    check('4b. responsible_department_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw4b);
    echo "    -> ข้อความจริง (4b): {$exMsg4b}\n";

    // -----------------------------------------------------------
    // ข้อ 5: planned_month นอกช่วง 1-12 (0 หรือ 13) ถูกปฏิเสธ
    // -----------------------------------------------------------
    $threw5a = false;
    try {
        procurementPlanCreate(
            ['item_name' => ITEM_PREFIX . '5a', 'budget_amount' => '1000', 'fiscal_year_id' => $fyId, 'planned_month' => 0],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw5a = true; }
    check('5a. planned_month = 0 ถูกปฏิเสธด้วย InvalidArgumentException', $threw5a);

    $threw5b = false;
    try {
        procurementPlanCreate(
            ['item_name' => ITEM_PREFIX . '5b', 'budget_amount' => '1000', 'fiscal_year_id' => $fyId, 'planned_month' => 13],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw5b = true; }
    check('5b. planned_month = 13 ถูกปฏิเสธด้วย InvalidArgumentException', $threw5b);

    // -----------------------------------------------------------
    // ข้อ 6: decideProcurementPlan(approve) โดย userB (คนละคนกับผู้สร้าง) สำเร็จ
    // -----------------------------------------------------------
    $plan6Id = procurementPlanCreate(
        ['item_name' => ITEM_PREFIX . '6', 'budget_amount' => '99999', 'fiscal_year_id' => $fyId],
        $userA
    );
    decideProcurementPlan($plan6Id, 'approve', 'อนุมัติทดสอบข้อ 6', $userB);
    $after6 = procurementPlanGet($plan6Id);
    check('6. หลังอนุมัติ procurement_plans.status = approved', $after6['status'] === 'approved');
    check('6. มีแถวใน approvals (entity_type=procurement_plan) 1 แถว decision=approve',
        count($after6['approvals']) === 1 && $after6['approvals'][0]['decision'] === 'approve'
        && $after6['approvals'][0]['entity_type'] === 'procurement_plan');

    // -----------------------------------------------------------
    // ข้อ 7: decideProcurementPlan() โดยผู้สร้างเอง (userA) ถูกปฏิเสธ
    // -----------------------------------------------------------
    $plan7Id = procurementPlanCreate(
        ['item_name' => ITEM_PREFIX . '7', 'budget_amount' => '5000', 'fiscal_year_id' => $fyId],
        $userA
    );
    $threw7 = false;
    $exClass7 = '';
    $exMsg7 = '';
    try {
        decideProcurementPlan($plan7Id, 'approve', 'พยายามอนุมัติเอง', $userA);
    } catch (Throwable $e) {
        $threw7 = true;
        $exClass7 = get_class($e);
        $exMsg7 = $e->getMessage();
    }
    check('7. ผู้สร้าง (userA) พยายามอนุมัติแผนของตัวเอง ถูกปฏิเสธ', $threw7);
    check('7. exception ที่โยนคือ RuntimeException (จาก canApprove())', $exClass7 === 'RuntimeException');
    $after7 = procurementPlanGet($plan7Id);
    check('7. status ยังเป็น pending เหมือนเดิม', $after7['status'] === 'pending');
    check('7. ยังไม่มีแถวใน approvals เลย', $after7['approvals'] === []);
    echo "    -> ข้อความจริง: [{$exClass7}] {$exMsg7}\n";

    // -----------------------------------------------------------
    // ข้อ 8: decideProcurementPlan() ตัดสินใจซ้ำ ถูกปฏิเสธ
    // -----------------------------------------------------------
    $threw8 = false;
    $exClass8 = '';
    $exMsg8 = '';
    try {
        decideProcurementPlan($plan6Id, 'approve', 'พยายามอนุมัติซ้ำหลังจาก approve ไปแล้ว', $userB);
    } catch (RuntimeException $e) { $threw8 = true; $exClass8 = get_class($e); $exMsg8 = $e->getMessage(); }
    check('8. ตัดสินใจใบที่ approved ไปแล้วซ้ำ ถูกปฏิเสธด้วย RuntimeException', $threw8 && $exClass8 === 'RuntimeException');
    check('8. ข้อความมีคำว่า "ตัดสินใจซ้ำไม่ได้"', strpos($exMsg8, 'ตัดสินใจซ้ำไม่ได้') !== false);
    echo "    -> ข้อความจริง: {$exMsg8}\n";

    // -----------------------------------------------------------
    // ข้อ 9: procurementPlanGet() join funding_source_name/department_name ถูกต้อง
    // และมี approvals ครบ
    // -----------------------------------------------------------
    check('9. procurementPlanGet: funding_source_name ตรงกับ funding_sources.name_th',
        $plan1['funding_source_name'] === $fundingSourceName);
    check('9. procurementPlanGet: department_name ตรงกับ departments.name',
        $plan1['department_name'] === $departmentName);
    check('9. procurementPlanGet: มี key approvals เป็น array', is_array($plan1['approvals']));
    check('9. procurementPlanGet: แผนที่ยังไม่ตัดสินใจ approvals ว่างเปล่า', $plan1['approvals'] === []);
    check('9. procurementPlanGet: แผนที่อนุมัติแล้ว approvals มีครบ 1 แถว', count($after6['approvals']) === 1);

    // -----------------------------------------------------------
    // ข้อ 10: procurementPlanList(['status'=>'pending']) กรองถูกต้อง
    // -----------------------------------------------------------
    $pendingList = procurementPlanList(['status' => 'pending']);
    $pendingIds = array_column($pendingList, 'id');
    check('10. procurementPlanList(status=pending) มี plan7 (pending) อยู่ในผล', in_array($plan7Id, $pendingIds, true));
    check('10. procurementPlanList(status=pending) ไม่มี plan6 (approved แล้ว) อยู่ในผล', !in_array($plan6Id, $pendingIds, true));
    $allStatusPending = true;
    foreach ($pendingList as $row) {
        if ($row['status'] !== 'pending') { $allStatusPending = false; break; }
    }
    check('10. ทุกแถวที่คืนมามี status = pending จริง', $allStatusPending);

    $approvedList = procurementPlanList(['status' => 'approved', 'fiscal_year_id' => $fyId]);
    $approvedIds = array_column($approvedList, 'id');
    check('10. procurementPlanList(status=approved, fiscal_year_id) มี plan6 อยู่ในผล', in_array($plan6Id, $approvedIds, true));
    check('10. procurementPlanList(status=approved, fiscal_year_id) ไม่มี plan7 (pending) อยู่ในผล', !in_array($plan7Id, $approvedIds, true));

    // -----------------------------------------------------------
    // ข้อ 11: zero-trace บนความล้มเหลวกลางทาง (procurementPlanCreate) — เรียกภายใน
    // transaction ที่ผู้เรียกเปิดเองแล้ว rollBack ทันที
    // -----------------------------------------------------------
    $counterBefore11 = currentDocCounterNo($pdo, $fyId, 'plan');

    $pdo->beginTransaction();
    $plan11Id = procurementPlanCreate(
        ['item_name' => ITEM_PREFIX . '11 rollback', 'budget_amount' => '7777', 'fiscal_year_id' => $fyId],
        $userA
    );
    check('setup ข้อ 11: procurementPlanCreate ภายใน transaction ของผู้เรียกสำเร็จ (คืน id)', $plan11Id > 0);
    $pdo->rollBack();

    $counterAfter11 = currentDocCounterNo($pdo, $fyId, 'plan');
    $planCount11 = (int)$pdo->query("SELECT COUNT(*) FROM procurement_plans WHERE id = {$plan11Id}")->fetchColumn();
    check('11. หลัง rollBack ไม่มีแถวใน procurement_plans เหลืออยู่เลย', $planCount11 === 0);
    check('11. current_no ของ doc_counters (plan) กลับไปเท่าเดิมก่อนเรียก (เลขที่ปลดปล่อยคืนตาม rollback)',
        $counterAfter11 === $counterBefore11);
    echo "    -> current_no ก่อน={$counterBefore11} หลัง rollback={$counterAfter11}\n";

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupPlanTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริง
    $leftPlans = (int)$pdo->query("SELECT COUNT(*) FROM procurement_plans WHERE item_name LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    $leftApprovals = (int)$pdo->query("SELECT COUNT(*) FROM approvals a WHERE a.entity_type = 'procurement_plan' AND NOT EXISTS (SELECT 1 FROM procurement_plans pp WHERE pp.id = a.entity_id)")->fetchColumn();
    echo "cleanup: procurement_plans เหลือ {$leftPlans} แถว (ต้องเป็น 0)\n";
    echo "cleanup: approvals(procurement_plan) กำพร้าเหลือ {$leftApprovals} แถว (ต้องเป็น 0)\n";
    if ($leftPlans !== 0 || $leftApprovals !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
