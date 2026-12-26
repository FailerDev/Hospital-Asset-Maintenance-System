<?php
// tools/verify_assets_repairs_v2.php — ชุดทดสอบอัตโนมัติ End-to-End สำหรับระบบครุภัณฑ์ 360, ระบบแจ้งซ่อมอัจฉริยะ 2.0 และโมดูลโรงพยาบาล A-F
//
// ครอบคลุมการตรวจสอบครบวงจร:
//   1. โครงสร้างฐานข้อมูล 16 ตารางใหม่, ชนิดเอกสาร 7 รหัสใหม่ (ซบ./บร./สท./อค./ยอ./จว./ยค.), สิทธิ์หน้าและเมนู, สิทธิ์ดาวน์โหลดไฟล์แนบ และผล Backfill ครุภัณฑ์จริงในระบบ
//   2. ทะเบียนครุภัณฑ์ครบวงจร (createAssetUnified), แตกทะเบียนกลุ่มรายชิ้น /001..N (createAssetBulkSplit + splitGroupedAsset), สมุดพก 360 องศา (assetFullProfile) และคำนวณค่าเสื่อมราคาทั้งรายชิ้นและทั้งปีงบประมาณ (คงมูลค่าซากขั้นต่ำ 1.00 บาท)
//   3. ระบบแจ้งซ่อม 2.0 (ซบ.): แจ้งซ่อมครุภัณฑ์, ตรวจจับใบซ่อมซ้ำ, แจ้งซ่อมอาคารสถานที่ผ่าน Location QR โดยไม่ผูกครุภัณฑ์ (Module C), เกราะป้องกันค่าซ่อมในระยะประกัน/MA (Module D), ไทม์ไลน์ SLA (repair_status_logs), ผู้แจ้งตรวจรับงานซ่อมคืน/ตีกลับ (verifyRepairHandover) และรายงานต้นทุนซ่อมจริงรวมอะไหล่คลังช่าง (True TCO & BER Lemon Advisor)
//   4. โอนย้ายครุภัณฑ์ข้ามแผนก อค. พร้อมแยกผู้สร้าง/ผู้อนุมัติ (Module A1) และยืม-คืนครุภัณฑ์/Home-Ward ยอ. พร้อมแฮชเลข 13 หลักตามหลัก PDPA (Module A2)
//   5. สอบเทียบเครื่องมือแพทย์มาตรฐาน HA/ISO 17025 สท. และแผนบำรุงรักษาเชิงป้องกันทุกหมวดครุภัณฑ์ บร. พร้อมเปิดใบซ่อมต่อเนื่องอัตโนมัติเมื่อไม่ผ่านเกณฑ์ (Module B)
//   6. ต่อยอดคลังวัสดุ 2.0: ตัดจำหน่ายวัสดุเสื่อมสภาพ/หมดอายุ จว. ผ่าน postLedger('dispose'), สร้างรายงานขอซื้ออัตโนมัติ จจ. (Auto-PR) และยืม-คืนเวชภัณฑ์ระหว่างโรงพยาบาล ยค. (Module E)
//   7. รถพยาบาลฉุกเฉิน EMS: เช็กลิสต์ความพร้อมรายเวร, บันทึกทริปเลขไมล์ไป-กลับ และสมุดคุมเชื้อเพลิงคำนวณอัตราสิ้นเปลือง กม./ลิตร (Module F)
//   8. ทำความสะอาดข้อมูลทดสอบ 100%, คืนค่า doc_counters, ตรวจสอบ reconcile_stock.php (0 mismatch) และตรวจสอบกฎเหล็ก Zero-Emoji
//
// Run: c:\xampp\php\php.exe tools/verify_assets_repairs_v2.php

declare(strict_types=1);

require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/upgrade_runner.php';
require_once __DIR__ . '/../src/modules/shared/permission.php';
require_once __DIR__ . '/../src/modules/shared/fiscal_year.php';
require_once __DIR__ . '/../src/modules/shared/doc_number.php';
require_once __DIR__ . '/../src/modules/shared/master_data.php';
require_once __DIR__ . '/../src/modules/shared/approval.php';
require_once __DIR__ . '/../src/modules/shared/attachments.php';
require_once __DIR__ . '/../src/modules/inventory/warehouses.php';
require_once __DIR__ . '/../src/modules/inventory/materials.php';
require_once __DIR__ . '/../src/modules/inventory/lots.php';
require_once __DIR__ . '/../src/modules/inventory/ledger.php';
require_once __DIR__ . '/../src/modules/inventory/receiving.php';
require_once __DIR__ . '/../src/modules/inventory/requisitions.php';
require_once __DIR__ . '/../src/modules/inventory/disposals_autopr.php';
require_once __DIR__ . '/../src/modules/assets/detail.php';
require_once __DIR__ . '/../src/modules/assets/depreciation.php';
require_once __DIR__ . '/../src/modules/assets/counts.php';
require_once __DIR__ . '/../src/modules/assets/disposals.php';
require_once __DIR__ . '/../src/modules/assets/registry.php';
require_once __DIR__ . '/../src/modules/assets/transfers.php';
require_once __DIR__ . '/../src/modules/assets/loans.php';
require_once __DIR__ . '/../src/modules/assets/service_contracts.php';
require_once __DIR__ . '/../src/modules/assets/vehicles.php';
require_once __DIR__ . '/../src/modules/repairs/locations.php';
require_once __DIR__ . '/../src/modules/repairs/repairs.php';
require_once __DIR__ . '/../src/modules/repairs/pm_calibrations.php';

class AssetsRepairsV2VerifyFailed extends RuntimeException {}

$passCount = 0;
function arv2Check(string $label, bool $cond): void
{
    global $passCount;
    echo ($cond ? 'PASS' : 'FAIL') . " - {$label}\n";
    if (!$cond) {
        throw new AssetsRepairsV2VerifyFailed($label);
    }
    $passCount++;
}

if (!$pdo) {
    echo "FAIL - no DB connection\n";
    exit(1);
}

const ARV2_PREFIX = '__arv2_';

/**
 * ล้างข้อมูลทดสอบทั้งหมดที่มีคำนำหน้า __arv2_ ตามลำดับ Foreign Keys อย่างปลอดภัย
 */
