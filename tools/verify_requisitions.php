<?php
// tools/verify_requisitions.php — verifies createRequisition()/requisitionGet()/requisitionList()
// ใน src/modules/inventory/requisitions.php ครอบคลุม 6 กรณีตาม .superpowers/sdd/B03-task1-brief.md
// (ส่วนอนุมัติ/จ่ายของ — Task 2 — ยังไม่อยู่ในชุดทดสอบนี้)
//
// ข้อ 2 (items ว่างเปล่า) และข้อ 3/4 (material_id ไม่มีจริง / qty ผิด) พิสูจน์ว่าการตรวจสอบ
// ทั้งหมดเกิดขึ้น "ก่อน" เรียก nextDocNo() เสมอ — เช็คโดยเทียบ current_no ของ doc_counters
// (fiscal_year_id, 'req') ก่อน/หลังการเรียกที่คาดว่าจะถูกปฏิเสธ เหมือนวิธีที่
// tools/verify_receiving.php ใช้ตรวจ receiveStock() ในข้อ 5-8
//
// ข้อ 5 คือข้อที่สำคัญที่สุดของชุดทดสอบนี้ — พิสูจน์ว่า createRequisition() "ไม่" เช็คว่า
// qty_on_hand ของวัสดุพอหรือไม่ ณ ตอนสร้างใบเบิก (ใบเบิกคือคำขอ ไม่ใช่การจอง — ดูคอมเมนต์
// หัวไฟล์ requisitions.php) วัสดุทดสอบในข้อนี้ไม่เคยผ่าน receiveStock()/postLedger() เลย
// จึงมี qty_on_hand = 0 (ค่า default ของคอลัมน์) ตลอดการทดสอบ
//
// Run: /c/xampp/php/php.exe tools/verify_requisitions.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/inventory/requisitions.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE_PREFIX = '__reqtest_';

/**
 * ลบวัสดุ/ล็อต/บัญชีเดินสะพัด/ใบเบิก/รายการย่อย/ร่องรอยอนุมัติ/แจ้งเตือนของทดสอบทั้งหมด (ตาม code
 * ขึ้นต้น __reqtest_) เรียกทั้งก่อนเริ่มและตอนจบ — หาใบเบิกที่เกี่ยวข้องจาก material_id ของรายการย่อย
 * แทนการจด id เพื่อให้ cleanup ทำงานถูกต้องไม่ว่าสคริปต์จะตายกลางคันที่จุดไหนก็ตาม (Task 2 เพิ่ม
 * การลบ material_lots/stock_ledger/approvals เข้ามาด้วย เพราะ Task 2 เริ่มมีการรับเข้า/จ่ายจริง —
 * B06 Task 3 เพิ่มการลบ notifications เพราะ createRequisition()/decideRequisition() เข้าคิว
 * แจ้งเตือนจริงตั้งแต่ B06 เป็นต้นมา ถ้าไม่ลบจะเหลือ 'queued' ค้างในตารางจริงที่ cron_notify.php
 * (B06 Task 4) จะหยิบไปส่งจริงในภายหลัง)
 *
 * ลำดับการลบ (ต้องเรียงแบบนี้เพื่อไม่ชน FOREIGN KEY):
 *   1. approvals (entity_type='requisition', entity_id IN รายการที่เจอ) — ไม่มี FK เชื่อม
 *      requisitions แต่ต้องจับ id ไว้ก่อนที่ข้อ 2 จะลบ requisitions ทิ้ง
 *   1.5 notifications (ref_type='requisition', ref_id IN รายการที่เจอ) — ไม่มี FK เชื่อม
 *      requisitions เช่นกัน (เหตุผลเดียวกับ stock_ledger) ต้องจับ id ไว้ก่อนลบเช่นกัน
 *   2. requisitions (พา requisition_items และ requisition_issues ไปด้วยผ่าน ON DELETE CASCADE)
 *   3. stock_ledger ของวัสดุกลุ่มนี้ (ไม่มี FK แต่ต้องล้างเพื่อความสะอาด)
 *   4. material_lots ของวัสดุกลุ่มนี้ (fk_lot_material เป็น ON DELETE RESTRICT ต้องลบก่อน materials)
 *   5. materials
 */
function cleanupRequisitionTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `materials` WHERE code LIKE ?");
    $stmt->execute([CODE_PREFIX . '%']);
    $matIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!$matIds) {
        return;
    }
    $in = implode(',', array_fill(0, count($matIds), '?'));

    $reqStmt = $pdo->prepare("SELECT DISTINCT requisition_id FROM `requisition_items` WHERE material_id IN ({$in})");
    $reqStmt->execute($matIds);
    $reqIds = $reqStmt->fetchAll(PDO::FETCH_COLUMN);

    if ($reqIds) {
        $inR = implode(',', array_fill(0, count($reqIds), '?'));
        $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'requisition' AND entity_id IN ({$inR})")->execute($reqIds);
        $pdo->prepare("DELETE FROM `notifications` WHERE ref_type = 'requisition' AND ref_id IN ({$inR})")->execute($reqIds);
        $pdo->prepare("DELETE FROM `requisitions` WHERE id IN ({$inR})")->execute($reqIds);
    }

    $pdo->prepare("DELETE FROM `stock_ledger` WHERE material_id IN ({$in})")->execute($matIds);
    $pdo->prepare("DELETE FROM `material_lots` WHERE material_id IN ({$in})")->execute($matIds);
    $pdo->prepare("DELETE FROM `materials` WHERE id IN ({$in})")->execute($matIds);
}

