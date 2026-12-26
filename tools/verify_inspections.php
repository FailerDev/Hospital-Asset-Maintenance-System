<?php
// tools/verify_inspections.php — verifies createInspection()/addInspectionItem()/
// recordInspectionSignoff()/inspectionQuorumStatus()/inspectionGet()/inspectionList()/
// _inspectionRequireDraft() ใน src/modules/contract/inspections.php ครอบคลุม 15 กรณีตาม
// E03 Task 2 (Doc/superpowers/plans/2026-09-18-E03-inspections.md)
//
// **นี่คือชุดทดสอบของ Task 2 (CRUD พื้นฐาน) เท่านั้น — ยังไม่แตะ finalizeInspection()/
// auto-registration ซึ่งเป็น Task 3 แยกต่างหาก**
//
// ยึด pattern เดียวกับ tools/verify_contracts.php / tools/verify_committees.php:
// ใช้ check() helper, fixture ผ่านฟังก์ชันจริง (vendorCreate/createContract/committeeCreate/
// committeeDissolve), สร้างผู้ใช้ทดสอบตรงด้วย SQL (username ขึ้นต้น __insptest_) เพราะฐาน dev
// มีผู้ใช้จริงไม่พอสำหรับทดสอบองค์ประชุม (2 คน) + กรณี "ไม่ได้เป็นกรรมการ" (อีก 1 คน),
// ใช้วัสดุ/หมวดครุภัณฑ์ที่มีอยู่แล้วจริงในฐาน dev แทนการสร้างใหม่ ลบข้อมูลทดสอบทั้งก่อนและหลัง
//
// Run: /c/xampp/php/php.exe tools/verify_inspections.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/contract/inspections.php';
require_once __DIR__ . '/../src/modules/contract/contracts.php';
require_once __DIR__ . '/../src/modules/procurement/vendors.php';
require_once __DIR__ . '/../src/modules/procurement/committees.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const USER_PREFIX = '__insptest_';
const VENDOR_PREFIX = '__insptest_';
const CONTRACT_PREFIX = '__insptest_';
const COMMITTEE_PREFIX = '__insptest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด เรียกทั้งก่อนเริ่มและตอนจบ
 *
 * ลำดับการลบ (ต้องเรียงแบบนี้เพื่อไม่ชน FOREIGN KEY):
 *   1. inspections ที่ผูกกับคณะกรรมการทดสอบ (CASCADE ลบ inspection_items/
 *      inspection_committee_signoffs ให้อัตโนมัติ) — ต้องลบก่อนคณะกรรมการเสมอ เพราะ
 *      inspection_committee_signoffs.committee_member_id เป็น ON DELETE RESTRICT
 *   2. contract_milestones แล้ว contracts (fixture)
 *   3. committees (fixture) — CASCADE ลบ committee_members อัตโนมัติ
 *   4. vendors (fixture)
 *   5. users ทดสอบ (username ขึ้นต้น __insptest_)
 */
function cleanupInspectionTestData(PDO $pdo): void {
    // 1. inspections ที่ผูกกับคณะกรรมการทดสอบ
    $cStmt = $pdo->prepare("SELECT id FROM `committees` WHERE purpose LIKE ?");
    $cStmt->execute([COMMITTEE_PREFIX . '%']);
    $committeeIds = $cStmt->fetchAll(PDO::FETCH_COLUMN);
    if ($committeeIds) {
        $inC = implode(',', array_fill(0, count($committeeIds), '?'));
        $iStmt = $pdo->prepare("SELECT id FROM `inspections` WHERE committee_id IN ({$inC})");
        $iStmt->execute($committeeIds);
        $inspectionIds = $iStmt->fetchAll(PDO::FETCH_COLUMN);
        if ($inspectionIds) {
            $inI = implode(',', array_fill(0, count($inspectionIds), '?'));
            $pdo->prepare("DELETE FROM `inspections` WHERE id IN ({$inI})")->execute($inspectionIds);
        }
    }

    // 2. contracts fixture
    $stmt = $pdo->prepare("SELECT id FROM `contracts` WHERE title LIKE ?");
    $stmt->execute([CONTRACT_PREFIX . '%']);
    $contractIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if ($contractIds) {
        $in = implode(',', array_fill(0, count($contractIds), '?'));
        $pdo->prepare("DELETE FROM `contract_milestones` WHERE contract_id IN ({$in})")->execute($contractIds);
        $pdo->prepare("DELETE FROM `contracts` WHERE id IN ({$in})")->execute($contractIds);
    }

    // 3. committees fixture (cascade ลบ committee_members อัตโนมัติ)
    $pdo->prepare("DELETE FROM `committees` WHERE purpose LIKE ?")->execute([COMMITTEE_PREFIX . '%']);

    // 4. vendors fixture
    $pdo->prepare("DELETE FROM `vendors` WHERE vendor_code LIKE ?")->execute([VENDOR_PREFIX . '%']);

    // 5. users ทดสอบ
    $pdo->prepare("DELETE FROM `users` WHERE username LIKE ?")->execute([USER_PREFIX . '%']);
}

