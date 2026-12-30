<?php
// tools/verify_warehouse_rbac_strict.php
// End-to-End verification for Strict Per-Warehouse RBAC, Dynamic Warehouse Nav,
// page_permissions seed, and Zero-Emoji / Zero-Arrow compliance.
//
// Run: C:\xampp\php\php.exe tools/verify_warehouse_rbac_strict.php

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    $_SESSION = [];
}

require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/shared/permission.php';
require_once __DIR__ . '/../src/modules/inventory/warehouses.php';
require_once __DIR__ . '/../src/modules/shared/nav.php';

class StrictRbacVerifyFailed extends RuntimeException {}

const STRICT_TEST_PREFIX = '__strict_rbac_test_';

$passCount = 0;
function check(string $label, bool $cond): void
{
    global $passCount;
    echo ($cond ? 'PASS' : 'FAIL') . " - {$label}\n";
    if (!$cond) {
        throw new StrictRbacVerifyFailed($label);
    }
    $passCount++;
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    echo "FAIL - no DB connection\n";
    exit(1);
}

/**
 * Remove all temporary test users, roles, and assignments created by this script.
 */
function cleanupStrictTestData(PDO $pdo): void
{
    $uStmt = $pdo->prepare("SELECT id FROM `users` WHERE username LIKE ?");
    $uStmt->execute([STRICT_TEST_PREFIX . '%']);
    $userIds = array_map('intval', $uStmt->fetchAll(PDO::FETCH_COLUMN));
    if ($userIds) {
        $in = implode(',', array_fill(0, count($userIds), '?'));
        $pdo->prepare("DELETE FROM `user_warehouses` WHERE user_id IN ({$in})")->execute($userIds);
        $pdo->prepare("DELETE FROM `user_roles` WHERE user_id IN ({$in})")->execute($userIds);
        $pdo->prepare("DELETE FROM `users` WHERE id IN ({$in})")->execute($userIds);
    }

    $rStmt = $pdo->prepare("SELECT id FROM `roles` WHERE code LIKE ?");
    $rStmt->execute([STRICT_TEST_PREFIX . '%']);
    $roleIds = array_map('intval', $rStmt->fetchAll(PDO::FETCH_COLUMN));
    if ($roleIds) {
        $inR = implode(',', array_fill(0, count($roleIds), '?'));
        $pdo->prepare("DELETE FROM `role_permissions` WHERE role_id IN ({$inR})")->execute($roleIds);
        $pdo->prepare("DELETE FROM `user_roles` WHERE role_id IN ({$inR})")->execute($roleIds);
        $pdo->prepare("DELETE FROM `roles` WHERE id IN ({$inR})")->execute($roleIds);
    }

    $pdo->prepare("DELETE FROM `audit_logs` WHERE description LIKE ?")->execute(['%' . STRICT_TEST_PREFIX . '%']);
}

function createStrictTestUser(PDO $pdo, string $suffix, array $roleCodes, int $deptId): int
{
    $username = STRICT_TEST_PREFIX . $suffix;
    $ins = $pdo->prepare(
        "INSERT INTO `users` (username, password, fullname, position, department, department_id, status)
         VALUES (?, '!', ?, 'ผู้ทดสอบ RBAC', 'แผนกทดสอบ', ?, 'active')"
    );
    $ins->execute([$username, "Strict RBAC Test {$suffix}", $deptId]);
    $uid = (int)$pdo->lastInsertId();

    $rStmt = $pdo->prepare("SELECT id FROM `roles` WHERE code = ?");
    $urIns = $pdo->prepare("INSERT IGNORE INTO `user_roles` (user_id, role_id) VALUES (?, ?)");
    foreach ($roleCodes as $code) {
        $rStmt->execute([$code]);
        $rid = (int)$rStmt->fetchColumn();
        if ($rid > 0) {
            $urIns->execute([$uid, $rid]);
        }
    }
    return $uid;
}