/** สร้างวัสดุทดสอบตรงๆ ด้วย SQL (ไม่ผ่าน materialCreate เพื่อไม่พึ่งพาโมดูลอื่นในการตั้งค่าทดสอบ) */
function makeRequisitionTestMaterial(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare("INSERT INTO `materials` (code, name) VALUES (?, ?)");
    $stmt->execute([CODE_PREFIX . $suffix, "วัสดุทดสอบใบเบิก {$suffix}"]);
    return (int)$pdo->lastInsertId();
}

/**
 * สร้างล็อตทดสอบตรง ๆ ด้วย SQL แล้ว sync `materials.qty_on_hand` ให้ตรงกับล็อตที่เพิ่งสร้าง
 * (ตั้งเป็นค่าเดียวกับ qty_remaining ของล็อตนี้ เพราะทดสอบชุดนี้สร้างวัสดุใหม่ทีละตัวไม่มีล็อต
 * มาก่อน) เหตุผลเดียวกับ makeFefoTestLot() ใน tools/verify_fefo.php — lots.php ไม่มี lotCreate()
 * ในแผนนี้ และ postLedger()/issueFefo() ต้องการให้ cache ระดับวัสดุตรงกับผลรวมล็อตจริงเสมอ
 * ก่อนเริ่มตัดจ่าย มิเช่นนั้นจะโยน RuntimeException จากยอดไม่ตรงที่ไม่ได้ตั้งใจทดสอบ
 */
function makeRequisitionTestLot(PDO $pdo, int $materialId, int $fyId, string $qty, string $unitCost, string $suffix): int {
    $isAvailable = bccomp($qty, '0', 3) > 0 ? 1 : 0;
    $stmt = $pdo->prepare(
        "INSERT INTO `material_lots`
            (material_id, lot_no, qty_received, qty_remaining, unit_cost, expiry_date, received_date, fiscal_year_id, is_available, expiry_sort)
         VALUES (?, ?, ?, ?, ?, NULL, CURDATE(), ?, ?, '9999-12-31')"
    );
    $stmt->execute([$materialId, CODE_PREFIX . $suffix, $qty, $qty, $unitCost, $fyId, $isAvailable]);
    $lotId = (int)$pdo->lastInsertId();

    $pdo->prepare("UPDATE `materials` SET qty_on_hand = ?, is_low_stock = IF(min_qty > 0 AND ? <= min_qty, 1, 0) WHERE id = ?")->execute([$qty, $qty, $materialId]);

    return $lotId;
}

