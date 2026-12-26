<?php
// tools/verify_returns.php — verifies returnStock()/returnGet()/returnableQty() ใน
// src/modules/inventory/returns.php ครอบคลุม 7 กรณีตาม .superpowers/sdd/B04-task1-brief.md
//
// ทุกกรณีเริ่มจากสร้าง fixture เต็มสาย "รับเข้าคลัง -> สร้างใบเบิก -> อนุมัติ -> จ่ายจริง" ก่อน
// เสมอ โดยเรียกโมดูลจริงที่ผ่านการทดสอบมาแล้ว (receiveStock/createRequisition/decideRequisition/
// issueRequisition) แทนการ INSERT แถว requisition_issues ด้วยมือ เพื่อให้ fixture สะท้อนสภาพจริง
// ของระบบ (lot_id/unit_cost ที่ returnStock() จะอ่านมาต้องมาจากการจ่ายจริงผ่าน FEFO เท่านั้น)
//
// ข้อ 6 คือข้อที่พิสูจน์ว่า returnableQty() คิดยอดคืนสะสม "ข้ามธุรกรรม" ไม่ใช่แค่ภายในธุรกรรม
// เดียว — คืนครบใน returnStock() ครั้งที่ 1 (คนละครั้งกับครั้งที่ 2 ที่พยายามคืนซ้ำ) แล้วเทียบว่า
// ครั้งที่ 2 ถูกปฏิเสธเพราะยอดสะสมจากครั้งที่ 1 ถูกนำมารวมแล้ว
//
// ข้อ 7 (ล้มกลางทาง) เรียก _returnStockItem() ตรงๆ ทีละรายการ เหมือนที่ tools/verify_receiving.php
// ข้อ 9 ทำกับ _receiveStockItem() — เหตุผลเดียวกัน: returnStock() ตรวจ requisition_issue_id ของ
// "ทุก" รายการให้ผ่านหมดก่อนเปิด transaction เสมอ (requirement 1) รหัสปลอมจะถูกปฏิเสธตั้งแต่ก่อน
// แตะฐานข้อมูลเลย ไม่มีทางไปถึงกลางลูปได้ถ้าเรียกผ่าน returnStock() ตรงๆ
//
// Run: /c/xampp/php/php.exe tools/verify_returns.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/inventory/receiving.php';
require_once __DIR__ . '/../src/modules/inventory/requisitions.php';
require_once __DIR__ . '/../src/modules/inventory/returns.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE_PREFIX = '__rettest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด (ตาม code ขึ้นต้น __rettest_) เรียกทั้งก่อนเริ่มและตอนจบ — หา
 * requisition/requisition_items/requisition_issues/stock_returns ที่เกี่ยวข้องจาก material_id
 * ของทดสอบแทนการจด id เพื่อให้ cleanup ทำงานถูกต้องไม่ว่าสคริปต์จะตายกลางคันที่จุดไหนก็ตาม
 *
 * ลำดับการลบ (ต้องเรียงแบบนี้เพื่อไม่ชน FOREIGN KEY):
 *   1. stock_returns (พา stock_return_items ไปด้วยผ่าน ON DELETE CASCADE) — ต้องลบก่อน
 *      requisitions เสมอ เพราะ fk_returnitem_issue เป็น ON DELETE RESTRICT (ลบ requisitions
 *      ก่อนจะไปลบ requisition_issues ที่ยังมี stock_return_items อ้างอิงอยู่ไม่ได้)
 *   2. approvals (entity_type='requisition', entity_id IN รายการที่เจอ) — ไม่มี FK เชื่อม
 *      requisitions แต่ต้องจับ id ไว้ก่อนที่ข้อ 3 จะลบ requisitions ทิ้ง
 *   3. requisitions (พา requisition_items และ requisition_issues ไปด้วยผ่าน ON DELETE CASCADE)
 *   4. stock_receipts (พา stock_receipt_items ไปด้วยผ่าน ON DELETE CASCADE) — fixture ผ่าน
 *      receiveStock() จริง จึงมีแถวนี้ผูกกับวัสดุกลุ่มนี้ด้วย fk_ritem_material เป็น ON DELETE
 *      RESTRICT ต้องลบก่อน materials เช่นกัน
 *   5. stock_ledger ของวัสดุกลุ่มนี้ (ไม่มี FK แต่ต้องล้างเพื่อความสะอาด)
 *   6. material_lots ของวัสดุกลุ่มนี้ (fk_lot_material เป็น ON DELETE RESTRICT ต้องลบก่อน materials)
 *   7. materials
 */
function cleanupReturnTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `materials` WHERE code LIKE ?");
    $stmt->execute([CODE_PREFIX . '%']);
    $matIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!$matIds) {
        return;
    }
    $in = implode(',', array_fill(0, count($matIds), '?'));

    $itemStmt = $pdo->prepare("SELECT id, requisition_id FROM `requisition_items` WHERE material_id IN ({$in})");
    $itemStmt->execute($matIds);
    $reqItemRows = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
    $reqItemIds = array_map(fn($r) => (int)$r['id'], $reqItemRows);
    $reqIds = array_values(array_unique(array_map(fn($r) => (int)$r['requisition_id'], $reqItemRows)));

    if ($reqItemIds) {
        $inI = implode(',', array_fill(0, count($reqItemIds), '?'));
        $issueStmt = $pdo->prepare("SELECT id FROM `requisition_issues` WHERE requisition_item_id IN ({$inI})");
        $issueStmt->execute($reqItemIds);
        $issueIds = $issueStmt->fetchAll(PDO::FETCH_COLUMN);

        if ($issueIds) {
            $inIs = implode(',', array_fill(0, count($issueIds), '?'));
            $retStmt = $pdo->prepare("SELECT DISTINCT return_id FROM `stock_return_items` WHERE requisition_issue_id IN ({$inIs})");
            $retStmt->execute($issueIds);
            $returnIds = $retStmt->fetchAll(PDO::FETCH_COLUMN);

            if ($returnIds) {
                $inR = implode(',', array_fill(0, count($returnIds), '?'));
                $pdo->prepare("DELETE FROM `stock_returns` WHERE id IN ({$inR})")->execute($returnIds);
            }
        }
    }

    if ($reqIds) {
        $inR2 = implode(',', array_fill(0, count($reqIds), '?'));
        $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'requisition' AND entity_id IN ({$inR2})")->execute($reqIds);
        // B06 Task 3: createRequisition()/decideRequisition() เข้าคิวแจ้งเตือนจริงตั้งแต่ B06 —
        // ต้องลบก่อนลบ requisitions ทิ้ง ไม่งั้นจะเหลือ 'queued' ค้างในตารางจริงที่ cron_notify.php
        // จะหยิบไปส่งจริงในภายหลัง (ไม่มี FK เชื่อม requisitions จึงต้องจับ id ไว้ก่อนเช่นเดียวกับ
        // approvals ข้างบน)
        $pdo->prepare("DELETE FROM `notifications` WHERE ref_type = 'requisition' AND ref_id IN ({$inR2})")->execute($reqIds);
        $pdo->prepare("DELETE FROM `requisitions` WHERE id IN ({$inR2})")->execute($reqIds);
    }

    // fixture ผ่าน receiveStock() จริง (ดู makeIssuedTestLine()) จึงมีแถว stock_receipt_items
    // ผูกกับวัสดุเหล่านี้ด้วย — fk_ritem_material เป็น ON DELETE RESTRICT ต้องลบ stock_receipts
    // (ซึ่งพา stock_receipt_items ไปด้วยผ่าน ON DELETE CASCADE) ก่อนจะลบ materials ได้
    $rcStmt = $pdo->prepare("SELECT DISTINCT receipt_id FROM `stock_receipt_items` WHERE material_id IN ({$in})");
    $rcStmt->execute($matIds);
    $receiptIds = $rcStmt->fetchAll(PDO::FETCH_COLUMN);
    if ($receiptIds) {
        $inRc = implode(',', array_fill(0, count($receiptIds), '?'));
        $pdo->prepare("DELETE FROM `stock_receipts` WHERE id IN ({$inRc})")->execute($receiptIds);
    }

    $pdo->prepare("DELETE FROM `stock_ledger` WHERE material_id IN ({$in})")->execute($matIds);
    $pdo->prepare("DELETE FROM `material_lots` WHERE material_id IN ({$in})")->execute($matIds);
    $pdo->prepare("DELETE FROM `materials` WHERE id IN ({$in})")->execute($matIds);
}