/** Collect all URLs from a navTree() recursively */
function collectNavUrls(array $nodes): array
{
    $urls = [];
    foreach ($nodes as $n) {
        if (!empty($n['url'])) {
            $urls[] = (string)$n['url'];
        }
        if (!empty($n['children'])) {
            $urls = array_merge($urls, collectNavUrls($n['children']));
        }
    }
    return $urls;
}

cleanupStrictTestData($pdo);
$exitCode = 0;

try {
    $deptId = (int)$pdo->query("SELECT id FROM `departments` ORDER BY id LIMIT 1")->fetchColumn();
    check('0.1 พบข้อมูลหน่วยงานอย่างน้อย 1 แถว', $deptId > 0);

    $whGen  = warehouseGetByCode('WH-GEN');
    $whDrug = warehouseGetByCode('WH-DRUG');
    $whLab  = warehouseGetByCode('WH-LAB');
    check('0.2 พบคลังมาตรฐาน WH-GEN, WH-DRUG, WH-LAB ในฐานข้อมูล',
        $whGen !== null && $whDrug !== null && $whLab !== null
    );
    $whGenId  = (int)$whGen['id'];
    $whDrugId = (int)$whDrug['id'];
    $whLabId  = (int)$whLab['id'];

    $activeWarehouses = warehouseList(['is_active' => 1]);
    check('0.3 มีคลังวัสดุที่เปิดใช้งานอยู่จริง', count($activeWarehouses) >= 3);

    // สร้าง role ชั่วคราวที่มีสิทธิ์ inventory ครบทุกตัว (รวม inventory.requisition.approve scope=all และ inventory.period.close)
    // แต่ไม่ใช่ admin / supply_head เพื่อทดสอบ granular flags ทุกตัวแบบ non-global
    $fullInvRoleCode = STRICT_TEST_PREFIX . 'wh_ops';
    $pdo->prepare(
        "INSERT INTO `roles` (code, name_th, description, is_system, sort_order)
         VALUES (?, 'บทบาททดสอบคลังแบบละเอียด', 'ชั่วคราวสำหรับทดสอบ granular flags', 0, 999)"
    )->execute([$fullInvRoleCode]);
    $fullInvRoleId = (int)$pdo->lastInsertId();
    $pdo->prepare(
        "INSERT INTO `role_permissions` (role_id, permission_id, scope)
         SELECT ?, id, 'all' FROM `permissions`
         WHERE code IN (
             'core.index.view',
             'inventory.material.view',
             'inventory.material.manage',
             'inventory.receipt.create',
             'inventory.requisition.create',
             'inventory.requisition.approve',
             'inventory.requisition.issue',
             'inventory.period.close'
         )"
    )->execute([$fullInvRoleId]);

    $adminUid       = createStrictTestUser($pdo, 'admin', ['admin'], $deptId);
    $supplyHeadUid  = createStrictTestUser($pdo, 'supply_head', ['supply_head'], $deptId);
    $singleDrugUid  = createStrictTestUser($pdo, 'single_drug', ['store_officer'], $deptId);
    $unassignedUid  = createStrictTestUser($pdo, 'unassigned_store', ['store_officer'], $deptId);
    $staffUid       = createStrictTestUser($pdo, 'staff', ['staff'], $deptId);
    $deptHeadUid    = createStrictTestUser($pdo, 'dept_head', ['dept_head'], $deptId);

    // Granular flag test users (non-global, holding all inventory.* permissions at system level)
    $viewerUid      = createStrictTestUser($pdo, 'flag_viewer', [$fullInvRoleCode], $deptId);
    $receiverUid    = createStrictTestUser($pdo, 'flag_receive', [$fullInvRoleCode], $deptId);
    $issuerUid      = createStrictTestUser($pdo, 'flag_issue', [$fullInvRoleCode], $deptId);
    $approverUid    = createStrictTestUser($pdo, 'flag_approve', [$fullInvRoleCode], $deptId);
    $counterUid     = createStrictTestUser($pdo, 'flag_count', [$fullInvRoleCode], $deptId);
    $closerUid      = createStrictTestUser($pdo, 'flag_close', [$fullInvRoleCode], $deptId);
    $managerUid     = createStrictTestUser($pdo, 'flag_manager', [$fullInvRoleCode], $deptId);
    $multiWhUid     = createStrictTestUser($pdo, 'multi_wh', ['store_officer'], $deptId);

    // มอบสิทธิ์ user_warehouses
    userWarehouseAssign($singleDrugUid, $whDrugId, [
        'access_level' => 'operator',
        'can_receive'  => 1,
        'can_issue'    => 1,
        'can_approve'  => 0,
        'can_count'    => 1,
        'can_close_period' => 0,
        'is_default'   => 1,
    ], $adminUid);

    userWarehouseAssign($viewerUid, $whDrugId, [
        'access_level' => 'viewer',
        'can_receive' => 0, 'can_issue' => 0, 'can_approve' => 0, 'can_count' => 0, 'can_close_period' => 0,
    ], $adminUid);

    userWarehouseAssign($receiverUid, $whDrugId, [
        'access_level' => 'operator',
        'can_receive' => 1, 'can_issue' => 0, 'can_approve' => 0, 'can_count' => 0, 'can_close_period' => 0,
    ], $adminUid);

    userWarehouseAssign($issuerUid, $whDrugId, [
        'access_level' => 'operator',
        'can_receive' => 0, 'can_issue' => 1, 'can_approve' => 0, 'can_count' => 0, 'can_close_period' => 0,
    ], $adminUid);

    userWarehouseAssign($approverUid, $whDrugId, [
        'access_level' => 'approver',
        'can_receive' => 0, 'can_issue' => 0, 'can_approve' => 1, 'can_count' => 0, 'can_close_period' => 0,
    ], $adminUid);

    userWarehouseAssign($counterUid, $whDrugId, [
        'access_level' => 'operator',
        'can_receive' => 0, 'can_issue' => 0, 'can_approve' => 0, 'can_count' => 1, 'can_close_period' => 0,
    ], $adminUid);

    userWarehouseAssign($closerUid, $whDrugId, [
        'access_level' => 'operator',
        'can_receive' => 0, 'can_issue' => 0, 'can_approve' => 0, 'can_count' => 0, 'can_close_period' => 1,
    ], $adminUid);

    userWarehouseAssign($managerUid, $whDrugId, [
        'access_level' => 'manager',
        'can_receive' => 0, 'can_issue' => 0, 'can_approve' => 0, 'can_count' => 0, 'can_close_period' => 0,
    ], $adminUid);

    userWarehouseAssign($multiWhUid, $whDrugId, ['access_level' => 'operator', 'can_receive' => 1, 'is_default' => 0], $adminUid);
    userWarehouseAssign($multiWhUid, $whLabId,  ['access_level' => 'operator', 'can_issue' => 1,   'is_default' => 1], $adminUid);

    // =========================================================================
    // 1. Strict canOnWarehouse()
    // =========================================================================
    foreach ([$whGenId, $whDrugId, $whLabId] as $wid) {
        check("1.1 admin มีสิทธิ์ครบทุกคลัง (wh={$wid})",
            canOnWarehouse('inventory.material.view', $wid, $adminUid)
            && canOnWarehouse('inventory.receipt.create', $wid, $adminUid)
            && canOnWarehouse('inventory.requisition.issue', $wid, $adminUid)
            && canOnWarehouse('inventory.material.manage', $wid, $adminUid)
            && canOnWarehouse('inventory.period.close', $wid, $adminUid)
        );
        check("1.2 supply_head มีสิทธิ์ครบทุกคลัง (wh={$wid})",
            canOnWarehouse('inventory.material.view', $wid, $supplyHeadUid)
            && canOnWarehouse('inventory.receipt.create', $wid, $supplyHeadUid)
            && canOnWarehouse('inventory.requisition.issue', $wid, $supplyHeadUid)
            && canOnWarehouse('inventory.material.manage', $wid, $supplyHeadUid)
            && canOnWarehouse('inventory.period.close', $wid, $supplyHeadUid)
        );
    }

    // Single-warehouse store_officer (WH-DRUG only)
    check('1.3 store_officer ประจำ WH-DRUG ใช้งาน WH-DRUG ได้ตามธงสิทธิ์',
        canOnWarehouse('inventory.material.view', $whDrugId, $singleDrugUid) === true
        && canOnWarehouse('inventory.receipt.create', $whDrugId, $singleDrugUid) === true
        && canOnWarehouse('inventory.requisition.issue', $whDrugId, $singleDrugUid) === true
        && canOnWarehouse('inventory.material.manage', $whDrugId, $singleDrugUid) === true
    );
    check('1.4 store_officer ประจำ WH-DRUG ถูกปฏิเสธทุกสิทธิ์บน WH-GEN และ WH-LAB',
        canOnWarehouse('inventory.material.view', $whGenId, $singleDrugUid) === false
        && canOnWarehouse('inventory.receipt.create', $whGenId, $singleDrugUid) === false
        && canOnWarehouse('inventory.requisition.issue', $whGenId, $singleDrugUid) === false
        && canOnWarehouse('inventory.material.manage', $whGenId, $singleDrugUid) === false
        && canOnWarehouse('inventory.material.view', $whLabId, $singleDrugUid) === false
        && canOnWarehouse('inventory.receipt.create', $whLabId, $singleDrugUid) === false
        && canOnWarehouse('inventory.requisition.issue', $whLabId, $singleDrugUid) === false
        && canOnWarehouse('inventory.material.manage', $whLabId, $singleDrugUid) === false
    );

    // Unassigned store_officer (0 rows in user_warehouses) -> DENIED on all warehouses including WH 1!
    foreach (array_unique([1, $whGenId, $whDrugId, $whLabId]) as $wid) {
        check("1.5 unassigned store_officer (0 แถว) ถูกปฏิเสธทุกสิทธิ์บนคลัง #{$wid} (รวมคลัง 1)",
            canOnWarehouse('inventory.material.view', $wid, $unassignedUid) === false
            && canOnWarehouse('inventory.receipt.create', $wid, $unassignedUid) === false
            && canOnWarehouse('inventory.requisition.issue', $wid, $unassignedUid) === false
            && canOnWarehouse('inventory.material.manage', $wid, $unassignedUid) === false
        );
    }

    // Granular flags on WH-DRUG
    check('1.6 viewer: ดูได้อย่างเดียว แต่รับเข้า/จ่าย/อนุมัติ/จัดการ/ปิดงวดไม่ได้',
        canOnWarehouse('inventory.material.view', $whDrugId, $viewerUid) === true
        && canOnWarehouse('inventory.receipt.create', $whDrugId, $viewerUid) === false
        && canOnWarehouse('inventory.requisition.issue', $whDrugId, $viewerUid) === false
        && canOnWarehouse('inventory.requisition.approve', $whDrugId, $viewerUid) === false
        && canOnWarehouse('inventory.material.manage', $whDrugId, $viewerUid) === false
        && canOnWarehouse('inventory.period.close', $whDrugId, $viewerUid) === false
    );
    check('1.7 can_receive=1: รับเข้าได้ แต่จ่าย/อนุมัติ/จัดการ/ปิดงวดไม่ได้',
        canOnWarehouse('inventory.receipt.create', $whDrugId, $receiverUid) === true
        && canOnWarehouse('inventory.requisition.issue', $whDrugId, $receiverUid) === false
        && canOnWarehouse('inventory.requisition.approve', $whDrugId, $receiverUid) === false
        && canOnWarehouse('inventory.material.manage', $whDrugId, $receiverUid) === false
        && canOnWarehouse('inventory.period.close', $whDrugId, $receiverUid) === false
    );
    check('1.8 can_issue=1: จ่ายได้ แต่รับเข้า/อนุมัติ/จัดการ/ปิดงวดไม่ได้',
        canOnWarehouse('inventory.requisition.issue', $whDrugId, $issuerUid) === true
        && canOnWarehouse('inventory.receipt.create', $whDrugId, $issuerUid) === false
        && canOnWarehouse('inventory.requisition.approve', $whDrugId, $issuerUid) === false
        && canOnWarehouse('inventory.material.manage', $whDrugId, $issuerUid) === false
        && canOnWarehouse('inventory.period.close', $whDrugId, $issuerUid) === false
    );
    check('1.9 can_approve=1 / approver: อนุมัติได้ แต่รับเข้า/จ่าย/จัดการ/ปิดงวดไม่ได้',
        canOnWarehouse('inventory.requisition.approve', $whDrugId, $approverUid) === true
        && canOnWarehouse('inventory.receipt.create', $whDrugId, $approverUid) === false
        && canOnWarehouse('inventory.requisition.issue', $whDrugId, $approverUid) === false
        && canOnWarehouse('inventory.material.manage', $whDrugId, $approverUid) === false
        && canOnWarehouse('inventory.period.close', $whDrugId, $approverUid) === false
    );
    check('1.10 can_count=1: จัดการ/ตรวจนับ (inventory.material.manage) ได้ แต่รับเข้า/จ่าย/อนุมัติ/ปิดงวดไม่ได้',
        canOnWarehouse('inventory.material.manage', $whDrugId, $counterUid) === true
        && canOnWarehouse('inventory.receipt.create', $whDrugId, $counterUid) === false
        && canOnWarehouse('inventory.requisition.issue', $whDrugId, $counterUid) === false
        && canOnWarehouse('inventory.requisition.approve', $whDrugId, $counterUid) === false
        && canOnWarehouse('inventory.period.close', $whDrugId, $counterUid) === false
    );
    check('1.11 can_close_period=1: ปิดงวด (inventory.period.close) ได้ แต่รับเข้า/จ่าย/อนุมัติ/จัดการไม่ได้',
        canOnWarehouse('inventory.period.close', $whDrugId, $closerUid) === true
        && canOnWarehouse('inventory.receipt.create', $whDrugId, $closerUid) === false
        && canOnWarehouse('inventory.requisition.issue', $whDrugId, $closerUid) === false
        && canOnWarehouse('inventory.requisition.approve', $whDrugId, $closerUid) === false
        && canOnWarehouse('inventory.material.manage', $whDrugId, $closerUid) === false
    );
    check('1.12 access_level=manager: ผ่านทุกสิทธิ์คลังบน WH-DRUG แต่ยังถูกปฏิเสธบน WH-LAB',
        canOnWarehouse('inventory.material.view', $whDrugId, $managerUid) === true
        && canOnWarehouse('inventory.receipt.create', $whDrugId, $managerUid) === true
        && canOnWarehouse('inventory.requisition.issue', $whDrugId, $managerUid) === true
        && canOnWarehouse('inventory.requisition.approve', $whDrugId, $managerUid) === true
        && canOnWarehouse('inventory.material.manage', $whDrugId, $managerUid) === true
        && canOnWarehouse('inventory.period.close', $whDrugId, $managerUid) === true
        && canOnWarehouse('inventory.material.view', $whLabId, $managerUid) === false
    );

    // OR-piped permissions and fail-closed unknown permission
    check('1.13 OR-piped permissions ทำงานถูกต้อง (receiver ผ่าน receipt|manage บน WH-DRUG แต่ไม่ผ่านบน WH-LAB)',
        canOnWarehouse('inventory.receipt.create|inventory.material.manage', $whDrugId, $receiverUid) === true
        && canOnWarehouse('inventory.receipt.create|inventory.material.manage', $whLabId, $receiverUid) === false
        && canOnWarehouse('inventory.requisition.issue|inventory.material.manage', $whDrugId, $receiverUid) === false
    );
    check('1.14 Fail-closed: permission นอกกลุ่มคลัง (core.index.view) คืน false สำหรับ operator',
        canOnWarehouse('core.index.view', $whDrugId, $receiverUid) === false
    );

    // staff with inventory.requisition.create
    check('1.15 staff สร้างใบเบิกไปยังคลังใดก็ได้ แต่ดู/รับเข้า/จ่ายไม่ได้',
        canOnWarehouse('inventory.requisition.create', $whGenId, $staffUid) === true
        && canOnWarehouse('inventory.requisition.create', $whDrugId, $staffUid) === true
        && canOnWarehouse('inventory.requisition.create', $whLabId, $staffUid) === true
        && canOnWarehouse('inventory.material.view', $whGenId, $staffUid) === false
        && canOnWarehouse('inventory.receipt.create', $whDrugId, $staffUid) === false
        && canOnWarehouse('inventory.requisition.issue', $whLabId, $staffUid) === false
    );

    // dept_head with department-scoped inventory.requisition.approve
    check('1.16 dept_head อนุมัติใบเบิกระดับแผนกข้ามคลังได้ แต่ดูสต็อกคลังที่ไม่ได้รับมอบหมายไม่ได้',
        canOnWarehouse('inventory.requisition.approve', $whDrugId, $deptHeadUid) === true
        && canOnWarehouse('inventory.material.view', $whDrugId, $deptHeadUid) === false
    );

    // Warehouse helpers
    check('1.17 userAllowedWarehouses() และ defaultWarehouseIdForUser() เข้มงวด',
        count(userAllowedWarehouses($unassignedUid)) === 0
        && defaultWarehouseIdForUser($unassignedUid) === 0
        && count(userAllowedWarehouses($singleDrugUid)) === 1
        && (int)userAllowedWarehouses($singleDrugUid)[0]['id'] === $whDrugId
        && defaultWarehouseIdForUser($singleDrugUid) === $whDrugId
        && defaultWarehouseIdForUser($multiWhUid) === $whLabId // is_default=1 on WH-LAB
    );
    check('1.18 canAccessWarehouseHub() อนุญาตเฉพาะ global หรือผู้ใช้ที่มี >1 คลัง',
        canAccessWarehouseHub($adminUid) === true
        && canAccessWarehouseHub($supplyHeadUid) === true
        && canAccessWarehouseHub($multiWhUid) === true
        && canAccessWarehouseHub($singleDrugUid) === false
        && canAccessWarehouseHub($unassignedUid) === false
    );

    // =========================================================================
    // 2. navTree() dynamic warehouse items & active highlight
    // =========================================================================
    $adminUrls      = collectNavUrls(navTree($adminUid));
    $singleUrls     = collectNavUrls(navTree($singleDrugUid));
    $unassignedUrls = collectNavUrls(navTree($unassignedUid));

    $allActiveWhUrls = array_map(
        static fn($w) => 'pm/inventory/warehouse.php?id=' . (int)$w['id'],
        $activeWarehouses
    );
    $missingForAdmin = array_diff($allActiveWhUrls, $adminUrls);
    check('2.1 Global user (admin) เห็นลิงก์ pm/inventory/warehouse.php?id=... ครบทุกคลังที่เปิดใช้งาน (' . count($allActiveWhUrls) . ' คลัง)',
        empty($missingForAdmin)
    );

    $singleWhUrls = array_values(array_filter(
        $singleUrls,
        static fn($u) => strpos($u, 'pm/inventory/warehouse.php?id=') === 0
    ));
    check('2.2 Single-warehouse user เห็นเฉพาะคลังที่ได้รับมอบหมาย (WH-DRUG) เพียง 1 ลิงก์',
        count($singleWhUrls) === 1
        && $singleWhUrls[0] === 'pm/inventory/warehouse.php?id=' . $whDrugId
    );

    $unassignedWhUrls = array_values(array_filter(
        $unassignedUrls,
        static fn($u) => strpos($u, 'pm/inventory/warehouse.php?id=') === 0
    ));
    check('2.3 Unassigned user เห็น 0 ลิงก์คลังวัสดุใน sidebar',
        count($unassignedWhUrls) === 0
    );

    // Active highlight check on query-string warehouse URL
    $prevGetId = $_GET['id'] ?? null;
    $_GET['id'] = (string)$whDrugId;
    $renderedSingle = renderNav($singleDrugUid, 'pm/inventory/warehouse.php');
    if ($prevGetId === null) {
        unset($_GET['id']);
    } else {
        $_GET['id'] = $prevGetId;
    }
    check('2.4 renderNav() ไฮไลต์ pm-nav-active ให้ pm/inventory/warehouse.php?id=' . $whDrugId,
        strpos($renderedSingle, 'pm-nav-active') !== false
        && strpos($renderedSingle, 'pm/inventory/warehouse.php?id=' . $whDrugId) !== false
    );

    // =========================================================================
    // 3. page_permissions in live DB
    // =========================================================================
    $pp = pageRequiredPermission('pm/inventory/warehouse.php');
    check('3.1 page_permissions ในฐานจริงมี pm/inventory/warehouse.php -> inventory.material.view (is_public=0)',
        $pp['known'] === true
        && $pp['is_public'] === false
        && $pp['permission'] === 'inventory.material.view'
    );

    // =========================================================================
    // 4. Zero Unicode Emojis & Zero Unicode Arrows in warehouse.php & modified files
    // =========================================================================
    $filesToScan = array_merge(
        [
            __DIR__ . '/../src/modules/shared/permission.php',
            __DIR__ . '/../src/modules/shared/nav.php',
            __DIR__ . '/../src/modules/inventory/warehouses.php',
        ],
        glob(__DIR__ . '/../public/pm/inventory/*.php') ?: []
    );

    $emojiPattern = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}]/u';
    $arrowPattern = '/[\x{2190}-\x{21FF}\x{2794}-\x{27BF}]/u';
    $emojiHits = [];
    $arrowHits = [];

    foreach ($filesToScan as $f) {
        $src = file_get_contents($f);
        if ($src === false) {
            continue;
        }
        $rel = str_replace(realpath(__DIR__ . '/..') . DIRECTORY_SEPARATOR, '', realpath($f) ?: $f);
        if (preg_match($emojiPattern, $src)) {
            $emojiHits[] = $rel;
        }
        if (preg_match($arrowPattern, $src)) {
            $arrowHits[] = $rel;
        }
    }
    check(
        '4.1 Zero Unicode emojis across public/pm/inventory/*.php & RBAC/nav core (' . count($filesToScan) . ' files)'
        . ($emojiHits ? ' — FOUND IN: ' . implode(', ', $emojiHits) : ''),
        empty($emojiHits)
    );
    check(
        '4.2 Zero Unicode arrows across public/pm/inventory/*.php & RBAC/nav core (' . count($filesToScan) . ' files)'
        . ($arrowHits ? ' — FOUND IN: ' . implode(', ', $arrowHits) : ''),
        empty($arrowHits)
    );

} catch (StrictRbacVerifyFailed $e) {
    $exitCode = 1;
} finally {
    cleanupStrictTestData($pdo);
    $remUsers = (int)$pdo->query("SELECT COUNT(*) FROM `users` WHERE username LIKE '__strict_rbac_test_%'")->fetchColumn();
    $remRoles = (int)$pdo->query("SELECT COUNT(*) FROM `roles` WHERE code LIKE '__strict_rbac_test_%'")->fetchColumn();
    if ($remUsers > 0 || $remRoles > 0) {
        echo "FAIL - cleanup left {$remUsers} test users / {$remRoles} test roles\n";
        $exitCode = 1;
    } else {
        echo "PASS - cleanup removed all __strict_rbac_test_ rows\n";
    }
}

echo "\n" . ($exitCode === 0 ? "ALL {$passCount} STRICT WAREHOUSE RBAC CHECKS PASSED\n" : "VERIFICATION FAILED\n");
exit($exitCode);