function currentDocCounterNo(PDO $pdo, int $fyId, string $code): int {
    $stmt = $pdo->prepare("SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$fyId, $code]);
    $v = $stmt->fetchColumn();
    return $v === false ? 0 : (int)$v;
}

/**
 * หาผู้ใช้จริงอย่างน้อยสองคนที่มีสิทธิ์ทั้ง inventory.requisition.create, .approve และ .issue
 * พร้อมกัน (บทบาท admin ในข้อมูลจริงของระบบนี้ให้สิทธิ์ทุกโมดูลรวมทั้งสามสิทธิ์นี้อยู่แล้ว) —
 * ใช้ผู้ใช้จริงแทนการสร้างผู้ใช้ทดสอบใหม่ เพราะบรีฟ B03 Task 2 ระบุเฉพาะ materials/material_lots/
 * stock_ledger/requisitions/requisition_items/requisition_issues/approvals เป็นข้อมูลทดสอบที่ต้อง
 * ทำความสะอาด ไม่ได้รวม users — และการทดสอบกฎห้ามอนุมัติเอกสารของตนเอง (ข้อ 9) ต้องใช้ผู้ใช้ที่มี
 * อยู่จริงในตาราง users อยู่แล้ว (recordDecision() ตรวจว่า approver_id มีอยู่จริงในตาราง users)
 *
 * โยน RuntimeException ถ้าหาไม่ครบสองคน (สภาพแวดล้อมทดสอบไม่พร้อม ไม่ใช่บั๊กของโค้ดที่ทดสอบ)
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
            . 'ครบทั้งสามสิทธิ์ เพื่อทดสอบกฎห้ามอนุมัติเอกสารของตนเอง (พบ ' . count($ids) . ' คน)'
        );
    }
    return [(int)$ids[0], (int)$ids[1]];
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupRequisitionTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $reqType = docTypeByCode('req');
    check('setup: doc_types มีชนิดเอกสาร req', $reqType !== null);
    // \d{3,} ไม่ใช่ \d{3} เพราะ formatDocNo() (doc_number.php) ใช้ str_pad() แบบ "เติม 0 อย่างน้อย
    // 3 หลัก" ไม่ใช่ "ตัดให้เหลือ 3 หลักเป๊ะ" — ตัวนับที่เกิน 999 (เกิดขึ้นจริงหลังทดสอบสะสมมามาก)
    // ยังคงเป็นรูปแบบเอกสารที่ถูกต้อง ไม่ใช่บั๊ก
    $docNoPattern = '/^' . preg_quote($reqType['prefix'], '/') . '\d{3,}\/\d{4}$/u';

    // -----------------------------------------------------------
    // ข้อ 1: สร้างใบเบิกสำเร็จ ได้เลขที่เอกสารรูปแบบ บว.xxx/ปีงบ และ status = pending
    // -----------------------------------------------------------
    $matA = makeRequisitionTestMaterial($pdo, 'A');
    check('setup: สร้างวัสดุทดสอบ A สำเร็จ', $matA > 0);

    $reqId1 = createRequisition(
        ['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'purpose' => 'ทดสอบข้อ 1'],
        [['material_id' => $matA, 'qty' => 5]]
    );
    check('1. createRequisition คืน id ของ requisitions ที่สร้าง', $reqId1 > 0);

    $req1 = requisitionGet($reqId1);
    check('1. requisitionGet พบใบที่เพิ่งสร้าง', $req1 !== null);
    echo "    -> doc_no ที่ได้จริง: {$req1['doc_no']}\n";
    check('1. doc_no ตรงรูปแบบ ' . $reqType['prefix'] . 'xxx/ปีงบ', preg_match($docNoPattern, $req1['doc_no']) === 1);
    check('1. status = pending', $req1['status'] === 'pending');

    // -----------------------------------------------------------
    // ข้อ 2: items ว่างเปล่าถูกปฏิเสธ ไม่มีเลขที่เอกสารถูกจ่ายออกไป
    // -----------------------------------------------------------
    $counterBefore2 = currentDocCounterNo($pdo, $fyId, 'req');
    $threw2 = false;
    $exMsg2 = '';
    try {
        createRequisition(['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId], []);
    } catch (InvalidArgumentException $e) { $threw2 = true; $exMsg2 = $e->getMessage(); }
    $counterAfter2 = currentDocCounterNo($pdo, $fyId, 'req');
    check('2. items ว่างเปล่า ถูกปฏิเสธด้วย InvalidArgumentException', $threw2);
    check('2. current_no ของ doc_counters (req) ไม่ขยับเลย (ไม่มีเลขที่เอกสารถูกจ่ายออกไป)', $counterAfter2 === $counterBefore2);
    echo "    -> ข้อความจริง: {$exMsg2} | current_no ก่อน={$counterBefore2} หลัง={$counterAfter2}\n";

    // -----------------------------------------------------------
    // ข้อ 3: material_id ที่ไม่มีอยู่จริงถูกปฏิเสธ
    // -----------------------------------------------------------
    $counterBefore3 = currentDocCounterNo($pdo, $fyId, 'req');
    $bogusMaterialId = 900000000; // ไม่มีจริงแน่นอน
    $threw3 = false;
    $exMsg3 = '';
    try {
        createRequisition(['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId],
            [['material_id' => $bogusMaterialId, 'qty' => 5]]);
    } catch (InvalidArgumentException $e) { $threw3 = true; $exMsg3 = $e->getMessage(); }
    $counterAfter3 = currentDocCounterNo($pdo, $fyId, 'req');
    check('3. material_id ที่ไม่มีอยู่จริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw3);
    check('3. current_no ของ doc_counters (req) ไม่ขยับเลย', $counterAfter3 === $counterBefore3);
    echo "    -> ข้อความจริง: {$exMsg3}\n";

    // -----------------------------------------------------------
    // ข้อ 4: qty เป็น 0 หรือติดลบถูกปฏิเสธ
    // -----------------------------------------------------------
    $matB = makeRequisitionTestMaterial($pdo, 'B');
    $counterBefore4 = currentDocCounterNo($pdo, $fyId, 'req');

    $threw4a = false;
    try {
        createRequisition(['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId],
            [['material_id' => $matB, 'qty' => 0]]);
    } catch (InvalidArgumentException $e) { $threw4a = true; }
    check('4a. qty = 0 ถูกปฏิเสธด้วย InvalidArgumentException', $threw4a);

    $threw4b = false;
    try {
        createRequisition(['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId],
            [['material_id' => $matB, 'qty' => -3]]);
    } catch (InvalidArgumentException $e) { $threw4b = true; }
    check('4b. qty ติดลบ ถูกปฏิเสธด้วย InvalidArgumentException', $threw4b);

    $counterAfter4 = currentDocCounterNo($pdo, $fyId, 'req');
    check('4. current_no ของ doc_counters (req) ไม่ขยับเลยหลังทั้งสองกรณี', $counterAfter4 === $counterBefore4);

    // -----------------------------------------------------------
    // ข้อ 5: สร้างใบเบิกสำเร็จได้แม้วัสดุที่ขอมี qty_on_hand เป็น 0 อยู่
    // (ยืนยันว่าไม่เช็คของพอตอนสร้าง — ข้อที่สำคัญที่สุดของชุดทดสอบนี้)
    // -----------------------------------------------------------
    $matC = makeRequisitionTestMaterial($pdo, 'C');
    $qtyOnHandC = materialGet($matC)['qty_on_hand'];
    check('5. setup: วัสดุทดสอบ C มี qty_on_hand = 0 จริง (ไม่เคยรับเข้าเลย)', bccomp($qtyOnHandC, '0', 3) === 0);

    $reqId5 = null;
    $threw5 = false;
    $exMsg5 = '';
    try {
        $reqId5 = createRequisition(
            ['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'purpose' => 'ทดสอบข้อ 5 — ของหมดสต๊อก'],
            [['material_id' => $matC, 'qty' => 999]] // ขอมากกว่าที่มีอยู่มาก (0) โดยตั้งใจ
        );
    } catch (Throwable $e) {
        $threw5 = true;
        $exMsg5 = get_class($e) . ': ' . $e->getMessage();
    }
    check('5. createRequisition สำเร็จแม้ qty_on_hand ของวัสดุเป็น 0 (ไม่มีการเช็คสต๊อกตอนสร้าง)', !$threw5 && $reqId5 > 0);
    echo "    -> ผลจริง: " . ($threw5 ? "ถูกปฏิเสธผิดคาด ({$exMsg5})" : "สร้างสำเร็จ id={$reqId5}") . "\n";

    if ($reqId5 !== null && $reqId5 > 0) {
        $req5 = requisitionGet($reqId5);
        check('5. requisitionGet พบใบที่สร้างในข้อ 5 และ status = pending', $req5 !== null && $req5['status'] === 'pending');
        $qtyOnHandCAfter = materialGet($matC)['qty_on_hand'];
        check('5. qty_on_hand ของวัสดุ C ยังเป็น 0 เท่าเดิม (สร้างใบเบิกไม่แตะยอดคงเหลือเลย)',
            bccomp($qtyOnHandCAfter, '0', 3) === 0);
    }

    // -----------------------------------------------------------
    // ข้อ 6: requisitionGet คืนรายการย่อยพร้อมชื่อวัสดุและ approvalTrail ว่างเปล่า
    // (ยังไม่มีการอนุมัติ — งานอนุมัติเป็นของ Task 2)
    // -----------------------------------------------------------
    $matD1 = makeRequisitionTestMaterial($pdo, 'D1');
    $matD2 = makeRequisitionTestMaterial($pdo, 'D2');
    check('setup ข้อ 6: สร้างวัสดุทดสอบ D1, D2 สำเร็จ', $matD1 > 0 && $matD2 > 0);

    $reqId6 = createRequisition(
        ['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'purpose' => 'ทดสอบข้อ 6'],
        [
            ['material_id' => $matD1, 'qty' => 7],
            ['material_id' => $matD2, 'qty' => 12],
        ]
    );
    check('6. createRequisition (2 รายการ) คืน id สำเร็จ', $reqId6 > 0);

    $req6 = requisitionGet($reqId6);
    check('6. requisitionGet พบใบที่เพิ่งสร้าง', $req6 !== null);
    check('6. requisitionGet คืน items 2 รายการ', count($req6['items']) === 2);

    $namesOk = true;
    $codesOk = true;
    $qtyOk = true;
    foreach ($req6['items'] as $it) {
        $mat = materialGet((int)$it['material_id']);
        if ($it['material_name'] !== $mat['name']) { $namesOk = false; }
        if ($it['material_code'] !== $mat['code']) { $codesOk = false; }
        if ((int)$it['material_id'] === $matD1 && bccomp($it['qty_requested'], '7', 3) !== 0) { $qtyOk = false; }
        if ((int)$it['material_id'] === $matD2 && bccomp($it['qty_requested'], '12', 3) !== 0) { $qtyOk = false; }
    }
    check('6. แต่ละรายการมี material_name ตรงกับชื่อวัสดุจริง (ไม่ใช่แค่ id)', $namesOk);
    check('6. แต่ละรายการมี material_code ตรงกับรหัสวัสดุจริง', $codesOk);
    check('6. qty_requested ของแต่ละรายการตรงกับที่ขอเบิกจริง', $qtyOk);
    check('6. แต่ละรายการมี key "issues" เป็น array ว่างเปล่า (ยังไม่มีการจ่ายจริง — Task 2)',
        isset($req6['items'][0]['issues']) && $req6['items'][0]['issues'] === []
        && isset($req6['items'][1]['issues']) && $req6['items'][1]['issues'] === []);
    check('6. approvalTrail ว่างเปล่า (ยังไม่มีการอนุมัติเลย)', $req6['approvals'] === []);
    check('6. creator_name เป็น key ที่มีอยู่ในผลลัพธ์ (LEFT JOIN users)', array_key_exists('creator_name', $req6));

    // -----------------------------------------------------------
    // เพิ่มเติม: requisitionList() — ตัวกรอง status / fiscal_year_id และการต่อ scope_sql
    // -----------------------------------------------------------
    $listAll = requisitionList(['fiscal_year_id' => $fyId]);
    $ourReqIds = array_filter([$reqId1, $reqId5, $reqId6]);
    $listedIds = array_map(fn($r) => (int)$r['id'], $listAll);
    $foundAll = true;
    foreach ($ourReqIds as $rid) {
        if (!in_array($rid, $listedIds, true)) { $foundAll = false; }
    }
    check('เพิ่มเติม: requisitionList(fiscal_year_id) คืนใบเบิกทั้งหมดของปีงบนั้น รวมใบที่สร้างในชุดทดสอบนี้', $foundAll);

    $listPending = requisitionList(['fiscal_year_id' => $fyId, 'status' => 'pending']);
    $listPendingIds = array_map(fn($r) => (int)$r['id'], $listPending);
    $allPending = true;
    foreach ($listPending as $r) {
        if ($r['status'] !== 'pending') { $allPending = false; }
    }
    check('เพิ่มเติม: requisitionList(status=pending) คืนเฉพาะใบที่ status=pending จริง', $allPending);
    check('เพิ่มเติม: requisitionList(status=pending) รวมใบทดสอบของเรา (ทุกใบยังเป็น pending)',
        in_array($reqId1, $listPendingIds, true) && in_array($reqId6, $listPendingIds, true));

    // scope_sql/scope_params: จำลองเงื่อนไข "เฉพาะที่ id ไม่ตรงกับ $reqId1" ที่คำนวณไว้แล้ว
    // จากภายนอก (จำลอง scopeFilter() — ตัวฟังก์ชันเองไม่รู้จัก/ไม่เรียก scopeFilter() เลย)
    $listScoped = requisitionList([
        'fiscal_year_id' => $fyId,
        'scope_sql'      => 'r.id <> ?',
        'scope_params'   => [$reqId1],
    ]);
    $listScopedIds = array_map(fn($r) => (int)$r['id'], $listScoped);
    check('เพิ่มเติม: requisitionList ต่อ scope_sql/scope_params ที่ส่งเข้ามาได้ถูกต้อง (ตัดใบที่ id ตรงเงื่อนไขออกจริง)',
        !in_array($reqId1, $listScopedIds, true) && in_array($reqId6, $listScopedIds, true));

    // =================================================================================
    // ส่วนที่ 2 (Task 2): decideRequisition() / issueRequisition()
    // ตาม .superpowers/sdd/B03-task2-brief.md ข้อ 7-16
    // =================================================================================
    [$userA, $userB] = findTwoApproverUserIds($pdo);
    echo "    -> ใช้ผู้ใช้จริงสองคนทดสอบ: userA={$userA} userB={$userB}\n";

    // ตรวจซอร์สโค้ดของ decideRequisition() ก่อนรันเทส — ต้องไม่มีการเขียนเงื่อนไข
    // "created_by ... userId" ซ้ำเองที่ใดเลยในฟังก์ชันนี้ (ต้องผ่าน canApprove() เพียงจุดเดียว
    // เท่านั้น ตาม Global Constraints และข้อ 3 ของบรีฟ) — อ่านซอร์สจริงมาตรวจ ไม่ใช่แค่เชื่อคอมเมนต์
    $reqSrc = file_get_contents(__DIR__ . '/../src/modules/inventory/requisitions.php');
    $fnStart = strpos($reqSrc, 'function decideRequisition');
    check('setup: พบฟังก์ชัน decideRequisition() ในซอร์ส', $fnStart !== false);
    $fnEnd = strpos($reqSrc, "\nfunction ", $fnStart + 1);
    $decideSrc = substr($reqSrc, $fnStart, ($fnEnd !== false ? $fnEnd - $fnStart : null));
    // ตรวจทีละบรรทัด: บรรทัดใดก็ตามที่มีทั้ง "created_by" และ "userId" พร้อมตัวดำเนินการเปรียบเทียบ
    // (!==, ===, !=, ==) อยู่ในบรรทัดเดียวกัน "และไม่ใช่บรรทัดที่เรียก canApprove()" ถือว่าเป็นการ
    // เขียนเงื่อนไขเปรียบเทียบเจ้าของเอกสารซ้ำเอง ซึ่งต้องไม่มีอยู่เลย (ยกเว้นอาร์กิวเมนต์ที่ส่ง
    // เข้า canApprove() ตรง ๆ ซึ่งไม่ใช่การเปรียบเทียบ — เป็นการส่งค่าไปให้ canApprove() ตัดสินใจ)
    $manualCheckFound = false;
    $manualCheckLine  = '';
    foreach (explode("\n", $decideSrc) as $line) {
        if (stripos($line, 'canApprove') !== false) {
            continue; // บรรทัดที่เรียก canApprove() จริง (มี created_by/userId เป็นอาร์กิวเมนต์) ไม่นับ
        }
        $hasBoth = (stripos($line, 'created_by') !== false) && (stripos($line, 'userId') !== false);
        $hasCmp  = (strpos($line, '!==') !== false || strpos($line, '===') !== false
                 || strpos($line, '!=') !== false || strpos($line, '==') !== false);
        if ($hasBoth && $hasCmp) {
            $manualCheckFound = true;
            $manualCheckLine  = trim($line);
            break;
        }
    }
    check(
        '9-setup: decideRequisition() ไม่มีการเขียนเงื่อนไขเปรียบเทียบ created_by กับ userId เอง '
        . '(ต้องผ่าน canApprove() เพียงจุดเดียวเท่านั้น)',
        !$manualCheckFound
    );
    if ($manualCheckFound) {
        echo "    -> พบเงื่อนไขต้องสงสัย: {$manualCheckLine}\n";
    }
    // ค้นหา "!canApprove(" (การเรียกใช้จริงในเงื่อนไข if) ไม่ใช่แค่ "canApprove(" เฉย ๆ ที่อาจ
    // ไปเจอข้อความในคอมเมนต์อธิบายฟังก์ชันที่พูดถึง canApprove() ก่อนหน้าการเรียกจริงได้
    $canApproveCallPos = strpos($reqSrc, '!canApprove(', $fnStart);
    check('9-setup: พบการเรียกใช้ canApprove() จริง (ในรูป "!canApprove(") ภายใน decideRequisition()', $canApproveCallPos !== false);
    $canApproveLineNo = substr_count(substr($reqSrc, 0, $canApproveCallPos), "\n") + 1;
    $canApproveLine = trim(explode("\n", $reqSrc)[$canApproveLineNo - 1]);
    echo "    -> canApprove() ถูกเรียกที่ src/modules/inventory/requisitions.php บรรทัด {$canApproveLineNo}: {$canApproveLine}\n";

    // -----------------------------------------------------------
    // ข้อ 7: อนุมัติใบที่ pending สำเร็จ status เป็น approved และ approvalTrail มี 1 แถว decision=approve
    // -----------------------------------------------------------
    $mat7 = makeRequisitionTestMaterial($pdo, '7');
    $req7 = createRequisition(
        ['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'purpose' => 'ทดสอบข้อ 7'],
        [['material_id' => $mat7, 'qty' => 5]],
        $userA
    );
    decideRequisition($req7, 'approve', 'อนุมัติทดสอบข้อ 7', $userB);
    $after7 = requisitionGet($req7);
    check('7. หลังอนุมัติ status เป็น approved', $after7['status'] === 'approved');
    check('7. approvalTrail มี 1 แถว decision=approve', count($after7['approvals']) === 1 && $after7['approvals'][0]['decision'] === 'approve');
    check('7. qty_approved ของรายการถูกตั้งเท่ากับ qty_requested (5) หลังอนุมัติ',
        bccomp($after7['items'][0]['qty_approved'], '5', 3) === 0);

    // -----------------------------------------------------------
    // ข้อ 8: ไม่อนุมัติใบที่ pending สำเร็จ status เป็น rejected
    // -----------------------------------------------------------
    $mat8 = makeRequisitionTestMaterial($pdo, '8');
    $req8 = createRequisition(
        ['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'purpose' => 'ทดสอบข้อ 8'],
        [['material_id' => $mat8, 'qty' => 3]],
        $userA
    );
    decideRequisition($req8, 'reject', 'ไม่อนุมัติทดสอบข้อ 8', $userB);
    $after8 = requisitionGet($req8);
    check('8. หลังไม่อนุมัติ status เป็น rejected', $after8['status'] === 'rejected');
    check('8. approvalTrail มี 1 แถว decision=reject', count($after8['approvals']) === 1 && $after8['approvals'][0]['decision'] === 'reject');

    // -----------------------------------------------------------
    // ข้อ 9 (สำคัญที่สุดของทั้งแผน B03): ผู้สร้างใบเบิกพยายามอนุมัติใบของตัวเอง แม้จะมีสิทธิ์
    // inventory.requisition.approve ต้องถูกปฏิเสธด้วย RuntimeException จาก canApprove() เท่านั้น
    // -----------------------------------------------------------
    $mat9 = makeRequisitionTestMaterial($pdo, '9');
    $req9 = createRequisition(
        ['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'purpose' => 'ทดสอบข้อ 9 — ห้ามอนุมัติเอง'],
        [['material_id' => $mat9, 'qty' => 4]],
        $userA
    );
    $threw9 = false;
    $exClass9 = '';
    $exMsg9 = '';
    try {
        decideRequisition($req9, 'approve', 'พยายามอนุมัติใบของตัวเอง', $userA);
    } catch (Throwable $e) {
        $threw9 = true;
        $exClass9 = get_class($e);
        $exMsg9 = $e->getMessage();
    }
    check('9. ผู้สร้าง (userA) พยายามอนุมัติใบของตัวเอง ถูกปฏิเสธ', $threw9);
    check('9. exception ที่โยนคือ RuntimeException (มาจาก canApprove() ไม่ใช่ InvalidArgumentException อื่น)', $exClass9 === 'RuntimeException');
    $after9a = requisitionGet($req9);
    check('9. สถานะยังเป็น pending เหมือนเดิม (การพยายามอนุมัติเองไม่มีผลใด ๆ ต่อข้อมูล)', $after9a['status'] === 'pending');
    check('9. ยังไม่มีแถวใน approvalTrail เลย (recordDecision() ไม่เคยถูกเรียกถึง)', $after9a['approvals'] === []);
    echo "    -> ข้อความจริงตอนถูกปฏิเสธ: [{$exClass9}] {$exMsg9}\n";

    // -----------------------------------------------------------
    // ข้อ 10: คนอื่นที่มีสิทธิ์อนุมัติ (userB) อนุมัติใบเดียวกัน (req9) ได้สำเร็จ
    // -----------------------------------------------------------
    decideRequisition($req9, 'approve', 'อนุมัติโดยผู้อื่นทดสอบข้อ 10', $userB);
    $after10 = requisitionGet($req9);
    check('10. userB (ไม่ใช่ผู้สร้าง) อนุมัติสำเร็จ status เป็น approved', $after10['status'] === 'approved');
    check('10. approvalTrail มี 1 แถว decision=approve โดย userB', count($after10['approvals']) === 1
        && $after10['approvals'][0]['decision'] === 'approve'
        && (int)$after10['approvals'][0]['approver_id'] === $userB);

    // -----------------------------------------------------------
    // ข้อ 11: อนุมัติใบที่ approved ไปแล้วซ้ำอีกครั้ง ถูกปฏิเสธ (สถานะไม่ใช่ pending)
    // -----------------------------------------------------------
    $threw11 = false;
    $exClass11 = '';
    try {
        decideRequisition($req9, 'approve', 'พยายามอนุมัติซ้ำ', $userB);
    } catch (Throwable $e) { $threw11 = true; $exClass11 = get_class($e); }
    check('11. อนุมัติใบที่ approved ไปแล้วซ้ำ ถูกปฏิเสธด้วย RuntimeException', $threw11 && $exClass11 === 'RuntimeException');
    $after11 = requisitionGet($req9);
    check('11. approvalTrail ยังคงมีแค่ 1 แถวเท่าเดิม (การพยายามซ้ำไม่เพิ่มร่องรอยใหม่)', count($after11['approvals']) === 1);

    // -----------------------------------------------------------
    // ข้อ 12: จ่ายของใบที่ยังเป็น pending (ยังไม่อนุมัติ) ถูกปฏิเสธ
    // -----------------------------------------------------------
    $mat12 = makeRequisitionTestMaterial($pdo, '12');
    $req12 = createRequisition(
        ['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'purpose' => 'ทดสอบข้อ 12'],
        [['material_id' => $mat12, 'qty' => 2]],
        $userA
    );
    check('setup ข้อ 12: ใบเบิกยังเป็น pending', requisitionGet($req12)['status'] === 'pending');
    $threw12 = false;
    $exClass12 = '';
    try {
        issueRequisition($req12, $userB);
    } catch (Throwable $e) { $threw12 = true; $exClass12 = get_class($e); }
    check('12. จ่ายของใบที่ยัง pending ถูกปฏิเสธด้วย RuntimeException', $threw12 && $exClass12 === 'RuntimeException');
    check('12. status ยังเป็น pending เหมือนเดิม (ไม่ถูกเปลี่ยนแม้พยายามจ่ายของ)', requisitionGet($req12)['status'] === 'pending');

    // -----------------------------------------------------------
    // ข้อ 13: ใบเบิกที่อนุมัติแล้ว จ่ายของสำเร็จ requisition_issues มีแถวตรงกับล็อตที่ issueFefo
    // เลือก และ requisition_items.qty_issued เท่ากับ qty_approved
    // -----------------------------------------------------------
    $mat13 = makeRequisitionTestMaterial($pdo, '13');
    $lot13 = makeRequisitionTestLot($pdo, $mat13, $fyId, '50', '2.5000', '13');
    $req13 = createRequisition(
        ['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'purpose' => 'ทดสอบข้อ 13'],
        [['material_id' => $mat13, 'qty' => 20]],
        $userA
    );
    decideRequisition($req13, 'approve', null, $userB);
    $issued13 = issueRequisition($req13, $userB);
    check('13. issueRequisition คืนรายการที่จ่ายจริง 1 รายการ (ล็อตเดียวพอ)', count($issued13) === 1);
    check('13. ล็อตที่จ่ายคือ lot13 จำนวน 20 ตรงกับที่ allocateFefo ควรเลือก',
        count($issued13) === 1 && $issued13[0]['lot_id'] === $lot13 && bccomp($issued13[0]['qty'], '20', 3) === 0);

    $item13 = requisitionGet($req13)['items'][0];
    check('13. qty_issued ของรายการเท่ากับ qty_approved (20)', bccomp($item13['qty_issued'], $item13['qty_approved'], 3) === 0);

    $issueRows13Stmt = $pdo->prepare("SELECT * FROM `requisition_issues` WHERE requisition_item_id = ?");
    $issueRows13Stmt->execute([$item13['id']]);
    $issueRows13 = $issueRows13Stmt->fetchAll(PDO::FETCH_ASSOC);
    check('13. requisition_issues มี 1 แถว ตรงกับล็อตที่ issueFefo เลือก (lot13, qty=20)',
        count($issueRows13) === 1
        && (int)$issueRows13[0]['lot_id'] === $lot13
        && bccomp($issueRows13[0]['qty'], '20', 3) === 0);

    // -----------------------------------------------------------
    // ข้อ 14: ใบเบิกที่ขอ 2 วัสดุ จ่ายสำเร็จทั้งคู่ ledger มีรายการของทั้งสองวัสดุ
    // ref_type = requisition ref_id ตรงกับใบเบิก
    // -----------------------------------------------------------
    $mat14a = makeRequisitionTestMaterial($pdo, '14a');
    $mat14b = makeRequisitionTestMaterial($pdo, '14b');
    makeRequisitionTestLot($pdo, $mat14a, $fyId, '30', '1.0000', '14a');
    makeRequisitionTestLot($pdo, $mat14b, $fyId, '30', '1.0000', '14b');
    $req14 = createRequisition(
        ['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'purpose' => 'ทดสอบข้อ 14'],
        [
            ['material_id' => $mat14a, 'qty' => 10],
            ['material_id' => $mat14b, 'qty' => 15],
        ],
        $userA
    );
    decideRequisition($req14, 'approve', null, $userB);
    $issued14 = issueRequisition($req14, $userB);
    check('14. issueRequisition คืนรายการที่จ่ายจริง 2 รายการ (คนละวัสดุ)', count($issued14) === 2);

    $ledger14Stmt = $pdo->prepare("SELECT * FROM `stock_ledger` WHERE ref_type = 'requisition' AND ref_id = ? ORDER BY id ASC");
    $ledger14Stmt->execute([$req14]);
    $ledger14 = $ledger14Stmt->fetchAll(PDO::FETCH_ASSOC);
    $ledger14MatIds = array_map(fn($r) => (int)$r['material_id'], $ledger14);
    check('14. stock_ledger มีรายการของทั้งสองวัสดุ ref_type=requisition ref_id ตรงกับใบเบิก',
        count($ledger14) === 2
        && in_array($mat14a, $ledger14MatIds, true) && in_array($mat14b, $ledger14MatIds, true));

    // -----------------------------------------------------------
    // ข้อ 15: status เป็น issued หลังจ่ายสำเร็จ (ตรวจทั้ง req13 และ req14)
    // -----------------------------------------------------------
    check('15. req13 status เป็น issued หลังจ่ายสำเร็จ', requisitionGet($req13)['status'] === 'issued');
    check('15. req14 status เป็น issued หลังจ่ายสำเร็จ', requisitionGet($req14)['status'] === 'issued');

    // -----------------------------------------------------------
    // ข้อ 16 (สำคัญเป็นอันดับสอง): ใบเบิก 2 รายการ ทำให้รายการที่ 2 ของไม่พอ (qty_approved
    // เกินยอดคงเหลือโดยตั้งใจ) หลัง rollback ต้องไม่เหลือรอยแผลใด ๆ เลย รวมถึงรายการที่ 1
    // ที่ "จ่ายสำเร็จ" ไปแล้วก่อนรายการที่ 2 จะล้ม
    // -----------------------------------------------------------
    $mat16a = makeRequisitionTestMaterial($pdo, '16a'); // มีของพอ (30) ขอแค่ 10
    $mat16b = makeRequisitionTestMaterial($pdo, '16b'); // มีของไม่พอ (5) แต่จะอนุมัติ/ขอ 50
    $lot16a = makeRequisitionTestLot($pdo, $mat16a, $fyId, '30', '1.0000', '16a');
    $lot16b = makeRequisitionTestLot($pdo, $mat16b, $fyId, '5', '1.0000', '16b');

    $req16 = createRequisition(
        ['requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'purpose' => 'ทดสอบข้อ 16 — ล้มกลางทาง'],
        [
            ['material_id' => $mat16a, 'qty' => 10], // รายการที่ 1 — ของพอ จะ "จ่ายสำเร็จ" ก่อน
            ['material_id' => $mat16b, 'qty' => 50], // รายการที่ 2 — ของไม่พอ (มีแค่ 5) ต้องล้ม
        ],
        $userA
    );
    decideRequisition($req16, 'approve', null, $userB);

    // ค่าก่อนพยายามจ่าย — ต้องกลับมาเป๊ะทุกค่าหลัง rollback
    $matAQtyBefore16 = materialGet($mat16a)['qty_on_hand'];
    $lotAQtyBefore16 = lotGet($lot16a)['qty_remaining'];
    check('setup ข้อ 16: qty_on_hand ของวัสดุรายการที่ 1 (mat16a) ก่อนพยายามจ่ายคือ 30', bccomp($matAQtyBefore16, '30', 3) === 0);

    $threw16 = false;
    $exClass16 = '';
    $exMsg16 = '';
    try {
        issueRequisition($req16, $userB);
    } catch (Throwable $e) {
        $threw16 = true;
        $exClass16 = get_class($e);
        $exMsg16 = $e->getMessage();
    }
    check('16. issueRequisition ล้มเหลวเพราะรายการที่ 2 ของไม่พอ (RuntimeException จาก issueFefo)', $threw16 && $exClass16 === 'RuntimeException');
    echo "    -> ข้อความจริงตอนล้ม: {$exMsg16}\n";

    $after16 = requisitionGet($req16);
    check('16. status ยังเป็น approved (ไม่ใช่ issued) หลัง rollback', $after16['status'] === 'approved');

    $qtyIssuedAllZero16 = true;
    foreach ($after16['items'] as $it) {
        if (bccomp($it['qty_issued'], '0', 3) !== 0) { $qtyIssuedAllZero16 = false; }
    }
    check('16. qty_issued ของทุกรายการยังเป็น 0 (ไม่มีรายการใดถูกจ่ายค้างไว้เลย)', $qtyIssuedAllZero16);

    $itemIds16 = array_map(fn($it) => (int)$it['id'], $after16['items']);
    $inItems16 = implode(',', array_fill(0, count($itemIds16), '?'));
    $issueCount16Stmt = $pdo->prepare("SELECT COUNT(*) FROM `requisition_issues` WHERE requisition_item_id IN ({$inItems16})");
    $issueCount16Stmt->execute($itemIds16);
    check('16. requisition_issues ว่างเปล่าสำหรับใบนี้ทั้งใบ (ไม่มีรายการใดหลงเหลือแม้รายการที่ 1 จะ "จ่ายสำเร็จ" ไปแล้วก่อนล้ม)',
        (int)$issueCount16Stmt->fetchColumn() === 0);

    $matAQtyAfter16 = materialGet($mat16a)['qty_on_hand'];
    $lotAQtyAfter16 = lotGet($lot16a)['qty_remaining'];
    check('16. qty_on_hand ของวัสดุรายการที่ 1 (mat16a) กลับไปเป็นค่าก่อนพยายามจ่าย (30) เป๊ะ — ไม่ใช่ 20 ที่ "จ่ายสำเร็จ" ไปแล้วก่อนล้ม',
        bccomp($matAQtyAfter16, $matAQtyBefore16, 3) === 0);
    check('16. qty_remaining ของ lot16a (ล็อตของรายการที่ 1) กลับไปเป็นค่าก่อนพยายามจ่ายเป๊ะเช่นกัน',
        bccomp($lotAQtyAfter16, $lotAQtyBefore16, 3) === 0);
    echo "    -> mat16a qty_on_hand ก่อน={$matAQtyBefore16} หลัง rollback={$matAQtyAfter16} | "
       . "lot16a qty_remaining ก่อน={$lotAQtyBefore16} หลัง rollback={$lotAQtyAfter16}\n";

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupRequisitionTestData($pdo);
}

exit($anyFail ? 1 : 0);
