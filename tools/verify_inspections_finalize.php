<?php
// tools/verify_inspections_finalize.php — verifies finalizeInspection() +
// _registerInspectionAsset()/_registerInspectionMaterial() ใน
// src/modules/contract/inspections_finalize.php ครอบคลุม 8 กรณีตาม E03 Task 3
// (Doc/superpowers/plans/2026-09-18-E03-inspections.md)
//
// **นี่คือชุดทดสอบที่สำคัญที่สุดของทั้งแผน E03** เพราะเป็นจุดเดียวที่แตะทั้ง postLedger()
// (ประตูเดียวของบัญชีวัสดุ) และเส้นทางสร้างแถว assets โดยตรง
//
// ข้อ 7 (idempotency): เรียก finalizeInspection() ซ้ำกับใบที่ finalize สำเร็จไปแล้วจากข้อ 1
// โดยตรง — พิสูจน์ว่า _inspectionRequireDraft() ปฏิเสธทันทีด้วย RuntimeException ก่อนแตะ
// ฐานข้อมูลใด ๆ เพิ่ม ไม่มีทางวนเข้าลูป auto-registration ซ้ำได้
//
// ข้อ 8 (zero-trace กลางทาง): สร้างใบตรวจรับที่มี 2 รายการ material รายการแรก (mat8a) จะ
// "สำเร็จ" จริงภายในธุรกรรมของ finalizeInspection() (เขียนแถวจริงผ่าน receiveStock() แต่ยังไม่
// commit เพราะ receiveStock() เข้าร่วม transaction ของ finalizeInspection()) ก่อนที่รายการที่สอง
// (mat8b) จะล้มเหลว — mat8b ถูกทำให้ไม่ผ่านการตรวจสอบของ receiveStock() ด้วยการ soft-delete
// (UPDATE materials SET deleted_at) ตรง ๆ หลังจาก addInspectionItem() ผ่านไปแล้ว จำลอง
// ความไม่สอดคล้องของข้อมูลกลางทาง (เดินผ่าน hard DELETE ไม่ได้จริง เพราะ
// fk_inspection_item_material เป็น ON DELETE RESTRICT — inspection_items ยังอ้างอิงแถวนี้อยู่)
// นี่คือเส้นทางโค้ดจริงของ finalizeInspection() ไม่ใช่การเรียกฟังก์ชันภายในลัดขั้นตอนแบบ
// verify_receiving.php ข้อ 9 (ซึ่งจำเป็นต้องลัดเพราะ receiveStock() ตรวจทุกรายการก่อนเปิด
// transaction เสมอ — แต่ finalizeInspection() ไม่ตรวจ material_id ของแต่ละรายการซ้ำก่อนวนลูป
// จึงล้มเหลวกลางลูปได้จริงผ่านเส้นทางปกติ)
//
// ยึด pattern เดียวกับ tools/verify_inspections.php (Task 2) และ tools/verify_receiving.php:
// fixture ผ่านฟังก์ชันจริงทั้งหมด (vendorCreate/createContract/committeeCreate/createInspection/
// addInspectionItem/recordInspectionSignoff), วัสดุทดสอบสร้างตรงด้วย SQL (ไม่ผ่าน materialCreate()
// เหมือน verify_receiving.php) เพื่อไม่กระทบ qty_on_hand ของวัสดุจริงในฐาน dev, ลบข้อมูลทดสอบ
// ทั้งก่อนและหลัง รวมทุกตารางที่ auto-registration แตะจริง
//
// Run: /c/xampp/php/php.exe tools/verify_inspections_finalize.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/contract/inspections.php';
require_once __DIR__ . '/../src/modules/contract/inspections_finalize.php';
require_once __DIR__ . '/../src/modules/contract/contracts.php';
require_once __DIR__ . '/../src/modules/procurement/vendors.php';
require_once __DIR__ . '/../src/modules/procurement/committees.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const USER_PREFIX      = '__inspftest_';
const VENDOR_PREFIX     = '__inspftest_';
const CONTRACT_PREFIX   = '__inspftest_';
const COMMITTEE_PREFIX  = '__inspftest_';
const MATERIAL_PREFIX   = '__inspftest_';
const ASSET_NAME_PREFIX = '__inspftest_';

/**
 * ลบข้อมูลทดสอบทั้งหมด เรียกทั้งก่อนเริ่มและตอนจบ — ต้องเรียงลำดับตาม FK เสมอ:
 *   1. assets ที่ auto-register สร้าง (ไม่มี FK ผูกกับ inspection_item_id จึงลบเมื่อไหร่ก็ได้
 *      แต่ทำก่อนเพื่อความชัดเจน) — จับคู่ด้วย name LIKE prefix
 *   2. stock_ledger / material_lots ของวัสดุทดสอบ (จับคู่ด้วย material_id)
 *   3. stock_receipts ที่เกี่ยวข้อง (ลบแล้ว stock_receipt_items หายตาม ON DELETE CASCADE)
 *   4. inspections ที่ผูกกับคณะกรรมการทดสอบ (CASCADE ลบ inspection_items/
 *      inspection_committee_signoffs อัตโนมัติ) — ต้องทำก่อนข้อ 5 (materials) เพราะ
 *      fk_inspection_item_material เป็น ON DELETE RESTRICT
 *   5. materials ทดสอบ (ตอนนี้ไม่มี inspection_items เหลืออ้างอิงแล้ว ลบได้)
 *   6. contract_milestones แล้ว contracts (fixture)
 *   7. committees (fixture) — CASCADE ลบ committee_members อัตโนมัติ (ต้องทำหลังข้อ 4 เพราะ
 *      fk_inspection_committee เป็น ON DELETE RESTRICT)
 *   8. vendors (fixture)
 *   9. users ทดสอบ
 */