/** สร้างวัสดุทดสอบตรงๆ ด้วย SQL (ไม่ผ่าน materialCreate เพื่อไม่พึ่งพาโมดูลอื่นในการตั้งค่าทดสอบ) */
function makeReturnTestMaterial(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare("INSERT INTO `materials` (code, name) VALUES (?, ?)");
    $stmt->execute([CODE_PREFIX . $suffix, "วัสดุทดสอบคืนวัสดุ {$suffix}"]);
    return (int)$pdo->lastInsertId();
}

function currentDocCounterNo(PDO $pdo, int $fyId, string $code): int {
    $stmt = $pdo->prepare("SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$fyId, $code]);
    $v = $stmt->fetchColumn();
    return $v === false ? 0 : (int)$v;
}

/**
 * หาผู้ใช้จริงอย่างน้อยสองคนที่มีสิทธิ์ครบ create/approve/issue พร้อมกัน — เหตุผลเดียวกับ
 * findTwoApproverUserIds() ใน tools/verify_requisitions.php (ดูคอมเมนต์ที่นั่น)
 *
 * @return array{0:int,1:int} [userIdA, userIdB]
 */
function findTwoReturnTestUserIds(PDO $pdo): array {
    $stmt = $pdo->query(
        "SELECT DISTINCT u.id
         FROM `users` u
         JOIN `user_roles` ur ON ur.user_id = u.id
         JOIN `role_permissions` rp ON rp.role_id = ur.role_id
         JOIN `permissions` p ON p.id = rp.permission_id
         WHERE p.code IN ('inventory.requisition.create','inventory.requisition.approve','inventory.requisition.issue')
         GROUP BY u.id
         HAVING COUNT(DISTINCT p.code) = 3
         ORDER BY u.id ASC
         LIMIT 2"
    );
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) < 2) {
        throw new RuntimeException(
            'ต้องมีผู้ใช้จริงอย่างน้อย 2 คนที่มีสิทธิ์ inventory.requisition.create/.approve/.issue '
            . 'ครบทั้งสามสิทธิ์ เพื่อสร้าง fixture การจ่ายจริง (พบ ' . count($ids) . ' คน)'
        );
    }
    return [(int)$ids[0], (int)$ids[1]];
}

/**
 * สร้างสาย fixture เต็ม: รับเข้าคลัง($receiveQty) -> สร้างใบเบิก($issueQty) -> อนุมัติ -> จ่ายจริง
 * ผ่านโมดูลจริงทั้งหมด (ไม่ INSERT ด้วยมือ) คืน [materialId, lotId, requisitionIssueId, requisitionId]
 *
 * ตั้งใจให้ $receiveQty >= $issueQty เสมอ และมีล็อตเดียวเท่านั้น เพื่อให้ issueFefo() เลือกล็อต
 * เดียวนี้แน่นอน ไม่กระจายหลายล็อต (ทำให้ทดสอบ returnStock() ต่อ 1 requisition_issue_id ได้ตรงไปตรงมา)
 */
