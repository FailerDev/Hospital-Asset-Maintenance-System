<?php
// tools/verify_procurement_requests.php — verifies createProcurementRequest()/decideProcurementRequest()/
// procurementRequestGet()/procurementRequestList() ใน src/modules/procurement/requests.php ครอบคลุม
// 12 กรณีตาม .superpowers/sdd/d04-task2-brief.md
//
// ใช้ผู้ใช้จริง 2 คน (userA ผู้สร้างรายงานขอซื้อขอจ้าง, userB ผู้อนุมัติ) — เทียบ current_no ของ
// doc_counters (proc) ก่อน/หลังการเรียกที่คาดว่าจะถูกปฏิเสธ เหมือนวิธีที่
// tools/verify_procurement_plans.php ทำกับ plan
//
// Run: /c/xampp/php/php.exe tools/verify_procurement_requests.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/procurement/requests.php';
require_once __DIR__ . '/../src/modules/procurement/plans.php';
require_once __DIR__ . '/../src/modules/procurement/vendors.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const ITEM_PREFIX = '__reqtest_';

/**
 * ลบร่องรอยอนุมัติ/รายงานขอซื้อขอจ้างทดสอบ + fixture (แผน/ผู้ขาย) ทั้งหมด
 * (ตาม title/item_name/vendor_code/vendor_name ขึ้นต้น __reqtest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ (ต้องเรียงแบบนี้เพื่อไม่ชน FOREIGN KEY):
 *   1. approvals (entity_type='procurement_request', entity_id IN รายการที่เจอ)
 *   2. procurement_request_items (ผ่าน CASCADE ตอนลบ procurement_requests อยู่แล้ว แต่ลบตรงไว้กันเหนียว)
 *   3. procurement_requests
 *   4. procurement_plans (fixture ที่ใช้อ้างอิง)
 *   5. vendors (fixture ที่ใช้อ้างอิง)
 */
function cleanupRequestTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `procurement_requests` WHERE title LIKE ?");
    $stmt->execute([ITEM_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'procurement_request' AND entity_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `procurement_request_items` WHERE request_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `procurement_requests` WHERE id IN ({$in})")->execute($ids);
    }

    $planStmt = $pdo->prepare("SELECT id FROM `procurement_plans` WHERE item_name LIKE ?");
    $planStmt->execute([ITEM_PREFIX . '%']);
    $planIds = $planStmt->fetchAll(PDO::FETCH_COLUMN);
    if ($planIds) {
        $inP = implode(',', array_fill(0, count($planIds), '?'));
        $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'procurement_plan' AND entity_id IN ({$inP})")->execute($planIds);
        $pdo->prepare("DELETE FROM `procurement_plans` WHERE id IN ({$inP})")->execute($planIds);
    }
    $pdo->prepare("DELETE FROM `vendors` WHERE vendor_code LIKE ?")->execute([ITEM_PREFIX . '%']);
}

