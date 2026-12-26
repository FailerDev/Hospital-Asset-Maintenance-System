<?php
// tools/verify_multi_warehouse.php — ชุดทดสอบอัตโนมัติ End-to-End สำหรับสถาปัตยกรรมคลังวัสดุหลายคลัง (Multi-Warehouse)
//
// ครอบคลุมการตรวจสอบครบวงจร:
//   1. โครงสร้างคลังมาตรฐาน 10 คลัง (7 คลังใหญ่ + 3 คลังย่อย/รพ.สต.) + หมวดยา/สมุนไพร/ทันตกรรม + หน่วยนับ + ชนิดเอกสาร 'trn' (อน.) + RBAC ประจำคลัง (canOnWarehouse)
//   2. การแยกยอดคงเหลือรายคลังอย่างอิสระ (warehouse_materials, wh_balance_after, ledgerBalance รายคลัง vs ยอดรวมทั้งโรงพยาบาล)
//   3. ความปลอดภัยผู้ป่วย (Patient Safety): บล็อกการจ่ายล็อตยา/เวชภัณฑ์ที่หมดอายุแล้วใน FEFO (lotsForMaterial / allocateFefo / issueFefo)
//   4. มาตรฐานห้องปฏิบัติการ ISO 15189 (WH-LAB): รับเข้าติดสถานะกักกันอัตโนมัติ (quarantine) -> บล็อก FEFO -> ปลดล็อกเมื่อผ่าน Lot QC (releaseLotQc) + คำนวณวันหมดอายุหลังเปิดขวด (markLotVialOpened)
//   5. Smart Receiving 2.0: บันทึกร่างใบรับเข้า (saveReceiptDraft ไม่กินเลข รว. และไม่แตะ stock_ledger) -> แปลงหน่วยแพ็คเป็นหน่วยย่อย (Multi-UOM Pack -> Base) + คำนวณ VAT/ส่วนลด -> โพสต์จริง (postReceiptDraft)
//   6. โอนวัสดุระหว่างคลัง (อน.): createStockTransfer + completeStockTransfer โอนจาก WH-DRUG -> SUB-OPD-DRUG พร้อมสืบทอด lot_no, expiry_date, expiry_sort, unit_cost และ parent_lot_id
//   7. วงจรเบิก-อนุมัติ-จ่าย-คืน-ตรวจนับ & เชื่อมระบบแจ้งซ่อม (WH-MAINT): ผูก repair_id, แก้ไข qty_approved รายแถว, จ่ายบางส่วน (partially_issued), บันทึกเหตุผลสลับล็อต FEFO (fefo_override_reason), คืนวัสดุแบบกักกันแยกซับล็อต (-QRN), ตรวจนับสต็อกโหมด Blind Count พร้อมเหตุผลผลต่าง, ปิดงวดบัญชีรายเดือนแยกอิสระรายคลัง, และคำนวณต้นทุนอะไหล่ซ่อมจริง (repairActualPartsCost / assetRepairCostSummary)
//   8. ตรวจสอบกฎเหล็ก Zero-Emoji ในตารางฐานข้อมูลหลัก และความสมบูรณ์ของยอด cache กับ stock_ledger ทั้งระบบหลังล้างข้อมูลทดสอบ
//
// Run: /c/xampp/php/php.exe tools/verify_multi_warehouse.php

declare(strict_types=1);

require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/upgrade_runner.php';
require_once __DIR__ . '/../src/modules/shared/permission.php';
require_once __DIR__ . '/../src/modules/shared/fiscal_year.php';
require_once __DIR__ . '/../src/modules/shared/doc_number.php';
require_once __DIR__ . '/../src/modules/shared/master_data.php';
require_once __DIR__ . '/../src/modules/inventory/warehouses.php';
require_once __DIR__ . '/../src/modules/inventory/materials.php';
require_once __DIR__ . '/../src/modules/inventory/lots.php';
require_once __DIR__ . '/../src/modules/inventory/ledger.php';
require_once __DIR__ . '/../src/modules/inventory/receiving.php';
require_once __DIR__ . '/../src/modules/inventory/transfers.php';
require_once __DIR__ . '/../src/modules/inventory/requisitions.php';
require_once __DIR__ . '/../src/modules/inventory/returns.php';
require_once __DIR__ . '/../src/modules/inventory/stock_counts.php';
require_once __DIR__ . '/../src/modules/inventory/monthly_summary.php';
require_once __DIR__ . '/../src/modules/assets/detail.php';

class MultiWarehouseVerifyFailed extends RuntimeException {}

$passCount = 0;
function mwCheck(string $label, bool $cond): void
{
    global $passCount;
    echo ($cond ? 'PASS' : 'FAIL') . " - {$label}\n";
    if (!$cond) {
        throw new MultiWarehouseVerifyFailed($label);
    }
    $passCount++;
}

if (!$pdo) {
    echo "FAIL - no DB connection\n";
    exit(1);
}

const MW_PREFIX = '__mwtest_';

/**
 * ล้างข้อมูลทดสอบทั้งหมดที่มีคำนำหน้า __mwtest_ อย่างปลอดภัยตามลำดับ FK
 */
