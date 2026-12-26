<?php
// tools/verify_contracts.php — verifies createContract()/recordMilestoneDelivery()/
// contractGet()/contractList() ใน src/modules/contract/contracts.php ครอบคลุม
// 13 กรณีตาม .superpowers/sdd/e01-task2-brief.md
//
// สัญญาจ่ายเลขที่เอกสารทันทีตอนสร้าง (ไม่มีขั้นตอนอนุมัติแยกเหมือน D04) พร้อมงวดงานทั้งหมด
// ในธุรกรรมเดียว (percent รวมต้องเป็น 100.00 พอดี) ค่าปรับคำนวณตอนบันทึกวันที่ส่งมอบจริงเท่านั้น
// fixture vendors ต้องสร้างผ่าน vendorCreate() จริง (ต้อง require functions.php ด้วยเพราะ
// vendorCreate() เรียก logAudit() — ปัญหาเดียวกับที่พบใน D04)
//
// Run: /c/xampp/php/php.exe tools/verify_contracts.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/contract/contracts.php';
require_once __DIR__ . '/../src/modules/procurement/vendors.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const ITEM_PREFIX = '__conttest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (title/vendor_code ขึ้นต้น __conttest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ (ต้องเรียงแบบนี้เพื่อไม่ชน FOREIGN KEY):
 *   1. contract_milestones (ผ่าน CASCADE ตอนลบ contracts อยู่แล้ว แต่ลบตรงไว้กันเหนียว)
 *   2. contracts
 *   3. vendors (fixture ที่ใช้อ้างอิง)
 */
function cleanupContractTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `contracts` WHERE title LIKE ?");
    $stmt->execute([ITEM_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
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
cleanupContractTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $contType = docTypeByCode('cont');
    check('setup: doc_types มีชนิดเอกสาร cont', $contType !== null);
    $docNoPattern = '/^' . preg_quote($contType['prefix'], '/') . '\d{3}\/\d{4}$/u';

    $userRow = $pdo->query("SELECT id FROM `users` ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('setup: มีผู้ใช้จริงอย่างน้อย 1 คน', $userRow !== false);
    $userA = (int)$userRow['id'];
    echo "    -> ใช้ผู้ใช้จริงทดสอบ: userA={$userA}\n";

    $today = date('Y-m-d');

    // fixture: ผู้ขายจริง 2 ราย (ผ่าน vendorCreate() ให้ได้ doc_no/แถวจริง)
    $fixtureVendorId = vendorCreate(
        ['vendor_code' => ITEM_PREFIX . 'V001', 'name' => ITEM_PREFIX . 'ผู้ขายทดสอบหนึ่ง'],
        $userA
    );
    check('setup: สร้างผู้ขาย fixture ที่หนึ่งสำเร็จ', $fixtureVendorId > 0);
    $fixtureVendor = vendorGet($fixtureVendorId);

    $fixtureVendorId2 = vendorCreate(
        ['vendor_code' => ITEM_PREFIX . 'V002', 'name' => ITEM_PREFIX . 'ผู้ขายทดสอบสอง'],
        $userA
    );
    check('setup: สร้างผู้ขาย fixture ที่สองสำเร็จ', $fixtureVendorId2 > 0);

    // id ที่ไม่มีอยู่จริงแน่ๆ
    $bogusVendorId = (int)$pdo->query("SELECT MAX(id) + 999999 FROM `vendors`")->fetchColumn();

    // -----------------------------------------------------------
    // ข้อ 1: createContract() สร้างสำเร็จพร้อมจ่ายเลขที่เอกสารทันที (doc_no ขึ้นต้นด้วย สญ.)
    // wht_amount/งวดงาน amount คำนวณถูกต้อง: amount=100000, wht_rate=3.00 -> wht_amount=3000.00
    // งวดงาน 2 งวด percent=40,60 -> amount=40000.00,60000.00
    // (ใช้สัญญานี้ต่อในข้อ 6/7/9/10 ด้วย เพราะต้อง amount=100000, fine_rate=0.0010)
    // -----------------------------------------------------------
    $contract1Id = createContract(
        [
            'vendor_id' => $fixtureVendorId,
            'contract_type' => 'จ้างเหมาบริการ',
            'title' => ITEM_PREFIX . '1 จ้างเหมาบำรุงรักษาลิฟต์',
            'amount' => '100000',
            'wht_rate' => '3.00',
            'fine_rate' => '0.0010',
            'deadline_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [
            ['percent' => '40', 'due_date' => $today],
            ['percent' => '60', 'due_date' => $today],
        ],
        $userA
    );
    check('1. createContract คืน id ของ contracts ที่สร้าง', $contract1Id > 0);

    $contract1 = contractGet($contract1Id);
    check('1. contractGet พบสัญญาที่เพิ่งสร้าง', $contract1 !== null);
    echo "    -> doc_no ที่ได้จริง: {$contract1['doc_no']}\n";
    check('1. doc_no ไม่เป็น NULL และตรงรูปแบบ ' . $contType['prefix'] . 'xxx/ปีงบ',
        $contract1['doc_no'] !== null && preg_match($docNoPattern, $contract1['doc_no']) === 1);
    check('1. status = active', $contract1['status'] === 'active');
    check('1. wht_amount = 3000.00 (100000 x 3.00%)', $contract1['wht_amount'] === '3000.00');
    check('1. งวดงานมี 2 แถว', count($contract1['milestones']) === 2);
    check('1. งวดที่ 1 percent=40.00 amount=40000.00',
        $contract1['milestones'][0]['percent'] === '40.00' && $contract1['milestones'][0]['amount'] === '40000.00');
    check('1. งวดที่ 2 percent=60.00 amount=60000.00',
        $contract1['milestones'][1]['percent'] === '60.00' && $contract1['milestones'][1]['amount'] === '60000.00');

    $milestone1Id = (int)$contract1['milestones'][0]['id'];
    $milestone2Id = (int)$contract1['milestones'][1]['id'];

    // -----------------------------------------------------------
    // ข้อ 2: percent รวมกันไม่เท่า 100 (40+50=90) -> InvalidArgumentException มีคำว่า "100.00"
    // ไม่กินเลขที่เอกสารทิ้ง
    // -----------------------------------------------------------
    $counterBefore2 = currentDocCounterNo($pdo, $fyId, 'cont');
    $threw2 = false;
    $exMsg2 = '';
    try {
        createContract(
            [
                'vendor_id' => $fixtureVendorId,
                'contract_type' => 'ซื้อขาย',
                'title' => ITEM_PREFIX . '2 percent รวมไม่ครบ',
                'amount' => '50000',
                'deadline_date' => $today,
                'fiscal_year_id' => $fyId,
            ],
            [
                ['percent' => '40', 'due_date' => $today],
                ['percent' => '50', 'due_date' => $today],
            ],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw2 = true; $exMsg2 = $e->getMessage(); }
    $counterAfter2 = currentDocCounterNo($pdo, $fyId, 'cont');
    check('2. percent รวมกันไม่เท่า 100 ถูกปฏิเสธด้วย InvalidArgumentException', $threw2);
    check('2. ข้อความมีคำว่า "100.00"', strpos($exMsg2, '100.00') !== false);
    check('2. current_no ของ doc_counters (cont) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter2 === $counterBefore2);
    echo "    -> ข้อความจริง: {$exMsg2} | current_no ก่อน={$counterBefore2} หลัง={$counterAfter2}\n";

    // -----------------------------------------------------------
    // ข้อ 3: ไม่มีงวดงานเลย ([]) -> InvalidArgumentException ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore3 = currentDocCounterNo($pdo, $fyId, 'cont');
    $threw3 = false;
    try {
        createContract(
            [
                'vendor_id' => $fixtureVendorId,
                'contract_type' => 'ซื้อขาย',
                'title' => ITEM_PREFIX . '3 ไม่มีงวดงาน',
                'amount' => '10000',
                'deadline_date' => $today,
                'fiscal_year_id' => $fyId,
            ],
            [],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw3 = true; }
    $counterAfter3 = currentDocCounterNo($pdo, $fyId, 'cont');
    check('3. ไม่มีงวดงานเลย ([]) ถูกปฏิเสธด้วย InvalidArgumentException', $threw3);
    check('3. current_no ของ doc_counters (cont) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter3 === $counterBefore3);
    echo "    -> current_no ก่อน={$counterBefore3} หลัง={$counterAfter3}\n";

    // -----------------------------------------------------------
    // ข้อ 4: vendor_id ที่ไม่มีจริง -> InvalidArgumentException ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore4 = currentDocCounterNo($pdo, $fyId, 'cont');
    $threw4 = false;
    $exMsg4 = '';
    try {
        createContract(
            [
                'vendor_id' => $bogusVendorId,
                'contract_type' => 'ซื้อขาย',
                'title' => ITEM_PREFIX . '4 vendor ไม่มีจริง',
                'amount' => '10000',
                'deadline_date' => $today,
                'fiscal_year_id' => $fyId,
            ],
            [['percent' => '100', 'due_date' => $today]],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw4 = true; $exMsg4 = $e->getMessage(); }
    $counterAfter4 = currentDocCounterNo($pdo, $fyId, 'cont');
    check('4. vendor_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw4);
    check('4. current_no ของ doc_counters (cont) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter4 === $counterBefore4);
    echo "    -> ข้อความจริง: {$exMsg4}\n";

    // -----------------------------------------------------------
    // ข้อ 5: amount เป็น 0 หรือติดลบ ถูกปฏิเสธทั้งคู่ ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore5 = currentDocCounterNo($pdo, $fyId, 'cont');
    $threw5a = false;
    try {
        createContract(
            [
                'vendor_id' => $fixtureVendorId,
                'contract_type' => 'ซื้อขาย',
                'title' => ITEM_PREFIX . '5a amount ศูนย์',
                'amount' => '0',
                'deadline_date' => $today,
                'fiscal_year_id' => $fyId,
            ],
            [['percent' => '100', 'due_date' => $today]],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw5a = true; }
    check('5a. amount = 0 ถูกปฏิเสธด้วย InvalidArgumentException', $threw5a);

    $threw5b = false;
    try {
        createContract(
            [
                'vendor_id' => $fixtureVendorId,
                'contract_type' => 'ซื้อขาย',
                'title' => ITEM_PREFIX . '5b amount ติดลบ',
                'amount' => '-500',
                'deadline_date' => $today,
                'fiscal_year_id' => $fyId,
            ],
            [['percent' => '100', 'due_date' => $today]],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw5b = true; }
    check('5b. amount ติดลบ ถูกปฏิเสธด้วย InvalidArgumentException', $threw5b);

    $counterAfter5 = currentDocCounterNo($pdo, $fyId, 'cont');
    check('5. current_no ของ doc_counters (cont) ไม่ขยับเลยจากทั้งสองกรณี', $counterAfter5 === $counterBefore5);
    echo "    -> current_no ก่อน={$counterBefore5} หลัง={$counterAfter5}\n";

    // -----------------------------------------------------------
    // ข้อ 6: recordMilestoneDelivery() ส่งตรงเวลา (delivered_date = due_date)
    // -> fine_days=0, fine_amount='0.00' (ใช้งวดที่ 1 ของ contract1)
    // -----------------------------------------------------------
    $result6 = recordMilestoneDelivery($contract1Id, $milestone1Id, $today);
    check('6. recordMilestoneDelivery คืน array', is_array($result6));
    check('6. ส่งตรงเวลา fine_days = 0', $result6['fine_days'] === 0);
    check("6. ส่งตรงเวลา fine_amount = '0.00'", $result6['fine_amount'] === '0.00');

    // -----------------------------------------------------------
    // ข้อ 7: recordMilestoneDelivery() ส่งช้า 10 วัน — contract1 amount=100000, fine_rate=0.0010
    // -> fine_days=10, fine_amount = 100000 x 0.0010 x 10 = 1000.00 เป๊ะ (ใช้งวดที่ 2 ของ contract1)
    // -----------------------------------------------------------
    $delivered7 = date('Y-m-d', strtotime($today . ' +10 days'));
    $result7 = recordMilestoneDelivery($contract1Id, $milestone2Id, $delivered7);
    check('7. ส่งช้า 10 วัน fine_days = 10', $result7['fine_days'] === 10);
    check("7. ส่งช้า 10 วัน fine_amount = '1000.00' เป๊ะ (100000 x 0.0010 x 10)", $result7['fine_amount'] === '1000.00');

    // -----------------------------------------------------------
    // ข้อ 8: recordMilestoneDelivery() ส่งเร็วกว่ากำหนด -> fine_days=0 (ไม่ติดลบ)
    // ใช้สัญญาใหม่ (contract8) เพราะงวดงานของ contract1 ถูกใช้ไปหมดแล้วในข้อ 6/7
    // -----------------------------------------------------------
    $dueDate8 = date('Y-m-d', strtotime($today . ' +5 days'));
    $contract8Id = createContract(
        [
            'vendor_id' => $fixtureVendorId,
            'contract_type' => 'จ้างเหมาบริการ',
            'title' => ITEM_PREFIX . '8 ส่งเร็วกว่ากำหนด',
            'amount' => '20000',
            'fine_rate' => '0.0020',
            'deadline_date' => $dueDate8,
            'fiscal_year_id' => $fyId,
        ],
        [['percent' => '100', 'due_date' => $dueDate8]],
        $userA
    );
    $contract8 = contractGet($contract8Id);
    $milestone8Id = (int)$contract8['milestones'][0]['id'];
    $result8 = recordMilestoneDelivery($contract8Id, $milestone8Id, $today);
    check('8. ส่งเร็วกว่ากำหนด fine_days = 0 (ไม่ติดลบ)', $result8['fine_days'] === 0);
    check("8. ส่งเร็วกว่ากำหนด fine_amount = '0.00'", $result8['fine_amount'] === '0.00');

    // -----------------------------------------------------------
    // ข้อ 9: recordMilestoneDelivery() งวดที่บันทึกไปแล้ว เรียกซ้ำ -> RuntimeException
    // (milestone1Id ถูกบันทึกไปแล้วในข้อ 6)
    // -----------------------------------------------------------
    $threw9 = false;
    $exMsg9 = '';
    try {
        recordMilestoneDelivery($contract1Id, $milestone1Id, $today);
    } catch (RuntimeException $e) { $threw9 = true; $exMsg9 = $e->getMessage(); }
    check('9. บันทึกวันที่ส่งมอบซ้ำ ถูกปฏิเสธด้วย RuntimeException', $threw9);
    echo "    -> ข้อความจริง: {$exMsg9}\n";

    // -----------------------------------------------------------
    // ข้อ 10: milestoneId ที่ไม่ใช่ของ contractId ที่ระบุ -> InvalidArgumentException
    // (milestone1Id เป็นของ contract1Id ไม่ใช่ contract8Id)
    // -----------------------------------------------------------
    $threw10 = false;
    $exMsg10 = '';
    try {
        recordMilestoneDelivery($contract8Id, $milestone1Id, $today);
    } catch (InvalidArgumentException $e) { $threw10 = true; $exMsg10 = $e->getMessage(); }
    check('10. milestoneId ที่ไม่ใช่ของ contractId ที่ระบุ ถูกปฏิเสธด้วย InvalidArgumentException', $threw10);
    echo "    -> ข้อความจริง: {$exMsg10}\n";

    // -----------------------------------------------------------
    // ข้อ 11: contractGet() คืน milestones เรียงตาม milestone_no, vendor_name join ถูกต้อง
    // -----------------------------------------------------------
    $contract1AfterDelivery = contractGet($contract1Id);
    $milestoneNos = array_column($contract1AfterDelivery['milestones'], 'milestone_no');
    check('11. contractGet: milestones เรียงตาม milestone_no (1,2)', $milestoneNos === [1, 2]);
    check('11. contractGet: vendor_name ตรงกับ vendors.name ของผู้ขายที่อ้างอิง',
        $contract1AfterDelivery['vendor_name'] === $fixtureVendor['name']);

    // -----------------------------------------------------------
    // ข้อ 12: contractList() กรองตาม status/vendor_id ถูกต้อง
    // (contract9 อยู่ภายใต้ fixtureVendorId2 เพื่อทดสอบ vendor_id filter, ปรับ status เป็น
    // 'completed' โดยตรงทาง SQL เพื่อทดสอบ status filter — ในแผนนี้ยังไม่มีฟังก์ชันเปลี่ยนสถานะสัญญา)
    // -----------------------------------------------------------
    $contract9Id = createContract(
        [
            'vendor_id' => $fixtureVendorId2,
            'contract_type' => 'ซื้อขาย',
            'title' => ITEM_PREFIX . '9 ผู้ขายที่สอง',
            'amount' => '5000',
            'deadline_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [['percent' => '100', 'due_date' => $today]],
        $userA
    );
    $pdo->prepare("UPDATE `contracts` SET status = 'completed' WHERE id = ?")->execute([$contract9Id]);

    $vendorFiltered = contractList(['vendor_id' => $fixtureVendorId2]);
    $vendorFilteredIds = array_column($vendorFiltered, 'id');
    check('12. contractList(vendor_id=fixtureVendorId2) มี contract9 อยู่ในผล', in_array($contract9Id, $vendorFilteredIds, true));
    check('12. contractList(vendor_id=fixtureVendorId2) ไม่มี contract1 (ผู้ขายคนละราย) อยู่ในผล',
        !in_array($contract1Id, $vendorFilteredIds, true));
    $allVendorMatch = true;
    foreach ($vendorFiltered as $row) {
        if ((int)$row['vendor_id'] !== $fixtureVendorId2) { $allVendorMatch = false; break; }
    }
    check('12. ทุกแถวที่คืนมามี vendor_id = fixtureVendorId2 จริง', $allVendorMatch);

    $activeList = contractList(['status' => 'active']);
    $activeIds = array_column($activeList, 'id');
    check('12. contractList(status=active) มี contract1 (ยัง active) อยู่ในผล', in_array($contract1Id, $activeIds, true));
    check('12. contractList(status=active) ไม่มี contract9 (completed แล้ว) อยู่ในผล', !in_array($contract9Id, $activeIds, true));

    $completedList = contractList(['status' => 'completed', 'vendor_id' => $fixtureVendorId2]);
    $completedIds = array_column($completedList, 'id');
    check('12. contractList(status=completed, vendor_id=fixtureVendorId2) มี contract9 อยู่ในผล',
        in_array($contract9Id, $completedIds, true));

    // -----------------------------------------------------------
    // ข้อ 13: zero-trace บนความล้มเหลวกลางทาง (createContract) — เรียกภายใน transaction
    // ที่ผู้เรียกเปิดเองแล้วสั่ง rollBack() ทันทีหลังเรียกสำเร็จ
    // -----------------------------------------------------------
    $counterBefore13 = currentDocCounterNo($pdo, $fyId, 'cont');

    $pdo->beginTransaction();
    $contract13Id = createContract(
        [
            'vendor_id' => $fixtureVendorId,
            'contract_type' => 'ซื้อขาย',
            'title' => ITEM_PREFIX . '13 rollback',
            'amount' => '30000',
            'deadline_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [
            ['percent' => '30', 'due_date' => $today],
            ['percent' => '70', 'due_date' => $today],
        ],
        $userA
    );
    check('setup ข้อ 13: createContract ภายใน transaction ของผู้เรียกสำเร็จ (คืน id)', $contract13Id > 0);
    $pdo->rollBack();

    $counterAfter13 = currentDocCounterNo($pdo, $fyId, 'cont');
    $contractCount13 = (int)$pdo->query("SELECT COUNT(*) FROM contracts WHERE id = {$contract13Id}")->fetchColumn();
    $milestoneCount13 = (int)$pdo->query("SELECT COUNT(*) FROM contract_milestones WHERE contract_id = {$contract13Id}")->fetchColumn();
    check('13. หลัง rollBack ไม่มีแถวใน contracts เหลืออยู่เลย', $contractCount13 === 0);
    check('13. หลัง rollBack ไม่มีแถวใน contract_milestones เหลืออยู่เลย', $milestoneCount13 === 0);
    check('13. current_no ของ doc_counters (cont) กลับไปเท่าเดิมก่อนเรียก (เลขที่ปลดปล่อยคืนตาม rollback)',
        $counterAfter13 === $counterBefore13);
    echo "    -> current_no ก่อน={$counterBefore13} หลัง rollback={$counterAfter13}\n";

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupContractTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริง
    $leftContracts = (int)$pdo->query("SELECT COUNT(*) FROM contracts WHERE title LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    $leftMilestones = (int)$pdo->query("SELECT COUNT(*) FROM contract_milestones cm WHERE NOT EXISTS (SELECT 1 FROM contracts c WHERE c.id = cm.contract_id)")->fetchColumn();
    $leftVendors = (int)$pdo->query("SELECT COUNT(*) FROM vendors WHERE vendor_code LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    echo "cleanup: contracts เหลือ {$leftContracts} แถว (ต้องเป็น 0)\n";
    echo "cleanup: contract_milestones กำพร้าเหลือ {$leftMilestones} แถว (ต้องเป็น 0)\n";
    echo "cleanup: vendors fixture เหลือ {$leftVendors} แถว (ต้องเป็น 0)\n";
    if ($leftContracts !== 0 || $leftMilestones !== 0 || $leftVendors !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
