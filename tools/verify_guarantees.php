<?php
// tools/verify_guarantees.php — verifies createGuarantee()/returnGuarantee()/forfeitGuarantee()/
// guaranteeGet()/guaranteeList() ใน src/modules/contract/guarantees.php ครอบคลุม 12 กรณีตาม
// Doc/superpowers/plans/2026-09-18-E02-contract-guarantees.md (Task 2 Step 2)
//
// หลักประกันจ่ายเลขที่เอกสารทันทีตอนสร้าง (ไม่มีขั้นตอนอนุมัติแยก) สถานะเปลี่ยนแบบ state
// transition ธรรมดา (held -> returned หรือ held -> forfeited) fixture vendors/contracts ต้อง
// สร้างผ่าน vendorCreate()/createContract() จริง (ต้อง require functions.php ด้วยเพราะ
// vendorCreate() เรียก logAudit() — ปัญหาเดียวกับที่พบใน D04/E01)
//
// Run: /c/xampp/php/php.exe tools/verify_guarantees.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/contract/contracts.php';
require_once __DIR__ . '/../src/modules/contract/guarantees.php';
require_once __DIR__ . '/../src/modules/procurement/vendors.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const ITEM_PREFIX = '__gttest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (title/vendor_code ขึ้นต้น __gttest_) เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ (ต้องเรียงแบบนี้เพื่อไม่ชน FOREIGN KEY):
 *   1. contract_guarantees (FK RESTRICT ไปที่ contracts — ต้องลบก่อน contracts เสมอ)
 *   2. contract_milestones (ผ่าน CASCADE ตอนลบ contracts อยู่แล้ว แต่ลบตรงไว้กันเหนียว)
 *   3. contracts
 *   4. vendors (fixture ที่ใช้อ้างอิง)
 */
function cleanupGuaranteeTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `contracts` WHERE title LIKE ?");
    $stmt->execute([ITEM_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM `contract_guarantees` WHERE contract_id IN ({$in})")->execute($ids);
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
cleanupGuaranteeTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $bondType = docTypeByCode('bond');
    check('setup: doc_types มีชนิดเอกสาร bond', $bondType !== null);
    $docNoPattern = '/^' . preg_quote($bondType['prefix'], '/') . '\d{3}\/\d{4}$/u';

    $userRow = $pdo->query("SELECT id FROM `users` ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('setup: มีผู้ใช้จริงอย่างน้อย 1 คน', $userRow !== false);
    $userA = (int)$userRow['id'];
    echo "    -> ใช้ผู้ใช้จริงทดสอบ: userA={$userA}\n";

    $today = date('Y-m-d');
    $tomorrow = date('Y-m-d', strtotime($today . ' +1 day'));

    // fixture: ผู้ขายจริง + สัญญาจริง 2 ราย (ผ่าน vendorCreate()/createContract() ให้ได้แถวจริง)
    $fixtureVendorId = vendorCreate(
        ['vendor_code' => ITEM_PREFIX . 'V001', 'name' => ITEM_PREFIX . 'ผู้ขายทดสอบหนึ่ง'],
        $userA
    );
    check('setup: สร้างผู้ขาย fixture ที่หนึ่งสำเร็จ', $fixtureVendorId > 0);

    $contract1Id = createContract(
        [
            'vendor_id' => $fixtureVendorId,
            'contract_type' => 'จ้างเหมาบริการ',
            'title' => ITEM_PREFIX . '1 สัญญาทดสอบหลักประกัน',
            'amount' => '100000',
            'deadline_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [['percent' => '100', 'due_date' => $today]],
        $userA
    );
    check('setup: สร้างสัญญา fixture ที่หนึ่งสำเร็จ', $contract1Id > 0);
    $contract1 = contractGet($contract1Id);

    $fixtureVendorId2 = vendorCreate(
        ['vendor_code' => ITEM_PREFIX . 'V002', 'name' => ITEM_PREFIX . 'ผู้ขายทดสอบสอง'],
        $userA
    );
    check('setup: สร้างผู้ขาย fixture ที่สองสำเร็จ', $fixtureVendorId2 > 0);

    $contract2Id = createContract(
        [
            'vendor_id' => $fixtureVendorId2,
            'contract_type' => 'ซื้อขาย',
            'title' => ITEM_PREFIX . '2 สัญญาทดสอบหลักประกันที่สอง',
            'amount' => '50000',
            'deadline_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [['percent' => '100', 'due_date' => $today]],
        $userA
    );
    check('setup: สร้างสัญญา fixture ที่สองสำเร็จ', $contract2Id > 0);

    // contract_id ที่ไม่มีอยู่จริงแน่ๆ
    $bogusContractId = (int)$pdo->query("SELECT MAX(id) + 999999 FROM `contracts`")->fetchColumn();

    // -----------------------------------------------------------
    // ข้อ 1: createGuarantee() สร้างสำเร็จพร้อมจ่ายเลขที่เอกสารทันที (doc_no ขึ้นต้นด้วย ลป.)
    // status='held'
    // -----------------------------------------------------------
    $guarantee1Id = createGuarantee(
        [
            'contract_id' => $contract1Id,
            'guarantee_kind' => 'สัญญา',
            'amount' => '5000',
            'issuer' => ITEM_PREFIX . 'ธนาคารทดสอบ',
            'reference_no' => ITEM_PREFIX . 'REF001',
            'received_date' => $today,
            'expiry_date' => $tomorrow,
        ],
        $userA
    );
    check('1. createGuarantee คืน id ของ contract_guarantees ที่สร้าง', $guarantee1Id > 0);

    $guarantee1 = guaranteeGet($guarantee1Id);
    check('1. guaranteeGet พบหลักประกันที่เพิ่งสร้าง', $guarantee1 !== null);
    echo "    -> doc_no ที่ได้จริง: {$guarantee1['doc_no']}\n";
    check('1. doc_no ไม่เป็น NULL และตรงรูปแบบ ' . $bondType['prefix'] . 'xxx/ปีงบ',
        $guarantee1['doc_no'] !== null && preg_match($docNoPattern, $guarantee1['doc_no']) === 1);
    check("1. status = 'held'", $guarantee1['status'] === 'held');

    // -----------------------------------------------------------
    // ข้อ 2: contract_id ที่ไม่มีจริง -> InvalidArgumentException ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore2 = currentDocCounterNo($pdo, $fyId, 'bond');
    $threw2 = false;
    $exMsg2 = '';
    try {
        createGuarantee(
            [
                'contract_id' => $bogusContractId,
                'guarantee_kind' => 'สัญญา',
                'amount' => '1000',
                'received_date' => $today,
                'expiry_date' => $tomorrow,
            ],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw2 = true; $exMsg2 = $e->getMessage(); }
    $counterAfter2 = currentDocCounterNo($pdo, $fyId, 'bond');
    check('2. contract_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw2);
    check('2. current_no ของ doc_counters (bond) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter2 === $counterBefore2);
    echo "    -> ข้อความจริง: {$exMsg2} | current_no ก่อน={$counterBefore2} หลัง={$counterAfter2}\n";

    // -----------------------------------------------------------
    // ข้อ 3: guarantee_kind ที่ไม่ใช่ค่าที่รองรับ -> InvalidArgumentException ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore3 = currentDocCounterNo($pdo, $fyId, 'bond');
    $threw3 = false;
    $exMsg3 = '';
    try {
        createGuarantee(
            [
                'contract_id' => $contract1Id,
                'guarantee_kind' => 'ไม่มีค่านี้',
                'amount' => '1000',
                'received_date' => $today,
                'expiry_date' => $tomorrow,
            ],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw3 = true; $exMsg3 = $e->getMessage(); }
    $counterAfter3 = currentDocCounterNo($pdo, $fyId, 'bond');
    check('3. guarantee_kind ที่ไม่ใช่ค่าที่รองรับ ถูกปฏิเสธด้วย InvalidArgumentException', $threw3);
    check('3. current_no ของ doc_counters (bond) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter3 === $counterBefore3);
    echo "    -> ข้อความจริง: {$exMsg3}\n";

    // -----------------------------------------------------------
    // ข้อ 4: expiry_date ก่อน received_date -> InvalidArgumentException ไม่กินเลขทิ้ง
    // -----------------------------------------------------------
    $counterBefore4 = currentDocCounterNo($pdo, $fyId, 'bond');
    $threw4 = false;
    $exMsg4 = '';
    try {
        createGuarantee(
            [
                'contract_id' => $contract1Id,
                'guarantee_kind' => 'สัญญา',
                'amount' => '1000',
                'received_date' => $tomorrow,
                'expiry_date' => $today,
            ],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw4 = true; $exMsg4 = $e->getMessage(); }
    $counterAfter4 = currentDocCounterNo($pdo, $fyId, 'bond');
    check('4. expiry_date ก่อน received_date ถูกปฏิเสธด้วย InvalidArgumentException', $threw4);
    check('4. current_no ของ doc_counters (bond) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter4 === $counterBefore4);
    echo "    -> ข้อความจริง: {$exMsg4}\n";

    // -----------------------------------------------------------
    // ข้อ 5: returnGuarantee() สำเร็จ -> status='returned', return_date ตรงตามที่ส่งเข้าไป
    // (ใช้ guarantee1 ที่ยัง held อยู่)
    // -----------------------------------------------------------
    returnGuarantee($guarantee1Id, $tomorrow, $userA);
    $guarantee1AfterReturn = guaranteeGet($guarantee1Id);
    check("5. returnGuarantee สำเร็จ status = 'returned'", $guarantee1AfterReturn['status'] === 'returned');
    check('5. return_date ตรงตามที่ส่งเข้าไป', $guarantee1AfterReturn['return_date'] === $tomorrow);

    // -----------------------------------------------------------
    // ข้อ 6: returnGuarantee() ซ้ำ (สถานะไม่ใช่ held แล้ว) -> RuntimeException
    // -----------------------------------------------------------
    $threw6 = false;
    $exMsg6 = '';
    try {
        returnGuarantee($guarantee1Id, $tomorrow, $userA);
    } catch (RuntimeException $e) { $threw6 = true; $exMsg6 = $e->getMessage(); }
    check('6. returnGuarantee ซ้ำ ถูกปฏิเสธด้วย RuntimeException', $threw6);
    echo "    -> ข้อความจริง: {$exMsg6}\n";

    // -----------------------------------------------------------
    // ข้อ 7: forfeitGuarantee() สำเร็จ (หลักประกันชิ้นใหม่ที่ยัง held)
    // -> status='forfeited', forfeit_reason ถูกบันทึก
    // -----------------------------------------------------------
    $guarantee2Id = createGuarantee(
        [
            'contract_id' => $contract1Id,
            'guarantee_kind' => 'ผลงาน',
            'amount' => '2000',
            'received_date' => $today,
            'expiry_date' => $tomorrow,
        ],
        $userA
    );
    check('setup ข้อ 7: สร้างหลักประกันชิ้นใหม่ (held) สำเร็จ', $guarantee2Id > 0);

    $forfeitReason = ITEM_PREFIX . 'คู่สัญญาผิดสัญญา';
    forfeitGuarantee($guarantee2Id, $forfeitReason, $userA);
    $guarantee2AfterForfeit = guaranteeGet($guarantee2Id);
    check("7. forfeitGuarantee สำเร็จ status = 'forfeited'", $guarantee2AfterForfeit['status'] === 'forfeited');
    check('7. forfeit_reason ถูกบันทึกตรงตามที่ส่งเข้าไป', $guarantee2AfterForfeit['forfeit_reason'] === $forfeitReason);

    // -----------------------------------------------------------
    // ข้อ 8: forfeitGuarantee() ไม่ระบุเหตุผล (string ว่าง) -> InvalidArgumentException
    // (ใช้หลักประกันชิ้นใหม่ที่ยัง held เพื่อไม่ให้ชนกับกรณี "สถานะไม่ใช่ held" ของข้อ 9)
    // -----------------------------------------------------------
    $guarantee3Id = createGuarantee(
        [
            'contract_id' => $contract1Id,
            'guarantee_kind' => 'ซอง',
            'amount' => '1500',
            'received_date' => $today,
            'expiry_date' => $tomorrow,
        ],
        $userA
    );
    check('setup ข้อ 8: สร้างหลักประกันชิ้นใหม่ (held) สำเร็จ', $guarantee3Id > 0);

    $threw8 = false;
    $exMsg8 = '';
    try {
        forfeitGuarantee($guarantee3Id, '', $userA);
    } catch (InvalidArgumentException $e) { $threw8 = true; $exMsg8 = $e->getMessage(); }
    check('8. forfeitGuarantee ไม่ระบุเหตุผล ถูกปฏิเสธด้วย InvalidArgumentException', $threw8);
    echo "    -> ข้อความจริง: {$exMsg8}\n";
    $guarantee3AfterFailedForfeit = guaranteeGet($guarantee3Id);
    check('8. หลักประกันยังคงสถานะ held อยู่ (ไม่ถูกเปลี่ยนเมื่อ validation ล้มเหลว)',
        $guarantee3AfterFailedForfeit['status'] === 'held');

    // -----------------------------------------------------------
    // ข้อ 9: forfeitGuarantee() ซ้ำ (สถานะไม่ใช่ held แล้ว) -> RuntimeException
    // (ใช้ guarantee2 ที่ถูกริบไปแล้วในข้อ 7)
    // -----------------------------------------------------------
    $threw9 = false;
    $exMsg9 = '';
    try {
        forfeitGuarantee($guarantee2Id, ITEM_PREFIX . 'เหตุผลซ้ำ', $userA);
    } catch (RuntimeException $e) { $threw9 = true; $exMsg9 = $e->getMessage(); }
    check('9. forfeitGuarantee ซ้ำ ถูกปฏิเสธด้วย RuntimeException', $threw9);
    echo "    -> ข้อความจริง: {$exMsg9}\n";

    // -----------------------------------------------------------
    // ข้อ 10: guaranteeGet() join contract_doc_no/vendor_name ถูกต้อง
    // -----------------------------------------------------------
    $guarantee1Full = guaranteeGet($guarantee1Id);
    check('10. guaranteeGet: contract_doc_no ตรงกับ contracts.doc_no ของสัญญาที่อ้างอิง',
        $guarantee1Full['contract_doc_no'] === $contract1['doc_no']);
    check('10. guaranteeGet: vendor_name ตรงกับ vendors.name ของผู้ขายที่อ้างอิง (ผ่านสัญญา)',
        $guarantee1Full['vendor_name'] === $contract1['vendor_name']);

    // -----------------------------------------------------------
    // ข้อ 11: guaranteeList() กรองตาม status/contract_id ถูกต้อง
    // (guarantee4 ผูกกับ contract2Id เพื่อทดสอบ contract_id filter)
    // -----------------------------------------------------------
    $guarantee4Id = createGuarantee(
        [
            'contract_id' => $contract2Id,
            'guarantee_kind' => 'สัญญา',
            'amount' => '3000',
            'received_date' => $today,
            'expiry_date' => $tomorrow,
        ],
        $userA
    );
    check('setup ข้อ 11: สร้างหลักประกันผูกกับสัญญาที่สองสำเร็จ', $guarantee4Id > 0);

    $contract1Filtered = guaranteeList(['contract_id' => $contract1Id]);
    $contract1FilteredIds = array_column($contract1Filtered, 'id');
    check('11. guaranteeList(contract_id=contract1Id) มี guarantee1/2/3 อยู่ในผล',
        in_array($guarantee1Id, $contract1FilteredIds, true)
        && in_array($guarantee2Id, $contract1FilteredIds, true)
        && in_array($guarantee3Id, $contract1FilteredIds, true));
    check('11. guaranteeList(contract_id=contract1Id) ไม่มี guarantee4 (สัญญาคนละฉบับ) อยู่ในผล',
        !in_array($guarantee4Id, $contract1FilteredIds, true));
    $allContractMatch = true;
    foreach ($contract1Filtered as $row) {
        if ((int)$row['contract_id'] !== $contract1Id) { $allContractMatch = false; break; }
    }
    check('11. ทุกแถวที่คืนมามี contract_id = contract1Id จริง', $allContractMatch);

    $heldList = guaranteeList(['status' => 'held']);
    $heldIds = array_column($heldList, 'id');
    check('11. guaranteeList(status=held) มี guarantee3 (ยัง held) อยู่ในผล', in_array($guarantee3Id, $heldIds, true));
    check('11. guaranteeList(status=held) ไม่มี guarantee1 (returned แล้ว) อยู่ในผล', !in_array($guarantee1Id, $heldIds, true));
    check('11. guaranteeList(status=held) ไม่มี guarantee2 (forfeited แล้ว) อยู่ในผล', !in_array($guarantee2Id, $heldIds, true));

    $statusAndContractList = guaranteeList(['status' => 'forfeited', 'contract_id' => $contract1Id]);
    $statusAndContractIds = array_column($statusAndContractList, 'id');
    check('11. guaranteeList(status=forfeited, contract_id=contract1Id) มี guarantee2 อยู่ในผล',
        in_array($guarantee2Id, $statusAndContractIds, true));

    // -----------------------------------------------------------
    // ข้อ 12: zero-trace บนความล้มเหลวกลางทาง (createGuarantee) — เรียกภายใน transaction
    // ที่ผู้เรียกเปิดเองแล้วสั่ง rollBack() ทันทีหลังเรียกสำเร็จ
    // -----------------------------------------------------------
    $counterBefore12 = currentDocCounterNo($pdo, $fyId, 'bond');

    $pdo->beginTransaction();
    $guarantee12Id = createGuarantee(
        [
            'contract_id' => $contract1Id,
            'guarantee_kind' => 'สัญญา',
            'amount' => '9999',
            'received_date' => $today,
            'expiry_date' => $tomorrow,
        ],
        $userA
    );
    check('setup ข้อ 12: createGuarantee ภายใน transaction ของผู้เรียกสำเร็จ (คืน id)', $guarantee12Id > 0);
    $pdo->rollBack();

    $counterAfter12 = currentDocCounterNo($pdo, $fyId, 'bond');
    $guaranteeCount12 = (int)$pdo->query("SELECT COUNT(*) FROM contract_guarantees WHERE id = {$guarantee12Id}")->fetchColumn();
    check('12. หลัง rollBack ไม่มีแถวใน contract_guarantees เหลืออยู่เลย', $guaranteeCount12 === 0);
    check('12. current_no ของ doc_counters (bond) กลับไปเท่าเดิมก่อนเรียก (เลขที่ปลดปล่อยคืนตาม rollback)',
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
    cleanupGuaranteeTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริง — เช็คตรงด้วย id ของหลักประกันทดสอบที่รู้จักทั้งหมด
    // (มั่นใจกว่าการ join กับ contracts เพราะ contracts fixture ถูกลบไปแล้วในขั้นตอนข้างต้น)
    $knownGuaranteeIds = array_values(array_filter([
        $guarantee1Id ?? null, $guarantee2Id ?? null, $guarantee3Id ?? null,
        $guarantee4Id ?? null, $guarantee12Id ?? null,
    ]));
    $leftGuarantees = 0;
    if ($knownGuaranteeIds) {
        $in = implode(',', array_map('intval', $knownGuaranteeIds));
        $leftGuarantees = (int)$pdo->query("SELECT COUNT(*) FROM contract_guarantees WHERE id IN ({$in})")->fetchColumn();
    }
    $leftContracts = (int)$pdo->query("SELECT COUNT(*) FROM contracts WHERE title LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    $leftMilestones = (int)$pdo->query("SELECT COUNT(*) FROM contract_milestones cm WHERE NOT EXISTS (SELECT 1 FROM contracts c WHERE c.id = cm.contract_id)")->fetchColumn();
    $leftVendors = (int)$pdo->query("SELECT COUNT(*) FROM vendors WHERE vendor_code LIKE '" . ITEM_PREFIX . "%'")->fetchColumn();
    echo "cleanup: contract_guarantees เหลือ {$leftGuarantees} แถว (ต้องเป็น 0)\n";
    echo "cleanup: contracts เหลือ {$leftContracts} แถว (ต้องเป็น 0)\n";
    echo "cleanup: contract_milestones กำพร้าเหลือ {$leftMilestones} แถว (ต้องเป็น 0)\n";
    echo "cleanup: vendors fixture เหลือ {$leftVendors} แถว (ต้องเป็น 0)\n";
    if ($leftGuarantees !== 0 || $leftContracts !== 0 || $leftMilestones !== 0 || $leftVendors !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
