<?php
// tools/verify_rbac_hardening.php
// End-to-End verification for RBAC Hardening (#8 findings #1, #2, #4, #5, #7, #8, #9, #10, #11).
// Cleans up all temporary __hardening_test_* rows in finally.
//
// Run: C:\xampp\php\php.exe tools/verify_rbac_hardening.php

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    $_SESSION = [];
}

require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/shared/permission.php';
require_once __DIR__ . '/../src/modules/shared/fiscal_year.php';
require_once __DIR__ . '/../src/modules/shared/doc_number.php';
require_once __DIR__ . '/../src/modules/shared/approval.php';
require_once __DIR__ . '/../src/modules/shared/attachments.php';
require_once __DIR__ . '/../src/modules/inventory/warehouses.php';
require_once __DIR__ . '/../src/modules/inventory/disposals_autopr.php';
require_once __DIR__ . '/../src/modules/assets/transfers.php';

class RbacHardeningVerifyFailed extends RuntimeException {}

const HRD_PREFIX = '__hardening_test_';

$passCount = 0;
function check(string $label, bool $cond): void
{
    global $passCount;
    echo ($cond ? 'PASS' : 'FAIL') . " - {$label}\n";
    if (!$cond) {
        throw new RbacHardeningVerifyFailed($label);
    }
    $passCount++;
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    echo "FAIL - no DB connection\n";
    exit(1);
}

$createdRepairIds   = [];
$createdReceiptIds  = [];
$createdDisposalIds = [];
$createdTransferIds = [];
$createdAssetIds    = [];

function cleanupHardeningTestData(
    PDO $pdo,
    array $repairIds,
    array $receiptIds,
    array $disposalIds,
    array $transferIds,
    array $assetIds
): void {
    if ($disposalIds) {
        $in = implode(',', array_fill(0, count($disposalIds), '?'));
        $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'stock_disposal' AND entity_id IN ({$in})")->execute($disposalIds);
        $pdo->prepare("DELETE FROM `stock_disposal_items` WHERE disposal_id IN ({$in})")->execute($disposalIds);
        $pdo->prepare("DELETE FROM `stock_disposals` WHERE id IN ({$in})")->execute($disposalIds);
    }
    if ($transferIds) {
        $in = implode(',', array_fill(0, count($transferIds), '?'));
        $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'asset_transfer' AND entity_id IN ({$in})")->execute($transferIds);
        $pdo->prepare("DELETE FROM `asset_transfer_items` WHERE transfer_id IN ({$in})")->execute($transferIds);
        $pdo->prepare("DELETE FROM `asset_transfers` WHERE id IN ({$in})")->execute($transferIds);
    }
    if ($receiptIds) {
        $in = implode(',', array_fill(0, count($receiptIds), '?'));
        $pdo->prepare("DELETE FROM `stock_receipt_items` WHERE receipt_id IN ({$in})")->execute($receiptIds);
        $pdo->prepare("DELETE FROM `stock_receipts` WHERE id IN ({$in})")->execute($receiptIds);
    }
    if ($repairIds) {
        $in = implode(',', array_fill(0, count($repairIds), '?'));
        $pdo->prepare("DELETE FROM `repairs` WHERE id IN ({$in})")->execute($repairIds);
    }
    if ($assetIds) {
        $in = implode(',', array_fill(0, count($assetIds), '?'));
        $pdo->prepare("DELETE FROM `assets` WHERE id IN ({$in})")->execute($assetIds);
    }

    // Fallback cleanup by prefix
    $pdo->prepare("DELETE FROM `repairs` WHERE serial_number LIKE ?")->execute([HRD_PREFIX . '%']);
    $pdo->prepare("DELETE FROM `assets` WHERE asset_code LIKE ?")->execute([HRD_PREFIX . '%']);
    $pdo->prepare("DELETE FROM `stock_receipts` WHERE note LIKE ?")->execute([HRD_PREFIX . '%']);
    $pdo->prepare("DELETE FROM `stock_disposals` WHERE note LIKE ?")->execute([HRD_PREFIX . '%']);
    $pdo->prepare("DELETE FROM `asset_transfers` WHERE reason LIKE ?")->execute([HRD_PREFIX . '%']);

    $uStmt = $pdo->prepare("SELECT id FROM `users` WHERE username LIKE ?");
    $uStmt->execute([HRD_PREFIX . '%']);
    $uIds = array_map('intval', $uStmt->fetchAll(PDO::FETCH_COLUMN));
    if ($uIds) {
        $inU = implode(',', array_fill(0, count($uIds), '?'));
        $pdo->prepare("DELETE FROM `user_warehouses` WHERE user_id IN ({$inU})")->execute($uIds);
        $pdo->prepare("DELETE FROM `user_roles` WHERE user_id IN ({$inU})")->execute($uIds);
        $pdo->prepare("DELETE FROM `users` WHERE id IN ({$inU})")->execute($uIds);
    }

    $pdo->prepare("DELETE FROM `audit_logs` WHERE description LIKE ?")->execute(['%' . HRD_PREFIX . '%']);
}