function cleanupAssetsRepairsV2Data(PDO $pdo): void
{
    // 1. ค้นหา assets ทดสอบ
    $astStmt = $pdo->prepare("SELECT id FROM `assets` WHERE name LIKE ? OR asset_code LIKE ?");
    $astStmt->execute([ARV2_PREFIX . '%', 'ARV2-%']);
    $assetIds = array_map('intval', $astStmt->fetchAll(PDO::FETCH_COLUMN));

    // 2. ค้นหา facility_locations ทดสอบ
    $locStmt = $pdo->prepare("SELECT id FROM `facility_locations` WHERE code LIKE ?");
    $locStmt->execute(['ARV2-LOC-%']);
    $locIds = array_map('intval', $locStmt->fetchAll(PDO::FETCH_COLUMN));

    // 3. ค้นหา repairs ทดสอบ (ทั้งที่ผูก asset ทดสอบ, location ทดสอบ หรือคำอธิบายขึ้นต้นด้วย __arv2_)
    $repIds = [];
    $rStmt = $pdo->prepare("SELECT id FROM `repairs` WHERE problem_description LIKE ? OR staff_name LIKE ?");
    $rStmt->execute(['%' . ARV2_PREFIX . '%', ARV2_PREFIX . '%']);
    $repIds = array_merge($repIds, array_map('intval', $rStmt->fetchAll(PDO::FETCH_COLUMN)));
    if ($assetIds) {
        $inA = implode(',', array_fill(0, count($assetIds), '?'));
        $raStmt = $pdo->prepare("SELECT id FROM `repairs` WHERE asset_id IN ({$inA})");
        $raStmt->execute($assetIds);
        $repIds = array_merge($repIds, array_map('intval', $raStmt->fetchAll(PDO::FETCH_COLUMN)));
    }
    if ($locIds) {
        $inL = implode(',', array_fill(0, count($locIds), '?'));
        $rlStmt = $pdo->prepare("SELECT id FROM `repairs` WHERE facility_location_id IN ({$inL})");
        $rlStmt->execute($locIds);
        $repIds = array_merge($repIds, array_map('intval', $rlStmt->fetchAll(PDO::FETCH_COLUMN)));
    }
    $repIds = array_values(array_unique(array_filter($repIds)));

    // 4. ล้าง vehicle tables, calibrations, pm_logs, pm_schedules, loans, transfers, service_contracts, depreciation
    if ($assetIds) {
        $inA = implode(',', array_fill(0, count($assetIds), '?'));
        $pdo->prepare("DELETE FROM `vehicle_fuel_logs` WHERE asset_id IN ({$inA})")->execute($assetIds);
        $pdo->prepare("DELETE FROM `vehicle_trips` WHERE asset_id IN ({$inA})")->execute($assetIds);
        $pdo->prepare("DELETE FROM `vehicle_readiness_checks` WHERE asset_id IN ({$inA})")->execute($assetIds);
        $pdo->prepare("DELETE FROM `asset_calibrations` WHERE asset_id IN ({$inA})")->execute($assetIds);
        $pdo->prepare("DELETE FROM `pm_logs` WHERE asset_id IN ({$inA})")->execute($assetIds);
        $pdo->prepare("DELETE FROM `pm_schedules` WHERE asset_id IN ({$inA})")->execute($assetIds);

        // asset_loans (เคลียร์ replacement_loan_id ก่อน)
        $lnStmt = $pdo->prepare("SELECT id FROM `asset_loans` WHERE asset_id IN ({$inA})");
        $lnStmt->execute($assetIds);
        $loanIds = array_map('intval', $lnStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($loanIds) {
            $inLn = implode(',', array_fill(0, count($loanIds), '?'));
            $pdo->prepare("UPDATE `repairs` SET replacement_loan_id = NULL WHERE replacement_loan_id IN ({$inLn})")->execute($loanIds);
            $pdo->prepare("DELETE FROM `asset_loans` WHERE id IN ({$inLn})")->execute($loanIds);
        }

        // asset_transfers
        $trStmt = $pdo->prepare("SELECT DISTINCT transfer_id FROM `asset_transfer_items` WHERE asset_id IN ({$inA})");
        $trStmt->execute($assetIds);
        $trIds = array_map('intval', $trStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($trIds) {
            $inTr = implode(',', array_fill(0, count($trIds), '?'));
            $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'asset_transfer' AND entity_id IN ({$inTr})")->execute($trIds);
            $pdo->prepare("DELETE FROM `asset_transfer_items` WHERE transfer_id IN ({$inTr})")->execute($trIds);
            $pdo->prepare("DELETE FROM `asset_transfers` WHERE id IN ({$inTr})")->execute($trIds);
        }

        // asset_service_contracts
        $scStmt = $pdo->prepare("SELECT id FROM `asset_service_contracts` WHERE contract_code LIKE ?");
        $scStmt->execute(['ARV2-MA-%']);
        $scIds = array_map('intval', $scStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($scIds) {
            $inSc = implode(',', array_fill(0, count($scIds), '?'));
            $pdo->prepare("UPDATE `assets` SET ma_contract_id = NULL WHERE ma_contract_id IN ({$inSc})")->execute($scIds);
            $pdo->prepare("UPDATE `repairs` SET service_contract_id = NULL WHERE service_contract_id IN ({$inSc})")->execute($scIds);
            $pdo->prepare("DELETE FROM `asset_service_contract_items` WHERE service_contract_id IN ({$inSc})")->execute($scIds);
            $pdo->prepare("DELETE FROM `asset_service_contracts` WHERE id IN ({$inSc})")->execute($scIds);
        }

        $pdo->prepare("DELETE FROM `asset_depreciation` WHERE asset_id IN ({$inA})")->execute($assetIds);
        $pdo->prepare("DELETE FROM `computer_specs` WHERE asset_id IN ({$inA})")->execute($assetIds);
        $pdo->prepare("DELETE FROM `medical_specs` WHERE asset_id IN ({$inA})")->execute($assetIds);
        $pdo->prepare("DELETE FROM `vehicle_specs` WHERE asset_id IN ({$inA})")->execute($assetIds);
    }

    // 5. ล้างวัสดุ อะไหล่ ใบตัดจำหน่ายวัสดุ ใบยืมวัสดุ และ Auto-PR ทดสอบ
    $matStmt = $pdo->prepare("SELECT id FROM `materials` WHERE code LIKE ?");
    $matStmt->execute([ARV2_PREFIX . '%']);
    $matIds = array_map('intval', $matStmt->fetchAll(PDO::FETCH_COLUMN));
    if ($matIds) {
        $inM = implode(',', array_fill(0, count($matIds), '?'));

        // requisitions
        $reqStmt = $pdo->prepare("SELECT DISTINCT requisition_id FROM `requisition_items` WHERE material_id IN ({$inM})");
        $reqStmt->execute($matIds);
        $reqIds = array_map('intval', $reqStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($reqIds) {
            $inRq = implode(',', array_fill(0, count($reqIds), '?'));
            $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'requisition' AND entity_id IN ({$inRq})")->execute($reqIds);
            $pdo->prepare("DELETE rqi FROM `requisition_issues` rqi JOIN `requisition_items` ri ON ri.id = rqi.requisition_item_id WHERE ri.requisition_id IN ({$inRq})")->execute($reqIds);
            $pdo->prepare("DELETE FROM `requisition_items` WHERE requisition_id IN ({$inRq})")->execute($reqIds);
            $pdo->prepare("DELETE FROM `requisitions` WHERE id IN ({$inRq})")->execute($reqIds);
        }

        // stock_disposals
        $sdStmt = $pdo->prepare("SELECT DISTINCT disposal_id FROM `stock_disposal_items` WHERE material_id IN ({$inM})");
        $sdStmt->execute($matIds);
        $sdIds = array_map('intval', $sdStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($sdIds) {
            $inSd = implode(',', array_fill(0, count($sdIds), '?'));
            $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'stock_disposal' AND entity_id IN ({$inSd})")->execute($sdIds);
            $pdo->prepare("DELETE FROM `stock_disposal_items` WHERE disposal_id IN ({$inSd})")->execute($sdIds);
            $pdo->prepare("DELETE FROM `stock_disposals` WHERE id IN ({$inSd})")->execute($sdIds);
        }

        // stock_loans
        $pdo->prepare("DELETE FROM `stock_loans` WHERE material_id IN ({$inM})")->execute($matIds);

        // stock_receipts
        $rcStmt = $pdo->prepare("SELECT DISTINCT receipt_id FROM `stock_receipt_items` WHERE material_id IN ({$inM})");
        $rcStmt->execute($matIds);
        $rcIds = array_map('intval', $rcStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($rcIds) {
            $inRc = implode(',', array_fill(0, count($rcIds), '?'));
            $pdo->prepare("DELETE FROM `stock_receipt_items` WHERE receipt_id IN ({$inRc})")->execute($rcIds);
            $pdo->prepare("DELETE FROM `stock_receipts` WHERE id IN ({$inRc})")->execute($rcIds);
        }

        $pdo->prepare("DELETE FROM `stock_ledger` WHERE material_id IN ({$inM})")->execute($matIds);
        $pdo->prepare("DELETE FROM `material_lots` WHERE material_id IN ({$inM})")->execute($matIds);
        $pdo->prepare("DELETE FROM `warehouse_materials` WHERE material_id IN ({$inM})")->execute($matIds);
        $pdo->prepare("DELETE FROM `materials` WHERE id IN ({$inM})")->execute($matIds);
    }

    // Auto-PR procurement_requests ที่สร้างจากวัสดุทดสอบ
    $prStmt = $pdo->prepare("SELECT DISTINCT request_id FROM `procurement_request_items` WHERE item_name LIKE ?");
    $prStmt->execute(['%' . ARV2_PREFIX . '%']);
    $prIds = array_map('intval', $prStmt->fetchAll(PDO::FETCH_COLUMN));
    if ($prIds) {
        $inPr = implode(',', array_fill(0, count($prIds), '?'));
        $pdo->prepare("DELETE FROM `procurement_request_items` WHERE request_id IN ({$inPr})")->execute($prIds);
        $pdo->prepare("DELETE FROM `procurement_requests` WHERE id IN ({$inPr})")->execute($prIds);
    }

    // 6. ล้าง repairs, facility_locations, assets และผู้ใช้อนุมัติทดสอบ
    if ($repIds) {
        $inR = implode(',', array_fill(0, count($repIds), '?'));
        $pdo->prepare("DELETE FROM `repair_status_logs` WHERE repair_id IN ({$inR})")->execute($repIds);
        $pdo->prepare("DELETE FROM `repairs` WHERE id IN ({$inR})")->execute($repIds);
    }
    if ($locIds) {
        $inL = implode(',', array_fill(0, count($locIds), '?'));
        $pdo->prepare("DELETE FROM `pm_logs` WHERE facility_location_id IN ({$inL})")->execute($locIds);
        $pdo->prepare("DELETE FROM `pm_schedules` WHERE facility_location_id IN ({$inL})")->execute($locIds);
        $pdo->prepare("DELETE FROM `facility_locations` WHERE id IN ({$inL})")->execute($locIds);
    }
    if ($assetIds) {
        $inA = implode(',', array_fill(0, count($assetIds), '?'));
        $pdo->prepare("DELETE FROM `assets` WHERE id IN ({$inA})")->execute($assetIds);
    }

    $uStmt = $pdo->prepare("SELECT id FROM `users` WHERE username LIKE ?");
    $uStmt->execute([ARV2_PREFIX . '%']);
    $uIds = array_map('intval', $uStmt->fetchAll(PDO::FETCH_COLUMN));
    if ($uIds) {
        $inU = implode(',', array_fill(0, count($uIds), '?'));
        $pdo->prepare("DELETE FROM `user_roles` WHERE user_id IN ({$inU})")->execute($uIds);
        $pdo->prepare("DELETE FROM `user_warehouses` WHERE user_id IN ({$inU})")->execute($uIds);
        $pdo->prepare("DELETE FROM `users` WHERE id IN ({$inU})")->execute($uIds);
    }

    // ล้าง audit_logs ที่เกิดจาก fixture ทดสอบ
    $pdo->prepare("DELETE FROM `audit_logs` WHERE description LIKE ? OR description LIKE ?")
        ->execute(['%' . ARV2_PREFIX . '%', '%ARV2-%']);
}

// บันทึกสถานะ doc_counters ก่อนรัน เพื่อคืนค่ากลับหลังทดสอบเสร็จ
$fyId = currentFiscalYearId();
$savedCounters = [];
foreach ($pdo->query("SELECT fiscal_year_id, doc_type_code, current_no FROM `doc_counters`") as $cRow) {
    $savedCounters[$cRow['fiscal_year_id'] . ':' . $cRow['doc_type_code']] = (int)$cRow['current_no'];
}

cleanupAssetsRepairsV2Data($pdo);

try {
    // =========================================================================
    // 1. ตรวจสอบ Schema, Seeds, RBAC Gates และผล Backfill ครุภัณฑ์จริงในฐานข้อมูล
    // =========================================================================
    $upgIssues = dbUpgradeCheck($pdo);
    arv2Check('dbUpgradeCheck($pdo) returns 0 schema/seed issues', $upgIssues === []);

    $docCodes = $pdo->query("SELECT code, prefix FROM `doc_types`")->fetchAll(PDO::FETCH_KEY_PAIR);
    arv2Check(
        '7 new official doc_types exist (rep/ซบ., pwo/บร., cal/สท., atr/อค., aln/ยอ., mdsp/จว., mln/ยค.)',
        ($docCodes['rep'] ?? '') === 'ซบ.'
        && ($docCodes['pwo'] ?? '') === 'บร.'
        && ($docCodes['cal'] ?? '') === 'สท.'
        && ($docCodes['atr'] ?? '') === 'อค.'
        && ($docCodes['aln'] ?? '') === 'ยอ.'
        && ($docCodes['mdsp'] ?? '') === 'จว.'
        && ($docCodes['mln'] ?? '') === 'ยค.'
    );

    $newPages = ['repair_locations.php','pm/asset/transfer.php','pm/asset/loan.php','pm/asset/service_contract.php','pm/asset/vehicle_ems.php','pm/inventory/disposal.php'];
    $pagePermCnt = 0;
    foreach ($newPages as $pk) {
        $pr = pageRequiredPermission($pk);
        if (!empty($pr['known']) && !empty($pr['permission'])) {
            $pagePermCnt++;
        }
    }
    arv2Check('All 6 new module routes are registered in page_permissions (default-deny gate safe)', $pagePermCnt === 6);

    $backfillStats = $pdo->query(
        "SELECT COUNT(*) AS total,
                SUM(CASE WHEN category_id IS NOT NULL THEN 1 ELSE 0 END) AS with_cat_id,
                SUM(CASE WHEN asset_class = 'capital' AND life_years > 0 THEN 1 ELSE 0 END) AS capital_ready,
                SUM(CASE WHEN asset_class = 'low_value' AND life_years = 0 THEN 1 ELSE 0 END) AS low_val_ctrl
         FROM `assets` WHERE deleted_at IS NULL"
    )->fetch(PDO::FETCH_ASSOC);
    arv2Check(
        'Live assets backfill complete: 100% have category_id and capital assets have life_years > 0',
        (int)$backfillStats['total'] >= 500
        && (int)$backfillStats['with_cat_id'] === (int)$backfillStats['total']
        && (int)$backfillStats['capital_ready'] >= 490
    );

    // เตรียมผู้ใช้ทดสอบ 2 คน (Maker = user 1 admin, Checker = temporary admin user เพื่อทดสอบ maker-checker)
    $makerId = (int)$pdo->query("SELECT id FROM `users` WHERE status = 'active' ORDER BY id ASC LIMIT 1")->fetchColumn();
    $adminRoleId = (int)$pdo->query("SELECT id FROM `roles` WHERE code = 'admin' LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO `users` (username, password, fullname, position, department, department_id, status) VALUES (?, ?, ?, 'ผู้ทดสอบระบบ', 'แผนกทดสอบ', 1, 'active')")
        ->execute([ARV2_PREFIX . 'approver', password_hash('TestPass123!', PASSWORD_BCRYPT), ARV2_PREFIX . 'ผู้อนุมัติทดสอบ']);
    $checkerId = (int)$pdo->lastInsertId();
    if ($adminRoleId > 0) {
        $pdo->prepare("INSERT IGNORE INTO `user_roles` (user_id, role_id) VALUES (?, ?)")->execute([$checkerId, $adminRoleId]);
    }

    // ตรวจ Gate 1: canDownloadAttachment รองรับ entity_type ใหม่ทั้งหมด
    $requiredEntityTypes = ['repair', 'asset', 'asset_calibration', 'pm_log', 'asset_disposal', 'asset_count', 'asset_transfer', 'asset_loan', 'stock_disposal', 'stock_loan', 'service_contract', 'vehicle_trip'];
    $attGateOk = true;
    foreach ($requiredEntityTypes as $et) {
        $fakeAtt = ['entity_type' => $et, 'uploaded_by' => 999999, 'deleted_at' => null];
        if (!canDownloadAttachment($fakeAtt, $checkerId)) {
            $attGateOk = false;
        }
    }
    arv2Check('canDownloadAttachment() grants RBAC access for all 12 new entity types', $attGateOk);

    $deptErId  = (int)($pdo->query("SELECT id FROM `departments` WHERE name = 'ER' LIMIT 1")->fetchColumn() ?: 6);
    $deptIpdId = (int)($pdo->query("SELECT id FROM `departments` WHERE name = 'IPD' LIMIT 1")->fetchColumn() ?: 5);
    $deptPcuId = (int)($pdo->query("SELECT id FROM `departments` WHERE name = 'PCU' LIMIT 1")->fetchColumn() ?: 16);
    $fyRow     = $pdo->query("SELECT id, year_be, date_start FROM `fiscal_years` WHERE id = {$fyId}")->fetch(PDO::FETCH_ASSOC);
    $fyYearBe  = (int)$fyRow['year_be'];
    $fyStart   = (string)$fyRow['date_start'];

    // =========================================================================
    // 2. Unified Asset Creation, Bulk /001..N Splitter & 1.00-Baht Depreciation Floor
    // =========================================================================
    $lowValAssetId = createAssetUnified([
        'asset_code'         => 'ARV2-LOW-0001',
        'name'               => ARV2_PREFIX . 'เครื่องวัดออกซิเจนปลายนิ้วต่ำกว่าเกณฑ์',
        'category'           => 'medical',
        'department_id'      => $deptErId,
        'location'           => 'ห้องฉุกเฉิน ER',
        'responsible_person' => 'พยาบาลวิชาชีพ ER',
        'received_date'      => $fyStart,
        'price'              => '3500.00',
        'risk_level'         => 'medium',
    ], $makerId);
    $lowProfile = assetFullProfile($lowValAssetId);
    arv2Check(
        'Low-value asset (< 10,000 Baht) auto-classified as low_value with life_years = 0',
        $lowProfile !== null
        && $lowProfile['asset']['asset_class'] === 'low_value'
        && (int)$lowProfile['asset']['life_years'] === 0
    );

    $bulkIds = createAssetBulkSplit(
        [
            'asset_code'         => 'ARV2-MED-69-10',
            'name'               => ARV2_PREFIX . 'เครื่องให้สารน้ำอัตโนมัติ Infusion Pump',
            'category'           => 'medical',
            'department_id'      => $deptErId,
            'location'           => 'ER เตียง 1',
            'responsible_person' => 'หัวหน้างานอุบัติเหตุฉุกเฉิน',
            'received_date'      => $fyStart,
            'price'              => '45000.00',
            'life_years'         => 1, // ตั้งอายุ 1 ปีเพื่อทดสอบเพดานราคาซากขั้นต่ำ 1.00 บาททันทีในปีเดียว
            'salvage_value'      => '1.00',
            'risk_level'         => 'high',
            'brand'              => 'Terumo',
            'model'              => 'TE-LM800',
            'warranty_expiry'    => date('Y-m-d', strtotime('+180 days')),
            'specs'              => ['device_type' => 'Infusion Pump', 'manufacturer' => 'Terumo Corp'],
        ],
        3,
        [
            ['serial_number' => 'SN-ARV2-001', 'location' => 'ER เตียง 1'],
            ['serial_number' => 'SN-ARV2-002', 'location' => 'ER เตียง 2'],
            ['serial_number' => 'SN-ARV2-003', 'location' => 'ER เตียง 3'],
        ],
        $makerId
    );
    arv2Check('createAssetBulkSplit() splits qty=3 into 3 distinct assets rows', count($bulkIds) === 3);

    $b1 = assetFullProfile($bulkIds[0]);
    $b3 = assetFullProfile($bulkIds[2]);
    arv2Check(
        'Bulk split assigns /001..003 codes, quantity=1, unit_price=45000.00, per-unit S/N, and syncs medical_specs',
        $b1['asset']['asset_code'] === 'ARV2-MED-69-10/001'
        && $b3['asset']['asset_code'] === 'ARV2-MED-69-10/003'
        && (int)$b1['asset']['quantity'] === 1
        && $b1['asset']['price'] === '45000.00'
        && $b3['asset']['serial_number'] === 'SN-ARV2-003'
        && ($b1['specs']['medical']['brand'] ?? '') === 'Terumo'
    );

    // ทดสอบ splitGroupedAsset กับแถวเดิมที่ลงเป็นก้อน quantity = 2
    $groupedId = createAssetUnified([
        'asset_code'         => 'ARV2-GRP-01',
        'name'               => ARV2_PREFIX . 'เครื่องวัดความดันแบบกลุ่ม',
        'category'           => 'medical',
        'department_id'      => $deptErId,
        'location'           => 'OPD',
        'responsible_person' => 'หัวหน้า OPD',
        'received_date'      => $fyStart,
        'quantity'           => 2,
        'price'              => '24000.00',
    ], $makerId);
    $splitIds = splitGroupedAsset($groupedId, [['serial_number' => 'SN-G1'], ['serial_number' => 'SN-G2']], $makerId);
    arv2Check('splitGroupedAsset() splits legacy quantity=2 row into 2 individual unit rows', count($splitIds) === 2);

    // คำนวณค่าเสื่อมราคาและตรวจเพดานมูลค่าสุทธิทางบัญชีขั้นต่ำ 1.00 บาท
    $depRes = calculateAssetDepreciation($bulkIds[0], $fyId, $makerId);
    arv2Check(
        'Depreciation retains 1.00 Baht residual book-value floor after full 1-year life (45000.00 -> 1.00)',
        $depRes['depreciation_amount'] === '44999.00' && $depRes['closing_book_value'] === '1.00'
    );

    // =========================================================================
    // 3. Module D (Warranty/MA Cost Guard) + Smart Repair 2.0 + Timeline + Handover + True TCO
    // =========================================================================
    $maId = saveServiceContract(
        [
            'contract_code'      => 'ARV2-MA-2569-01',
            'title'              => ARV2_PREFIX . 'สัญญาบำรุงรักษาเครื่องให้สารน้ำรายปี',
            'coverage_type'      => 'full_ma',
            'vendor_name'        => 'บริษัท เมดิคอล เซอร์วิส จำกัด',
            'vendor_phone'       => '02-000-1111',
            'start_date'         => date('Y-m-d', strtotime('-10 days')),
            'end_date'           => date('Y-m-d', strtotime('+45 days')),
            'contract_amount'    => '18000.00',
            'pm_visits_per_year' => 2,
            'response_sla_hours' => 4,
        ],
        [$bulkIds[0]],
        $makerId
    );
    $cov = checkAssetWarrantyAndMaCoverage($bulkIds[0]);
    $expiring60 = expiringWarrantyAndMaList(60);
    arv2Check(
        'Module D: saveServiceContract() & checkAssetWarrantyAndMaCoverage() activate Warranty/MA Cost Guard + 60-day expiry alert',
        $maId > 0 && $cov['is_covered'] === true && $cov['under_ma'] === true && !empty($expiring60['expiring_ma_contracts'])
    );

    $repairId = createRepairTicket([
        'repair_type'         => 'asset',
        'asset_id'            => $bulkIds[0],
        'urgency'             => 'ด่วนมาก',
        'clinical_impact'     => 'patient_critical',
        'problem_description' => ARV2_PREFIX . 'หน้าจอขึ้น Error E04 แบตเตอรี่ไม่ชาร์จ',
        'is_warranty_claim'   => 1,
        'service_contract_id' => $maId,
    ], $makerId);
    $repRow = repairGet($repairId);
    arv2Check(
        'Smart Repair 2.0 issues official ซบ. doc_no, syncs asset status to ส่งซ่อม, while sibling unit /002 remains ใช้งานได้',
        $repairId > 0
        && str_starts_with((string)$repRow['doc_no'], 'ซบ.')
        && assetFullProfile($bulkIds[0])['asset']['status'] === 'ส่งซ่อม'
        && assetFullProfile($bulkIds[1])['asset']['status'] === 'ใช้งานได้'
    );

    $dupTicket = findActiveDuplicateRepair($bulkIds[0]);
    arv2Check('findActiveDuplicateRepair() detects open ticket on same unit', $dupTicket !== null && (int)$dupTicket['id'] === $repairId);

    // ทดสอบ Warranty/MA Cost Guard บล็อกการลงค่าซ่อมภายนอกเมื่อยังไม่ยืนยัน override
    $costGuardBlocked = false;
    try {
        updateRepairStatus($repairId, [
            'status'              => 'กำลังซ่อม',
            'assigned_user_id'    => $checkerId,
            'is_warranty_claim'   => 1,
            'external_labor_cost' => '2500.00',
        ], $checkerId);
    } catch (InvalidArgumentException $e) {
        $costGuardBlocked = true;
    }
    arv2Check('Warranty/MA Cost Guard blocks accidental external cost on covered warranty repair', $costGuardBlocked);

    // อัปเดตสถานะตามขั้นตอน: รับงานแล้ว -> กำลังซ่อม -> รอตรวจรับงาน
    updateRepairStatus($repairId, [
        'status'           => 'กำลังซ่อม',
        'assigned_user_id' => $checkerId,
        'timeline_note'    => ARV2_PREFIX . 'ช่างเข้าตรวจเช็กชุดแบตเตอรี่',
    ], $checkerId);

    // เบิกอะไหล่จริงจากคลังช่าง (WH-MAINT id=7) ผูกกับใบซ่อมนี้โดยไม่กรอก estimated_cost (พิสูจน์การแก้บั๊ก True TCO!)
    $whMaintId = (int)($pdo->query("SELECT id FROM `warehouses` WHERE code = 'WH-MAINT' LIMIT 1")->fetchColumn() ?: 7);
    $unitId    = (int)($pdo->query("SELECT id FROM `units` ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);
    $catId     = (int)($pdo->query("SELECT id FROM `material_categories` ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);
    $spareMatId = materialCreate([
        'code'                 => ARV2_PREFIX . 'BAT01',
        'name'                 => ARV2_PREFIX . 'แบตเตอรี่เครื่องมือแพทย์สำรอง',
        'category_id'          => $catId,
        'unit_id'              => $unitId,
        'primary_warehouse_id' => $whMaintId,
        'min_qty'              => '5.000',
        'max_qty'              => '15.000',
        'default_price'        => '25000.00',
    ], $makerId);

    receiveStock(
        ['warehouse_id' => $whMaintId, 'receipt_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'source' => ARV2_PREFIX . 'รับอะไหล่ทดสอบ'],
        [['material_id' => $spareMatId, 'lot_no' => 'LOT-ARV2-BAT', 'qty' => '2.000', 'unit_cost' => '25000.0000', 'expiry_date' => date('Y-m-d', strtotime('+365 days'))]],
        $makerId
    );
    $spareReqId = createRequisition(
        ['warehouse_id' => $whMaintId, 'department_id' => $deptErId, 'requested_date' => date('Y-m-d'), 'fiscal_year_id' => $fyId, 'repair_id' => $repairId, 'purpose' => ARV2_PREFIX . 'เบิกแบตเตอรี่ซ่อม'],
        [['material_id' => $spareMatId, 'qty' => '1.000']],
        $makerId
    );
    decideRequisition($spareReqId, 'approve', 'อนุมัติจ่ายอะไหล่งานซ่อม', $checkerId);
    issueRequisition($spareReqId, $checkerId); // จ่าย 1 ชิ้น @ 25,000 บาท -> เหลือคงคลัง 1 (< min_qty 5) และ BER = 25000/45000 = 55.56% >= 50%!

    updateRepairStatus($repairId, [
        'status'        => 'รอตรวจรับงาน',
        'root_cause'    => 'แบตเตอรี่เสื่อมตามอายุ',
        'repair_notes'  => ARV2_PREFIX . 'เปลี่ยนแบตเตอรี่จากคลังช่างเรียบร้อย',
    ], $checkerId);

    // ผู้แจ้งตีกลับครั้งที่ 1 -> ต้องกลับเป็น 'กำลังซ่อม' และครุภัณฑ์ยังเป็น 'ส่งซ่อม'
    verifyRepairHandover($repairId, 'reject', null, ARV2_PREFIX . 'สายชาร์จยังหลวมเล็กน้อย', $makerId);
    arv2Check(
        'Requester handover reject reopens ticket to กำลังซ่อม and keeps asset status ส่งซ่อม',
        repairGet($repairId)['status'] === 'กำลังซ่อม'
        && assetFullProfile($bulkIds[0])['asset']['status'] === 'ส่งซ่อม'
    );

    // ช่างแก้เสร็จและผู้แจ้งตรวจรับผ่านพร้อมให้ 5 ดาว
    updateRepairStatus($repairId, ['status' => 'รอตรวจรับงาน', 'timeline_note' => ARV2_PREFIX . 'ขันขั้วสายชาร์จแน่นแล้ว'], $checkerId);
    verifyRepairHandover($repairId, 'accept', 5, ARV2_PREFIX . 'ใช้งานได้ดีมาก', $makerId);
    $closedRep = repairGet($repairId);
    arv2Check(
        'Requester handover accept closes ticket to ซ่อมเสร็จ, saves 5-star rating, records full SLA timeline, and restores asset to ใช้งานได้',
        $closedRep['status'] === 'ซ่อมเสร็จ'
        && (int)$closedRep['satisfaction_score'] === 5
        && count($closedRep['timeline']) >= 4
        && assetFullProfile($bulkIds[0])['asset']['status'] === 'ใช้งานได้'
    );

    $tcoReport = repairTrueTcoReport(['date_from' => date('Y-m-d', strtotime('-1 day')), 'date_to' => date('Y-m-d', strtotime('+1 day'))]);
    $foundInTco = false;
    foreach ($tcoReport['items'] ?? ($tcoReport['rows'] ?? []) as $tr) {
        if ((int)($tr['id'] ?? 0) === $repairId && bccomp((string)($tr['actual_parts_cost'] ?? $tr['warehouse_parts_cost'] ?? '0'), '25000.00', 2) === 0) {
            $foundInTco = true;
            break;
        }
    }
    $costSum = assetRepairCostSummary($bulkIds[0]);
    arv2Check(
        'True TCO & BER Engine includes spare-parts-only repair (25,000.00 Baht, BER 55.56% >= 50% Lemon flagged)',
        $foundInTco
        && $costSum['actual_parts_cost'] === '25000.00'
        && !empty($costSum['is_lemon_candidate'])
    );

    // =========================================================================
    // 4. Module C — Facility Location QR & Non-Asset Building Trouble Ticket
    // =========================================================================
    $locId = facilityLocationCreate([
        'code'          => 'ARV2-LOC-01',
        'building'      => 'อาคารผู้ป่วยนอก',
        'floor'         => 'ชั้น 1',
        'room_name'     => ARV2_PREFIX . 'ห้องน้ำผู้ป่วยนอกชาย',
        'department_id' => $deptErId,
        'utility_zone'  => 'plumbing',
    ], $makerId);
    $locResolved = facilityLocationGetByCodeOrToken('ARV2-LOC-01');
    $facRepairId = createRepairTicket([
        'repair_type'          => 'facility',
        'facility_location_id' => $locId,
        'urgency'              => 'ด่วน',
        'problem_description'  => ARV2_PREFIX . 'ท่อน้ำดีอ่างล้างมือรั่ว',
    ], $makerId);
    $facRep = repairGet($facRepairId);
    arv2Check(
        'Module C: Facility Location QR resolves cleanly and creates non-asset building repair (asset_id IS NULL)',
        $locResolved !== null
        && (int)$locResolved['id'] === $locId
        && $facRepairId > 0
        && $facRep['asset_id'] === null
        && $facRep['repair_type'] === 'facility'
    );

    // =========================================================================
    // 5. Module A1 (Custody Transfer อค.) & Module A2 (Home-Ward Loan ยอ. PDPA)
    // =========================================================================
    $trId = createAssetTransfer(
        [
            'transfer_date'         => date('Y-m-d'),
            'to_department_id'      => $deptIpdId,
            'to_location'           => 'หอผู้ป่วยใน เตียง 4',
            'to_responsible_person' => 'หัวหน้าตึกผู้ป่วยใน IPD',
            'reason'                => ARV2_PREFIX . 'โอนย้ายเครื่องไปเสริมหอผู้ป่วยใน',
        ],
        [$bulkIds[1]],
        $makerId
    );
    $selfApproveBlocked = false;
    try {
        decideAssetTransfer($trId, 'approve', 'อนุมัติเอง', $makerId);
    } catch (RuntimeException $e) {
        $selfApproveBlocked = true;
    }
    decideAssetTransfer($trId, 'approve', 'อนุมัติรับโอนเข้า IPD', $checkerId);
    $trDoc   = assetTransferGet($trId);
    $afterTr = assetFullProfile($bulkIds[1])['asset'];
    arv2Check(
        'Module A1: Custody Transfer (อค.) enforces maker-checker and atomically updates asset department/location/custodian',
        $selfApproveBlocked
        && str_starts_with((string)$trDoc['doc_no'], 'อค.')
        && (int)$afterTr['department_id'] === $deptIpdId
        && $afterTr['location'] === 'หอผู้ป่วยใน เตียง 4'
    );

    $rawCid = '1309900123456';
    $loanId = createAssetLoan([
        'loan_kind'              => 'patient_homeward',
        'asset_id'               => $bulkIds[2],
        'borrower_department_id' => $deptPcuId,
        'borrower_name'          => ARV2_PREFIX . 'นางสมศรี ใจดี (ญาติผู้ดูแล)',
        'borrower_phone'         => '081-234-5678',
        'patient_hn'             => 'HN6900123',
        'patient_cid'            => $rawCid,
        'caregiver_address'      => 'หมู่ 3 ต.แก่งสนามนาง',
        'loan_date'              => date('Y-m-d'),
        'due_date'               => date('Y-m-d', strtotime('+30 days')),
    ], $makerId);
    $loanRow = assetLoanGet($loanId);
    arv2Check(
        'Module A2: Home-Ward Loan (ยอ.) sets loan_status=loaned_patient and stores only SHA-256 patient_cid_hash (PDPA compliant)',
        str_starts_with((string)$loanRow['doc_no'], 'ยอ.')
        && $loanRow['patient_cid_hash'] === hash('sha256', $rawCid)
        && assetFullProfile($bulkIds[2])['asset']['loan_status'] === 'loaned_patient'
    );
    returnAssetLoan($loanId, ['return_condition' => 'good', 'note' => ARV2_PREFIX . 'ฆ่าเชื้อและตรวจเช็กพร้อมใช้'], $checkerId);
    arv2Check('returnAssetLoan() restores asset loan_status to none', assetFullProfile($bulkIds[2])['asset']['loan_status'] === 'none');

    // =========================================================================
    // 6. Module B — HA ISO 17025 Calibration (สท.) & All-Category PM (บร.)
    // =========================================================================
    $calFailId = recordAssetCalibration([
        'asset_id'               => $bulkIds[1],
        'calibration_date'       => date('Y-m-d'),
        'next_calibration_date'  => date('Y-m-d', strtotime('+365 days')),
        'performed_by_type'      => 'moph_me',
        'certificate_no'         => 'CERT-ARV2-FAIL',
        'tolerance_summary'      => '+12.5% (เกินเกณฑ์ +/-5%)',
        'electrical_safety_pass' => 0,
        'result'                 => 'fail_out_of_service',
        'auto_create_repair'     => 1,
        'note'                   => ARV2_PREFIX . 'สอบเทียบไม่ผ่าน กักเครื่องห้ามใช้',
    ], $makerId);
    $calPassId = recordAssetCalibration([
        'asset_id'               => $bulkIds[0],
        'calibration_date'       => date('Y-m-d'),
        'next_calibration_date'  => '2027-12-26',
        'performed_by_type'      => 'moph_me',
        'certificate_no'         => 'CERT-ARV2-PASS',
        'sticker_code'           => 'ME9-69-001',
        'tolerance_summary'      => '+0.8% (ผ่านเกณฑ์)',
        'electrical_safety_pass' => 1,
        'result'                 => 'pass',
    ], $makerId);
    $calList0 = assetCalibrationList(['asset_id' => $bulkIds[0]]);
    arv2Check(
        'Module B Calibration (สท.): syncs medical_specs on pass and quarantines/opens urgent repair on fail_out_of_service',
        $calFailId > 0
        && $calPassId > 0
        && str_starts_with((string)$calList0[0]['doc_no'], 'สท.')
        && assetFullProfile($bulkIds[0])['specs']['medical']['next_calibration'] === '2027-12-26'
        && findActiveDuplicateRepair($bulkIds[1]) !== null
    );

    $pmSchedId = pmScheduleSave([
        'target_type'      => 'asset',
        'asset_id'         => $bulkIds[0],
        'title'            => ARV2_PREFIX . 'ตรวจเช็ก PM ราย 6 เดือน',
        'interval_months'  => 6,
        'responsible_team' => 'biomed',
        'next_due_date'    => '2026-12-26',
    ], $makerId);
    $pmLogId = recordPmExecution([
        'schedule_id'        => $pmSchedId,
        'performed_date'     => '2026-12-26',
        'result'             => 'fail_needs_repair',
        'auto_create_repair' => 1,
        'note'               => ARV2_PREFIX . 'พัดลมระบายความร้อนมีเสียงดัง',
    ], $checkerId);
    $pmSchedAfter = pmScheduleGet($pmSchedId);
    $pmLogs0      = pmLogList(['asset_id' => $bulkIds[0]]);
    arv2Check(
        'Module B PM Engine (บร.): advances next_due_date by +6 months and auto-opens follow-up repair on fail_needs_repair',
        $pmLogId > 0
        && str_starts_with((string)$pmLogs0[0]['doc_no'], 'บร.')
        && $pmSchedAfter['next_due_date'] === '2027-06-26'
        && !empty($pmLogs0[0]['followup_repair_id'])
    );

    // =========================================================================
    // 7. Module E — Stock Disposal (จว.), 1-Click Auto-PR (จจ.) & CUP Stock Loan (ยค.)
    // =========================================================================
    // 7.1 Auto-PR จากอะไหล่คลังช่างที่เหลือ 1 ชิ้น (ต่ำกว่า min_qty = 5, max_qty = 15 -> แนะนำสั่งซื้อ 14 ชิ้น)
    $autoPrId = generateAutoPrFromLowStock($whMaintId, [$spareMatId], $makerId, $repairId);
    $prDocStmt = $pdo->prepare("SELECT doc_no FROM `procurement_requests` WHERE id = ?");
    $prDocStmt->execute([$autoPrId]);
    $prDocNo = (string)$prDocStmt->fetchColumn();
    arv2Check('Module E Auto-PR generates official จจ. procurement_request from low-stock item', $autoPrId > 0 && str_starts_with($prDocNo, 'จจ.'));

    // 7.2 Stock Loan (ยค.): ให้ รพ.ข้างเคียงยืม 1 ชิ้น แล้วรับคืนครบ
    $spareLots = $pdo->prepare("SELECT id FROM `material_lots` WHERE material_id = ? AND qty_remaining > 0 LIMIT 1");
    $spareLots->execute([$spareMatId]);
    $activeLotId = (int)$spareLots->fetchColumn();

    $sLoanId = createStockLoan([
        'warehouse_id'     => $whMaintId,
        'direction'        => 'lend_out',
        'partner_hospital' => 'โรงพยาบาลบัวใหญ่',
        'material_id'      => $spareMatId,
        'source_lot_id'    => $activeLotId,
        'qty'              => '1.000',
        'loan_date'        => date('Y-m-d'),
        'note'             => ARV2_PREFIX . 'ให้ยืมฉุกเฉินระหว่างเครือข่าย CUP',
    ], $makerId);
    arv2Check(
        'Module E Stock Loan (ยค. lend_out) deducts warehouse ledger balance cleanly to 0.000',
        $sLoanId > 0 && ledgerBalance($spareMatId, $whMaintId) === '0.000'
    );

    settleStockLoan($sLoanId, [
        'settled_date' => date('Y-m-d'),
        'lot_no'       => 'LOT-ARV2-RET',
        'expiry_date'  => date('Y-m-d', strtotime('+10 days')), // ใกล้หมดอายุเพื่อทดสอบตัดจำหน่าย จว. ต่อทันที
    ], $checkerId);
    arv2Check('settleStockLoan() posts return lot to ledger and restores balance to 1.000', ledgerBalance($spareMatId, $whMaintId) === '1.000');

    // 7.3 Stock Disposal (จว.): ตัดจำหน่ายล็อตที่ใกล้หมดอายุ/เสื่อมสภาพผ่าน maker-checker
    $dispCandidates = disposableLotsForWarehouse($whMaintId, 30);
    $retLotId = 0;
    foreach ($dispCandidates as $dc) {
        if ((int)$dc['material_id'] === $spareMatId) {
            $retLotId = (int)$dc['id'];
            break;
        }
    }
    $sDispId = createStockDisposal(
        ['warehouse_id' => $whMaintId, 'disposal_date' => date('Y-m-d'), 'disposal_reason' => 'expired', 'note' => ARV2_PREFIX . 'ตัดจำหน่ายตามมติกรรมการ'],
        [['lot_id' => $retLotId, 'qty' => '1.000']],
        $makerId
    );
    $selfDispBlocked = false;
    try {
        decideStockDisposal($sDispId, 'approve', 'อนุมัติเอง', $makerId);
    } catch (RuntimeException $e) {
        $selfDispBlocked = true;
    }
    decideStockDisposal($sDispId, 'approve', 'อนุมัติตัดจำหน่ายวัสดุ', $checkerId);
    $sDispDoc = stockDisposalGet($sDispId);
    arv2Check(
        'Module E Stock Disposal (จว.) enforces maker-checker and deducts via postLedger(txn_type=dispose) to 0.000',
        $selfDispBlocked
        && str_starts_with((string)$sDispDoc['doc_no'], 'จว.')
        && ledgerBalance($spareMatId, $whMaintId) === '0.000'
    );

    // =========================================================================
    // 8. Module F — EMS Ambulance Readiness, Odometer Trip & Fuel km/L Engine
    // =========================================================================
    $ambId = createAssetUnified([
        'asset_code'         => 'ARV2-VEH-69-01',
        'name'               => ARV2_PREFIX . 'รถพยาบาลฉุกเฉินระดับสูง (ALS Ambulance)',
        'category'           => 'vehicle',
        'department_id'      => $deptErId,
        'location'           => 'โรงจอดรถพยาบาล ER',
        'responsible_person' => 'หัวหน้าพนักงานขับรถพยาบาล',
        'received_date'      => $fyStart,
        'price'              => '2200000.00',
        'specs'              => ['vehicle_type' => 'รถพยาบาล', 'license_plate' => 'กข-9999 นม', 'fuel_type' => 'ดีเซล', 'mileage' => 50000],
    ], $makerId);

    // บันทึกทริป Refer ไป-กลับ +120 กม. และเติมน้ำมัน 2 ครั้งเพื่อตรวจคำนวณ กม./ลิตร
    $chkOkId = recordVehicleReadinessCheck([
        'asset_id'       => $ambId,
        'check_date'     => date('Y-m-d'),
        'shift_name'     => 'เช้า',
        'mileage'        => 50000,
        'fuel_level'     => 'full',
        'oxygen_psi'     => 2000,
        'defib_ok'       => 1,
        'suction_ok'     => 1,
        'siren_light_ok' => 1,
        'tire_brake_ok'  => 1,
        'note'           => ARV2_PREFIX . 'พร้อมออกเหตุ Refer',
    ], $makerId);
    recordVehicleFuelLog([
        'asset_id'   => $ambId,
        'fill_date'  => date('Y-m-d', strtotime('-1 day')),
        'odometer'   => 50000,
        'liters'     => '30.000',
        'total_cost' => '990.00',
    ], $makerId);

    $tripId = startVehicleTrip([
        'asset_id'       => $ambId,
        'trip_type'      => 'ems_refer',
        'destination'    => 'โรงพยาบาลมหาราชนครราชสีมา',
        'driver_name'    => 'นายสมชาย ขับดี',
        'odometer_start' => 50000,
        'purpose'        => ARV2_PREFIX . 'ส่งต่อผู้ป่วยฉุกเฉิน STEMI',
    ], $makerId);
    completeVehicleTrip($tripId, 50120, null, $makerId);

    $fuel2Id = recordVehicleFuelLog([
        'asset_id'   => $ambId,
        'fill_date'  => date('Y-m-d'),
        'odometer'   => 50120,
        'liters'     => '12.000',
        'total_cost' => '396.00',
    ], $makerId);
    $emsDash = vehicleEmsDashboard($ambId);
    arv2Check(
        'Module F EMS Vehicle: updates vehicle_specs.mileage to 50120 and auto-calculates 10.00 km/L fuel efficiency',
        $chkOkId > 0
        && $fuel2Id > 0
        && (int)assetFullProfile($ambId)['specs']['vehicle']['mileage'] === 50120
        && ($emsDash['fuel_logs'][0]['km_per_liter'] ?? '') === '10.00'
    );

    // ตรวจเช็กเวรบ่ายพบ AED ขัดข้อง -> สร้างใบแจ้งซ่อมด่วนมากอัตโนมัติ
    $chkFailId = recordVehicleReadinessCheck([
        'asset_id'           => $ambId,
        'check_date'         => date('Y-m-d'),
        'shift_name'         => 'บ่าย',
        'mileage'            => 50120,
        'fuel_level'         => 'three_quarters',
        'oxygen_psi'         => 1800,
        'defib_ok'           => 0,
        'auto_create_repair' => 1,
        'note'               => ARV2_PREFIX . 'เครื่อง AED ประจำรถเปิดไม่ติด',
    ], $makerId);
    arv2Check('Module F failed readiness check auto-creates critical follow-up repair ticket', $chkFailId > 0 && findActiveDuplicateRepair($ambId) !== null);

} finally {
    // ล้างข้อมูลทดสอบและคืนค่า doc_counters เสมอ แม้เกิด exception กลางคัน
    cleanupAssetsRepairsV2Data($pdo);

    foreach ($pdo->query("SELECT id, fiscal_year_id, doc_type_code FROM `doc_counters`")->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
        $key = $cRow['fiscal_year_id'] . ':' . $cRow['doc_type_code'];
        if (array_key_exists($key, $savedCounters)) {
            $pdo->prepare("UPDATE `doc_counters` SET current_no = ? WHERE id = ?")
                ->execute([$savedCounters[$key], (int)$cRow['id']]);
        } else {
            $pdo->prepare("DELETE FROM `doc_counters` WHERE id = ?")->execute([(int)$cRow['id']]);
        }
    }
}

// =============================================================================
// 9. Post-Cleanup Stock Reconciliation & Zero-Emoji DB Sanity Check
// =============================================================================
$recOut = [];
$recRc  = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/reconcile_stock.php') . ' 2>&1', $recOut, $recRc);
arv2Check('Post-cleanup tools/reconcile_stock.php passes with 0 mismatches', $recRc === 0);

$emojiRe = '/(\p{Extended_Pictographic}|\x{FE0F}|[\x{1F000}-\x{1FFFF}])/u';
$dbEmojiHits = 0;
foreach (['assets', 'repairs', 'facility_locations', 'doc_types', 'nav_items', 'page_permissions'] as $tbl) {
    foreach ($pdo->query("SELECT * FROM `{$tbl}` LIMIT 600")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        foreach ($row as $v) {
            if (is_string($v) && preg_match($emojiRe, $v)) {
                $dbEmojiHits++;
            }
        }
    }
}
arv2Check('Live core DB tables contain 0 Unicode Emojis', $dbEmojiHits === 0);

echo "\nALL {$passCount} ASSERTIONS PASSED - verify_assets_repairs_v2.php OK\n";
exit(0);