function currentDocCounterNo(PDO $pdo, int $fyId, string $code): int {
    $stmt = $pdo->prepare("SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$fyId, $code]);
    $v = $stmt->fetchColumn();
    return $v === false ? 0 : (int)$v;
}

/**
 * หาผู้ใช้จริงอย่างน้อยสองคนที่มีสิทธิ์ทั้ง procurement.request.create และ procurement.request.approve
 * พร้อมกัน (บทบาท supply_head ในระบบจริงมีทั้งคู่) — ใช้ผู้ใช้จริงแทนการสร้างผู้ใช้ทดสอบใหม่
 * (recordDecision() ตรวจว่า approver_id มีอยู่จริงในตาราง users)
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
         WHERE p.code IN ('procurement.request.create','procurement.request.approve')
         GROUP BY u.id
         HAVING COUNT(DISTINCT p.code) = 2
         ORDER BY u.id ASC
         LIMIT 2"
    );
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) < 2) {
        throw new RuntimeException(
            'ต้องมีผู้ใช้จริงอย่างน้อย 2 คนที่มีสิทธิ์ procurement.request.create/procurement.request.approve '
            . 'ครบทั้งสองสิทธิ์ เพื่อทดสอบกฎห้ามอนุมัติเอกสารของตนเอง (พบ ' . count($ids) . ' คน)'
        );
    }
    return [(int)$ids[0], (int)$ids[1]];
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupRequestTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $procType = docTypeByCode('proc');
    check('setup: doc_types มีชนิดเอกสาร proc', $procType !== null);
    $docNoPattern = '/^' . preg_quote($procType['prefix'], '/') . '\d{3}\/\d{4}$/u';

    [$userA, $userB] = findTwoApproverUserIds($pdo);
    echo "    -> ใช้ผู้ใช้จริงสองคนทดสอบ: userA={$userA} (ผู้สร้างรายงาน) userB={$userB} (ผู้อนุมัติ)\n";

    // fixture: แผนจัดซื้อจัดจ้างจริง 1 แถว + ผู้ขายจริง 1 แถว ไว้ทดสอบ join ของ procurementRequestGet()
    $fixturePlanId = procurementPlanCreate(
        ['item_name' => ITEM_PREFIX . 'fixture plan', 'budget_amount' => '500000', 'fiscal_year_id' => $fyId],
        $userA
    );
    check('setup: สร้างแผนจัดซื้อจัดจ้าง fixture สำเร็จ', $fixturePlanId > 0);

    $fixtureVendorId = vendorCreate(
        ['vendor_code' => ITEM_PREFIX . 'V001', 'name' => ITEM_PREFIX . 'ร้านทดสอบ'],
        $userA
    );
    check('setup: สร้างผู้ขาย fixture สำเร็จ', $fixtureVendorId > 0);

    // ทดสอบว่าแผนที่ยัง pending ไม่สามารถนำไปอ้างอิงสร้างรายงานขอซื้อขอจ้างได้ ก่อนอนุมัติแผน fixture
    $threwUnapprovedPlan = false;
    try {
        createProcurementRequest(
            [
                'title' => ITEM_PREFIX . '0 แผนยังไม่อนุมัติ',
                'fiscal_year_id' => $fyId,
                'procurement_plan_id' => $fixturePlanId,
            ],
            [['item_name' => 'กระดาษ A4', 'quantity' => 1, 'unit' => 'รีม', 'estimated_unit_price' => '150.00']],
            $userA
        );
    } catch (InvalidArgumentException $e) {
        $threwUnapprovedPlan = true;
    }
    check('setup: แผนจัดซื้อที่ยังไม่อนุมัติ (pending) ถูกปฏิเสธก่อนอนุมัติจริง', $threwUnapprovedPlan);

    if (canApprove('procurement.plan.approve', $userA, $userB)) {
        decideProcurementPlan($fixturePlanId, 'approve', 'อนุมัติแผน fixture สำหรับทดสอบรายงานขอซื้อขอจ้าง', $userB);
    } else {
        $pdo->prepare("UPDATE `procurement_plans` SET status = 'approved' WHERE id = ?")->execute([$fixturePlanId]);
    }
    check('setup: อนุมัติแผนจัดซื้อจัดจ้าง fixture สำเร็จ (status = approved)', procurementPlanGet($fixturePlanId)['status'] === 'approved');

    // id ที่ไม่มีอยู่จริงแน่ๆ สำหรับกรณีทดสอบ 5
    $bogusPlanId   = (int)$pdo->query("SELECT MAX(id) + 999999 FROM `procurement_plans`")->fetchColumn();
    $bogusVendorId = (int)$pdo->query("SELECT MAX(id) + 999999 FROM `vendors`")->fetchColumn();

    // -----------------------------------------------------------
    // ข้อ 1: createProcurementRequest() สร้างสำเร็จพร้อมจ่ายเลขที่เอกสารทันที
    // total_amount ตรงกับผลรวมรายการย่อยเป๊ะ: 3x150.50 + 2x999.99 = 451.50 + 1999.98 = 2451.48
    // -----------------------------------------------------------
    $req1Id = createProcurementRequest(
        [
            'title' => ITEM_PREFIX . '1 จัดซื้อวัสดุสำนักงาน',
            'fiscal_year_id' => $fyId,
            'procurement_plan_id' => $fixturePlanId,
            'vendor_id' => $fixtureVendorId,
        ],
        [
            ['item_name' => 'กระดาษ A4', 'quantity' => 3, 'unit' => 'รีม', 'estimated_unit_price' => '150.50'],
            ['item_name' => 'หมึกพิมพ์', 'quantity' => 2, 'unit' => 'กล่อง', 'estimated_unit_price' => '999.99'],
        ],
        $userA
    );
    check('1. createProcurementRequest คืน id ของ procurement_requests ที่สร้าง', $req1Id > 0);

    $req1 = procurementRequestGet($req1Id);
    check('1. procurementRequestGet พบรายงานที่เพิ่งสร้าง', $req1 !== null);
    echo "    -> doc_no ที่ได้จริง: {$req1['doc_no']}\n";
    check('1. doc_no ไม่เป็น NULL และตรงรูปแบบ ' . $procType['prefix'] . 'xxx/ปีงบ',
        $req1['doc_no'] !== null && preg_match($docNoPattern, $req1['doc_no']) === 1);
    check('1. status = pending', $req1['status'] === 'pending');
    check('1. total_amount = 2451.48 ตรงกับผลรวมรายการย่อยเป๊ะ', $req1['total_amount'] === '2451.48');

    // -----------------------------------------------------------
    // ข้อ 2: ไม่มีรายการ ([]) ถูกปฏิเสธ ไม่กินเลขที่เอกสาร
    // -----------------------------------------------------------
    $counterBefore2 = currentDocCounterNo($pdo, $fyId, 'proc');
    $threw2 = false;
    $exMsg2 = '';
    try {
        createProcurementRequest(['title' => ITEM_PREFIX . '2', 'fiscal_year_id' => $fyId], [], $userA);
    } catch (InvalidArgumentException $e) { $threw2 = true; $exMsg2 = $e->getMessage(); }
    $counterAfter2 = currentDocCounterNo($pdo, $fyId, 'proc');
    check('2. ไม่มีรายการ ([]) ถูกปฏิเสธด้วย InvalidArgumentException', $threw2);
    check('2. current_no ของ doc_counters (proc) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter2 === $counterBefore2);
    echo "    -> ข้อความจริง: {$exMsg2} | current_no ก่อน={$counterBefore2} หลัง={$counterAfter2}\n";

    // -----------------------------------------------------------
    // ข้อ 3: ไม่ระบุ title ถูกปฏิเสธ ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore3 = currentDocCounterNo($pdo, $fyId, 'proc');
    $threw3 = false;
    $exMsg3 = '';
    try {
        createProcurementRequest(
            ['title' => '', 'fiscal_year_id' => $fyId],
            [['item_name' => 'x', 'quantity' => 1, 'estimated_unit_price' => '10']],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw3 = true; $exMsg3 = $e->getMessage(); }
    $counterAfter3 = currentDocCounterNo($pdo, $fyId, 'proc');
    check('3. ไม่ระบุ title ถูกปฏิเสธด้วย InvalidArgumentException', $threw3);
    check('3. current_no ของ doc_counters (proc) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter3 === $counterBefore3);
    echo "    -> ข้อความจริง: {$exMsg3} | current_no ก่อน={$counterBefore3} หลัง={$counterAfter3}\n";

    // -----------------------------------------------------------
    // ข้อ 4: quantity เป็น 0 หรือติดลบ ถูกปฏิเสธทั้งคู่ ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore4 = currentDocCounterNo($pdo, $fyId, 'proc');
    $threw4a = false;
    try {
        createProcurementRequest(
            ['title' => ITEM_PREFIX . '4a', 'fiscal_year_id' => $fyId],
            [['item_name' => 'x', 'quantity' => 0, 'estimated_unit_price' => '10']],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw4a = true; }
    check('4a. quantity = 0 ถูกปฏิเสธด้วย InvalidArgumentException', $threw4a);

    $threw4b = false;
    try {
        createProcurementRequest(
            ['title' => ITEM_PREFIX . '4b', 'fiscal_year_id' => $fyId],
            [['item_name' => 'x', 'quantity' => -5, 'estimated_unit_price' => '10']],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw4b = true; }
    check('4b. quantity ติดลบ ถูกปฏิเสธด้วย InvalidArgumentException', $threw4b);

    $counterAfter4 = currentDocCounterNo($pdo, $fyId, 'proc');
    check('4. current_no ของ doc_counters (proc) ไม่ขยับเลยจากทั้งสองกรณี', $counterAfter4 === $counterBefore4);
    echo "    -> current_no ก่อน={$counterBefore4} หลัง={$counterAfter4}\n";

    // -----------------------------------------------------------
    // ข้อ 5: procurement_plan_id/vendor_id ที่ไม่มีจริง ถูกปฏิเสธทั้งคู่
    // -----------------------------------------------------------
    $threw5a = false;
    $exMsg5a = '';
    try {
        createProcurementRequest(
            ['title' => ITEM_PREFIX . '5a', 'fiscal_year_id' => $fyId, 'procurement_plan_id' => $bogusPlanId],
            [['item_name' => 'x', 'quantity' => 1, 'estimated_unit_price' => '10']],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw5a = true; $exMsg5a = $e->getMessage(); }
    check('5a. procurement_plan_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw5a);
    echo "    -> ข้อความจริง (5a): {$exMsg5a}\n";

    $threw5b = false;
    $exMsg5b = '';
    try {
        createProcurementRequest(
            ['title' => ITEM_PREFIX . '5b', 'fiscal_year_id' => $fyId, 'vendor_id' => $bogusVendorId],
            [['item_name' => 'x', 'quantity' => 1, 'estimated_unit_price' => '10']],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw5b = true; $exMsg5b = $e->getMessage(); }
    check('5b. vendor_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw5b);
    echo "    -> ข้อความจริง (5b): {$exMsg5b}\n";

    // -----------------------------------------------------------
    // ข้อ 6: ไม่ระบุ procurement_plan_id/vendor_id เลย (ทั้งคู่เป็น optional) -> สร้างสำเร็จ
    // ค่าทั้งสองเป็น NULL
    // -----------------------------------------------------------
    $req6Id = createProcurementRequest(
        ['title' => ITEM_PREFIX . '6 ไม่ระบุแผน/ผู้ขาย', 'fiscal_year_id' => $fyId],
        [['item_name' => 'y', 'quantity' => 1, 'estimated_unit_price' => '100']],
        $userA
    );
    $req6 = procurementRequestGet($req6Id);
    check('6. สร้างสำเร็จโดยไม่ระบุ procurement_plan_id/vendor_id', $req6 !== null);
    check('6. procurement_plan_id เป็น NULL', $req6['procurement_plan_id'] === null);
    check('6. vendor_id เป็น NULL', $req6['vendor_id'] === null);
    check('6. plan_doc_no เป็น NULL (ไม่มีแผนอ้างอิง)', $req6['plan_doc_no'] === null);
    check('6. vendor_name เป็น NULL (ไม่มีผู้ขายอ้างอิง)', $req6['vendor_name'] === null);

    // -----------------------------------------------------------
    // ข้อ 7: decideProcurementRequest(approve) โดย userB (คนละคนกับผู้สร้าง) สำเร็จ
    // -----------------------------------------------------------
    $req7Id = createProcurementRequest(
        ['title' => ITEM_PREFIX . '7', 'fiscal_year_id' => $fyId],
        [['item_name' => 'z', 'quantity' => 1, 'estimated_unit_price' => '999']],
        $userA
    );
    decideProcurementRequest($req7Id, 'approve', 'อนุมัติทดสอบข้อ 7', $userB);
    $after7 = procurementRequestGet($req7Id);
    check('7. หลังอนุมัติ procurement_requests.status = approved', $after7['status'] === 'approved');
    check('7. มีแถวใน approvals (entity_type=procurement_request) 1 แถว decision=approve',
        count($after7['approvals']) === 1 && $after7['approvals'][0]['decision'] === 'approve'
        && $after7['approvals'][0]['entity_type'] === 'procurement_request');

    // -----------------------------------------------------------
    // ข้อ 8: decideProcurementRequest() โดยผู้สร้างเอง (userA) ถูกปฏิเสธ
    // -----------------------------------------------------------
    $req8Id = createProcurementRequest(
        ['title' => ITEM_PREFIX . '8', 'fiscal_year_id' => $fyId],
        [['item_name' => 'w', 'quantity' => 1, 'estimated_unit_price' => '500']],
        $userA
    );
    $threw8 = false;
    $exClass8 = '';
    $exMsg8 = '';
    try {
        decideProcurementRequest($req8Id, 'approve', 'พยายามอนุมัติเอง', $userA);
    } catch (Throwable $e) {
        $threw8 = true;
        $exClass8 = get_class($e);
        $exMsg8 = $e->getMessage();
    }
    check('8. ผู้สร้าง (userA) พยายามอนุมัติรายงานของตัวเอง ถูกปฏิเสธ', $threw8);
    check('8. exception ที่โยนคือ RuntimeException (จาก canApprove())', $exClass8 === 'RuntimeException');
    $after8 = procurementRequestGet($req8Id);
    check('8. status ยังเป็น pending เหมือนเดิม', $after8['status'] === 'pending');
    check('8. ยังไม่มีแถวใน approvals เลย', $after8['approvals'] === []);
    echo "    -> ข้อความจริง: [{$exClass8}] {$exMsg8}\n";

    // -----------------------------------------------------------
    // ข้อ 9: decideProcurementRequest() ตัดสินใจซ้ำ ถูกปฏิเสธ
    // -----------------------------------------------------------
    $threw9 = false;
    $exClass9 = '';
    $exMsg9 = '';
    try {
        decideProcurementRequest($req7Id, 'approve', 'พยายามอนุมัติซ้ำหลังจาก approve ไปแล้ว', $userB);
    } catch (RuntimeException $e) { $threw9 = true; $exClass9 = get_class($e); $exMsg9 = $e->getMessage(); }
    check('9. ตัดสินใจใบที่ approved ไปแล้วซ้ำ ถูกปฏิเสธด้วย RuntimeException', $threw9 && $exClass9 === 'RuntimeException');
    check('9. ข้อความมีคำว่า "ตัดสินใจซ้ำไม่ได้"', strpos($exMsg9, 'ตัดสินใจซ้ำไม่ได้') !== false);
    echo "    -> ข้อความจริง: {$exMsg9}\n";

    // -----------------------------------------------------------
    // ข้อ 10: procurementRequestGet() คืน items ครบ, plan_doc_no/vendor_name join ถูกต้อง
    // เมื่อระบุไว้ (req1), เป็น null เมื่อไม่ได้ระบุ (req6), approvals ครบ
    // -----------------------------------------------------------
    check('10. procurementRequestGet: items มี 2 แถวตรงกับที่สร้าง', count($req1['items']) === 2);
    $itemNames1 = array_column($req1['items'], 'item_name');
    check('10. procurementRequestGet: item_name ครบทั้งสองรายการ',
        in_array('กระดาษ A4', $itemNames1, true) && in_array('หมึกพิมพ์', $itemNames1, true));

    $plan1 = procurementPlanGet($fixturePlanId);
    $vendor1 = vendorGet($fixtureVendorId);
    check('10. procurementRequestGet: plan_doc_no ตรงกับ procurement_plans.doc_no ของแผนที่อ้างอิง',
        $req1['plan_doc_no'] === $plan1['doc_no']);
    check('10. procurementRequestGet: vendor_name ตรงกับ vendors.name ของผู้ขายที่อ้างอิง',
        $req1['vendor_name'] === $vendor1['name']);
    check('10. procurementRequestGet: req6 (ไม่ได้ระบุแผน/ผู้ขาย) plan_doc_no/vendor_name เป็น null',
        $req6['plan_doc_no'] === null && $req6['vendor_name'] === null);
    check('10. procurementRequestGet: มี key approvals เป็น array', is_array($req1['approvals']));
    check('10. procurementRequestGet: รายงานที่ยังไม่ตัดสินใจ approvals ว่างเปล่า', $req1['approvals'] === []);
    check('10. procurementRequestGet: รายงานที่อนุมัติแล้ว approvals มีครบ 1 แถว', count($after7['approvals']) === 1);

    // -----------------------------------------------------------
    // ข้อ 11: procurementRequestList() กรองตาม status/fiscal_year_id ถูกต้อง
    // -----------------------------------------------------------
    $pendingList = procurementRequestList(['status' => 'pending']);
    $pendingIds = array_column($pendingList, 'id');
    check('11. procurementRequestList(status=pending) มี req8 (pending) อยู่ในผล', in_array($req8Id, $pendingIds, true));
    check('11. procurementRequestList(status=pending) ไม่มี req7 (approved แล้ว) อยู่ในผล', !in_array($req7Id, $pendingIds, true));
    $allStatusPending = true;
    foreach ($pendingList as $row) {
        if ($row['status'] !== 'pending') { $allStatusPending = false; break; }
    }
    check('11. ทุกแถวที่คืนมามี status = pending จริง', $allStatusPending);

    $approvedList = procurementRequestList(['status' => 'approved', 'fiscal_year_id' => $fyId]);
    $approvedIds = array_column($approvedList, 'id');
    check('11. procurementRequestList(status=approved, fiscal_year_id) มี req7 อยู่ในผล', in_array($req7Id, $approvedIds, true));
    check('11. procurementRequestList(status=approved, fiscal_year_id) ไม่มี req8 (pending) อยู่ในผล', !in_array($req8Id, $approvedIds, true));

    // -----------------------------------------------------------
    // ข้อ 12: zero-trace บนความล้มเหลวกลางทาง (createProcurementRequest) — เรียกภายใน
    // transaction ที่ผู้เรียกเปิดเองแล้ว rollBack ทันที
    // -----------------------------------------------------------
    $counterBefore12 = currentDocCounterNo($pdo, $fyId, 'proc');

    $pdo->beginTransaction();
    $req12Id = createProcurementRequest(
        ['title' => ITEM_PREFIX . '12 rollback', 'fiscal_year_id' => $fyId],
        [
            ['item_name' => 'a', 'quantity' => 1, 'estimated_unit_price' => '111'],
            ['item_name' => 'b', 'quantity' => 2, 'estimated_unit_price' => '222'],
        ],
        $userA
    );
    check('setup ข้อ 12: createProcurementRequest ภายใน transaction ของผู้เรียกสำเร็จ (คืน id)', $req12Id > 0);
    $pdo->rollBack();

    $counterAfter12 = currentDocCounterNo($pdo, $fyId, 'proc');
    $reqCount12 = (int)$pdo->query("SELECT COUNT(*) FROM procurement_requests WHERE id = {$req12Id}")->fetchColumn();
    $itemCount12 = (int)$pdo->query("SELECT COUNT(*) FROM procurement_request_items WHERE request_id = {$req12Id}")->fetchColumn();
    check('12. หลัง rollBack ไม่มีแถวใน procurement_requests เหลืออยู่เลย', $reqCount12 === 0);
    check('12. หลัง rollBack ไม่มีแถวใน procurement_request_items เหลืออยู่เลย', $itemCount12 === 0);
    check('12. current_no ของ doc_counters (proc) กลับไปเท่าเดิมก่อนเรียก (เลขที่ปลดปล่อยคืนตาม rollback)',
        $counterAfter12 === $counterBefore12);
    echo "    -> current_no ก่อน={$counterBefore12} หลัง rollback={$counterAfter12}\n";

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupRequestTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริง
    $leftRequests = (int)$pdo->query("SELECT COUNT(*) FROM procurement_requests WHERE title LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    $leftItems = (int)$pdo->query("SELECT COUNT(*) FROM procurement_request_items pri WHERE NOT EXISTS (SELECT 1 FROM procurement_requests pr WHERE pr.id = pri.request_id)")->fetchColumn();
    $leftApprovals = (int)$pdo->query("SELECT COUNT(*) FROM approvals a WHERE a.entity_type = 'procurement_request' AND NOT EXISTS (SELECT 1 FROM procurement_requests pr WHERE pr.id = a.entity_id)")->fetchColumn();
    $leftPlans = (int)$pdo->query("SELECT COUNT(*) FROM procurement_plans WHERE item_name LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    $leftVendors = (int)$pdo->query("SELECT COUNT(*) FROM vendors WHERE vendor_code LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    echo "cleanup: procurement_requests เหลือ {$leftRequests} แถว (ต้องเป็น 0)\n";
    echo "cleanup: procurement_request_items กำพร้าเหลือ {$leftItems} แถว (ต้องเป็น 0)\n";
    echo "cleanup: approvals(procurement_request) กำพร้าเหลือ {$leftApprovals} แถว (ต้องเป็น 0)\n";
    echo "cleanup: procurement_plans fixture เหลือ {$leftPlans} แถว (ต้องเป็น 0)\n";
    echo "cleanup: vendors fixture เหลือ {$leftVendors} แถว (ต้องเป็น 0)\n";
    if ($leftRequests !== 0 || $leftItems !== 0 || $leftApprovals !== 0 || $leftPlans !== 0 || $leftVendors !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