/** สร้างผู้ใช้ทดสอบตรง ๆ ด้วย SQL คืน id */
function makeInspectionTestUser(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare(
        "INSERT INTO `users` (username, password, fullname, position, department, status)
         VALUES (?, ?, ?, ?, ?, 'active')"
    );
    $stmt->execute([
        USER_PREFIX . $suffix,
        password_hash('test1234', PASSWORD_DEFAULT),
        "ผู้ทดสอบตรวจรับ {$suffix}",
        "ตำแหน่งทดสอบ {$suffix}",
        'หน่วยทดสอบ',
    ]);
    return (int)$pdo->lastInsertId();
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupInspectionTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $today = date('Y-m-d');

    // ---- ผู้ใช้ทดสอบ: userA/userB เป็นกรรมการ, userC ไม่ได้เป็นกรรมการของคณะกรรมการทดสอบใด ----
    $userA = makeInspectionTestUser($pdo, 'a');
    $userB = makeInspectionTestUser($pdo, 'b');
    $userC = makeInspectionTestUser($pdo, 'c');
    check('setup: สร้างผู้ใช้ทดสอบ 3 คนสำเร็จ', $userA > 0 && $userB > 0 && $userC > 0);

    // ---- คณะกรรมการทดสอบที่ active มีสมาชิก 2 คน (userA, userB) ----
    $committeeActiveId = committeeCreate(
        [
            'committee_type' => 'คณะกรรมการตรวจรับพัสดุ',
            'purpose'        => COMMITTEE_PREFIX . 'active ตรวจรับ',
            'appointed_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [
            ['user_id' => $userA, 'role_in_committee' => 'ประธานกรรมการ'],
            ['user_id' => $userB, 'role_in_committee' => 'กรรมการ'],
        ],
        $userA
    );
    check('setup: สร้างคณะกรรมการทดสอบ (active) สำเร็จ', $committeeActiveId > 0);

    // ---- คณะกรรมการทดสอบที่จะถูกยุบ (ใช้ทดสอบข้อ 3) ----
    $committeeToDissolveId = committeeCreate(
        [
            'committee_type' => 'คณะกรรมการตรวจรับพัสดุ',
            'purpose'        => COMMITTEE_PREFIX . 'จะถูกยุบ',
            'appointed_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [
            ['user_id' => $userA, 'role_in_committee' => 'ประธานกรรมการ'],
            ['user_id' => $userB, 'role_in_committee' => 'กรรมการ'],
        ],
        $userA
    );
    check('setup: สร้างคณะกรรมการทดสอบ (จะยุบ) สำเร็จ', $committeeToDissolveId > 0);
    $dissolved = committeeDissolve($committeeToDissolveId, $userA);
    check('setup: ยุบคณะกรรมการทดสอบสำเร็จ', $dissolved === true);

    // ---- ผู้ขาย + สัญญา fixture (ใช้ทดสอบ contract_id ของ createInspection/inspectionList ข้อ 14) ----
    $fixtureVendorId = vendorCreate(
        ['vendor_code' => VENDOR_PREFIX . 'V001', 'name' => VENDOR_PREFIX . 'ผู้ขายทดสอบ'],
        $userA
    );
    check('setup: สร้างผู้ขาย fixture สำเร็จ', $fixtureVendorId > 0);

    $fixtureContractId = createContract(
        [
            'vendor_id' => $fixtureVendorId,
            'contract_type' => 'ซื้อขาย',
            'title' => CONTRACT_PREFIX . 'สัญญาทดสอบตรวจรับ',
            'amount' => '50000',
            'deadline_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [['percent' => '100', 'due_date' => $today]],
        $userA
    );
    check('setup: สร้างสัญญา fixture สำเร็จ', $fixtureContractId > 0);

    // ---- วัสดุ/หมวดครุภัณฑ์ที่มีอยู่แล้วจริงในฐาน dev (ไม่สร้างใหม่) ----
    $materialRow = $pdo->query("SELECT id FROM `materials` WHERE deleted_at IS NULL LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('setup: มีวัสดุที่ใช้งานอยู่จริงอย่างน้อย 1 รายการในฐาน dev', $materialRow !== false);
    $realMaterialId = (int)$materialRow['id'];

    $categoryRow = $pdo->query("SELECT id FROM `asset_categories` LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('setup: มีหมวดครุภัณฑ์อยู่จริงอย่างน้อย 1 รายการในฐาน dev', $categoryRow !== false);
    $realCategoryId = (int)$categoryRow['id'];

    // ---- id ที่ไม่มีอยู่จริงแน่ๆ ----
    $bogusCommitteeId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 999999 FROM `committees`")->fetchColumn();
    $bogusMaterialId  = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 999999 FROM `materials`")->fetchColumn();
    $bogusCategoryId  = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 999999 FROM `asset_categories`")->fetchColumn();

    echo "    -> userA={$userA} userB={$userB} userC={$userC} committeeActive={$committeeActiveId}"
        . " committeeDissolved={$committeeToDissolveId} realMaterialId={$realMaterialId} realCategoryId={$realCategoryId}\n";

    // -----------------------------------------------------------
    // ข้อ 1: createInspection() สร้างสำเร็จ status='draft', result='pending', doc_no เป็น NULL
    // -----------------------------------------------------------
    $inspection1Id = createInspection(
        [
            'committee_id' => $committeeActiveId,
            'inspection_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        $userA
    );
    check('1. createInspection คืน id > 0', $inspection1Id > 0);

    $inspection1 = inspectionGet($inspection1Id);
    check('1. inspectionGet พบใบตรวจรับที่เพิ่งสร้าง', $inspection1 !== null);
    check("1. status = 'draft'", $inspection1['status'] === 'draft');
    check("1. result = 'pending'", $inspection1['result'] === 'pending');
    check('1. doc_no เป็น NULL', $inspection1['doc_no'] === null);

    // -----------------------------------------------------------
    // ข้อ 2: createInspection() ด้วย committee_id ที่ไม่มีจริง -> InvalidArgumentException
    // -----------------------------------------------------------
    $threw2 = false;
    $exMsg2 = '';
    try {
        createInspection(
            ['committee_id' => $bogusCommitteeId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw2 = true; $exMsg2 = $e->getMessage(); }
    check('2. committee_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw2);
    echo "    -> ข้อความจริง: {$exMsg2}\n";

    // -----------------------------------------------------------
    // ข้อ 3: createInspection() ด้วยคณะกรรมการที่ยุบไปแล้ว -> InvalidArgumentException
    // -----------------------------------------------------------
    $threw3 = false;
    $exMsg3 = '';
    try {
        createInspection(
            ['committee_id' => $committeeToDissolveId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw3 = true; $exMsg3 = $e->getMessage(); }
    check('3. คณะกรรมการที่ยุบไปแล้ว ถูกปฏิเสธด้วย InvalidArgumentException', $threw3);
    echo "    -> ข้อความจริง: {$exMsg3}\n";

    // -----------------------------------------------------------
    // ข้อ 4: addInspectionItem() target_type=material สำเร็จ item_no=1 แล้ว item_no=2 อัตโนมัติ
    // -----------------------------------------------------------
    $item1Id = addInspectionItem(
        $inspection1Id,
        ['target_type' => 'material', 'material_id' => $realMaterialId, 'qty' => '5', 'unit_cost' => '100'],
        $userA
    );
    check('4. addInspectionItem (material) คืน id > 0', $item1Id > 0);

    $item2Id = addInspectionItem(
        $inspection1Id,
        ['target_type' => 'material', 'material_id' => $realMaterialId, 'qty' => '3', 'unit_cost' => '50'],
        $userA
    );
    check('4. addInspectionItem รายการที่สองสำเร็จ', $item2Id > 0);

    $inspection1AfterItems = inspectionGet($inspection1Id);
    $itemNos = array_column($inspection1AfterItems['items'], 'item_no');
    check('4. item_no เริ่มที่ 1 และรายการที่สอง item_no=2 อัตโนมัติ', $itemNos === [1, 2]);

    // -----------------------------------------------------------
    // ข้อ 5: addInspectionItem() target_type=asset สำเร็จ (คนละใบตรวจรับกับข้อ 4)
    // -----------------------------------------------------------
    $inspection2Id = createInspection(
        ['committee_id' => $committeeActiveId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    check('setup ข้อ 5: สร้างใบตรวจรับที่สองสำเร็จ', $inspection2Id > 0);

    $assetItemId = addInspectionItem(
        $inspection2Id,
        [
            'target_type' => 'asset',
            'asset_name' => COMMITTEE_PREFIX . 'เครื่องพิมพ์ทดสอบ',
            'asset_category_id' => $realCategoryId,
            'qty' => '1',
            'unit_cost' => '15000',
        ],
        $userA
    );
    check('5. addInspectionItem (asset) คืน id > 0', $assetItemId > 0);

    $inspection2AfterItem = inspectionGet($inspection2Id);
    check('5. รายการที่เพิ่มเป็น target_type=asset', $inspection2AfterItem['items'][0]['target_type'] === 'asset');
    check('5. asset_name ถูกบันทึกถูกต้อง', $inspection2AfterItem['items'][0]['asset_name'] === COMMITTEE_PREFIX . 'เครื่องพิมพ์ทดสอบ');

    // -----------------------------------------------------------
    // ข้อ 6: addInspectionItem() target_type=material แต่ material_id ไม่มีจริง -> InvalidArgumentException
    // -----------------------------------------------------------
    $threw6 = false;
    try {
        addInspectionItem(
            $inspection1Id,
            ['target_type' => 'material', 'material_id' => $bogusMaterialId, 'qty' => '1', 'unit_cost' => '10'],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw6 = true; }
    check('6. material_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw6);

    // -----------------------------------------------------------
    // ข้อ 7: addInspectionItem() target_type=asset แต่ asset_category_id ไม่มีจริง -> InvalidArgumentException
    // -----------------------------------------------------------
    $threw7 = false;
    try {
        addInspectionItem(
            $inspection1Id,
            [
                'target_type' => 'asset',
                'asset_name' => 'ทดสอบ',
                'asset_category_id' => $bogusCategoryId,
                'qty' => '1',
                'unit_cost' => '10',
            ],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw7 = true; }
    check('7. asset_category_id ที่ไม่มีจริง ถูกปฏิเสธด้วย InvalidArgumentException', $threw7);

    // -----------------------------------------------------------
    // ข้อ 8: addInspectionItem() target_type ไม่ถูกต้อง -> InvalidArgumentException
    // -----------------------------------------------------------
    $threw8 = false;
    try {
        addInspectionItem(
            $inspection1Id,
            ['target_type' => 'foo', 'qty' => '1', 'unit_cost' => '10'],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw8 = true; }
    check('8. target_type ไม่ถูกต้อง ถูกปฏิเสธด้วย InvalidArgumentException', $threw8);

    // -----------------------------------------------------------
    // ข้อ 9: recordInspectionSignoff() โดยกรรมการจริง (userA) สำเร็จ decision ถูกบันทึกถูกต้อง
    // -----------------------------------------------------------
    $signoff1Id = recordInspectionSignoff($inspection1Id, $userA, 'accept', 'ตรวจรับครบถ้วน');
    check('9. recordInspectionSignoff คืน id > 0', $signoff1Id > 0);

    $inspection1AfterSignoff = inspectionGet($inspection1Id);
    $signoffA = null;
    foreach ($inspection1AfterSignoff['signoffs'] as $s) {
        if ((int)$s['id'] === $signoff1Id) { $signoffA = $s; break; }
    }
    check('9. บันทึก signoff เจอในรายการ signoffs', $signoffA !== null);
    check("9. decision = 'accept' ถูกบันทึกถูกต้อง", $signoffA['decision'] === 'accept');

    // -----------------------------------------------------------
    // ข้อ 10: recordInspectionSignoff() โดยผู้ใช้ที่ไม่ได้เป็นกรรมการ (userC) -> InvalidArgumentException
    // -----------------------------------------------------------
    $threw10 = false;
    $exMsg10 = '';
    try {
        recordInspectionSignoff($inspection1Id, $userC, 'accept');
    } catch (InvalidArgumentException $e) { $threw10 = true; $exMsg10 = $e->getMessage(); }
    check('10. ผู้ใช้ที่ไม่ได้เป็นกรรมการ ถูกปฏิเสธด้วย InvalidArgumentException', $threw10);
    echo "    -> ข้อความจริง: {$exMsg10}\n";

    // -----------------------------------------------------------
    // ข้อ 11: recordInspectionSignoff() ลงนามซ้ำโดยคนเดิม (userA ลงนามไปแล้วในข้อ 9) -> RuntimeException
    // -----------------------------------------------------------
    $threw11 = false;
    $exMsg11 = '';
    try {
        recordInspectionSignoff($inspection1Id, $userA, 'accept');
    } catch (RuntimeException $e) { $threw11 = true; $exMsg11 = $e->getMessage(); }
    check('11. ลงนามซ้ำโดยคนเดิม ถูกปฏิเสธด้วย RuntimeException', $threw11);
    echo "    -> ข้อความจริง: {$exMsg11}\n";

    // -----------------------------------------------------------
    // ข้อ 12: inspectionQuorumStatus() คืนค่าถูกต้องทุกสถานะ
    // -----------------------------------------------------------
    // 12a: ก่อนมีใครลงนาม (ใบตรวจรับใหม่ทั้งหมด)
    $inspection12aId = createInspection(
        ['committee_id' => $committeeActiveId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    $quorum12a = inspectionQuorumStatus($inspection12aId);
    check('12a. ก่อนมีใครลงนาม: total_members = 2', $quorum12a['total_members'] === 2);
    check('12a. ก่อนมีใครลงนาม: signed = 0', $quorum12a['signed'] === 0);
    check('12a. ก่อนมีใครลงนาม: complete = false', $quorum12a['complete'] === false);

    // 12b: ลงนามบางส่วน (แค่ userA)
    recordInspectionSignoff($inspection12aId, $userA, 'accept');
    $quorum12b = inspectionQuorumStatus($inspection12aId);
    check('12b. ลงนามบางส่วน: signed = 1', $quorum12b['signed'] === 1);
    check('12b. ลงนามบางส่วน: complete = false', $quorum12b['complete'] === false);

    // 12c: ลงนามครบทุกคนแบบ accept ทั้งหมด
    recordInspectionSignoff($inspection12aId, $userB, 'accept');
    $quorum12c = inspectionQuorumStatus($inspection12aId);
    check('12c. ลงนามครบ accept ทั้งหมด: complete = true', $quorum12c['complete'] === true);
    check('12c. ลงนามครบ accept ทั้งหมด: all_accepted = true', $quorum12c['all_accepted'] === true);
    check('12c. ลงนามครบ accept ทั้งหมด: any_rejected = false', $quorum12c['any_rejected'] === false);

    // 12d: ลงนามครบแต่มีคนหนึ่ง reject (ใบตรวจรับใหม่)
    $inspection12dId = createInspection(
        ['committee_id' => $committeeActiveId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    recordInspectionSignoff($inspection12dId, $userA, 'accept');
    recordInspectionSignoff($inspection12dId, $userB, 'reject', 'ของไม่ตรงสเปก');
    $quorum12d = inspectionQuorumStatus($inspection12dId);
    check('12d. ลงนามครบแต่มี reject: complete = true', $quorum12d['complete'] === true);
    check('12d. ลงนามครบแต่มี reject: all_accepted = false', $quorum12d['all_accepted'] === false);
    check('12d. ลงนามครบแต่มี reject: any_rejected = true', $quorum12d['any_rejected'] === true);

    // -----------------------------------------------------------
    // ข้อ 13: inspectionGet() คืน items[]/signoffs[]/quorum ถูกต้องครบ รวม join
    // material_code/asset_category_name/fullname
    // -----------------------------------------------------------
    $inspection13Id = createInspection(
        ['committee_id' => $committeeActiveId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    addInspectionItem(
        $inspection13Id,
        ['target_type' => 'material', 'material_id' => $realMaterialId, 'qty' => '2', 'unit_cost' => '20'],
        $userA
    );
    addInspectionItem(
        $inspection13Id,
        [
            'target_type' => 'asset',
            'asset_name' => COMMITTEE_PREFIX . 'ครุภัณฑ์ข้อ13',
            'asset_category_id' => $realCategoryId,
            'qty' => '1',
            'unit_cost' => '9999',
        ],
        $userA
    );
    recordInspectionSignoff($inspection13Id, $userA, 'accept', 'ทดสอบ join');

    $inspection13 = inspectionGet($inspection13Id);
    check('13. inspectionGet คืน items เป็น array มี 2 รายการ', is_array($inspection13['items']) && count($inspection13['items']) === 2);
    check('13. inspectionGet คืน signoffs เป็น array มี 1 รายการ', is_array($inspection13['signoffs']) && count($inspection13['signoffs']) === 1);
    check('13. inspectionGet คืน quorum เป็น array', is_array($inspection13['quorum']));

    $materialItem13 = $inspection13['items'][0];
    $realMaterialRow = $pdo->query("SELECT code FROM `materials` WHERE id = {$realMaterialId}")->fetch(PDO::FETCH_ASSOC);
    check('13. join material_code ถูกต้องตรงกับ materials.code', $materialItem13['material_code'] === $realMaterialRow['code']);

    $assetItem13 = $inspection13['items'][1];
    $realCategoryRow = $pdo->query("SELECT name_th FROM `asset_categories` WHERE id = {$realCategoryId}")->fetch(PDO::FETCH_ASSOC);
    check('13. join asset_category_name ถูกต้องตรงกับ asset_categories.name_th', $assetItem13['asset_category_name'] === $realCategoryRow['name_th']);

    $signoff13 = $inspection13['signoffs'][0];
    $userARow = $pdo->query("SELECT fullname FROM `users` WHERE id = {$userA}")->fetch(PDO::FETCH_ASSOC);
    check('13. join fullname ถูกต้องตรงกับ users.fullname ของผู้ลงนาม', $signoff13['fullname'] === $userARow['fullname']);

    // -----------------------------------------------------------
    // ข้อ 14: inspectionList() กรองตาม status/contract_id ถูกต้อง
    // -----------------------------------------------------------
    $inspection14Id = createInspection(
        [
            'committee_id' => $committeeActiveId,
            'contract_id' => $fixtureContractId,
            'inspection_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        $userA
    );
    check('setup ข้อ 14: สร้างใบตรวจรับที่ผูกกับสัญญา fixture สำเร็จ', $inspection14Id > 0);

    $draftList = inspectionList(['status' => 'draft']);
    $draftIds = array_column($draftList, 'id');
    check('14. inspectionList(status=draft) มีใบตรวจรับข้อ 1 อยู่ในผล (ยังเป็น draft ทั้งหมด)', in_array($inspection1Id, $draftIds, true));
    check('14. inspectionList(status=draft) มีใบตรวจรับข้อ 14 อยู่ในผล', in_array($inspection14Id, $draftIds, true));

    $finalizedList = inspectionList(['status' => 'finalized']);
    $finalizedIds = array_column($finalizedList, 'id');
    check('14. inspectionList(status=finalized) ไม่มีใบตรวจรับทดสอบใดเลย (ยังไม่มีใบไหน finalize)',
        !in_array($inspection1Id, $finalizedIds, true) && !in_array($inspection14Id, $finalizedIds, true));

    $contractFilteredList = inspectionList(['contract_id' => $fixtureContractId]);
    $contractFilteredIds = array_column($contractFilteredList, 'id');
    check('14. inspectionList(contract_id=fixtureContractId) มีใบตรวจรับข้อ 14 อยู่ในผล', in_array($inspection14Id, $contractFilteredIds, true));
    check('14. inspectionList(contract_id=fixtureContractId) ไม่มีใบตรวจรับข้อ 1 (ไม่ได้ผูกสัญญานี้) อยู่ในผล',
        !in_array($inspection1Id, $contractFilteredIds, true));
    $allContractMatch = true;
    foreach ($contractFilteredList as $row) {
        if ((int)$row['contract_id'] !== $fixtureContractId) { $allContractMatch = false; break; }
    }
    check('14. ทุกแถวที่คืนมามี contract_id = fixtureContractId จริง', $allContractMatch);

    // -----------------------------------------------------------
    // ข้อ 15: zero-trace บนความล้มเหลวกลางทาง — เรียก createInspection() แล้ว addInspectionItem()
    // ภายใน transaction ที่ผู้เรียกเปิดเองแล้วสั่ง rollBack() ทันที
    // -----------------------------------------------------------
    $pdo->beginTransaction();
    $inspection15Id = createInspection(
        ['committee_id' => $committeeActiveId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    check('setup ข้อ 15: createInspection ภายใน transaction ของผู้เรียกสำเร็จ (คืน id)', $inspection15Id > 0);
    $item15Id = addInspectionItem(
        $inspection15Id,
        ['target_type' => 'material', 'material_id' => $realMaterialId, 'qty' => '1', 'unit_cost' => '1'],
        $userA
    );
    check('setup ข้อ 15: addInspectionItem ภายใน transaction เดียวกันสำเร็จ (คืน id)', $item15Id > 0);
    $pdo->rollBack();

    $inspectionCount15 = (int)$pdo->query("SELECT COUNT(*) FROM inspections WHERE id = {$inspection15Id}")->fetchColumn();
    $itemCount15 = (int)$pdo->query("SELECT COUNT(*) FROM inspection_items WHERE inspection_id = {$inspection15Id}")->fetchColumn();
    check('15. หลัง rollBack ไม่มีแถวใน inspections เหลืออยู่เลย', $inspectionCount15 === 0);
    check('15. หลัง rollBack ไม่มีแถวใน inspection_items เหลืออยู่เลย', $itemCount15 === 0);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupInspectionTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริง
    $leftUsers = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE username LIKE '" . USER_PREFIX . "%'")->fetchColumn();
    $leftCommittees = (int)$pdo->query("SELECT COUNT(*) FROM committees WHERE purpose LIKE '" . COMMITTEE_PREFIX . "%'")->fetchColumn();
    $leftVendors = (int)$pdo->query("SELECT COUNT(*) FROM vendors WHERE vendor_code LIKE '" . VENDOR_PREFIX . "%'")->fetchColumn();
    $leftContracts = (int)$pdo->query("SELECT COUNT(*) FROM contracts WHERE title LIKE '" . CONTRACT_PREFIX . "%'")->fetchColumn();
    $leftInspections = (int)$pdo->query(
        "SELECT COUNT(*) FROM inspection_items ii WHERE ii.asset_name LIKE '" . COMMITTEE_PREFIX . "%'"
    )->fetchColumn();
    echo "cleanup: users ทดสอบเหลือ {$leftUsers} แถว (ต้องเป็น 0)\n";
    echo "cleanup: committees fixture เหลือ {$leftCommittees} แถว (ต้องเป็น 0)\n";
    echo "cleanup: vendors fixture เหลือ {$leftVendors} แถว (ต้องเป็น 0)\n";
    echo "cleanup: contracts fixture เหลือ {$leftContracts} แถว (ต้องเป็น 0)\n";
    echo "cleanup: inspection_items ที่หลงเหลือของ asset ทดสอบเหลือ {$leftInspections} แถว (ต้องเป็น 0)\n";
    if ($leftUsers !== 0 || $leftCommittees !== 0 || $leftVendors !== 0 || $leftContracts !== 0 || $leftInspections !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