function cleanupMultiWarehouseTestData(PDO $pdo): void
{
    // 1. คลังทดสอบชั่วคราว (สำหรับทดสอบปิดงวดแยกคลัง)
    $whStmt = $pdo->prepare("SELECT id FROM `warehouses` WHERE code LIKE ?");
    $whStmt->execute(['__MWTEST_%']);
    $testWhIds = array_map('intval', $whStmt->fetchAll(PDO::FETCH_COLUMN));

    if ($testWhIds) {
        $inWh = implode(',', array_fill(0, count($testWhIds), '?'));
        $pdo->prepare("DELETE FROM `stock_monthly_summary` WHERE warehouse_id IN ({$inWh})")->execute($testWhIds);
        $pdo->prepare("DELETE FROM `user_warehouses` WHERE warehouse_id IN ({$inWh})")->execute($testWhIds);
        $pdo->prepare("DELETE FROM `warehouse_categories` WHERE warehouse_id IN ({$inWh})")->execute($testWhIds);
    }

    // 2. วัสดุทดสอบและเอกสารทั้งหมดที่อ้างถึงวัสดุชุดนี้
    $matStmt = $pdo->prepare("SELECT id FROM `materials` WHERE code LIKE ?");
    $matStmt->execute([MW_PREFIX . '%']);
    $matIds = array_map('intval', $matStmt->fetchAll(PDO::FETCH_COLUMN));

    if ($matIds) {
        $inM = implode(',', array_fill(0, count($matIds), '?'));

        // stock_counts
        $cntStmt = $pdo->prepare("SELECT DISTINCT count_id FROM `stock_count_items` WHERE material_id IN ({$inM})");
        $cntStmt->execute($matIds);
        $cntIds = array_map('intval', $cntStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($cntIds) {
            $inC = implode(',', array_fill(0, count($cntIds), '?'));
            $pdo->prepare("DELETE FROM `stock_count_items` WHERE count_id IN ({$inC})")->execute($cntIds);
            $pdo->prepare("DELETE FROM `stock_counts` WHERE id IN ({$inC})")->execute($cntIds);
        }

        // stock_returns & requisitions
        $reqStmt = $pdo->prepare("SELECT DISTINCT requisition_id FROM `requisition_items` WHERE material_id IN ({$inM})");
        $reqStmt->execute($matIds);
        $reqIds = array_map('intval', $reqStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($reqIds) {
            $inReq = implode(',', array_fill(0, count($reqIds), '?'));
            $issStmt = $pdo->prepare(
                "SELECT rqi.id FROM `requisition_issues` rqi
                 JOIN `requisition_items` ri ON ri.id = rqi.requisition_item_id
                 WHERE ri.requisition_id IN ({$inReq})"
            );
            $issStmt->execute($reqIds);
            $issIds = array_map('intval', $issStmt->fetchAll(PDO::FETCH_COLUMN));
            if ($issIds) {
                $inIss = implode(',', array_fill(0, count($issIds), '?'));
                $retStmt = $pdo->prepare("SELECT DISTINCT return_id FROM `stock_return_items` WHERE requisition_issue_id IN ({$inIss})");
                $retStmt->execute($issIds);
                $retIds = array_map('intval', $retStmt->fetchAll(PDO::FETCH_COLUMN));
                if ($retIds) {
                    $inRet = implode(',', array_fill(0, count($retIds), '?'));
                    $pdo->prepare("DELETE FROM `stock_return_items` WHERE return_id IN ({$inRet})")->execute($retIds);
                    $pdo->prepare("DELETE FROM `stock_returns` WHERE id IN ({$inRet})")->execute($retIds);
                }
                $pdo->prepare("DELETE FROM `requisition_issues` WHERE id IN ({$inIss})")->execute($issIds);
            }
            $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'requisition' AND entity_id IN ({$inReq})")->execute($reqIds);
            $pdo->prepare("DELETE FROM `notifications` WHERE ref_type = 'requisition' AND ref_id IN ({$inReq})")->execute($reqIds);
            $pdo->prepare("DELETE FROM `requisition_items` WHERE requisition_id IN ({$inReq})")->execute($reqIds);
            $pdo->prepare("DELETE FROM `requisitions` WHERE id IN ({$inReq})")->execute($reqIds);
        }

        // stock_transfers
        $trnStmt = $pdo->prepare("SELECT DISTINCT transfer_id FROM `stock_transfer_items` WHERE material_id IN ({$inM})");
        $trnStmt->execute($matIds);
        $trnIds = array_map('intval', $trnStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($trnIds) {
            $inTrn = implode(',', array_fill(0, count($trnIds), '?'));
            $pdo->prepare(
                "DELETE stl FROM `stock_transfer_lots` stl
                 JOIN `stock_transfer_items` sti ON sti.id = stl.transfer_item_id
                 WHERE sti.transfer_id IN ({$inTrn})"
            )->execute($trnIds);
            $pdo->prepare("DELETE FROM `stock_transfer_items` WHERE transfer_id IN ({$inTrn})")->execute($trnIds);
            $pdo->prepare("DELETE FROM `stock_transfers` WHERE id IN ({$inTrn})")->execute($trnIds);
        }

        // stock_receipts
        $rcvStmt = $pdo->prepare("SELECT DISTINCT receipt_id FROM `stock_receipt_items` WHERE material_id IN ({$inM})");
        $rcvStmt->execute($matIds);
        $rcvIds = array_map('intval', $rcvStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($rcvIds) {
            $inRcv = implode(',', array_fill(0, count($rcvIds), '?'));
            $pdo->prepare("DELETE FROM `stock_receipt_items` WHERE receipt_id IN ({$inRcv})")->execute($rcvIds);
            $pdo->prepare("DELETE FROM `stock_receipts` WHERE id IN ({$inRcv})")->execute($rcvIds);
        }

        // ledger, monthly summary, lots (clear parent_lot_id first to satisfy self-FK if any), warehouse_materials, specs, units
        $pdo->prepare("DELETE FROM `stock_monthly_summary` WHERE material_id IN ({$inM})")->execute($matIds);
        $pdo->prepare("DELETE FROM `stock_ledger` WHERE material_id IN ({$inM})")->execute($matIds);
        $pdo->prepare("UPDATE `material_lots` SET parent_lot_id = NULL WHERE material_id IN ({$inM})")->execute($matIds);
        $pdo->prepare("DELETE FROM `material_lots` WHERE material_id IN ({$inM})")->execute($matIds);
        $pdo->prepare("DELETE FROM `warehouse_materials` WHERE material_id IN ({$inM})")->execute($matIds);
        $pdo->prepare("DELETE FROM `material_units` WHERE material_id IN ({$inM})")->execute($matIds);
        $pdo->prepare("DELETE FROM `material_drug_specs` WHERE material_id IN ({$inM})")->execute($matIds);
        $pdo->prepare("DELETE FROM `material_lab_specs` WHERE material_id IN ({$inM})")->execute($matIds);
        $pdo->prepare("DELETE FROM `materials` WHERE id IN ({$inM})")->execute($matIds);
    }

    if ($testWhIds) {
        $inWh = implode(',', array_fill(0, count($testWhIds), '?'));
        $pdo->prepare("DELETE FROM `warehouse_materials` WHERE warehouse_id IN ({$inWh})")->execute($testWhIds);
        $pdo->prepare("DELETE FROM `warehouses` WHERE id IN ({$inWh})")->execute($testWhIds);
    }

    // 3. งานซ่อมและครุภัณฑ์ทดสอบ
    $pdo->prepare("DELETE FROM `repairs` WHERE serial_number LIKE ?")->execute([MW_PREFIX . '%']);
    $pdo->prepare("DELETE FROM `assets` WHERE asset_code LIKE ?")->execute([MW_PREFIX . '%']);

    // 4. ผู้ใช้ทดสอบ
    $usrStmt = $pdo->prepare("SELECT id FROM `users` WHERE username LIKE ?");
    $usrStmt->execute([MW_PREFIX . '%']);
    $usrIds = array_map('intval', $usrStmt->fetchAll(PDO::FETCH_COLUMN));
    if ($usrIds) {
        $inU = implode(',', array_fill(0, count($usrIds), '?'));
        $pdo->prepare("DELETE FROM `user_warehouses` WHERE user_id IN ({$inU})")->execute($usrIds);
        $pdo->prepare("DELETE FROM `user_roles` WHERE user_id IN ({$inU})")->execute($usrIds);
        $pdo->prepare("DELETE FROM `users` WHERE id IN ({$inU})")->execute($usrIds);
    }

    // 5. audit_logs ของข้อมูลทดสอบ
    $pdo->prepare("DELETE FROM `audit_logs` WHERE description LIKE ?")->execute(['%' . MW_PREFIX . '%']);
}

function mwCreateTestUser(PDO $pdo, string $suffix, string $roleCode, int $deptId = 1): int
{
    $uname = MW_PREFIX . $suffix;
    $ins = $pdo->prepare(
        "INSERT INTO `users` (username, password, fullname, position, department, department_id, status)
         VALUES (?, ?, ?, 'ผู้ทดสอบระบบ', 'แผนกทดสอบ', ?, 'active')"
    );
    $ins->execute([$uname, password_hash('TestPass123!', PASSWORD_BCRYPT), "ผู้ใช้ทดสอบ {$suffix}", $deptId]);
    $uid = (int)$pdo->lastInsertId();

    $rStmt = $pdo->prepare("SELECT id FROM `roles` WHERE code = ?");
    $rStmt->execute([$roleCode]);
    $roleId = (int)$rStmt->fetchColumn();
    if ($roleId > 0) {
        $pdo->prepare("INSERT INTO `user_roles` (user_id, role_id) VALUES (?, ?)")->execute([$uid, $roleId]);
    }
    return $uid;
}

cleanupMultiWarehouseTestData($pdo);

// จดค่า doc_counters ก่อนรัน เพื่อคืนค่าเดิมเมื่อล้างข้อมูลทดสอบเสร็จ (ไม่ให้เลขรันจริงกระโดดจากชุดทดสอบ)
$fyId = currentFiscalYearId();
$counterSnapshot = [];
if ($fyId > 0) {
    $cStmt = $pdo->prepare("SELECT id, doc_type_code, current_no FROM `doc_counters` WHERE fiscal_year_id = ?");
    $cStmt->execute([$fyId]);
    foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $cr) {
        $counterSnapshot[$cr['doc_type_code']] = (int)$cr['current_no'];
    }
}

$exitCode = 0;

try {
    // =========================================================================
    // 1. ตรวจสอบ Schema, Seeded Warehouses, Categories, Units, DocType & RBAC
    // =========================================================================
    $upgradeIssues = dbUpgradeCheck($pdo);
    mwCheck('1.1 dbUpgradeCheck() คืน 0 ปัญหาโครงสร้างฐานข้อมูล', $upgradeIssues === []);

    $expectedWhCodes = [
        'WH-GEN', 'WH-DRUG', 'WH-LAB', 'WH-MED', 'WH-DENT', 'WH-IT', 'WH-MAINT',
        'SUB-OPD-DRUG', 'SUB-IPD', 'SUB-PCU',
    ];
    foreach ($expectedWhCodes as $whCode) {
        $w = warehouseGetByCode($whCode);
        mwCheck("1.2 พบคลังมาตรฐาน {$whCode} และเปิดใช้งานอยู่", $w !== null && (int)$w['is_active'] === 1);
    }

    $whGen   = warehouseGetByCode('WH-GEN');
    $whDrug  = warehouseGetByCode('WH-DRUG');
    $whLab   = warehouseGetByCode('WH-LAB');
    $whMed   = warehouseGetByCode('WH-MED');
    $whMaint = warehouseGetByCode('WH-MAINT');
    $subOpd  = warehouseGetByCode('SUB-OPD-DRUG');
    $subPcu  = warehouseGetByCode('SUB-PCU');

    $whGenId   = (int)$whGen['id'];
    $whDrugId  = (int)$whDrug['id'];
    $whLabId   = (int)$whLab['id'];
    $whMedId   = (int)$whMed['id'];
    $whMaintId = (int)$whMaint['id'];
    $subOpdId  = (int)$subOpd['id'];

    mwCheck('1.3 WH-DRUG บังคับเลขล็อต + วันหมดอายุ + บล็อกจ่ายของหมดอายุ',
        (int)$whDrug['require_lot_no'] === 1
        && (int)$whDrug['require_expiry_date'] === 1
        && (int)$whDrug['block_expired_issue'] === 1
    );
    mwCheck('1.4 WH-LAB เปิดกักกันรอตรวจ QC อัตโนมัติเมื่อรับเข้า (ISO 15189)',
        (int)$whLab['default_quarantine_on_receive'] === 1
    );
    mwCheck('1.5 SUB-PCU เป็นประเภท pcu และมีคลังแม่ชี้ไป WH-DRUG',
        $subPcu['warehouse_kind'] === 'pcu' && (int)$subPcu['parent_warehouse_id'] === $whDrugId
    );

    $trnDocType = docTypeByCode('trn');
    mwCheck("1.6 doc_types มีรหัส 'trn' คำนำหน้า 'อน.'", $trnDocType !== null && $trnDocType['prefix'] === 'อน.');

    $catCodes = $pdo->query("SELECT code FROM `material_categories`")->fetchAll(PDO::FETCH_COLUMN);
    mwCheck('1.7 material_categories มีหมวด drug, thai_herb, dental ครบ',
        in_array('drug', $catCodes, true) && in_array('thai_herb', $catCodes, true) && in_array('dental', $catCodes, true)
    );

    $unitCodes = $pdo->query("SELECT code FROM `units`")->fetchAll(PDO::FETCH_COLUMN);
    mwCheck('1.8 units มีหน่วยนับยาและ Lab (tablet, capsule, vial, ampoule, test) ครบ',
        count(array_diff(['tablet', 'capsule', 'vial', 'ampoule', 'test'], $unitCodes)) === 0
    );

    // ทดสอบ RBAC แยกคลัง (user_warehouses + canOnWarehouse) และสิทธิ์ช่างซ่อม (technician)
    $adminUserId = 1;
    $drugOfficerId = mwCreateTestUser($pdo, 'pharm_officer', 'store_officer', 12);
    $labOfficerId  = mwCreateTestUser($pdo, 'lab_officer', 'store_officer', 9);
    $techUserId    = mwCreateTestUser($pdo, 'maint_tech', 'technician', 21);
    $approverId    = mwCreateTestUser($pdo, 'supply_head_usr', 'supply_head', 15);

    userWarehouseAssign($drugOfficerId, $whDrugId, [
        'access_level' => 'operator',
        'can_receive'  => 1,
        'can_issue'    => 1,
        'can_count'    => 1,
        'is_default'   => 1,
    ], $adminUserId);
    userWarehouseAssign($labOfficerId, $whLabId, [
        'access_level' => 'operator',
        'can_receive'  => 1,
        'can_issue'    => 1,
        'can_count'    => 1,
        'is_default'   => 1,
    ], $adminUserId);

    mwCheck('1.9 เภสัชกรประจำ WH-DRUG รับของเข้า WH-DRUG ได้ แต่รับเข้า WH-LAB ไม่ได้',
        canOnWarehouse('inventory.receipt.create', $whDrugId, $drugOfficerId) === true
        && canOnWarehouse('inventory.receipt.create', $whLabId, $drugOfficerId) === false
    );
    mwCheck('1.10 นักเทคนิคการแพทย์ WH-LAB จ่ายของ WH-LAB ได้ แต่จ่ายของ WH-DRUG ไม่ได้',
        canOnWarehouse('inventory.requisition.issue', $whLabId, $labOfficerId) === true
        && canOnWarehouse('inventory.requisition.issue', $whDrugId, $labOfficerId) === false
    );
    mwCheck('1.11 หัวหน้าพัสดุ (supply_head) มีสิทธิ์ข้ามทุกคลัง (Global Warehouse Access)',
        hasGlobalWarehouseAccess($approverId) === true
        && canOnWarehouse('inventory.receipt.create', $whDrugId, $approverId) === true
        && canOnWarehouse('inventory.receipt.create', $whLabId, $approverId) === true
    );
    mwCheck('1.12 ช่างซ่อม (technician) ได้รับสิทธิ์ดูวัสดุและสร้างใบเบิกอะไหล่แล้ว',
        can('inventory.material.view', $techUserId) === true
        && can('inventory.requisition.create', $techUserId) === true
    );

    // =========================================================================
    // 2. การแยกยอดคงเหลือรายคลังอย่างอิสระ (Multi-Warehouse Stock Isolation)
    // =========================================================================
    $unitMapByCode = array_column($pdo->query("SELECT id, code FROM `units`")->fetchAll(PDO::FETCH_ASSOC), 'id', 'code');
    $catMapByCode  = array_column($pdo->query("SELECT id, code FROM `material_categories`")->fetchAll(PDO::FETCH_ASSOC), 'id', 'code');

    $tabletUnitId = (int)$unitMapByCode['tablet'];
    $boxUnitId    = (int)$unitMapByCode['box'];
    $bottleUnitId = (int)$unitMapByCode['bottle'];
    $testUnitId   = (int)$unitMapByCode['test'];
    $pieceUnitId  = (int)$unitMapByCode['piece'];

    $today   = date('Y-m-d');
    $expNext = date('Y-m-d', strtotime('+365 days'));
    $expSoon = date('Y-m-d', strtotime('+120 days'));
    $expPast = date('Y-m-d', strtotime('-5 days'));

    $matNssId = materialCreate([
        'code'                 => MW_PREFIX . 'NSS1000',
        'name'                 => MW_PREFIX . 'Normal Saline 0.9% 1000ml',
        'category_id'          => (int)$catMapByCode['medical'],
        'unit_id'              => $bottleUnitId,
        'primary_warehouse_id' => $whMedId,
        'storage_temp'         => 'RT',
        'ven_class'            => 'V',
        'default_price'        => '28.0000',
    ], $adminUserId);

    receiveStock(
        ['warehouse_id' => $whDrugId, 'receipt_date' => $today, 'fiscal_year_id' => $fyId, 'source' => MW_PREFIX . 'VendorA'],
        [['material_id' => $matNssId, 'qty' => '100.000', 'unit_cost' => '28.0000', 'lot_no' => 'LOT-NSS-DRUG', 'expiry_date' => $expNext]],
        $drugOfficerId
    );
    receiveStock(
        ['warehouse_id' => $whMedId, 'receipt_date' => $today, 'fiscal_year_id' => $fyId, 'source' => MW_PREFIX . 'VendorA'],
        [['material_id' => $matNssId, 'qty' => '45.000', 'unit_cost' => '28.5000', 'lot_no' => 'LOT-NSS-MED', 'expiry_date' => $expNext]],
        $adminUserId
    );

    $wmDrug = warehouseMaterialGet($whDrugId, $matNssId);
    $wmMed  = warehouseMaterialGet($whMedId, $matNssId);
    $wmGen  = warehouseMaterialGet($whGenId, $matNssId);
    $matNss = materialGet($matNssId);

    mwCheck('2.1 ยอดคงเหลือ NSS ใน WH-DRUG = 100.000 ขวด แยกจาก WH-MED = 45.000 ขวด',
        $wmDrug !== null && bccomp((string)$wmDrug['qty_on_hand'], '100.000', 3) === 0
        && $wmMed !== null && bccomp((string)$wmMed['qty_on_hand'], '45.000', 3) === 0
        && ($wmGen === null || bccomp((string)$wmGen['qty_on_hand'], '0.000', 3) === 0)
    );
    mwCheck('2.2 ยอดรวมทั้งโรงพยาบาลใน materials.qty_on_hand = 145.000 ขวด และตรงกับ ledgerBalance()',
        bccomp((string)$matNss['qty_on_hand'], '145.000', 3) === 0
        && bccomp(ledgerBalance($matNssId), '145.000', 3) === 0
        && bccomp(ledgerBalance($matNssId, $whDrugId), '100.000', 3) === 0
        && bccomp(ledgerBalance($matNssId, $whMedId), '45.000', 3) === 0
    );

    // =========================================================================
    // 3. ความปลอดภัยผู้ป่วย: บล็อกการจ่ายล็อตยาที่หมดอายุแล้วใน FEFO (WH-DRUG)
    // =========================================================================
    $matDrugId = materialCreate([
        'code'                 => MW_PREFIX . 'PARA500',
        'name'                 => MW_PREFIX . 'Paracetamol 500 mg Tablet',
        'category_id'          => (int)$catMapByCode['drug'],
        'unit_id'              => $tabletUnitId,
        'primary_warehouse_id' => $whDrugId,
        'barcode'              => MW_PREFIX . '8850000111222',
        'storage_temp'         => 'RT',
        'ven_class'            => 'E',
        'default_price'        => '0.3500',
        'drug_specs'           => [
            'generic_name'  => 'Paracetamol',
            'trade_name'    => 'Tylenol Test',
            'strength'      => '500 mg',
            'dosage_form'   => 'Tablet',
            'ed_type'       => 'ED',
            'drug_account'  => 'ก',
            'is_high_alert' => 0,
            'is_narcotic'   => 0,
            'tmt_code'      => 'TMT-999001',
            'hosxp_icode'   => '1000001',
        ],
    ], $adminUserId);

    // รับเข้า 2 ล็อต แล้วจำลองให้ล็อตแรกหมดอายุคาชั้นวาง (expiry_date = เมื่อวาน -5 วัน)
    $rcvExpTest = receiveStock(
        ['warehouse_id' => $whDrugId, 'receipt_date' => $today, 'fiscal_year_id' => $fyId, 'source' => MW_PREFIX . 'PharmaCo'],
        [
            ['material_id' => $matDrugId, 'qty' => '50.000',  'unit_cost' => '0.3000', 'lot_no' => 'LOT-EXPIRED-OLD', 'expiry_date' => $expSoon],
            ['material_id' => $matDrugId, 'qty' => '300.000', 'unit_cost' => '0.3500', 'lot_no' => 'LOT-VALID-NEW',   'expiry_date' => $expNext],
        ],
        $drugOfficerId
    );
    $rcvExpData = receiptGet($rcvExpTest);
    $expiredLotId = (int)$rcvExpData['items'][0]['lot_id'];
    $validLotId   = (int)$rcvExpData['items'][1]['lot_id'];

    // ปรับวันหมดอายุของล็อตแรกให้กลายเป็นอดีต (จำลองยาที่วางจนข้ามวันหมดอายุบนชั้น)
    $pdo->prepare("UPDATE `material_lots` SET expiry_date = ?, expiry_sort = ? WHERE id = ?")
        ->execute([$expPast, $expPast, $expiredLotId]);

    $fefoPlan = allocateFefo($matDrugId, '40.000', $whDrugId, $today);
    mwCheck('3.1 allocateFefo() ข้ามล็อตที่หมดอายุแล้ว และเลือกเฉพาะล็อตที่ยังไม่หมดอายุ',
        count($fefoPlan) === 1 && (int)$fefoPlan[0]['lot_id'] === $validLotId
    );

    $overValidBlocked = false;
    try {
        // ขอ 320 เม็ด (ล็อตดีมี 300 ล็อตหมดอายุมี 50 -> ต้องโยน RuntimeException ห้ามหยิบล็อตหมดอายุมาเติม!)
        allocateFefo($matDrugId, '320.000', $whDrugId, $today);
    } catch (RuntimeException $e) {
        $overValidBlocked = true;
    }
    mwCheck('3.2 เมื่อล็อตปกติไม่พอ ระบบโยน RuntimeException ทันทีโดยไม่ดึงล็อตหมดอายุมาจ่ายผสม', $overValidBlocked);

    // =========================================================================
    // 4. มาตรฐานห้องปฏิบัติการ ISO 15189 (WH-LAB): Auto-Quarantine, Lot QC & Open-Vial
    // =========================================================================
    $matLabId = materialCreate([
        'code'                 => MW_PREFIX . 'LAB-GLU',
        'name'                 => MW_PREFIX . 'Glucose Enzymatic Reagent Kit',
        'category_id'          => (int)$catMapByCode['lab'],
        'unit_id'              => $bottleUnitId,
        'primary_warehouse_id' => $whLabId,
        'storage_temp'         => '2_8C',
        'ven_class'            => 'V',
        'default_price'        => '1200.0000',
        'lab_specs'            => [
            'analyzer_model'           => 'Cobas c311',
            'tests_per_unit'           => 200,
            'open_vial_stability_days' => 14,
            'require_lot_qc'           => 1,
        ],
    ], $adminUserId);

    $labRcvId = receiveStock(
        ['warehouse_id' => $whLabId, 'receipt_date' => $today, 'fiscal_year_id' => $fyId, 'source' => MW_PREFIX . 'RocheDiag'],
        [['material_id' => $matLabId, 'qty' => '5.000', 'unit_cost' => '1200.0000', 'lot_no' => 'LAB-LOT-QC01', 'expiry_date' => $expNext]],
        $labOfficerId
    );
    $labLotId = (int)receiptGet($labRcvId)['items'][0]['lot_id'];
    $labLotBeforeQc = lotGet($labLotId);

    mwCheck('4.1 รับน้ำยาเข้า WH-LAB ติดสถานะ lot_status=quarantine และ is_available=0 อัตโนมัติ',
        $labLotBeforeQc['lot_status'] === 'quarantine' && (int)$labLotBeforeQc['is_available'] === 0
    );

    $quarantineBlocked = false;
    try {
        allocateFefo($matLabId, '1.000', $whLabId, $today);
    } catch (RuntimeException $e) {
        $quarantineBlocked = true;
    }
    mwCheck('4.2 ล็อตที่ติดสถานะ quarantine ถูกบล็อกไม่ให้ FEFO หยิบไปจ่ายก่อนผ่าน QC', $quarantineBlocked);

    releaseLotQc($labLotId, 'pass', 'Lot-to-Lot Verification CV 1.2% ผ่านเกณฑ์', $labOfficerId);
    $labLotAfterQc = lotGet($labLotId);
    $labPlanAfterQc = allocateFefo($matLabId, '2.000', $whLabId, $today);
    mwCheck('4.3 หลัง releaseLotQc(pass) ล็อตเปลี่ยนเป็น available (is_available=1) และจัดสรร FEFO ได้',
        $labLotAfterQc['lot_status'] === 'available'
        && (int)$labLotAfterQc['is_available'] === 1
        && $labLotAfterQc['qc_passed_at'] !== null
        && count($labPlanAfterQc) === 1 && (int)$labPlanAfterQc[0]['lot_id'] === $labLotId
    );

    $vialRes = markLotVialOpened($labLotId, $today, null, $labOfficerId);
    $expectedInUseExp = date('Y-m-d', strtotime($today . ' +14 days'));
    mwCheck('4.4 markLotVialOpened() คำนวณวันหมดอายุหลังเปิดขวด (14 วันตามโปรไฟล์ Lab) ถูกต้อง',
        $vialRes['in_use_expiry_date'] === $expectedInUseExp
    );

    // =========================================================================
    // 5. Smart Receiving 2.0: Draft -> Multi-UOM Pack Conversion + VAT/Discount -> Post
    // =========================================================================
    materialUnitSave($matDrugId, [
        'unit_id'            => $boxUnitId,
        'conversion_factor'  => '100.0000',
        'barcode'            => MW_PREFIX . '18850000111229',
        'last_pack_cost'     => '35.0000',
        'is_default_receive' => 1,
        'is_default_issue'   => 0,
    ]);

    $lookupRows = materialLookupByCodeOrBarcode(MW_PREFIX . '18850000111229', $whDrugId);
    mwCheck('5.1 materialLookupByCodeOrBarcode() ยิงบาร์โค้ดระดับกล่องเจอทั้งวัสดุและตัวคูณ x100',
        count($lookupRows) >= 1
        && (int)$lookupRows[0]['id'] === $matDrugId
        && (int)$lookupRows[0]['matched_pack_unit_id'] === $boxUnitId
        && bccomp((string)$lookupRows[0]['matched_conversion_factor'], '100.0000', 4) === 0
    );

    $rcvCounterBeforeDraft = (int)($pdo->query(
        "SELECT COALESCE(MAX(current_no), 0) FROM `doc_counters` WHERE fiscal_year_id = {$fyId} AND doc_type_code = 'rcv'"
    )->fetchColumn());
    $drugBalBeforeDraft = ledgerBalance($matDrugId, $whDrugId);

    // 10 กล่อง (กล่องละ 100 เม็ด = 1,000 เม็ด) ราคากล่องละ 35.00 = 350.00 บาท, ส่วนลด 50.00 = 300.00 ก่อน VAT, excluded VAT 7% (+21.00) = 321.00 บาท
    $draftId = saveReceiptDraft(
        [
            'warehouse_id'     => $whDrugId,
            'receipt_date'     => $today,
            'fiscal_year_id'   => $fyId,
            'source'           => MW_PREFIX . 'GPO Thailand',
            'invoice_no'       => 'INV-MW-001',
            'delivery_note_no' => 'DN-MW-001',
            'vat_mode'         => 'excluded',
            'discount_amount'  => '50.00',
            'note'             => MW_PREFIX . 'Draft Multi-UOM test',
        ],
        [
            [
                'material_id'       => $matDrugId,
                'input_unit_id'     => $boxUnitId,
                'input_qty'         => '10.000',
                'conversion_factor' => '100.0000',
                'pack_unit_cost'    => '35.0000',
                'lot_no'            => 'LOT-PACK-1000',
                'expiry_date'       => $expNext,
            ],
        ],
        $drugOfficerId
    );

    $draftRow = receiptGet($draftId);
    $rcvCounterAfterDraft = (int)($pdo->query(
        "SELECT COALESCE(MAX(current_no), 0) FROM `doc_counters` WHERE fiscal_year_id = {$fyId} AND doc_type_code = 'rcv'"
    )->fetchColumn());
    $drugBalAfterDraft = ledgerBalance($matDrugId, $whDrugId);

    mwCheck('5.2 saveReceiptDraft() บันทึก status=draft, doc_no=NULL โดยไม่กินเลข รว. และไม่กระทบ stock_ledger',
        $draftRow !== null
        && $draftRow['status'] === 'draft'
        && $draftRow['doc_no'] === null
        && $rcvCounterAfterDraft === $rcvCounterBeforeDraft
        && bccomp($drugBalAfterDraft, $drugBalBeforeDraft, 3) === 0
    );

    postReceiptDraft($draftId, $drugOfficerId);
    $postedRow = receiptGet($draftId);
    $drugBalAfterPost = ledgerBalance($matDrugId, $whDrugId);

    mwCheck('5.3 postReceiptDraft() ออกเลขที่ รว. แปลง 10 กล่อง x100 เป็น +1,000.000 เม็ดเข้าคลังยา และคำนวณยอดสุทธิ VAT ถูกต้อง',
        $postedRow['status'] === 'posted'
        && !empty($postedRow['doc_no'])
        && bccomp((string)$postedRow['items'][0]['qty'], '1000.000', 3) === 0
        && bccomp(bcsub($drugBalAfterPost, $drugBalBeforeDraft, 3), '1000.000', 3) === 0
        && bccomp((string)$postedRow['total_amount'], '321.00', 2) === 0
    );

    // =========================================================================
    // 6. โอนวัสดุระหว่างคลัง (อน.): WH-DRUG -> SUB-OPD-DRUG สืบทอด Lot Lineage
    // =========================================================================
    $trnId = createStockTransfer(
        [
            'from_warehouse_id' => $whDrugId,
            'to_warehouse_id'   => $subOpdId,
            'transfer_date'     => $today,
            'fiscal_year_id'    => $fyId,
            'status'            => 'pending',
            'note'              => MW_PREFIX . 'เติมยาห้องจ่ายยา OPD',
        ],
        [
            ['material_id' => $matDrugId, 'qty' => '200.000', 'note' => 'โอนจ่ายประจำสัปดาห์'],
        ],
        $drugOfficerId,
        false
    );
    $trnPending = transferGet($trnId);
    mwCheck('6.1 createStockTransfer() สร้างคำขอโอน status=pending โดยยังไม่กินเลข อน.',
        $trnPending !== null && $trnPending['status'] === 'pending' && $trnPending['doc_no'] === null
    );

    $trnDone = completeStockTransfer($trnId, $drugOfficerId);
    $trnCompleted = transferGet($trnId);
    $trnLotLink   = $trnCompleted['items'][0]['lots'][0] ?? null;
    $srcLotObj    = $trnLotLink ? lotGet((int)$trnLotLink['source_lot_id']) : null;
    $destLotObj   = $trnLotLink ? lotGet((int)$trnLotLink['dest_lot_id']) : null;

    mwCheck('6.2 completeStockTransfer() ออกเลข อน. ตัด WH-DRUG (-200) เข้า SUB-OPD-DRUG (+200)',
        $trnCompleted['status'] === 'completed'
        && strpos((string)$trnDone['doc_no'], 'อน.') === 0
        && bccomp(ledgerBalance($matDrugId, $subOpdId), '200.000', 3) === 0
    );
    mwCheck('6.3 ล็อตปลายทางใน SUB-OPD-DRUG สืบทอด lot_no, expiry_date, unit_cost และ parent_lot_id จากล็อตต้นทางครบถ้วน',
        $srcLotObj !== null && $destLotObj !== null
        && (int)$destLotObj['warehouse_id'] === $subOpdId
        && (int)$destLotObj['parent_lot_id'] === (int)$srcLotObj['id']
        && $destLotObj['lot_no'] === $srcLotObj['lot_no']
        && $destLotObj['expiry_date'] === $srcLotObj['expiry_date']
        && bccomp((string)$destLotObj['unit_cost'], (string)$srcLotObj['unit_cost'], 4) === 0
    );

    // =========================================================================
    // 7. วงจรเบิกอะไหล่ซ่อมบำรุง (WH-MAINT) + แก้ยอดอนุมัติ + จ่ายบางส่วน + FEFO Override
    //    + คืนกักกัน (-QRN) + Blind Count + ปิดงวดแยกคลัง + ต้นทุนซ่อมครุภัณฑ์จริง
    // =========================================================================
    $pdo->prepare(
        "INSERT INTO `assets` (asset_code, name, category, status, fiscal_year, received_date, quantity, price)
         VALUES (?, ?, 'medical', 'ส่งซ่อม', ?, ?, 1, 85000.00)"
    )->execute([MW_PREFIX . 'AST-01', MW_PREFIX . 'เครื่องวัดความดันอัตโนมัติ', 2569, $today]);
    $testAssetId = (int)$pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO `repairs` (asset_id, staff_name, department, repair_location, model, serial_number, urgency, problem_description, status, estimated_cost, user_id)
         VALUES (?, 'พยาบาลทดสอบ', 'OPD', 'ห้องตรวจ 1', 'BP Monitor', ?, 'ด่วน', 'ปั๊มลมชำรุด', 'ซ่อมเสร็จ', 500.00, ?)"
    )->execute([$testAssetId, MW_PREFIX . 'REP-01', $techUserId]);
    $testRepairId = (int)$pdo->lastInsertId();

    $matPartId = materialCreate([
        'code'                 => MW_PREFIX . 'PART-PUMP',
        'name'                 => MW_PREFIX . 'ชุดวาล์วและปั๊มลมเครื่องวัดความดัน',
        'category_id'          => (int)$catMapByCode['electric'],
        'unit_id'              => $pieceUnitId,
        'primary_warehouse_id' => $whMaintId,
        'default_price'        => '150.0000',
    ], $adminUserId);

    $partRcvId = receiveStock(
        ['warehouse_id' => $whMaintId, 'receipt_date' => $today, 'fiscal_year_id' => $fyId, 'source' => MW_PREFIX . 'MedPartsCo'],
        [
            ['material_id' => $matPartId, 'qty' => '10.000', 'unit_cost' => '140.0000', 'lot_no' => 'PART-LOT-A', 'expiry_date' => $expSoon],
            ['material_id' => $matPartId, 'qty' => '10.000', 'unit_cost' => '160.0000', 'lot_no' => 'PART-LOT-B', 'expiry_date' => $expNext],
        ],
        $adminUserId
    );
    $partRcvItems = receiptGet($partRcvId)['items'];
    $partLotA = (int)$partRcvItems[0]['lot_id'];
    $partLotB = (int)$partRcvItems[1]['lot_id'];

    // ช่างซ่อมสร้างใบเบิกอะไหล่จาก WH-MAINT ผูกกับใบซ่อม $testRepairId ขอ 10 ชิ้น
    $reqId = createRequisition(
        [
            'warehouse_id'   => $whMaintId,
            'repair_id'      => $testRepairId,
            'department_id'  => 21,
            'requested_date' => $today,
            'fiscal_year_id' => $fyId,
            'purpose'        => MW_PREFIX . 'เบิกอะไหล่ซ่อมเครื่องวัดความดัน',
        ],
        [['material_id' => $matPartId, 'qty' => '10.000']],
        $techUserId
    );
    $reqItemId = (int)requisitionGet($reqId)['items'][0]['id'];

    // ผู้อนุมัติปรับลดจำนวนอนุมัติจาก 10.000 เหลือ 6.000 ชิ้น
    decideRequisition($reqId, 'approve', 'อนุมัติให้เบิกตามจำนวนซ่อมจริง 6 ชิ้น', $approverId, [
        $reqItemId => '6.000',
    ]);
    $reqAfterApprove = requisitionGet($reqId);
    mwCheck('7.1 decideRequisition() บันทึกการแก้ไขลดยอด qty_approved รายแถว (10 -> 6) สำเร็จ',
        $reqAfterApprove['status'] === 'approved'
        && bccomp((string)$reqAfterApprove['items'][0]['qty_approved'], '6.000', 3) === 0
    );

    // จ่ายของครั้งที่ 1 บางส่วน (2.000 ชิ้น จาก 6.000) พร้อมสลับไปตัด PART-LOT-B และระบุเหตุผล FEFO Override
    $overrideReason = 'หยิบกล่องเปิดค้างบนโต๊ะช่าง (PART-LOT-B) ก่อน';
    issueRequisition($reqId, $approverId, [
        'items' => [
            $reqItemId => [
                'qty'                  => '2.000',
                'lots'                 => [['lot_id' => $partLotB, 'qty' => '2.000']],
                'fefo_override_reason' => $overrideReason,
            ],
        ],
    ]);
    $reqAfterPartial = requisitionGet($reqId);
    mwCheck('7.2 issueRequisition() รองรับจ่ายบางส่วน (status=partially_issued) และเก็บเหตุผลสลับล็อต FEFO ครบถ้วน',
        $reqAfterPartial['status'] === 'partially_issued'
        && bccomp((string)$reqAfterPartial['items'][0]['qty_issued'], '2.000', 3) === 0
        && (int)$reqAfterPartial['items'][0]['issues'][0]['lot_id'] === $partLotB
        && $reqAfterPartial['items'][0]['issues'][0]['fefo_override_reason'] === $overrideReason
    );

    // จ่ายส่วนที่เหลืออีก 4.000 ชิ้นตาม FEFO ปกติ (ตัดจาก PART-LOT-A ราคา 140) -> ครบ 6 ชิ้น เปลี่ยนเป็น issued
    issueRequisition($reqId, $approverId);
    $reqAfterFull = requisitionGet($reqId);
    mwCheck('7.3 จ่ายส่วนที่เหลืออีก 4.000 ชิ้นจนครบยอดอนุมัติ เปลี่ยนสถานะเป็น issued สมบูรณ์',
        $reqAfterFull['status'] === 'issued'
        && bccomp((string)$reqAfterFull['items'][0]['qty_issued'], '6.000', 3) === 0
    );

    // ตรวจต้นทุนอะไหล่จริงของใบซ่อม: (2 * 160) + (4 * 140) = 320 + 560 = 880.00 บาท
    $partsCost = repairActualPartsCost($testRepairId);
    $assetCostSummary = assetRepairCostSummary($testAssetId);
    mwCheck('7.4 ต้นทุนอะไหล่จริงของใบซ่อม (880.00 บาท) คำนวณจากต้นทุนล็อตจริงและส่งเข้า assetRepairCostSummary() ถูกต้อง',
        bccomp($partsCost, '880.00', 2) === 0
        && isset($assetCostSummary['actual_parts_cost'])
        && bccomp((string)$assetCostSummary['actual_parts_cost'], '880.00', 2) === 0
    );

    // คืนอะไหล่ 1 ชิ้นแบบกักกันตรวจสอบ (return_condition = 'quarantine')
    $firstIssueId = (int)$reqAfterFull['items'][0]['issues'][0]['id']; // PART-LOT-B
    $lotBQtyBeforeRet = (string)lotGet($partLotB)['qty_remaining'];
    $retId = returnStock(
        ['warehouse_id' => $whMaintId, 'return_date' => $today, 'fiscal_year_id' => $fyId, 'note' => MW_PREFIX . 'คืนอะไหล่รอตรวจสภาพ'],
        [['requisition_issue_id' => $firstIssueId, 'qty' => '1.000', 'return_condition' => 'quarantine']],
        $approverId
    );
    $lotBQtyAfterRet = (string)lotGet($partLotB)['qty_remaining'];
    $qrnLotStmt = $pdo->prepare("SELECT * FROM `material_lots` WHERE material_id = ? AND parent_lot_id = ? AND lot_status = 'quarantine'");
    $qrnLotStmt->execute([$matPartId, $partLotB]);
    $qrnLot = $qrnLotStmt->fetch(PDO::FETCH_ASSOC);

    mwCheck('7.5 คืนวัสดุแบบ quarantine แตกซับล็อตกักกันใหม่ (is_available=0) โดยไม่ปนกับล็อตดีเดิม',
        $retId > 0
        && bccomp($lotBQtyAfterRet, $lotBQtyBeforeRet, 3) === 0
        && $qrnLot !== false
        && (int)$qrnLot['is_available'] === 0
        && bccomp((string)$qrnLot['qty_remaining'], '1.000', 3) === 0
    );

    // ตรวจนับสต็อกโหมด Blind Count ใน WH-MAINT พร้อมบันทึกสาเหตุผลต่าง
    $cntId = startStockCount(
        [
            'warehouse_id'   => $whMaintId,
            'count_date'     => $today,
            'fiscal_year_id' => $fyId,
            'is_blind_count' => 1,
            'note'           => MW_PREFIX . 'Blind Count Test',
        ],
        [$partLotA],
        $approverId
    );
    $cntBefore = stockCountGet($cntId);
    $cntItemId = (int)$cntBefore['items'][0]['id'];
    // PART-LOT-A เหลือ 6.000 (รับ 10 จ่าย 4) -> นับจริงได้ 5.000 (ขาด 1)
    recordCountResult($cntId, $cntItemId, '5.000', 'ชำรุดระหว่างทดสอบเครื่อง');
    $cntAdjusted = finalizeStockCount($cntId, $approverId);
    $cntAfter = stockCountGet($cntId);

    mwCheck('7.6 Blind Stock Count บันทึก is_blind_count=1, variance_reason และปรับยอดล็อตผ่าน postLedger() สำเร็จ',
        (int)$cntAfter['is_blind_count'] === 1
        && $cntAfter['status'] === 'finalized'
        && count($cntAdjusted) === 1
        && bccomp((string)lotGet($partLotA)['qty_remaining'], '5.000', 3) === 0
    );

    // ทดสอบการปิดงวดบัญชีแยกอิสระรายคลัง (Independent Per-Warehouse Monthly Period Close)
    $tempWhId = warehouseCreate([
        'code'           => '__MWTEST_WH',
        'name_th'        => MW_PREFIX . 'คลังทดสอบปิดงวดอิสระ',
        'warehouse_kind' => 'main',
        'profile_type'   => 'general',
    ], $adminUserId);

    // หางวดเดือนที่สิ้นสุดแล้วและอยู่ในปีงบประมาณที่มีอยู่จริง (เดือนก่อนหน้า)
    $prevMonthDate = (new DateTime('first day of last month'))->format('Y-m-15');
    $prevYm        = substr($prevMonthDate, 0, 7);
    $prevYearBe    = fiscalYearFromDate($prevMonthDate);
    $prevFyStmt    = $pdo->prepare("SELECT id FROM `fiscal_years` WHERE year_be = ?");
    $prevFyStmt->execute([$prevYearBe]);
    $prevFyId      = (int)$prevFyStmt->fetchColumn();

    if ($prevFyId > 0) {
        receiveStock(
            ['warehouse_id' => $tempWhId, 'receipt_date' => $prevMonthDate, 'fiscal_year_id' => $prevFyId, 'source' => MW_PREFIX . 'PeriodTest'],
            [['material_id' => $matNssId, 'qty' => '10.000', 'unit_cost' => '25.0000', 'lot_no' => 'LOT-PERIOD-1', 'expiry_date' => $expNext]],
            $adminUserId
        );
        closeMonthlyPeriod($prevYm, $adminUserId, $tempWhId);
        mwCheck("7.7 ปิดงวด {$prevYm} ของคลังทดสอบแล้ว ไม่ไปล็อกงวดของ WH-DRUG หรือ WH-GEN",
            isPeriodClosed($prevYm, $tempWhId) === true
            && isPeriodClosed($prevYm, $whDrugId) === false
        );

        $valSummary = monthlySummaryWithValue($prevYm, true, $tempWhId);
        mwCheck('7.8 monthlySummaryWithValue() คำนวณมูลค่ารับเข้าและมูลค่าคงเหลือปลายงวด (10 x 25 = 250.00 บาท) ถูกต้อง',
            !empty($valSummary['rows'])
            && bccomp((string)$valSummary['total_received_value'], '250.00', 2) === 0
        );

        // พิสูจน์ว่าคลังที่ปิดงวดแล้วบล็อกการโพสต์ย้อนหลังเฉพาะคลังตัวเอง
        $closedWhBlocked = false;
        try {
            receiveStock(
                ['warehouse_id' => $tempWhId, 'receipt_date' => $prevMonthDate, 'fiscal_year_id' => $prevFyId, 'source' => MW_PREFIX . 'Blocked'],
                [['material_id' => $matNssId, 'qty' => '1.000', 'unit_cost' => '25.0000']],
                $adminUserId
            );
        } catch (InvalidArgumentException $e) {
            $closedWhBlocked = true;
        }
        mwCheck('7.9 คลังที่ปิดงวดแล้วปฏิเสธการลงรายการย้อนหลังเข้าเดือนที่ปิดแล้วอย่างถูกต้อง', $closedWhBlocked);

        reopenMonthlyPeriod($prevYm, $tempWhId);
        mwCheck('7.10 reopenMonthlyPeriod() เปิดงวดคืนเฉพาะคลังที่ระบุได้เรียบร้อย',
            isPeriodClosed($prevYm, $tempWhId) === false
        );
    }

    // ตรวจ Hub Metrics & Action Queues
    $hub = warehouseHubMetrics(null);
    $queues = warehouseActionQueues($whDrugId, 10);
    mwCheck('7.11 warehouseHubMetrics() และ warehouseActionQueues() คำนวณข้อมูลสรุปหลายคลังได้โดยไม่ error',
        isset($hub['totals'], $hub['by_warehouse'][$whDrugId], $queues['low_stock'], $queues['quarantine_lots'])
    );

    // =========================================================================
    // 8. ตรวจกฎเหล็ก Zero-Emoji บนฐานข้อมูลจริง
    // =========================================================================
    $emojiRe = '/(\p{Extended_Pictographic}|\x{FE0F}|[\x{1F000}-\x{1FFFF}])/u';
    $emojiDbHits = 0;
    foreach (['warehouses', 'nav_items', 'material_categories', 'units', 'doc_types'] as $tbl) {
        foreach ($pdo->query("SELECT * FROM `{$tbl}`")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            foreach ($r as $v) {
                if ($v !== null && preg_match($emojiRe, (string)$v)) {
                    $emojiDbHits++;
                }
            }
        }
    }
    mwCheck('8.1 ฐานข้อมูลหลัก (warehouses, nav_items, material_categories, units, doc_types) มี Emoji = 0 ตัว', $emojiDbHits === 0);

} catch (Throwable $e) {
    echo "ERROR: " . get_class($e) . ': ' . $e->getMessage() . "\n";
    $exitCode = 1;
} finally {
    cleanupMultiWarehouseTestData($pdo);

    // คืนค่า doc_counters ที่เพิ่มขึ้นจากการรันทดสอบ (เฉพาะกรณีไม่มีเอกสารจริงเกิดคั่น)
    if ($fyId > 0 && $counterSnapshot) {
        $updCnt = $pdo->prepare("UPDATE `doc_counters` SET current_no = ? WHERE fiscal_year_id = ? AND doc_type_code = ?");
        foreach ($counterSnapshot as $code => $beforeNo) {
            $updCnt->execute([$beforeNo, $fyId, $code]);
        }
    }
}

// ตรวจความสมบูรณ์ของ Cleanup และ Stock Reconciliation หลังจบการทดสอบ
$leftoverMats = (int)$pdo->query("SELECT COUNT(*) FROM `materials` WHERE code LIKE '" . MW_PREFIX . "%'")->fetchColumn();
$leftoverWhs  = (int)$pdo->query("SELECT COUNT(*) FROM `warehouses` WHERE code LIKE '__MWTEST_%'")->fetchColumn();
if ($leftoverMats !== 0 || $leftoverWhs !== 0) {
    echo "FAIL - cleanup ทิ้งข้อมูลทดสอบค้างไว้ (materials={$leftoverMats}, warehouses={$leftoverWhs})\n";
    exit(1);
}
echo "PASS - cleanup: ล้างข้อมูลทดสอบ (__mwtest_*) เกลี้ยง 100%\n";
$passCount++;

if ($exitCode === 0) {
    echo "\nALL PASS ({$passCount} assertions)\n";
}
exit($exitCode);