function cleanupFinalizeTestData(PDO $pdo): void {
    // 1. assets ที่ auto-register สร้าง
    $pdo->prepare("DELETE FROM `assets` WHERE name LIKE ?")->execute([ASSET_NAME_PREFIX . '%']);

    // วัสดุทดสอบ (ทั้ง active และที่ถูก soft-delete ไปแล้วในข้อ 8)
    $matStmt = $pdo->prepare("SELECT id FROM `materials` WHERE code LIKE ?");
    $matStmt->execute([MATERIAL_PREFIX . '%']);
    $matIds = $matStmt->fetchAll(PDO::FETCH_COLUMN);

    if ($matIds) {
        $in = implode(',', array_fill(0, count($matIds), '?'));

        // 2. stock_ledger / material_lots
        $pdo->prepare("DELETE FROM `stock_ledger` WHERE material_id IN ({$in})")->execute($matIds);
        $pdo->prepare("DELETE FROM `material_lots` WHERE material_id IN ({$in})")->execute($matIds);

        // 3. stock_receipts ที่เกี่ยวข้อง (พา stock_receipt_items ไปด้วยผ่าน ON DELETE CASCADE)
        $rcStmt = $pdo->prepare("SELECT DISTINCT receipt_id FROM `stock_receipt_items` WHERE material_id IN ({$in})");
        $rcStmt->execute($matIds);
        $receiptIds = $rcStmt->fetchAll(PDO::FETCH_COLUMN);
        if ($receiptIds) {
            $inR = implode(',', array_fill(0, count($receiptIds), '?'));
            $pdo->prepare("DELETE FROM `stock_receipts` WHERE id IN ({$inR})")->execute($receiptIds);
        }
    }

    // 4. inspections ที่ผูกกับคณะกรรมการทดสอบ
    $cStmt = $pdo->prepare("SELECT id FROM `committees` WHERE purpose LIKE ?");
    $cStmt->execute([COMMITTEE_PREFIX . '%']);
    $committeeIds = $cStmt->fetchAll(PDO::FETCH_COLUMN);
    if ($committeeIds) {
        $inC = implode(',', array_fill(0, count($committeeIds), '?'));
        $pdo->prepare("DELETE FROM `inspections` WHERE committee_id IN ({$inC})")->execute($committeeIds);
    }

    // 5. materials ทดสอบ
    if ($matIds) {
        $in = implode(',', array_fill(0, count($matIds), '?'));
        $pdo->prepare("DELETE FROM `materials` WHERE id IN ({$in})")->execute($matIds);
    }

    // 6. contracts fixture
    $stmt = $pdo->prepare("SELECT id FROM `contracts` WHERE title LIKE ?");
    $stmt->execute([CONTRACT_PREFIX . '%']);
    $contractIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if ($contractIds) {
        $inCo = implode(',', array_fill(0, count($contractIds), '?'));
        $pdo->prepare("DELETE FROM `contract_milestones` WHERE contract_id IN ({$inCo})")->execute($contractIds);
        $pdo->prepare("DELETE FROM `contracts` WHERE id IN ({$inCo})")->execute($contractIds);
    }

    // 7. committees fixture (cascade ลบ committee_members อัตโนมัติ)
    $pdo->prepare("DELETE FROM `committees` WHERE purpose LIKE ?")->execute([COMMITTEE_PREFIX . '%']);

    // 8. vendors fixture
    $pdo->prepare("DELETE FROM `vendors` WHERE vendor_code LIKE ?")->execute([VENDOR_PREFIX . '%']);

    // 9. users ทดสอบ
    $pdo->prepare("DELETE FROM `users` WHERE username LIKE ?")->execute([USER_PREFIX . '%']);
}

/** สร้างผู้ใช้ทดสอบตรง ๆ ด้วย SQL คืน id */
function makeFinalizeTestUser(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare(
        "INSERT INTO `users` (username, password, fullname, position, department, status)
         VALUES (?, ?, ?, ?, ?, 'active')"
    );
    $stmt->execute([
        USER_PREFIX . $suffix,
        password_hash('test1234', PASSWORD_DEFAULT),
        "ผู้ทดสอบปิดตรวจรับ {$suffix}",
        "ตำแหน่งทดสอบ {$suffix}",
        'หน่วยทดสอบ',
    ]);
    return (int)$pdo->lastInsertId();
}

/** สร้างวัสดุทดสอบตรง ๆ ด้วย SQL (ไม่ผ่าน materialCreate() เพื่อไม่พึ่งพาโมดูลอื่นในการตั้งค่าทดสอบ
 *  และไม่กระทบ qty_on_hand ของวัสดุจริงในฐาน dev — เหมือน verify_receiving.php) */