function makeHardeningUser(PDO $pdo, string $suffix, string $roleCode, int $deptId): int
{
    $uname = HRD_PREFIX . $suffix;
    $ins = $pdo->prepare(
        "INSERT INTO `users` (username, password, fullname, position, department, department_id, status)
         VALUES (?, '!', ?, 'ผู้ทดสอบ Hardening', 'แผนกทดสอบ', ?, 'active')"
    );
    $ins->execute([$uname, "Hardening Test {$suffix}", $deptId]);
    $uid = (int)$pdo->lastInsertId();

    $rStmt = $pdo->prepare("SELECT id FROM `roles` WHERE code = ?");
    $rStmt->execute([$roleCode]);
    $rid = (int)$rStmt->fetchColumn();
    if ($rid > 0) {
        $pdo->prepare("INSERT IGNORE INTO `user_roles` (user_id, role_id) VALUES (?, ?)")->execute([$uid, $rid]);
    }
    return $uid;
}

cleanupHardeningTestData($pdo, [], [], [], [], []);
$exitCode = 0;

try {
    $deptIds = array_map('intval', $pdo->query("SELECT id FROM `departments` ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN));
    check('0.1 พบหน่วยงานอย่างน้อย 2 แห่งสำหรับทดสอบข้ามแผนก', count($deptIds) >= 2);
    $deptA = $deptIds[0];
    $deptB = $deptIds[1];

    $fyId = currentFiscalYearId();
    check('0.2 มีปีงบประมาณปัจจุบันใช้งานอยู่', $fyId > 0);

    $whDrug = warehouseGetByCode('WH-DRUG');
    $whLab  = warehouseGetByCode('WH-LAB');
    check('0.3 พบคลัง WH-DRUG และ WH-LAB', $whDrug !== null && $whLab !== null);
    $whDrugId = (int)$whDrug['id'];
    $whLabId  = (int)$whLab['id'];

    $adminUid      = makeHardeningUser($pdo, 'admin', 'admin', $deptA);
    $supplyHeadUid = makeHardeningUser($pdo, 'supply_head', 'supply_head', $deptA);
    $supplyOffUid  = makeHardeningUser($pdo, 'supply_officer', 'supply_officer', $deptA);
    $storeDrugUid  = makeHardeningUser($pdo, 'store_drug', 'store_officer', $deptA);
    $storeNoneUid  = makeHardeningUser($pdo, 'store_none', 'store_officer', $deptA);
    $inspectorUid  = makeHardeningUser($pdo, 'inspector', 'inspector', $deptA);
    $techUid       = makeHardeningUser($pdo, 'tech', 'technician', $deptA);
    $staffAUid     = makeHardeningUser($pdo, 'staff_a', 'staff', $deptA);
    $staffBUid     = makeHardeningUser($pdo, 'staff_b', 'staff', $deptB);

    userWarehouseAssign($storeDrugUid, $whDrugId, [
        'access_level' => 'operator',
        'can_receive' => 1, 'can_issue' => 1, 'can_count' => 1, 'can_approve' => 0, 'can_close_period' => 0,
        'is_default' => 1,
    ], $adminUid);

    // =========================================================================
    // #8 Finding #1: public/pm/asset/vehicle_ems.php POST & UI gating
    // =========================================================================
    $emsSrc = file_get_contents(__DIR__ . '/../public/pm/asset/vehicle_ems.php');
    check('1.1 vehicle_ems.php บังคับ requirePermission(asset.asset.manage) ใน POST actions',
        $emsSrc !== false
        && strpos($emsSrc, "requirePermission('asset.asset.manage')") !== false
        && strpos($emsSrc, "can('asset.asset.manage'") !== false
    );

    // =========================================================================
    // #8 Finding #2: Attachment Download IDOR (repair, stock_*, asset_loan)
    // =========================================================================
    $pdo->prepare(
        "INSERT INTO `repairs` (staff_name, department, repair_location, model, serial_number, urgency, problem_description, status, user_id)
         VALUES ('Staff A', 'Dept A', 'Room 1', 'Printer', ?, 'ปกติ', 'Test IDOR', 'รอดำเนินการ', ?)"
    )->execute([HRD_PREFIX . 'REP-A', $staffAUid]);
    $repairAId = (int)$pdo->lastInsertId();
    $createdRepairIds[] = $repairAId;

    $repairAtt = [
        'entity_type' => 'repair',
        'entity_id'   => $repairAId,
        'uploaded_by' => $adminUid, // uploaded by someone else to isolate ownership check
        'deleted_at'  => null,
    ];
    check('2.1 canDownloadAttachment(repair): เจ้าของใบแจ้งซ่อมดาวน์โหลดได้',
        canDownloadAttachment($repairAtt, $staffAUid) === true
    );
    check('2.2 canDownloadAttachment(repair): staff คนอื่นถูกปฏิเสธ (กัน IDOR)',
        canDownloadAttachment($repairAtt, $staffBUid) === false
    );
    check('2.3 canDownloadAttachment(repair): technician (repair.repair.manage) ดาวน์โหลดได้',
        canDownloadAttachment($repairAtt, $techUid) === true
    );
    check('2.4 canDownloadAttachment(repair): ใบแจ้งซ่อมที่ไม่มีอยู่จริงถูกปฏิเสธ',
        canDownloadAttachment(['entity_type' => 'repair', 'entity_id' => 99999999, 'uploaded_by' => $adminUid, 'deleted_at' => null], $staffAUid) === false
    );

    // stock_receipt warehouse-scoped attachment check
    $pdo->prepare(
        "INSERT INTO `stock_receipts` (warehouse_id, doc_no, fiscal_year_id, receipt_date, source, status, note, created_by)
         VALUES (?, NULL, ?, CURDATE(), 'Test', 'draft', ?, ?)"
    )->execute([$whDrugId, $fyId, HRD_PREFIX . 'RCV-DRUG', $adminUid]);
    $rcvDrugId = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $rcvDrugId;

    $pdo->prepare(
        "INSERT INTO `stock_receipts` (warehouse_id, doc_no, fiscal_year_id, receipt_date, source, status, note, created_by)
         VALUES (?, NULL, ?, CURDATE(), 'Test', 'draft', ?, ?)"
    )->execute([$whLabId, $fyId, HRD_PREFIX . 'RCV-LAB', $adminUid]);
    $rcvLabId = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $rcvLabId;

    $attDrug = ['entity_type' => 'stock_receipt', 'entity_id' => $rcvDrugId, 'uploaded_by' => $adminUid, 'deleted_at' => null];
    $attLab  = ['entity_type' => 'stock_receipt', 'entity_id' => $rcvLabId,  'uploaded_by' => $adminUid, 'deleted_at' => null];

    check('2.5 canDownloadAttachment(stock_receipt): เจ้าหน้าที่คลังยาโหลดไฟล์คลังยาได้ แต่โหลดคลังแล็บไม่ได้',
        canDownloadAttachment($attDrug, $storeDrugUid) === true
        && canDownloadAttachment($attLab, $storeDrugUid) === false
    );
    check('2.6 canDownloadAttachment(stock_receipt): เจ้าหน้าที่คลังที่ยังไม่มอบคลังถูกปฏิเสธ',
        canDownloadAttachment($attDrug, $storeNoneUid) === false
    );

    // asset_loan attachment check
    $attAssetLoan = ['entity_type' => 'asset_loan', 'entity_id' => 1, 'uploaded_by' => $adminUid, 'deleted_at' => null];
    check('2.7 canDownloadAttachment(asset_loan): inspector (asset.asset.view เท่านั้น) ถูกปฏิเสธ แต่ supply_officer (asset.asset.manage) โหลดได้',
        canDownloadAttachment($attAssetLoan, $inspectorUid) === false
        && canDownloadAttachment($attAssetLoan, $supplyOffUid) === true
    );

    // =========================================================================
    // #8 Finding #4: contract.contract.view vs contract.contract.manage for inspector
    // =========================================================================
    check('4.1 inspector มีสิทธิ์ contract.contract.view แต่ไม่มี contract.contract.manage (แก้ SoD)',
        can('contract.contract.view', $inspectorUid) === true
        && can('contract.contract.manage', $inspectorUid) === false
    );
    check('4.2 supply_officer และ supply_head มีทั้ง contract.contract.view และ contract.contract.manage',
        can('contract.contract.view', $supplyOffUid) === true
        && can('contract.contract.manage', $supplyOffUid) === true
        && can('contract.contract.view', $supplyHeadUid) === true
        && can('contract.contract.manage', $supplyHeadUid) === true
    );
    $contractPagePerm = pageRequiredPermission('pm/contract/contract.php');
    check('4.3 page_permissions ของ pm/contract/contract.php เป็น contract.contract.view|contract.contract.manage',
        $contractPagePerm['known'] === true
        && $contractPagePerm['permission'] === 'contract.contract.view|contract.contract.manage'
    );
    $contractSrc = file_get_contents(__DIR__ . '/../public/pm/contract/contract.php');
    check('4.4 public/pm/contract/contract.php บังคับ requirePermission(contract.contract.manage) ใน POST',
        $contractSrc !== false
        && strpos($contractSrc, "requirePermission('contract.contract.manage')") !== false
    );

    // =========================================================================
    // #8 Finding #5: Stock Disposal & Auto-PR service-layer RBAC
    // =========================================================================
    $pdo->prepare(
        "INSERT INTO `stock_disposals` (warehouse_id, doc_no, fiscal_year_id, disposal_date, disposal_reason, note, status, total_value, created_by)
         VALUES (?, ?, ?, CURDATE(), 'expired', ?, 'pending', 100.00, ?)"
    )->execute([$whDrugId, HRD_PREFIX . 'DSP-1', $fyId, HRD_PREFIX . 'disposal', $storeDrugUid]);
    $dispId = (int)$pdo->lastInsertId();
    $createdDisposalIds[] = $dispId;

    $storeBlockedDisposal = false;
    try {
        decideStockDisposal($dispId, 'reject', 'test', $storeDrugUid);
    } catch (RuntimeException $e) {
        $storeBlockedDisposal = true;
    }
    check('5.1 decideStockDisposal() ปฏิเสธ store_officer (ไม่มีสิทธิ์อนุมัติ / เป็นผู้สร้างเอง)', $storeBlockedDisposal);

    // Another store_officer with can_count=1 on WH-DRUG (not creator) must STILL be blocked (no inventory.material.manage approval)
    $storeDrug2Uid = makeHardeningUser($pdo, 'store_drug2', 'store_officer', $deptA);
    userWarehouseAssign($storeDrug2Uid, $whDrugId, ['access_level' => 'operator', 'can_count' => 1], $adminUid);
    $store2BlockedDisposal = false;
    try {
        decideStockDisposal($dispId, 'reject', 'test', $storeDrug2Uid);
    } catch (RuntimeException $e) {
        $store2BlockedDisposal = true;
    }
    check('5.2 decideStockDisposal() ปฏิเสธ store_officer คนอื่นที่มีแค่ inventory.material.manage (can_count=1)', $store2BlockedDisposal);

    // supply_head (non-creator) CAN reject
    decideStockDisposal($dispId, 'reject', 'ทดสอบปฏิเสธโดยหัวหน้าพัสดุ', $supplyHeadUid);
    $dispAfter = $pdo->query("SELECT status FROM `stock_disposals` WHERE id = {$dispId}")->fetchColumn();
    check('5.3 decideStockDisposal() อนุญาต supply_head (ไม่ใช่ผู้สร้าง) ตัดสินใจได้', $dispAfter === 'rejected');

    // generateAutoPrFromLowStock() blocks store_officer (no procurement.request.create)
    $autoPrBlocked = false;
    try {
        generateAutoPrFromLowStock($whDrugId, [1], $storeDrugUid);
    } catch (RuntimeException $e) {
        $autoPrBlocked = true;
    }
    check('5.4 generateAutoPrFromLowStock() ปฏิเสธ store_officer ที่ไม่มีสิทธิ์ procurement.request.create', $autoPrBlocked);

    // =========================================================================
    // #8 Finding #7: Asset Transfer approval strictly requires asset.disposal.approve
    // =========================================================================
    $pdo->prepare(
        "INSERT INTO `assets` (asset_code, name, category, status, fiscal_year, received_date, quantity, price, department_id)
         VALUES (?, ?, 'computer', 'ส่งซ่อม', 2569, CURDATE(), 1, 25000.00, ?)"
    )->execute([HRD_PREFIX . 'AST-1', HRD_PREFIX . 'Test Asset', $deptA]);
    $assetId = (int)$pdo->lastInsertId();
    $createdAssetIds[] = $assetId;

    $pdo->prepare(
        "INSERT INTO `asset_transfers` (doc_no, fiscal_year_id, transfer_date, from_department_id, to_department_id, reason, status, created_by)
         VALUES (?, ?, CURDATE(), ?, ?, ?, 'pending', ?)"
    )->execute([HRD_PREFIX . 'ATR-1', $fyId, $deptA, $deptB, HRD_PREFIX . 'transfer', $supplyOffUid]);
    $trnId = (int)$pdo->lastInsertId();
    $createdTransferIds[] = $trnId;

    $techBlockedTrn = false;
    try {
        decideAssetTransfer($trnId, 'approve', 'test', $techUid);
    } catch (RuntimeException $e) {
        $techBlockedTrn = true;
    }
    check('7.1 decideAssetTransfer() ปฏิเสธ technician (มีแค่ asset.asset.manage ไม่มี asset.disposal.approve)', $techBlockedTrn);

    // supply_head (has asset.disposal.approve, not creator) CAN reject
    decideAssetTransfer($trnId, 'reject', 'ทดสอบปฏิเสธโอนย้ายครุภัณฑ์', $supplyHeadUid);
    $trnAfter = $pdo->query("SELECT status FROM `asset_transfers` WHERE id = {$trnId}")->fetchColumn();
    check('7.2 decideAssetTransfer() อนุญาต supply_head (มี asset.disposal.approve และไม่ใช่ผู้สร้าง)', $trnAfter === 'rejected');

    $assetTrnPageSrc = file_get_contents(__DIR__ . '/../public/pm/asset/transfer.php');
    check('7.3 public/pm/asset/transfer.php บังคับ requirePermission(asset.disposal.approve) ใน POST decide',
        $assetTrnPageSrc !== false
        && strpos($assetTrnPageSrc, "requirePermission('asset.disposal.approve')") !== false
    );

    // =========================================================================
    // #8 Finding #8: public/pm/index.php domain-gated SQL & Bento KPIs
    // =========================================================================
    $pmIndexSrc = file_get_contents(__DIR__ . '/../public/pm/index.php');
    check('8.1 public/pm/index.php ผูก SQL query และ Bento KPI ตามสิทธิ์รายโมดูล',
        $pmIndexSrc !== false
        && strpos($pmIndexSrc, 'if ($canInvView)') !== false
        && strpos($pmIndexSrc, 'if ($canAssetView)') !== false
        && strpos($pmIndexSrc, 'if ($canPlanView)') !== false
        && strpos($pmIndexSrc, 'if ($canConView)') !== false
        && strpos($pmIndexSrc, 'if ($canAuditView)') !== false
    );

    // =========================================================================
    // #8 Finding #9: nav_items vs page_permissions alignment in live DB
    // =========================================================================
    $alignedPages = [
        'pm/contract/contract.php'   => 'contract.contract.view|contract.contract.manage',
        'pm/asset/depreciation.php'  => 'asset.asset.view|asset.depreciation.run',
        'pm/asset/disposal.php'      => 'asset.asset.manage|asset.disposal.approve',
        'pm/procurement/request.php' => 'procurement.request.create|procurement.request.approve',
    ];
    $navStmt = $pdo->prepare("SELECT permission_code FROM `nav_items` WHERE url = ? AND is_active = 1 LIMIT 1");
    foreach ($alignedPages as $url => $expectedPerm) {
        $pp = pageRequiredPermission($url);
        $navStmt->execute([$url]);
        $navPerm = $navStmt->fetchColumn();
        check("9.1 {$url}: page_permissions และ nav_items ตรงกัน ({$expectedPerm})",
            $pp['known'] === true
            && $pp['permission'] === $expectedPerm
            && $navPerm === $expectedPerm
        );
    }

    // =========================================================================
    // #8 Finding #10: public/scan.php cross-department sensitive metadata masking
    // =========================================================================
    $scanSrc = file_get_contents(__DIR__ . '/../public/scan.php');
    check('10.1 public/scan.php ปกปิดข้อมูลอ่อนไหวข้ามแผนกเมื่อไม่มีสิทธิ์ asset.asset.view / repair.repair.manage',
        $scanSrc !== false
        && strpos($scanSrc, '$maskSensitiveAssetMeta') !== false
    );

    // =========================================================================
    // #8 Finding #11: public/api/test_connection.php fail-closed on DB outage
    // =========================================================================
    $tcSrc = file_get_contents(__DIR__ . '/../public/api/test_connection.php');
    check('11.1 public/api/test_connection.php ตั้งค่า $setup_done = true แบบ fail-closed เมื่อมี .env',
        $tcSrc !== false
        && preg_match('/\$setup_done\s*=\s*true\s*;/', $tcSrc) === 1
        && strpos($tcSrc, 'http_response_code(403)') !== false
    );

    // =========================================================================
    // 12. Zero Unicode Emojis & Zero Unicode Arrows across all modified files
    // =========================================================================
    $modifiedFiles = [
        __DIR__ . '/../src/modules/shared/attachments.php',
        __DIR__ . '/../public/pm/contract/contract.php',
        __DIR__ . '/../public/pm/asset/vehicle_ems.php',
        __DIR__ . '/../src/modules/assets/transfers.php',
        __DIR__ . '/../public/pm/asset/transfer.php',
        __DIR__ . '/../src/modules/inventory/disposals_autopr.php',
        __DIR__ . '/../public/pm/index.php',
        __DIR__ . '/../public/scan.php',
        __DIR__ . '/../public/api/test_connection.php',
    ];
    $emojiPattern = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}]/u';
    $arrowPattern = '/[\x{2190}-\x{21FF}\x{2794}-\x{27BF}]/u';
    $emojiHits = [];
    $arrowHits = [];
    foreach ($modifiedFiles as $mf) {
        $src = file_get_contents($mf);
        if ($src === false) {
            continue;
        }
        $rel = str_replace(realpath(__DIR__ . '/..') . DIRECTORY_SEPARATOR, '', realpath($mf) ?: $mf);
        if (preg_match($emojiPattern, $src)) {
            $emojiHits[] = $rel;
        }
        if (strpos($rel, 'public' . DIRECTORY_SEPARATOR) === 0 && preg_match($arrowPattern, $src)) {
            $arrowHits[] = $rel;
        }
    }
    check('12.1 Zero Unicode emojis across all 9 hardening PHP files' . ($emojiHits ? ' — FOUND: ' . implode(', ', $emojiHits) : ''), empty($emojiHits));
    check('12.2 Zero Unicode arrows across all 6 hardening public/ UI PHP files' . ($arrowHits ? ' — FOUND: ' . implode(', ', $arrowHits) : ''), empty($arrowHits));

} catch (RbacHardeningVerifyFailed $e) {
    $exitCode = 1;
} finally {
    cleanupHardeningTestData($pdo, $createdRepairIds, $createdReceiptIds, $createdDisposalIds, $createdTransferIds, $createdAssetIds);
    $remUsers = (int)$pdo->query("SELECT COUNT(*) FROM `users` WHERE username LIKE '__hardening_test_%'")->fetchColumn();
    if ($remUsers > 0) {
        echo "FAIL - cleanup left {$remUsers} test users\n";
        $exitCode = 1;
    } else {
        echo "PASS - cleanup removed all __hardening_test_ rows\n";
    }
}

echo "\n" . ($exitCode === 0 ? "ALL {$passCount} RBAC HARDENING CHECKS PASSED\n" : "HARDENING VERIFICATION FAILED\n");
exit($exitCode);
