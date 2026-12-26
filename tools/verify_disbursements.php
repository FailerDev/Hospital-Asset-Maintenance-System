<?php
// tools/verify_disbursements.php — verifies createDisbursement()/disbursementGet()/disbursementList()
// ใน src/modules/contract/disbursements.php ครอบคลุม 8 กรณีตาม
// Doc/superpowers/plans/2026-09-18-E04-disbursements.md (Task 2 Step 2)
//
// ตั้งเบิกจ่ายเงิน single-action ไม่มีขั้นตอนอนุมัติ จ่ายเลขที่เอกสารทันทีตอนสร้าง (เหมือน
// contracts/contract_guarantees) fixture vendors/contracts/milestones ต้องสร้างผ่าน
// vendorCreate()/createContract()/recordMilestoneDelivery() จริง (ต้อง require functions.php ด้วย
// เพราะ vendorCreate() เรียก logAudit() — ปัญหาเดียวกับที่พบใน D04/E01/E02)
//
// Run: /c/xampp/php/php.exe tools/verify_disbursements.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/contract/contracts.php';
require_once __DIR__ . '/../src/modules/contract/disbursements.php';
require_once __DIR__ . '/../src/modules/procurement/vendors.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const ITEM_PREFIX = '__dbtest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (title/vendor_code ขึ้นต้น __dbtest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ (ต้องเรียงแบบนี้เพื่อไม่ชน FOREIGN KEY):
 *   1. disbursements (FK RESTRICT ไปที่ contracts/contract_milestones — ต้องลบก่อนเสมอ)
 *   2. contract_milestones (ผ่าน CASCADE ตอนลบ contracts อยู่แล้ว แต่ลบตรงไว้กันเหนียว)
 *   3. contracts
 *   4. vendors (fixture ที่ใช้อ้างอิง)
 */
function cleanupDisbursementTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `contracts` WHERE title LIKE ?");
    $stmt->execute([ITEM_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM `disbursements` WHERE contract_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `contract_milestones` WHERE contract_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `contracts` WHERE id IN ({$in})")->execute($ids);
    }

    $pdo->prepare("DELETE FROM `vendors` WHERE vendor_code LIKE ?")->execute([ITEM_PREFIX . '%']);
}

function currentDocCounterNo(PDO $pdo, int $fyId, string $code): int {
    $stmt = $pdo->prepare("SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$fyId, $code]);
    $v = $stmt->fetchColumn();
    return $v === false ? 0 : (int)$v;
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupDisbursementTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $billType = docTypeByCode('bill');
    check('setup: doc_types มีชนิดเอกสาร bill', $billType !== null);
    $docNoPattern = '/^' . preg_quote($billType['prefix'], '/') . '\d{3}\/\d{4}$/u';

    $userRow = $pdo->query("SELECT id FROM `users` ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('setup: มีผู้ใช้จริงอย่างน้อย 1 คน', $userRow !== false);
    $userA = (int)$userRow['id'];
    echo "    -> ใช้ผู้ใช้จริงทดสอบ: userA={$userA}\n";

    $today = date('Y-m-d');
    $twoDaysAgo = date('Y-m-d', strtotime($today . ' -2 days'));
    $fiveDaysAgo = date('Y-m-d', strtotime($today . ' -5 days'));

    // -----------------------------------------------------------
    // fixture 1: ผู้ขาย+สัญญาหลัก มี 2 งวดงาน (A 60% ล่าช้าเล็กน้อย, B 40% ยังไม่ส่งมอบ)
    // -----------------------------------------------------------
    $vendor1Id = vendorCreate(
        ['vendor_code' => ITEM_PREFIX . 'V001', 'name' => ITEM_PREFIX . 'ผู้ขายทดสอบหนึ่ง'],
        $userA
    );
    check('setup: สร้างผู้ขาย fixture ที่หนึ่งสำเร็จ', $vendor1Id > 0);

    $contract1Id = createContract(
        [
            'vendor_id' => $vendor1Id,
            'contract_type' => 'จ้างเหมาบริการ',
            'title' => ITEM_PREFIX . '1 สัญญาทดสอบตั้งเบิก',
            'amount' => '100000',
            'wht_rate' => '3.00',
            'fine_rate' => '0.0001',
            'deadline_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [
            ['percent' => '60', 'due_date' => $twoDaysAgo],
            ['percent' => '40', 'due_date' => $today],
        ],
        $userA
    );
    check('setup: สร้างสัญญา fixture ที่หนึ่งสำเร็จ', $contract1Id > 0);
    $contract1 = contractGet($contract1Id);
    $milestoneAId = (int)$contract1['milestones'][0]['id'];
    $milestoneBId = (int)$contract1['milestones'][1]['id'];

    // งวด A ส่งมอบล่าช้า 2 วัน (fine_amount = 100000 x 0.0001 x 2 = 20.00) — งวด B ยังไม่ส่งมอบ
    $deliverA = recordMilestoneDelivery($contract1Id, $milestoneAId, $today);
    check('setup: recordMilestoneDelivery งวด A สำเร็จ fine_days=2', (int)$deliverA['fine_days'] === 2);
    check('setup: recordMilestoneDelivery งวด A คำนวณ fine_amount=20.00', $deliverA['fine_amount'] === '20.00');

    // งวดงานที่ไม่มีจริงแน่ๆ
    $bogusMilestoneId = (int)$pdo->query("SELECT MAX(id) + 999999 FROM `contract_milestones`")->fetchColumn();

    // -----------------------------------------------------------
    // ข้อ 1: createDisbursement() สำเร็จบนงวดงาน delivered ที่ยังไม่เคยตั้งเบิก
    // ตรวจสูตรครบ: amount / wht_amount / fine_amount / net_amount / doc_no ขึ้นต้นด้วย บก.
    // -----------------------------------------------------------
    $disbursement1Id = createDisbursement(
        ['contract_milestone_id' => $milestoneAId, 'disbursement_date' => $today],
        $userA
    );
    check('1. createDisbursement คืน id ของ disbursements ที่สร้าง', $disbursement1Id > 0);

    $disbursement1 = disbursementGet($disbursement1Id);
    check('1. disbursementGet พบใบตั้งเบิกที่เพิ่งสร้าง', $disbursement1 !== null);
    echo "    -> doc_no ที่ได้จริง: {$disbursement1['doc_no']}\n";
    check('1. doc_no ไม่เป็น NULL และตรงรูปแบบ ' . $billType['prefix'] . 'xxx/ปีงบ',
        $disbursement1['doc_no'] !== null && preg_match($docNoPattern, $disbursement1['doc_no']) === 1);

    $milestoneAAmount = (string)$contract1['milestones'][0]['amount'];
    $expectedWht = bcdiv(bcmul($milestoneAAmount, '3.00', 4), '100', 2);
    $expectedNet = bcsub(bcsub($milestoneAAmount, $expectedWht, 2), '20.00', 2);
    echo "    -> amount={$disbursement1['amount']} wht={$disbursement1['wht_amount']} fine={$disbursement1['fine_amount']} net={$disbursement1['net_amount']}\n";
    check('1. amount ตรงกับ milestone.amount (60000.00)', bccomp($disbursement1['amount'], $milestoneAAmount, 2) === 0);
    check('1. wht_amount = amount x contract.wht_rate / 100 (คำนวณด้วยมือแล้วเทียบ)',
        bccomp($disbursement1['wht_amount'], $expectedWht, 2) === 0);
    check('1. fine_amount ตรงกับ milestone.fine_amount เป๊ะ (20.00)',
        bccomp($disbursement1['fine_amount'], '20.00', 2) === 0);
    check('1. net_amount = amount - wht_amount - fine_amount เป๊ะ',
        bccomp($disbursement1['net_amount'], $expectedNet, 2) === 0);

    // -----------------------------------------------------------
    // ข้อ 2: งวด B ยัง status='pending' -> InvalidArgumentException ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore2 = currentDocCounterNo($pdo, $fyId, 'bill');
    $threw2 = false;
    $exMsg2 = '';
    try {
        createDisbursement(['contract_milestone_id' => $milestoneBId, 'disbursement_date' => $today], $userA);
    } catch (InvalidArgumentException $e) { $threw2 = true; $exMsg2 = $e->getMessage(); }
    $counterAfter2 = currentDocCounterNo($pdo, $fyId, 'bill');
    check('2. งวดงาน pending ถูกปฏิเสธด้วย InvalidArgumentException', $threw2);
    check('2. current_no ของ doc_counters (bill) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter2 === $counterBefore2);
    echo "    -> ข้อความจริง: {$exMsg2} | current_no ก่อน={$counterBefore2} หลัง={$counterAfter2}\n";

    // -----------------------------------------------------------
    // ข้อ 3: contract_milestone_id ที่ไม่มีจริง -> InvalidArgumentException
    // -----------------------------------------------------------
    $threw3 = false;
    $exMsg3 = '';
    try {
        createDisbursement(['contract_milestone_id' => $bogusMilestoneId, 'disbursement_date' => $today], $userA);
    } catch (InvalidArgumentException $e) { $threw3 = true; $exMsg3 = $e->getMessage(); }
    check('3. contract_milestone_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw3);
    echo "    -> ข้อความจริง: {$exMsg3}\n";

    // -----------------------------------------------------------
    // ข้อ 4: ตั้งเบิกซ้ำบนงวดงานเดิม (งวด A ที่ตั้งเบิกไปแล้วในข้อ 1) -> RuntimeException ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore4 = currentDocCounterNo($pdo, $fyId, 'bill');
    $threw4 = false;
    $exMsg4 = '';
    try {
        createDisbursement(['contract_milestone_id' => $milestoneAId, 'disbursement_date' => $today], $userA);
    } catch (RuntimeException $e) { $threw4 = true; $exMsg4 = $e->getMessage(); }
    $counterAfter4 = currentDocCounterNo($pdo, $fyId, 'bill');
    check('4. ตั้งเบิกซ้ำบนงวดงานเดิม ถูกปฏิเสธด้วย RuntimeException', $threw4);
    check('4. current_no ของ doc_counters (bill) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter4 === $counterBefore4);
    echo "    -> ข้อความจริง: {$exMsg4}\n";

    // -----------------------------------------------------------
    // ข้อ 5: net_amount ติดลบจริง — สัญญา fine_rate สูงมาก + ส่งมอบล่าช้ามาก
    // fine_amount (250000.00) > amount - wht_amount (100000.00) -> InvalidArgumentException
    // -----------------------------------------------------------
    $vendor2Id = vendorCreate(
        ['vendor_code' => ITEM_PREFIX . 'V002', 'name' => ITEM_PREFIX . 'ผู้ขายทดสอบสอง'],
        $userA
    );
    check('setup ข้อ 5: สร้างผู้ขาย fixture ที่สองสำเร็จ', $vendor2Id > 0);

    $contract2Id = createContract(
        [
            'vendor_id' => $vendor2Id,
            'contract_type' => 'ซื้อขาย',
            'title' => ITEM_PREFIX . '2 สัญญาทดสอบค่าปรับสูง',
            'amount' => '100000',
            'wht_rate' => '0',
            'fine_rate' => '0.5000',
            'deadline_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [['percent' => '100', 'due_date' => $fiveDaysAgo]],
        $userA
    );
    check('setup ข้อ 5: สร้างสัญญาค่าปรับสูงสำเร็จ', $contract2Id > 0);
    $contract2 = contractGet($contract2Id);
    $milestoneC2Id = (int)$contract2['milestones'][0]['id'];

    $deliverC2 = recordMilestoneDelivery($contract2Id, $milestoneC2Id, $today);
    check('setup ข้อ 5: recordMilestoneDelivery ส่งมอบล่าช้า 5 วันสำเร็จ', (int)$deliverC2['fine_days'] === 5);
    check('setup ข้อ 5: fine_amount คำนวณได้ 250000.00 (เกิน amount)', $deliverC2['fine_amount'] === '250000.00');

    $threw5 = false;
    $exMsg5 = '';
    try {
        createDisbursement(['contract_milestone_id' => $milestoneC2Id, 'disbursement_date' => $today], $userA);
    } catch (InvalidArgumentException $e) { $threw5 = true; $exMsg5 = $e->getMessage(); }
    check('5. net_amount ติดลบ ถูกปฏิเสธด้วย InvalidArgumentException พร้อมข้อความอธิบาย', $threw5 && str_contains($exMsg5, 'net_amount'));
    echo "    -> ข้อความจริง: {$exMsg5}\n";

    $chk5Stmt = $pdo->prepare("SELECT COUNT(*) FROM `disbursements` WHERE contract_milestone_id = ?");
    $chk5Stmt->execute([$milestoneC2Id]);
    check('5. ไม่มีแถวใหม่ถูกสร้างในตาราง disbursements', (int)$chk5Stmt->fetchColumn() === 0);

    // -----------------------------------------------------------
    // ข้อ 6: disbursementGet() join contract_doc_no/vendor_name/milestone_no/milestone_percent/
    // milestone_delivered_date ถูกต้องครบ (ใช้ disbursement1 ของงวด A)
    // -----------------------------------------------------------
    $disbursement1Full = disbursementGet($disbursement1Id);
    check('6. disbursementGet: contract_doc_no ตรงกับ contracts.doc_no ของสัญญาที่อ้างอิง',
        $disbursement1Full['contract_doc_no'] === $contract1['doc_no']);
    check('6. disbursementGet: vendor_name ตรงกับ vendors.name ของผู้ขายที่อ้างอิง (ผ่านสัญญา)',
        $disbursement1Full['vendor_name'] === $contract1['vendor_name']);
    check('6. disbursementGet: milestone_no ตรงกับงวด A (milestone_no=1)',
        (int)$disbursement1Full['milestone_no'] === 1);
    check('6. disbursementGet: milestone_percent ตรงกับงวด A (60.00)',
        bccomp($disbursement1Full['milestone_percent'], '60.00', 2) === 0);
    check('6. disbursementGet: milestone_delivered_date ตรงกับวันที่ส่งมอบจริง',
        $disbursement1Full['milestone_delivered_date'] === $today);

    // -----------------------------------------------------------
    // ข้อ 7: disbursementList() กรองตาม contract_id ถูกต้อง (ทดสอบด้วยสองสัญญาที่ต่างกัน)
    // -----------------------------------------------------------
    $vendor3Id = vendorCreate(
        ['vendor_code' => ITEM_PREFIX . 'V003', 'name' => ITEM_PREFIX . 'ผู้ขายทดสอบสาม'],
        $userA
    );
    check('setup ข้อ 7: สร้างผู้ขาย fixture ที่สามสำเร็จ', $vendor3Id > 0);

    $contract3Id = createContract(
        [
            'vendor_id' => $vendor3Id,
            'contract_type' => 'ซื้อขาย',
            'title' => ITEM_PREFIX . '3 สัญญาทดสอบตัวกรอง',
            'amount' => '50000',
            'wht_rate' => '0',
            'fine_rate' => '0',
            'deadline_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [['percent' => '100', 'due_date' => $today]],
        $userA
    );
    check('setup ข้อ 7: สร้างสัญญาที่สามสำเร็จ', $contract3Id > 0);
    $contract3 = contractGet($contract3Id);
    $milestoneC3Id = (int)$contract3['milestones'][0]['id'];
    recordMilestoneDelivery($contract3Id, $milestoneC3Id, $today);

    $disbursement3Id = createDisbursement(
        ['contract_milestone_id' => $milestoneC3Id, 'disbursement_date' => $today],
        $userA
    );
    check('setup ข้อ 7: createDisbursement บนสัญญาที่สามสำเร็จ', $disbursement3Id > 0);

    $contract1Filtered = disbursementList(['contract_id' => $contract1Id]);
    $contract1FilteredIds = array_column($contract1Filtered, 'id');
    check('7. disbursementList(contract_id=contract1Id) มี disbursement1 อยู่ในผล',
        in_array($disbursement1Id, $contract1FilteredIds, true));
    check('7. disbursementList(contract_id=contract1Id) ไม่มี disbursement3 (สัญญาคนละฉบับ) อยู่ในผล',
        !in_array($disbursement3Id, $contract1FilteredIds, true));
    $allContract1Match = true;
    foreach ($contract1Filtered as $row) {
        if ((int)$row['contract_id'] !== $contract1Id) { $allContract1Match = false; break; }
    }
    check('7. ทุกแถวที่คืนมามี contract_id = contract1Id จริง', $allContract1Match);

    $contract3Filtered = disbursementList(['contract_id' => $contract3Id]);
    $contract3FilteredIds = array_column($contract3Filtered, 'id');
    check('7. disbursementList(contract_id=contract3Id) มี disbursement3 อยู่ในผล',
        in_array($disbursement3Id, $contract3FilteredIds, true));
    check('7. disbursementList(contract_id=contract3Id) ไม่มี disbursement1 (สัญญาคนละฉบับ) อยู่ในผล',
        !in_array($disbursement1Id, $contract3FilteredIds, true));

    // -----------------------------------------------------------
    // ข้อ 8: zero-trace บนความล้มเหลวกลางทาง — เรียกภายใน transaction ที่ผู้เรียกเปิดเองแล้วสั่ง
    // rollBack() ทันทีหลังเรียกสำเร็จ (ใช้งวด B ที่เพิ่งบันทึกวันส่งมอบให้ delivered ก่อน)
    // -----------------------------------------------------------
    $deliverB = recordMilestoneDelivery($contract1Id, $milestoneBId, $today);
    check('setup ข้อ 8: recordMilestoneDelivery งวด B สำเร็จ (ตรงกำหนด fine_days=0)',
        (int)$deliverB['fine_days'] === 0);

    $counterBefore8 = currentDocCounterNo($pdo, $fyId, 'bill');

    $pdo->beginTransaction();
    $disbursement8Id = createDisbursement(
        ['contract_milestone_id' => $milestoneBId, 'disbursement_date' => $today],
        $userA
    );
    check('setup ข้อ 8: createDisbursement ภายใน transaction ของผู้เรียกสำเร็จ (คืน id)', $disbursement8Id > 0);
    $pdo->rollBack();

    $counterAfter8 = currentDocCounterNo($pdo, $fyId, 'bill');
    $disbursement8Count = (int)$pdo->query("SELECT COUNT(*) FROM disbursements WHERE id = {$disbursement8Id}")->fetchColumn();
    check('8. หลัง rollBack ไม่มีแถวใน disbursements เหลืออยู่เลย', $disbursement8Count === 0);
    check('8. current_no ของ doc_counters (bill) กลับไปเท่าเดิมก่อนเรียก (เลขที่ปลดปล่อยคืนตาม rollback)',
        $counterAfter8 === $counterBefore8);
    echo "    -> current_no ก่อน={$counterBefore8} หลัง rollback={$counterAfter8}\n";

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupDisbursementTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริง — เช็คตรงด้วย id ของใบตั้งเบิกทดสอบที่รู้จักทั้งหมด
    // (มั่นใจกว่าการ join กับ contracts เพราะ contracts fixture ถูกลบไปแล้วในขั้นตอนข้างต้น)
    $knownDisbursementIds = array_values(array_filter([
        $disbursement1Id ?? null, $disbursement3Id ?? null, $disbursement8Id ?? null,
    ]));
    $leftDisbursements = 0;
    if ($knownDisbursementIds) {
        $in = implode(',', array_map('intval', $knownDisbursementIds));
        $leftDisbursements = (int)$pdo->query("SELECT COUNT(*) FROM disbursements WHERE id IN ({$in})")->fetchColumn();
    }
    $leftContracts = (int)$pdo->query("SELECT COUNT(*) FROM contracts WHERE title LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    $leftMilestones = (int)$pdo->query("SELECT COUNT(*) FROM contract_milestones cm WHERE NOT EXISTS (SELECT 1 FROM contracts c WHERE c.id = cm.contract_id)")->fetchColumn();
    $leftVendors = (int)$pdo->query("SELECT COUNT(*) FROM vendors WHERE vendor_code LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    echo "cleanup: disbursements เหลือ {$leftDisbursements} แถว (ต้องเป็น 0)\n";
    echo "cleanup: contracts เหลือ {$leftContracts} แถว (ต้องเป็น 0)\n";
    echo "cleanup: contract_milestones กำพร้าเหลือ {$leftMilestones} แถว (ต้องเป็น 0)\n";
    echo "cleanup: vendors fixture เหลือ {$leftVendors} แถว (ต้องเป็น 0)\n";
    if ($leftDisbursements !== 0 || $leftContracts !== 0 || $leftMilestones !== 0 || $leftVendors !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