function makeFinalizeTestMaterial(PDO $pdo, string $suffix): int {
    $stmt = $pdo->prepare("INSERT INTO `materials` (code, name) VALUES (?, ?)");
    $stmt->execute([MATERIAL_PREFIX . $suffix, "วัสดุทดสอบตรวจรับ {$suffix}"]);
    return (int)$pdo->lastInsertId();
}

function docCounterValue(PDO $pdo, int $fyId, string $code): int {
    $stmt = $pdo->prepare("SELECT current_no FROM `doc_counters` WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$fyId, $code]);
    $v = $stmt->fetchColumn();
    return $v === false ? 0 : (int)$v;
}

function tableCountByMaterial(PDO $pdo, string $table, int $materialId): int {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE material_id = ?");
    $stmt->execute([$materialId]);
    return (int)$stmt->fetchColumn();
}

function globalCount(PDO $pdo, string $table): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupFinalizeTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $today = date('Y-m-d');
    $docNoPattern = '/^ตร\.\d{3}\/\d{4}$/u';

    // ---- ผู้ใช้ทดสอบ 2 คน เป็นกรรมการของคณะกรรมการทดสอบ ----
    $userA = makeFinalizeTestUser($pdo, 'a');
    $userB = makeFinalizeTestUser($pdo, 'b');
    check('setup: สร้างผู้ใช้ทดสอบ 2 คนสำเร็จ', $userA > 0 && $userB > 0);

    // ---- คณะกรรมการทดสอบ (active, สมาชิก 2 คน) ----
    $committeeId = committeeCreate(
        [
            'committee_type' => 'คณะกรรมการตรวจรับพัสดุ',
            'purpose'        => COMMITTEE_PREFIX . 'ตรวจรับ finalize',
            'appointed_date' => $today,
            'fiscal_year_id' => $fyId,
        ],
        [
            ['user_id' => $userA, 'role_in_committee' => 'ประธานกรรมการ'],
            ['user_id' => $userB, 'role_in_committee' => 'กรรมการ'],
        ],
        $userA
    );
    check('setup: สร้างคณะกรรมการทดสอบสำเร็จ', $committeeId > 0);

    // ---- ผู้ขาย + สัญญา fixture (ใช้ผูก contract_id ตอนลงทะเบียนครุภัณฑ์ข้อ 2) ----
    $vendorId = vendorCreate(
        ['vendor_code' => VENDOR_PREFIX . 'V001', 'name' => VENDOR_PREFIX . 'ผู้ขายทดสอบ'],
        $userA
    );
    check('setup: สร้างผู้ขาย fixture สำเร็จ', $vendorId > 0);

    $contractId = createContract(
        [
            'vendor_id'      => $vendorId,
            'contract_type'  => 'ซื้อขาย',
            'title'          => CONTRACT_PREFIX . 'สัญญาทดสอบ finalize',
            'amount'         => '100000',
            'deadline_date'  => $today,
            'fiscal_year_id' => $fyId,
        ],
        [['percent' => '100', 'due_date' => $today]],
        $userA
    );
    check('setup: สร้างสัญญา fixture สำเร็จ', $contractId > 0);

    // ---- วัสดุทดสอบ (สร้างตรงด้วย SQL ไม่กระทบวัสดุจริงในฐาน dev) ----
    $mat1 = makeFinalizeTestMaterial($pdo, 'mat1');  // ข้อ 1
    $mat3 = makeFinalizeTestMaterial($pdo, 'mat3');  // ข้อ 3 (ผสม)
    $mat4 = makeFinalizeTestMaterial($pdo, 'mat4');  // ข้อ 4 (ไม่ผ่าน)
    $mat5 = makeFinalizeTestMaterial($pdo, 'mat5');  // ข้อ 5 (องค์ประชุมไม่ครบ)
    $mat8a = makeFinalizeTestMaterial($pdo, 'mat8a'); // ข้อ 8 (รายการแรก "สำเร็จ" กลางทาง)
    $mat8b = makeFinalizeTestMaterial($pdo, 'mat8b'); // ข้อ 8 (รายการที่ทำให้ล้มกลางทาง)
    check(
        'setup: สร้างวัสดุทดสอบครบทุกตัวสำเร็จ',
        $mat1 > 0 && $mat3 > 0 && $mat4 > 0 && $mat5 > 0 && $mat8a > 0 && $mat8b > 0
    );

    // ---- หมวดครุภัณฑ์จริงในฐาน dev ที่มี default_salvage_rate ไม่เป็นศูนย์ (ให้การคำนวณมีความหมาย) ----
    $categoryRow = $pdo->query(
        "SELECT id, code, default_life_years, default_salvage_rate FROM `asset_categories` ORDER BY default_salvage_rate DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    check('setup: มีหมวดครุภัณฑ์อยู่จริงในฐาน dev', $categoryRow !== false);
    $catId = (int)$categoryRow['id'];
    $catCode = $categoryRow['code'];
    $catLifeYears = (int)$categoryRow['default_life_years'];
    $catSalvageRate = $categoryRow['default_salvage_rate'];

    echo "    -> userA={$userA} userB={$userB} committeeId={$committeeId} contractId={$contractId}"
        . " catId={$catId}({$catCode}) catSalvageRate={$catSalvageRate}\n";

    // =================================================================
    // ข้อ 1: material 1 รายการ + ลงนามรับครบทุกคน + finalize สำเร็จ
    // =================================================================
    $insp1Id = createInspection(
        ['committee_id' => $committeeId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    $item1Id = addInspectionItem(
        $insp1Id,
        ['target_type' => 'material', 'material_id' => $mat1, 'qty' => '12', 'unit_cost' => '25.5', 'note' => 'บันทึกข้อ1'],
        $userA
    );
    recordInspectionSignoff($insp1Id, $userA, 'accept');
    recordInspectionSignoff($insp1Id, $userB, 'accept');

    $rcCountBefore1 = tableCountByMaterial($pdo, 'stock_receipt_items', $mat1);
    $lotCountBefore1 = tableCountByMaterial($pdo, 'material_lots', $mat1);
    $ledgerCountBefore1 = tableCountByMaterial($pdo, 'stock_ledger', $mat1);

    $out1 = finalizeInspection($insp1Id, $userA);
    check('1. finalizeInspection คืน result = ผ่าน', $out1['result'] === 'ผ่าน');
    check('1. finalizeInspection คืน doc_no ขึ้นต้นด้วย ตร.', preg_match($docNoPattern, $out1['doc_no']) === 1);

    $insp1Row = $pdo->query("SELECT * FROM `inspections` WHERE id = {$insp1Id}")->fetch(PDO::FETCH_ASSOC);
    check("1. inspections.status = 'finalized'", $insp1Row['status'] === 'finalized');
    check("1. inspections.result = 'ผ่าน'", $insp1Row['result'] === 'ผ่าน');
    check('1. inspections.doc_no ขึ้นต้นด้วย ตร.', preg_match($docNoPattern, $insp1Row['doc_no']) === 1);
    check('1. inspections.finalized_at ไม่เป็น NULL', $insp1Row['finalized_at'] !== null);

    $item1Row = $pdo->query("SELECT * FROM `inspection_items` WHERE id = {$item1Id}")->fetch(PDO::FETCH_ASSOC);
    check('1. inspection_items.target_id ถูกเติมแล้ว', $item1Row['target_id'] !== null);
    check('1. inspection_items.registered_at ถูกเติมแล้ว', $item1Row['registered_at'] !== null);

    $rcCountAfter1 = tableCountByMaterial($pdo, 'stock_receipt_items', $mat1);
    check('1. stock_receipt_items ของวัสดุนี้ +1', $rcCountAfter1 === $rcCountBefore1 + 1);

    $newReceiptRow = $pdo->query(
        "SELECT sr.note FROM `stock_receipts` sr
         JOIN `stock_receipt_items` sri ON sri.receipt_id = sr.id
         WHERE sri.material_id = {$mat1} ORDER BY sr.id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    check(
        "1. stock_receipts.note มีคำว่า 'ลงทะเบียนอัตโนมัติจากการตรวจรับ'",
        $newReceiptRow !== false && strpos($newReceiptRow['note'], 'ลงทะเบียนอัตโนมัติจากการตรวจรับ') !== false
    );

    $lotCountAfter1 = tableCountByMaterial($pdo, 'material_lots', $mat1);
    check('1. material_lots ของวัสดุนี้ +1', $lotCountAfter1 === $lotCountBefore1 + 1);

    $lotRow1 = $pdo->query(
        "SELECT qty_remaining FROM `material_lots` WHERE material_id = {$mat1} ORDER BY id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    check('1. material_lots.qty_remaining เท่ากับ qty ที่ระบุ (12.000)', bccomp($lotRow1['qty_remaining'], '12.000', 3) === 0);

    $matRow1 = $pdo->query("SELECT qty_on_hand FROM `materials` WHERE id = {$mat1}")->fetch(PDO::FETCH_ASSOC);
    check('1. materials.qty_on_hand เพิ่มขึ้นตรงตามจำนวน (12.000)', bccomp($matRow1['qty_on_hand'], '12.000', 3) === 0);

    $ledgerCountAfter1 = tableCountByMaterial($pdo, 'stock_ledger', $mat1);
    check('1. stock_ledger ของวัสดุนี้ +1', $ledgerCountAfter1 === $ledgerCountBefore1 + 1);

    $ledgerRow1 = $pdo->query(
        "SELECT txn_type, ref_type FROM `stock_ledger` WHERE material_id = {$mat1} ORDER BY id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    check("1. stock_ledger.txn_type = 'receive'", $ledgerRow1['txn_type'] === 'receive');
    check("1. stock_ledger.ref_type = 'stock_receipt'", $ledgerRow1['ref_type'] === 'stock_receipt');

    // =================================================================
    // ข้อ 2: asset 1 รายการ + ลงนามรับครบทุกคน + finalize สำเร็จ
    // =================================================================
    $insp2Id = createInspection(
        ['committee_id' => $committeeId, 'contract_id' => $contractId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    $item2Id = addInspectionItem(
        $insp2Id,
        [
            'target_type' => 'asset',
            'asset_name' => ASSET_NAME_PREFIX . 'ครุภัณฑ์ทดสอบข้อ2',
            'asset_category_id' => $catId,
            'qty' => '2',
            'unit_cost' => '15000',
            'note' => 'บันทึกข้อ2',
        ],
        $userA
    );
    recordInspectionSignoff($insp2Id, $userA, 'accept');
    recordInspectionSignoff($insp2Id, $userB, 'accept');

    $assetCountBefore2 = globalCount($pdo, 'assets');

    $out2 = finalizeInspection($insp2Id, $userA);
    check('2. finalizeInspection คืน result = ผ่าน', $out2['result'] === 'ผ่าน');

    $assetCountAfter2 = globalCount($pdo, 'assets');
    check('2. assets +1', $assetCountAfter2 === $assetCountBefore2 + 1);

    $item2Row = $pdo->query("SELECT * FROM `inspection_items` WHERE id = {$item2Id}")->fetch(PDO::FETCH_ASSOC);
    check('2. inspection_items.target_id ถูกเติมแล้ว', $item2Row['target_id'] !== null);
    $assetId2 = (int)$item2Row['target_id'];

    $assetRow2 = $pdo->query("SELECT * FROM `assets` WHERE id = {$assetId2}")->fetch(PDO::FETCH_ASSOC);
    check('2. assets.name ตรงกับที่ระบุ', $assetRow2['name'] === ASSET_NAME_PREFIX . 'ครุภัณฑ์ทดสอบข้อ2');
    check('2. assets.category ตรงกับหมวดครุภัณฑ์ที่ใช้', $assetRow2['category'] === $catCode);
    check('2. assets.category_id ตรงกับหมวดครุภัณฑ์ที่ใช้', (int)$assetRow2['category_id'] === $catId);

    $expectedPrice2 = bcmul('15000', '2', 2); // unit_cost x qty
    check('2. assets.price = unit_cost x qty เป๊ะ', bccomp($assetRow2['price'], $expectedPrice2, 2) === 0);
    check("2. assets.status = 'ใช้งานได้'", $assetRow2['status'] === 'ใช้งานได้');
    check('2. assets.asset_code เป็น NULL', $assetRow2['asset_code'] === null);
    check('2. assets.contract_id ผูกถูกต้อง', (int)$assetRow2['contract_id'] === $contractId);
    check('2. assets.inspection_item_id ผูกถูกต้อง', (int)$assetRow2['inspection_item_id'] === $item2Id);
    check('2. assets.life_years ตรงกับค่าเริ่มต้นของหมวดครุภัณฑ์', (int)$assetRow2['life_years'] === $catLifeYears);

    $expectedSalvage2 = bcdiv(bcmul($expectedPrice2, (string)$catSalvageRate, 4), '100', 2);
    check('2. assets.salvage_value ตรงกับค่าเริ่มต้นของหมวดครุภัณฑ์ (คำนวณด้วยมือ)', bccomp($assetRow2['salvage_value'], $expectedSalvage2, 2) === 0);

    check('2. inspection_items.target_id ตรงกับ assets.id ที่สร้างใหม่', $assetId2 === (int)$item2Row['target_id']);

    // =================================================================
    // ข้อ 3: ผสม material 1 รายการ + asset 1 รายการในใบเดียวกัน finalize
    // =================================================================
    $insp3Id = createInspection(
        ['committee_id' => $committeeId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    $item3MatId = addInspectionItem(
        $insp3Id,
        ['target_type' => 'material', 'material_id' => $mat3, 'qty' => '4', 'unit_cost' => '8'],
        $userA
    );
    $item3AssetId = addInspectionItem(
        $insp3Id,
        [
            'target_type' => 'asset',
            'asset_name' => ASSET_NAME_PREFIX . 'ครุภัณฑ์ทดสอบข้อ3',
            'asset_category_id' => $catId,
            'qty' => '1',
            'unit_cost' => '5000',
        ],
        $userA
    );
    recordInspectionSignoff($insp3Id, $userA, 'accept');
    recordInspectionSignoff($insp3Id, $userB, 'accept');

    $assetCountBefore3 = globalCount($pdo, 'assets');
    $rcCountBefore3 = tableCountByMaterial($pdo, 'stock_receipt_items', $mat3);

    $out3 = finalizeInspection($insp3Id, $userA);
    check('3. finalizeInspection คืน result = ผ่าน', $out3['result'] === 'ผ่าน');

    $item3MatRow = $pdo->query("SELECT * FROM `inspection_items` WHERE id = {$item3MatId}")->fetch(PDO::FETCH_ASSOC);
    $item3AssetRow = $pdo->query("SELECT * FROM `inspection_items` WHERE id = {$item3AssetId}")->fetch(PDO::FETCH_ASSOC);
    check('3. รายการ material ลงทะเบียนสำเร็จ (target_id/registered_at ถูกเติม)',
        $item3MatRow['target_id'] !== null && $item3MatRow['registered_at'] !== null);
    check('3. รายการ asset ลงทะเบียนสำเร็จ (target_id/registered_at ถูกเติม)',
        $item3AssetRow['target_id'] !== null && $item3AssetRow['registered_at'] !== null);

    $assetCountAfter3 = globalCount($pdo, 'assets');
    $rcCountAfter3 = tableCountByMaterial($pdo, 'stock_receipt_items', $mat3);
    check('3. assets +1 พร้อมกับ material', $assetCountAfter3 === $assetCountBefore3 + 1);
    check('3. stock_receipt_items ของวัสดุนี้ +1 พร้อมกับ asset', $rcCountAfter3 === $rcCountBefore3 + 1);

    // =================================================================
    // ข้อ 4: มีกรรมการ reject อย่างน้อยหนึ่งคน ลงนามครบองค์ประชุม + finalize
    // =================================================================
    $insp4Id = createInspection(
        ['committee_id' => $committeeId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    $item4Id = addInspectionItem(
        $insp4Id,
        ['target_type' => 'material', 'material_id' => $mat4, 'qty' => '6', 'unit_cost' => '9'],
        $userA
    );
    recordInspectionSignoff($insp4Id, $userA, 'reject', 'ของไม่ตรงสเปก');
    recordInspectionSignoff($insp4Id, $userB, 'accept');

    $assetsBefore4 = globalCount($pdo, 'assets');
    $receiptsBefore4 = globalCount($pdo, 'stock_receipts');
    $lotsBefore4 = globalCount($pdo, 'material_lots');
    $ledgerBefore4 = globalCount($pdo, 'stock_ledger');

    $out4 = finalizeInspection($insp4Id, $userA);
    check('4. finalizeInspection คืน result = ไม่ผ่าน', $out4['result'] === 'ไม่ผ่าน');
    check('4. finalizeInspection คืน doc_no ถูกจ่ายจริง (ขึ้นต้นด้วย ตร.)', preg_match($docNoPattern, $out4['doc_no']) === 1);

    $insp4Row = $pdo->query("SELECT * FROM `inspections` WHERE id = {$insp4Id}")->fetch(PDO::FETCH_ASSOC);
    check("4. inspections.status = 'finalized'", $insp4Row['status'] === 'finalized');
    check("4. inspections.result = 'ไม่ผ่าน'", $insp4Row['result'] === 'ไม่ผ่าน');

    check('4. assets ไม่มีแถวใหม่เลย', globalCount($pdo, 'assets') === $assetsBefore4);
    check('4. stock_receipts ไม่มีแถวใหม่เลย', globalCount($pdo, 'stock_receipts') === $receiptsBefore4);
    check('4. material_lots ไม่มีแถวใหม่เลย', globalCount($pdo, 'material_lots') === $lotsBefore4);
    check('4. stock_ledger ไม่มีแถวใหม่เลย', globalCount($pdo, 'stock_ledger') === $ledgerBefore4);

    $item4Row = $pdo->query("SELECT * FROM `inspection_items` WHERE id = {$item4Id}")->fetch(PDO::FETCH_ASSOC);
    check('4. inspection_items.target_id ยังเป็น NULL', $item4Row['target_id'] === null);
    check('4. inspection_items.registered_at ยังเป็น NULL', $item4Row['registered_at'] === null);

    // =================================================================
    // ข้อ 5: finalize ก่อนกรรมการลงนามครบ (ลงนามแค่บางคน) -> InvalidArgumentException
    // =================================================================
    $insp5Id = createInspection(
        ['committee_id' => $committeeId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    addInspectionItem(
        $insp5Id,
        ['target_type' => 'material', 'material_id' => $mat5, 'qty' => '1', 'unit_cost' => '1'],
        $userA
    );
    recordInspectionSignoff($insp5Id, $userA, 'accept'); // เหลือ userB ยังไม่ลงนาม

    $docCounterBefore5 = docCounterValue($pdo, $fyId, 'recv');
    $threw5 = false;
    try {
        finalizeInspection($insp5Id, $userA);
    } catch (InvalidArgumentException $e) {
        $threw5 = true;
    }
    check('5. finalize ก่อนองค์ประชุมครบ ถูกปฏิเสธด้วย InvalidArgumentException', $threw5);

    $docCounterAfter5 = docCounterValue($pdo, $fyId, 'recv');
    check('5. doc_counters(recv) ไม่ขยับ', $docCounterAfter5 === $docCounterBefore5);

    $insp5Row = $pdo->query("SELECT status FROM `inspections` WHERE id = {$insp5Id}")->fetch(PDO::FETCH_ASSOC);
    check("5. inspections.status ยังเป็น 'draft'", $insp5Row['status'] === 'draft');

    // =================================================================
    // ข้อ 6: finalize ใบที่ไม่มีรายการเลย (ลงนามครบแต่ไม่มีรายการ) -> InvalidArgumentException
    // =================================================================
    $insp6Id = createInspection(
        ['committee_id' => $committeeId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    recordInspectionSignoff($insp6Id, $userA, 'accept');
    recordInspectionSignoff($insp6Id, $userB, 'accept');

    $docCounterBefore6 = docCounterValue($pdo, $fyId, 'recv');
    $threw6 = false;
    try {
        finalizeInspection($insp6Id, $userA);
    } catch (InvalidArgumentException $e) {
        $threw6 = true;
    }
    check('6. finalize ใบที่ไม่มีรายการเลย ถูกปฏิเสธด้วย InvalidArgumentException', $threw6);

    $docCounterAfter6 = docCounterValue($pdo, $fyId, 'recv');
    check('6. doc_counters(recv) ไม่ขยับ', $docCounterAfter6 === $docCounterBefore6);

    $insp6Row = $pdo->query("SELECT status FROM `inspections` WHERE id = {$insp6Id}")->fetch(PDO::FETCH_ASSOC);
    check("6. inspections.status ยังเป็น 'draft'", $insp6Row['status'] === 'draft');

    // =================================================================
    // ข้อ 7: idempotency — เรียก finalizeInspection() ซ้ำกับใบข้อ 1 ที่ finalize สำเร็จไปแล้ว
    // =================================================================
    $assetsBefore7 = globalCount($pdo, 'assets');
    $receiptsBefore7 = globalCount($pdo, 'stock_receipts');
    $lotsBefore7 = globalCount($pdo, 'material_lots');

    $threw7 = false;
    $exClass7 = '';
    try {
        finalizeInspection($insp1Id, $userA);
    } catch (RuntimeException $e) {
        $threw7 = true;
        $exClass7 = get_class($e);
    }
    check('7. เรียกซ้ำครั้งที่สอง throw RuntimeException ทันที', $threw7);
    check('7. exception เป็น RuntimeException เป๊ะ (ไม่ใช่ subclass อื่นที่ไม่คาดคิด)', $exClass7 === 'RuntimeException');

    check('7. assets ไม่มีแถวซ้ำเลย', globalCount($pdo, 'assets') === $assetsBefore7);
    check('7. stock_receipts ไม่มีแถวซ้ำเลย', globalCount($pdo, 'stock_receipts') === $receiptsBefore7);
    check('7. material_lots ไม่มีแถวซ้ำเลย', globalCount($pdo, 'material_lots') === $lotsBefore7);

    // =================================================================
    // ข้อ 8: zero-trace บนความล้มเหลวกลางทางของ auto-registration
    // =================================================================
    $insp8Id = createInspection(
        ['committee_id' => $committeeId, 'inspection_date' => $today, 'fiscal_year_id' => $fyId],
        $userA
    );
    $item8aId = addInspectionItem(
        $insp8Id,
        ['target_type' => 'material', 'material_id' => $mat8a, 'qty' => '5', 'unit_cost' => '10'],
        $userA
    );
    $item8bId = addInspectionItem(
        $insp8Id,
        ['target_type' => 'material', 'material_id' => $mat8b, 'qty' => '3', 'unit_cost' => '20'],
        $userA
    );
    recordInspectionSignoff($insp8Id, $userA, 'accept');
    recordInspectionSignoff($insp8Id, $userB, 'accept');

    // จำลองความไม่สอดคล้องของข้อมูลกลางทาง: soft-delete วัสดุของรายการที่สอง "หลังจาก"
    // addInspectionItem() ผ่านไปแล้ว (hard DELETE ทำไม่ได้จริง เพราะ fk_inspection_item_material
    // เป็น ON DELETE RESTRICT — inspection_items ยังอ้างอิงแถวนี้อยู่) — receiveStock() จะปฏิเสธ
    // รายการนี้ด้วยเหตุผลเดียวกับที่ addInspectionItem()/receiveStock() ปกติปฏิเสธวัสดุที่ถูก
    // soft-delete ไปแล้วเสมอ
    $pdo->prepare("UPDATE `materials` SET deleted_at = NOW() WHERE id = ?")->execute([$mat8b]);

    $docCounterBefore8 = docCounterValue($pdo, $fyId, 'recv');
    $rcCountBefore8a = tableCountByMaterial($pdo, 'stock_receipt_items', $mat8a);
    $lotCountBefore8a = tableCountByMaterial($pdo, 'material_lots', $mat8a);
    $ledgerCountBefore8a = tableCountByMaterial($pdo, 'stock_ledger', $mat8a);
    $assetsBefore8 = globalCount($pdo, 'assets');

    $threw8 = false;
    $exClass8 = '';
    try {
        finalizeInspection($insp8Id, $userA);
    } catch (Throwable $e) {
        $threw8 = true;
        $exClass8 = get_class($e);
    }
    check('8. finalizeInspection โยน exception เมื่อรายการที่สองล้มเหลวกลางลูป', $threw8);
    check('8. exception เป็น InvalidArgumentException (วัสดุถูก soft-delete)', $exClass8 === InvalidArgumentException::class);

    // รายการแรก (mat8a) ที่ "สำเร็จ" ไปแล้วในลูปก่อนรายการสองจะล้ม ต้องไม่เหลือรอยแผลเลย
    check('8. stock_receipt_items ของ mat8a ไม่มีแถวใหม่เหลือค้าง (rollback หมด)',
        tableCountByMaterial($pdo, 'stock_receipt_items', $mat8a) === $rcCountBefore8a);
    check('8. material_lots ของ mat8a ไม่มีแถวใหม่เหลือค้าง (rollback หมด)',
        tableCountByMaterial($pdo, 'material_lots', $mat8a) === $lotCountBefore8a);
    check('8. stock_ledger ของ mat8a ไม่มีแถวใหม่เหลือค้าง (rollback หมด)',
        tableCountByMaterial($pdo, 'stock_ledger', $mat8a) === $ledgerCountBefore8a);
    check('8. assets ไม่มีแถวใหม่เหลือค้างเลย', globalCount($pdo, 'assets') === $assetsBefore8);

    $insp8Row = $pdo->query("SELECT status FROM `inspections` WHERE id = {$insp8Id}")->fetch(PDO::FETCH_ASSOC);
    check("8. inspections.status ยังเป็น 'draft' (ไม่ถูกปิด)", $insp8Row['status'] === 'draft');

    $docCounterAfter8 = docCounterValue($pdo, $fyId, 'recv');
    check('8. doc_counters(recv) ไม่ขยับ (nextDocNo() ถูก rollback ไปด้วย)', $docCounterAfter8 === $docCounterBefore8);

    $item8aRow = $pdo->query("SELECT target_id, registered_at FROM `inspection_items` WHERE id = {$item8aId}")->fetch(PDO::FETCH_ASSOC);
    check('8. inspection_items (mat8a) target_id ยังเป็น NULL หลัง rollback', $item8aRow['target_id'] === null);
    check('8. inspection_items (mat8a) registered_at ยังเป็น NULL หลัง rollback', $item8aRow['registered_at'] === null);

    $item8bRow = $pdo->query("SELECT target_id, registered_at FROM `inspection_items` WHERE id = {$item8bId}")->fetch(PDO::FETCH_ASSOC);
    check('8. inspection_items (mat8b) target_id ยังเป็น NULL', $item8bRow['target_id'] === null);
    check('8. inspection_items (mat8b) registered_at ยังเป็น NULL', $item8bRow['registered_at'] === null);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupFinalizeTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริงทุกตารางที่แผนนี้แตะ
    $leftUsers      = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE username LIKE '" . USER_PREFIX . "%'")->fetchColumn();
    $leftCommittees = (int)$pdo->query("SELECT COUNT(*) FROM committees WHERE purpose LIKE '" . COMMITTEE_PREFIX . "%'")->fetchColumn();
    $leftVendors    = (int)$pdo->query("SELECT COUNT(*) FROM vendors WHERE vendor_code LIKE '" . VENDOR_PREFIX . "%'")->fetchColumn();
    $leftContracts  = (int)$pdo->query("SELECT COUNT(*) FROM contracts WHERE title LIKE '" . CONTRACT_PREFIX . "%'")->fetchColumn();
    $leftMaterials  = (int)$pdo->query("SELECT COUNT(*) FROM materials WHERE code LIKE '" . MATERIAL_PREFIX . "%'")->fetchColumn();
    $leftAssets     = (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE name LIKE '" . ASSET_NAME_PREFIX . "%'")->fetchColumn();
    $leftInspections = (int)$pdo->query(
        "SELECT COUNT(*) FROM inspections WHERE committee_id IN (SELECT id FROM committees WHERE purpose LIKE '" . COMMITTEE_PREFIX . "%')"
    )->fetchColumn();
    // material_lots/stock_ledger/stock_receipts ทดสอบทั้งหมดผูกกับวัสดุทดสอบเท่านั้น (ลบไปแล้วข้างบน
    // ถ้า materials ทดสอบเหลือ 0 แถว แปลว่าตารางลูกเหล่านี้ก็ต้องเหลือ 0 แถวไปด้วยเพราะ FK RESTRICT
    // ป้องกันไม่ให้ materials ทดสอบถูกลบถ้ายังมี stock_receipt_items เหลืออยู่ — ตรวจซ้ำตรง ๆ อีกชั้น)
    $leftLots    = (int)$pdo->query("SELECT COUNT(*) FROM material_lots WHERE material_id NOT IN (SELECT id FROM materials)")->fetchColumn();

    echo "cleanup: users ทดสอบเหลือ {$leftUsers} แถว (ต้องเป็น 0)\n";
    echo "cleanup: committees fixture เหลือ {$leftCommittees} แถว (ต้องเป็น 0)\n";
    echo "cleanup: vendors fixture เหลือ {$leftVendors} แถว (ต้องเป็น 0)\n";
    echo "cleanup: contracts fixture เหลือ {$leftContracts} แถว (ต้องเป็น 0)\n";
    echo "cleanup: materials ทดสอบเหลือ {$leftMaterials} แถว (ต้องเป็น 0)\n";
    echo "cleanup: assets ทดสอบเหลือ {$leftAssets} แถว (ต้องเป็น 0)\n";
    echo "cleanup: inspections ทดสอบเหลือ {$leftInspections} แถว (ต้องเป็น 0)\n";
    echo "cleanup: material_lots กำพร้า (ไม่มี material แม่แล้ว) เหลือ {$leftLots} แถว (ต้องเป็น 0)\n";

    if ($leftUsers !== 0 || $leftCommittees !== 0 || $leftVendors !== 0 || $leftContracts !== 0
        || $leftMaterials !== 0 || $leftAssets !== 0 || $leftInspections !== 0 || $leftLots !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