function makeIssuedTestLine(PDO $pdo, int $fyId, int $userA, int $userB, string $suffix, string $receiveQty, string $issueQty): array {
    $matId = makeReturnTestMaterial($pdo, $suffix);

    $today = date('Y-m-d');
    receiveStock(
        ['receipt_date' => $today, 'fiscal_year_id' => $fyId],
        [['material_id' => $matId, 'qty' => $receiveQty, 'unit_cost' => 2.5]]
    );

    $lotStmt = $pdo->prepare("SELECT id FROM `material_lots` WHERE material_id = ?");
    $lotStmt->execute([$matId]);
    $lotId = (int)$lotStmt->fetchColumn();

    $reqId = createRequisition(
        ['requested_date' => $today, 'fiscal_year_id' => $fyId, 'purpose' => "ทดสอบคืนวัสดุ {$suffix}"],
        [['material_id' => $matId, 'qty' => $issueQty]],
        $userA
    );
    decideRequisition($reqId, 'approve', null, $userB);
    issueRequisition($reqId, $userB);

    $itemIdStmt = $pdo->prepare("SELECT id FROM `requisition_items` WHERE requisition_id = ?");
    $itemIdStmt->execute([$reqId]);
    $reqItemId = (int)$itemIdStmt->fetchColumn();

    $issueIdStmt = $pdo->prepare("SELECT id FROM `requisition_issues` WHERE requisition_item_id = ?");
    $issueIdStmt->execute([$reqItemId]);
    $issueId = (int)$issueIdStmt->fetchColumn();

    return [$matId, $lotId, $issueId, $reqId];
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupReturnTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $retType = docTypeByCode('ret');
    check('setup: doc_types มีชนิดเอกสาร ret', $retType !== null);
    $docNoPattern = '/^' . preg_quote($retType['prefix'], '/') . '\d{3}\/\d{4}$/u';

    [$userA, $userB] = findTwoReturnTestUserIds($pdo);
    echo "    -> ใช้ผู้ใช้จริงสองคนสร้าง fixture: userA={$userA} userB={$userB}\n";

    $today = date('Y-m-d');

    // =====================================================================
    // การทำงานพื้นฐาน (ข้อ 1-3): รับเข้า 100 -> เบิก/จ่ายจริง 30 -> คืน 10
    // =====================================================================
    [$matA, $lotA, $issueA, $reqA] = makeIssuedTestLine($pdo, $fyId, $userA, $userB, 'A', '100', '30');
    check('setup ข้อ 1-3: lot A มี qty_remaining = 70 หลังจ่ายจริง (100 - 30)',
        bccomp(lotGet($lotA)['qty_remaining'], '70', 3) === 0);
    check('setup ข้อ 1-3: returnableQty(issueA) = 30 ก่อนคืนใดๆ เลย',
        bccomp(returnableQty($issueA), '30', 3) === 0);

    $returnId1 = returnStock(
        ['return_date' => $today, 'fiscal_year_id' => $fyId, 'note' => 'ทดสอบข้อ 1-3'],
        [['requisition_issue_id' => $issueA, 'qty' => 10]],
        $userA
    );
    check('1. returnStock คืน id ของ stock_returns ที่สร้าง', $returnId1 > 0);

    $return1 = returnGet($returnId1);
    check('1. returnGet พบใบที่เพิ่งสร้าง', $return1 !== null);
    echo "    -> doc_no ที่ได้จริง: {$return1['doc_no']}\n";
    check('1. doc_no ตรงรูปแบบ ' . $retType['prefix'] . 'xxx/ปีงบ', preg_match($docNoPattern, $return1['doc_no']) === 1);

    check('2. qty_remaining ของ lot A เพิ่มขึ้นเป็น 80 (70 + 10 ที่คืน — ล็อตเดิม ไม่ใช่ล็อตใหม่)',
        bccomp(lotGet($lotA)['qty_remaining'], '80', 3) === 0);
    $lotCountAfter1 = $pdo->prepare("SELECT COUNT(*) FROM `material_lots` WHERE material_id = ?");
    $lotCountAfter1->execute([$matA]);
    check('2. วัสดุ A ยังมีล็อตเดียวเท่าเดิม (ไม่มีล็อตใหม่ถูกสร้างจากการคืน)',
        (int)$lotCountAfter1->fetchColumn() === 1);

    check('3. returnableQty(issueA) ลดลงเหลือ 20 (30 - 10 ที่คืนไปแล้ว)',
        bccomp(returnableQty($issueA), '20', 3) === 0);

    check('เพิ่มเติม: returnGet คืนรายการย่อยพร้อม material_code/lot_no/requisition_id ที่ถูกต้อง',
        count($return1['items']) === 1
        && $return1['items'][0]['material_code'] === (CODE_PREFIX . 'A')
        && (int)$return1['items'][0]['requisition_id'] === $reqA
        && bccomp($return1['items'][0]['qty'], '10', 3) === 0);

    // =====================================================================
    // การตรวจสอบก่อนบันทึก
    // =====================================================================

    // ---- ข้อ 4: requisition_issue_id ที่ไม่มีอยู่จริง ถูกปฏิเสธ ----
    $counterBefore4 = currentDocCounterNo($pdo, $fyId, 'ret');
    $bogusIssueId = 900000000; // ไม่มีจริงแน่นอน
    $threw4 = false;
    $exMsg4 = '';
    try {
        returnStock(['return_date' => $today, 'fiscal_year_id' => $fyId],
            [['requisition_issue_id' => $bogusIssueId, 'qty' => 5]]);
    } catch (InvalidArgumentException $e) { $threw4 = true; $exMsg4 = $e->getMessage(); }
    $counterAfter4 = currentDocCounterNo($pdo, $fyId, 'ret');
    check('4. requisition_issue_id ที่ไม่มีอยู่จริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw4);
    check('4. current_no ของ doc_counters (ret) ไม่ขยับเลย (ตรวจสอบเกิดก่อนเรียก nextDocNo() เสมอ)',
        $counterAfter4 === $counterBefore4);
    echo "    -> ข้อความจริง: {$exMsg4} | current_no ก่อน={$counterBefore4} หลัง={$counterAfter4}\n";

    // ---- ข้อ 5: คืนเกินกว่าที่เบิกไปจริง ถูกปฏิเสธ พร้อมข้อความบอกว่าคืนได้อีกเท่าไร ----
    // ตอนนี้ returnableQty(issueA) = 20 (จากข้อ 3) — ขอคืน 25 ต้องถูกปฏิเสธ
    $counterBefore5 = currentDocCounterNo($pdo, $fyId, 'ret');
    $threw5 = false;
    $exMsg5 = '';
    try {
        returnStock(['return_date' => $today, 'fiscal_year_id' => $fyId],
            [['requisition_issue_id' => $issueA, 'qty' => 25]]);
    } catch (InvalidArgumentException $e) { $threw5 = true; $exMsg5 = $e->getMessage(); }
    $counterAfter5 = currentDocCounterNo($pdo, $fyId, 'ret');
    check('5. คืนเกินกว่าที่เบิกไปจริง (ขอ 25 คืนได้อีกแค่ 20) ถูกปฏิเสธด้วย InvalidArgumentException', $threw5);
    check('5. ข้อความ exception บอกจำนวนที่คืนได้อีก (20.000) ไว้จริง', strpos($exMsg5, '20.000') !== false);
    check('5. current_no ของ doc_counters (ret) ไม่ขยับเลย', $counterAfter5 === $counterBefore5);
    echo "    -> ข้อความจริง: {$exMsg5}\n";
    check('5. returnableQty(issueA) ยังเป็น 20 เท่าเดิม (การพยายามคืนเกินที่ถูกปฏิเสธไม่กระทบยอด)',
        bccomp(returnableQty($issueA), '20', 3) === 0);

    // =====================================================================
    // ข้อ 6: คืนครบตามที่เบิกไปแล้วครั้งหนึ่ง (returnStock ครั้งที่ 1) แล้วพยายามคืนซ้ำอีกแม้แค่
    // 1 หน่วยในธุรกรรมแยกต่างหาก (returnStock ครั้งที่ 2) ต้องถูกปฏิเสธเพราะ returnableQty()
    // คิดยอดสะสมข้ามธุรกรรม ไม่ใช่แค่ภายในธุรกรรมเดียว — ใช้ fixture คนละเส้นกับข้อ 1-5 (matF)
    // เพื่อไม่ให้ยอดคงเหลือจากข้อก่อนหน้ามาปนกัน
    // =====================================================================
    [$matF, $lotF, $issueF, $reqF] = makeIssuedTestLine($pdo, $fyId, $userA, $userB, 'F', '50', '15');
    check('setup ข้อ 6: returnableQty(issueF) = 15 ก่อนคืนใดๆ เลย',
        bccomp(returnableQty($issueF), '15', 3) === 0);

    // ธุรกรรมที่ 1: คืนครบเต็มจำนวน 15
    $returnId6a = returnStock(
        ['return_date' => $today, 'fiscal_year_id' => $fyId, 'note' => 'ทดสอบข้อ 6 — คืนครบ'],
        [['requisition_issue_id' => $issueF, 'qty' => 15]],
        $userA
    );
    check('6. returnStock ครั้งที่ 1 (คืนครบ 15) สำเร็จ', $returnId6a > 0);
    check('6. returnableQty(issueF) เหลือ 0 หลังคืนครบ', bccomp(returnableQty($issueF), '0', 3) === 0);

    // ธุรกรรมที่ 2 (แยกจากครั้งที่ 1 โดยสมบูรณ์): พยายามคืนซ้ำอีกแค่ 1 หน่วย ต้องถูกปฏิเสธ
    $threw6b = false;
    $exClass6b = '';
    $exMsg6b = '';
    try {
        returnStock(
            ['return_date' => $today, 'fiscal_year_id' => $fyId, 'note' => 'ทดสอบข้อ 6 — พยายามคืนซ้ำ'],
            [['requisition_issue_id' => $issueF, 'qty' => 1]],
            $userA
        );
    } catch (Throwable $e) {
        $threw6b = true;
        $exClass6b = get_class($e);
        $exMsg6b = $e->getMessage();
    }
    check('6. returnStock ครั้งที่ 2 (ธุรกรรมแยกต่างหาก คืนซ้ำอีกแค่ 1 หน่วย) ถูกปฏิเสธ', $threw6b);
    check('6. exception ที่โยนคือ InvalidArgumentException', $exClass6b === 'InvalidArgumentException');
    check('6. returnableQty(issueF) ยังคงเป็น 0 เท่าเดิม (ไม่ติดลบ ไม่เปลี่ยนแปลงจากความพยายามที่ถูกปฏิเสธ)',
        bccomp(returnableQty($issueF), '0', 3) === 0);
    echo "    -> ข้อความจริงตอนพยายามคืนซ้ำ: [{$exClass6b}] {$exMsg6b}\n";

    // =====================================================================
    // ข้อ 7 (สำคัญที่สุด): ล้มกลางทางต้องไม่เหลือรอยแผล — คืน 2 รายการ ทำให้รายการที่ 2 ล้มเหลว
    // โดยตั้งใจด้วย requisition_issue_id ปลอมแทรกกลางทาง เรียก _returnStockItem() ตรงๆ ทีละ
    // รายการ (bypass การตรวจสอบด่านหน้าของ returnStock() ซึ่งจะปฏิเสธ id ปลอมนี้ก่อนแตะฐานข้อมูล
    // เลยถ้าเรียกผ่าน returnStock() ตรงๆ — ดูคอมเมนต์หัวไฟล์)
    // =====================================================================
    [$matG, $lotG, $issueG, $reqG] = makeIssuedTestLine($pdo, $fyId, $userA, $userB, 'G', '50', '20');
    $lotGQtyBefore7 = lotGet($lotG)['qty_remaining'];
    check('setup ข้อ 7: lot G มี qty_remaining = 30 ก่อนพยายามคืน (50 - 20)',
        bccomp($lotGQtyBefore7, '30', 3) === 0);

    $counterBefore7 = currentDocCounterNo($pdo, $fyId, 'ret');
    $bogusIssueId7 = 900000002; // ไม่มีจริงแน่นอน — ใช้แทนรายการที่ 2
    $threw7 = false;
    $exMsg7 = '';
    $docNo7 = null;
    $returnId7 = null;

    $pdo->beginTransaction();
    try {
        $docNo7 = nextDocNo('ret', $fyId);

        $insHeader7 = $pdo->prepare(
            "INSERT INTO `stock_returns` (doc_no, fiscal_year_id, return_date) VALUES (?, ?, ?)"
        );
        $insHeader7->execute([$docNo7, $fyId, $today]);
        $returnId7 = (int)$pdo->lastInsertId();

        // รายการที่ 1 — "สำเร็จ" จริงในธุรกรรมนี้ (สร้างแถว stock_return_items + ลง ledger จริง)
        _returnStockItem($returnId7, $issueG, '5.000', $today, $fyId, $docNo7, null);

        // รายการที่ 2 — requisition_issue_id ปลอมแทรกกลางทาง (ไม่มีอยู่จริง) ทำให้
        // _returnIssueRow() โยน InvalidArgumentException กลางลูป
        _returnStockItem($returnId7, $bogusIssueId7, '5.000', $today, $fyId, $docNo7, null);

        $pdo->commit();
    } catch (Throwable $e) {
        $threw7 = true;
        $exMsg7 = get_class($e) . ': ' . $e->getMessage();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    check('7. รายการที่ 2 (requisition_issue_id ปลอม) ทำให้เกิด exception จริงกลางธุรกรรม', $threw7);
    echo "    -> ข้อความจริง: {$exMsg7}\n";
    echo "    -> doc_no ที่ nextDocNo() จ่ายให้ใบนี้ (ก่อนล้ม): {$docNo7}\n";

    $retCount7 = $pdo->prepare("SELECT COUNT(*) FROM `stock_returns` WHERE id = ?");
    $retCount7->execute([$returnId7]);
    check('7. ไม่มีแถวใน stock_returns เหลืออยู่เลย (rollback ทั้งหัวเอกสาร)', (int)$retCount7->fetchColumn() === 0);

    $riCount7 = $pdo->prepare("SELECT COUNT(*) FROM `stock_return_items` WHERE return_id = ?");
    $riCount7->execute([$returnId7]);
    check('7. ไม่มีแถวใน stock_return_items เหลืออยู่เลย (รวมรายการที่ 1 ที่ "สำเร็จ" ไปแล้วก่อนรายการ 2 ล้ม)',
        (int)$riCount7->fetchColumn() === 0);

    $ledCount7 = $pdo->prepare("SELECT COUNT(*) FROM `stock_ledger` WHERE ref_type = 'stock_return' AND ref_id = ?");
    $ledCount7->execute([$returnId7]);
    check('7. ไม่มีแถวใน stock_ledger (ref_type=stock_return) เหลืออยู่เลย', (int)$ledCount7->fetchColumn() === 0);

    $lotGQtyAfter7 = lotGet($lotG)['qty_remaining'];
    check('7. qty_remaining ของ lot G กลับไปเป็นค่าก่อนพยายามคืน (30) เป๊ะ — ไม่ใช่ 35 ที่ "สำเร็จ" ไปแล้วก่อนล้ม',
        bccomp($lotGQtyAfter7, $lotGQtyBefore7, 3) === 0);
    check('7. returnableQty(issueG) ยังเป็น 20 เท่าเดิม (ไม่มีการคืนใดถูกนับ แม้รายการที่ 1 จะ "สำเร็จ" ไปแล้วก่อนล้ม)',
        bccomp(returnableQty($issueG), '20', 3) === 0);
    echo "    -> lot G qty_remaining ก่อน={$lotGQtyBefore7} หลัง rollback={$lotGQtyAfter7}\n";

    $counterAfterRollback7 = currentDocCounterNo($pdo, $fyId, 'ret');
    check('7. current_no ของ doc_counters (ret) กลับไปเท่ากับก่อนเรียกข้อ 7 พอดี (nextDocNo() '
        . 'อยู่ในธุรกรรมเดียวกับข้อ 7 ทั้งหมด rollback จึงยกเลิกการกินเลขไปด้วย — ไม่มีเลขหายทิ้ง)',
        $counterAfterRollback7 === $counterBefore7);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupReturnTestData($pdo);
}

exit($anyFail ? 1 : 0);
