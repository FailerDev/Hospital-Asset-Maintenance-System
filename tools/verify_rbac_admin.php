<?php
// tools/verify_rbac_admin.php
// End-to-End verification for 3-Tier Modular RBAC (Dynamic Modules, Custom Roles,
// Multi-Role Union, User Permission Overrides, Future-Module Extensibility).
// Cleans up all __rbac_admin_test_* rows in finally.
//
// Run: C:\xampp\php\php.exe tools/verify_rbac_admin.php

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    $_SESSION = [];
}

require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/upgrade_runner.php';
require_once __DIR__ . '/../src/modules/shared/permission.php';
require_once __DIR__ . '/../src/modules/shared/rbac_admin.php';

class RbacAdminVerifyFailed extends RuntimeException {}

const RBA_PREFIX = '__rbac_admin_test_';
const FUTURE_MOD_CODE = 'futuremod';
const FUTURE_PERM_CODE = 'futuremod.item.view';

$passCount = 0;
function check(string $label, bool $cond): void
{
    global $passCount;
    echo ($cond ? 'PASS' : 'FAIL') . " - {$label}\n";
    if (!$cond) {
        throw new RbacAdminVerifyFailed($label);
    }
    $passCount++;
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    echo "FAIL - no DB connection\n";
    exit(1);
}

function cleanupRbacAdminTestData(PDO $pdo): void
{
    $uStmt = $pdo->prepare("SELECT id FROM `users` WHERE username LIKE ?");
    $uStmt->execute([RBA_PREFIX . '%']);
    $uIds = array_map('intval', $uStmt->fetchAll(PDO::FETCH_COLUMN));
    if ($uIds) {
        $inU = implode(',', array_fill(0, count($uIds), '?'));
        $pdo->prepare("DELETE FROM `user_permissions` WHERE user_id IN ({$inU})")->execute($uIds);
        $pdo->prepare("DELETE FROM `user_warehouses` WHERE user_id IN ({$inU})")->execute($uIds);
        $pdo->prepare("DELETE FROM `user_roles` WHERE user_id IN ({$inU})")->execute($uIds);
        $pdo->prepare("DELETE FROM `users` WHERE id IN ({$inU})")->execute($uIds);
    }

    $rStmt = $pdo->prepare("SELECT id FROM `roles` WHERE code LIKE ?");
    $rStmt->execute([RBA_PREFIX . '%']);
    $rIds = array_map('intval', $rStmt->fetchAll(PDO::FETCH_COLUMN));
    if ($rIds) {
        $inR = implode(',', array_fill(0, count($rIds), '?'));
        $pdo->prepare("DELETE FROM `role_permissions` WHERE role_id IN ({$inR})")->execute($rIds);
        $pdo->prepare("DELETE FROM `user_roles` WHERE role_id IN ({$inR})")->execute($inR);
        $pdo->prepare("DELETE FROM `roles` WHERE id IN ({$inR})")->execute($inR);
    }

    // Synthetic future module permission
    $pStmt = $pdo->prepare("SELECT id FROM `permissions` WHERE code = ?");
    $pStmt->execute([FUTURE_PERM_CODE]);
    $pId = (int)$pStmt->fetchColumn();
    if ($pId > 0) {
        $pdo->prepare("DELETE FROM `user_permissions` WHERE permission_id = ?")->execute([$pId]);
        $pdo->prepare("DELETE FROM `role_permissions` WHERE permission_id = ?")->execute([$pId]);
        $pdo->prepare("DELETE FROM `permissions` WHERE id = ?")->execute([$pId]);
    }

    $pdo->prepare("DELETE FROM `audit_logs` WHERE description LIKE ?")->execute(['%' . RBA_PREFIX . '%']);
    clearPermissionCache();
}

function makeRbaUser(PDO $pdo, string $suffix, array $roleCodes, int $deptId): int
{
    $uname = RBA_PREFIX . $suffix;
    $ins = $pdo->prepare(
        "INSERT INTO `users` (username, password, fullname, position, department, department_id, status)
         VALUES (?, '!', ?, 'ผู้ทดสอบ RBAC Admin', 'แผนกทดสอบ', ?, 'active')"
    );
    $ins->execute([$uname, "RBAC Admin Test {$suffix}", $deptId]);
    $uid = (int)$pdo->lastInsertId();

    $rStmt = $pdo->prepare("SELECT id FROM `roles` WHERE code = ?");
    $urIns = $pdo->prepare("INSERT IGNORE INTO `user_roles` (user_id, role_id) VALUES (?, ?)");
    foreach ($roleCodes as $rc) {
        $rStmt->execute([$rc]);
        $rid = (int)$rStmt->fetchColumn();
        if ($rid > 0) {
            $urIns->execute([$uid, $rid]);
        }
    }
    clearPermissionCache($uid);
    return $uid;
}

cleanupRbacAdminTestData($pdo);
$exitCode = 0;

try {
    $deptId = (int)$pdo->query("SELECT id FROM `departments` ORDER BY id LIMIT 1")->fetchColumn();
    check('0.1 พบข้อมูลหน่วยงานอย่างน้อย 1 แห่ง', $deptId > 0);

    // =========================================================================
    // 1. Schema, dbUpgradeCheck(), and roles.php page_permissions
    // =========================================================================
    $hasUpTable = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_permissions'"
    )->fetchColumn();
    check('1.1 ตาราง user_permissions มีอยู่จริงในฐานข้อมูล knhre', $hasUpTable === 1);

    $upgradeIssues = dbUpgradeCheck($pdo);
    check('1.2 dbUpgradeCheck($pdo) คืน 0 ปัญหา', $upgradeIssues === []);

    $rolesPagePerm = pageRequiredPermission('roles.php');
    check('1.3 page_permissions มี roles.php -> system.user.manage (is_public=0)',
        $rolesPagePerm['known'] === true
        && $rolesPagePerm['is_public'] === false
        && $rolesPagePerm['permission'] === 'system.user.manage'
    );

    // Lookup permission IDs for tests
    $permMap = array_column(
        $pdo->query("SELECT id, code FROM `permissions`")->fetchAll(PDO::FETCH_ASSOC),
        'id',
        'code'
    );
    $permReqCreateId = (int)($permMap['inventory.requisition.create'] ?? 0);
    $permMatViewId   = (int)($permMap['inventory.material.view'] ?? 0);
    $permUserMgrId   = (int)($permMap['system.user.manage'] ?? 0);
    $permAuditViewId = (int)($permMap['system.audit.view'] ?? 0);
    check('1.4 พบ permission IDs หลักครบถ้วน',
        $permReqCreateId > 0 && $permMatViewId > 0 && $permUserMgrId > 0 && $permAuditViewId > 0
    );

    $adminUid = makeRbaUser($pdo, 'admin', ['admin'], $deptId);
    $staffUid = makeRbaUser($pdo, 'staff', ['staff'], $deptId);

    // =========================================================================
    // 2. Custom Role CRUD + Clone + System Role Delete Protection
    // =========================================================================
    $staffRoleId = (int)$pdo->query("SELECT id FROM `roles` WHERE code = 'staff'")->fetchColumn();
    $adminRoleId = (int)$pdo->query("SELECT id FROM `roles` WHERE code = 'admin'")->fetchColumn();

    $customRoleCode = RBA_PREFIX . 'custom1';
    $customRoleId = rbacCreateRole([
        'code'               => $customRoleCode,
        'name_th'            => 'บทบาททดสอบคลอน',
        'description'        => 'สร้างโดยชุดทดสอบ',
        'clone_from_role_id' => $staffRoleId,
    ], $adminUid);
    check('2.1 rbacCreateRole() สร้างบทบาทใหม่พร้อมคลอนสิทธิ์จาก staff สำเร็จ', $customRoleId > 0);

    $clonedPerms = rbacGetRolePermissions($customRoleId);
    $staffPerms  = rbacGetRolePermissions($staffRoleId);
    check('2.2 สิทธิ์ของบทบาทที่คลอนตรงกับบทบาทต้นแบบ (staff)', count($clonedPerms) === count($staffPerms) && count($clonedPerms) > 0);

    $updated = rbacUpdateRole($customRoleId, [
        'name_th'     => 'บทบาททดสอบอัปเดตแล้ว',
        'description' => 'อัปเดตคำอธิบาย',
    ], $adminUid);
    $roleFetched = rbacGetRole($customRoleId);
    check('2.3 rbacUpdateRole() และ rbacGetRole() อัปเดตและอ่านค่าได้ถูกต้อง',
        $updated === true && $roleFetched !== null && $roleFetched['name_th'] === 'บทบาททดสอบอัปเดตแล้ว'
    );

    rbacSaveRolePermissions($customRoleId, [
        $permReqCreateId => 'all',
        $permMatViewId   => 'department',
    ], $adminUid);
    $savedPerms = rbacGetRolePermissions($customRoleId);
    check('2.4 rbacSaveRolePermissions() บันทึกสิทธิ์และ scope ของบทบาทใหม่ถูกต้อง',
        count($savedPerms) === 2
        && ($savedPerms[$permReqCreateId]['scope'] ?? '') === 'all'
        && ($savedPerms[$permMatViewId]['scope'] ?? '') === 'department'
    );

    // Protect admin role from losing system.user.manage
    $adminOriginalPerms = rbacGetRolePermissions($adminRoleId);
    $adminWithoutUserMgr = [];
    foreach ($adminOriginalPerms as $pid => $info) {
        if ((int)$pid !== $permUserMgrId) {
            $adminWithoutUserMgr[(int)$pid] = $info['scope'];
        }
    }
    $adminPermProtected = false;
    try {
        rbacSaveRolePermissions($adminRoleId, $adminWithoutUserMgr, $adminUid);
    } catch (Throwable $e) {
        $adminPermProtected = true;
    }
    // Even if implementation silently preserves system.user.manage instead of throwing, verify admin still has it!
    $adminPermsAfter = rbacGetRolePermissions($adminRoleId);
    check('2.5 ป้องกันบทบาท admin ไม่ให้สูญเสียสิทธิ์ system.user.manage',
        $adminPermProtected || isset($adminPermsAfter[$permUserMgrId])
    );

    // System role delete protection
    $sysDeleteBlocked = false;
    try {
        rbacDeleteRole($adminRoleId, $adminUid);
    } catch (Throwable $e) {
        $sysDeleteBlocked = true;
    }
    check('2.6 rbacDeleteRole() ปฏิเสธการลบบทบาทระบบ (admin / is_system=1)', $sysDeleteBlocked);

    // =========================================================================
    // 3. Multi-Role Union + Widest Scope Resolution
    // =========================================================================
    // staff has inventory.requisition.create (own); customRole has inventory.requisition.create (all) & inventory.material.view (department)
    rbacSetUserRoles($staffUid, ['staff', $customRoleCode], $adminUid);
    check('3.1 Multi-Role union: รวมสิทธิ์จากทั้ง 2 บทบาท และเลือก scope ที่กว้างที่สุด (all > own)',
        can('repair.repair.create', $staffUid) === true
        && can('inventory.material.view', $staffUid) === true
        && permissionScope('inventory.material.view', $staffUid) === 'department'
        && permissionScope('inventory.requisition.create', $staffUid) === 'all'
    );

    // Empty roles blocked
    $emptyRoleBlocked = false;
    try {
        rbacSetUserRoles($staffUid, [], $adminUid);
    } catch (Throwable $e) {
        $emptyRoleBlocked = true;
    }
    check('3.2 rbacSetUserRoles() ปฏิเสธการส่งรายการบทบาทว่างเปล่า', $emptyRoleBlocked);

    // Self admin demotion blocked
    $selfDemoteBlocked = false;
    try {
        rbacSetUserRoles($adminUid, ['staff'], $adminUid);
    } catch (Throwable $e) {
        $selfDemoteBlocked = true;
    }
    check('3.3 rbacSetUserRoles() ป้องกันผู้ดูแลระบบถอดบทบาท admin ของตนเอง', $selfDemoteBlocked);

    // =========================================================================
    // 4. User Permission Overrides (Allow / Deny + Effective Matrix + Self-Lockout)
    // =========================================================================
    // Give staffUid: ALLOW system.audit.view (all), ALLOW inventory.material.view (all - widens department->all), DENY repair.repair.create (revokes role allow)
    $permRepairCreateId = (int)($permMap['repair.repair.create'] ?? 0);
    rbacSaveUserOverrides($staffUid, [
        $permAuditViewId    => ['effect' => 'allow', 'scope' => 'all', 'note' => 'grant audit view'],
        $permMatViewId      => ['effect' => 'allow', 'scope' => 'all', 'note' => 'widen to all'],
        $permRepairCreateId => ['effect' => 'deny',  'scope' => 'all', 'note' => 'revoke repair create'],
    ], $adminUid);

    $directPerms = userDirectPermissions($staffUid);
    check('4.1 userDirectPermissions() คืนค่า override ทั้ง 3 รายการครบถ้วน',
        count($directPerms) === 3
        && ($directPerms['system.audit.view']['effect'] ?? '') === 'allow'
        && ($directPerms['repair.repair.create']['effect'] ?? '') === 'deny'
    );
    check('4.2 Override Allow เพิ่มสิทธิ์ใหม่ (system.audit.view) และขยาย scope (inventory.material.view -> all)',
        can('system.audit.view', $staffUid) === true
        && permissionScope('inventory.material.view', $staffUid) === 'all'
    );
    check('4.3 Override Deny ชนะ Role Allow (repair.repair.create ถูกระงับแม้มีในบทบาท staff)',
        can('repair.repair.create', $staffUid) === false
        && permissionScope('repair.repair.create', $staffUid) === null
    );

    $matrix = rbacGetUserEffectiveMatrix($staffUid);
    $foundSources = [];
    foreach ($matrix['modules'] as $mod) {
        foreach ($mod['permissions'] as $p) {
            $foundSources[$p['code']] = $p['source'];
        }
    }
    check('4.4 rbacGetUserEffectiveMatrix() ระบุ source ถูกต้อง (override_allow / override_deny / role)',
        ($foundSources['system.audit.view'] ?? '') === 'override_allow'
        && ($foundSources['repair.repair.create'] ?? '') === 'override_deny'
        && ($foundSources['inventory.requisition.create'] ?? '') === 'role'
    );

    // Self-lockout protection on user overrides (admin cannot deny system.user.manage on self)
    $selfDenyBlocked = false;
    try {
        rbacSaveUserOverrides($adminUid, [
            $permUserMgrId => ['effect' => 'deny', 'scope' => 'all', 'note' => 'self lockout attempt'],
        ], $adminUid);
    } catch (Throwable $e) {
        $selfDenyBlocked = true;
    }
    check('4.5 rbacSaveUserOverrides() ป้องกัน admin ระงับสิทธิ์ system.user.manage ของตนเอง', $selfDenyBlocked);

    // Detach custom role from staffUid and delete custom role cleanly
    rbacSetUserRoles($staffUid, ['staff'], $adminUid);
    $deletedCustom = rbacDeleteRole($customRoleId, $adminUid);
    check('4.6 rbacDeleteRole() ลบบทบาทกำหนดเองที่ไม่มีผู้ใช้งานค้างอยู่ได้สำเร็จ',
        $deletedCustom === true && rbacGetRole($customRoleId) === null
    );

    // =========================================================================
    // 5. Dynamic Future-Module Extensibility
    // =========================================================================
    $pdo->prepare(
        "INSERT INTO `permissions` (code, module, label_th, sort_order)
         VALUES (?, ?, 'ดูรายการโมดูลอนาคต (ทดสอบ)', 9999)"
    )->execute([FUTURE_PERM_CODE, FUTURE_MOD_CODE]);

    $grouped = rbacListPermissionsGrouped();
    $futureModEntry = null;
    foreach ($grouped as $g) {
        if (($g['code'] ?? '') === FUTURE_MOD_CODE) {
            $futureModEntry = $g;
            break;
        }
    }
    $futurePermFound = false;
    if ($futureModEntry !== null) {
        foreach ($futureModEntry['permissions'] as $fp) {
            if (($fp['code'] ?? '') === FUTURE_PERM_CODE) {
                $futurePermFound = true;
                break;
            }
        }
    }
    check('5.1 Dynamic Future-Module: rbacListPermissionsGrouped() ค้นพบโมดูลอนาคต (futuremod) อัตโนมัติพร้อมไอคอน fa-solid fa-cube',
        $futureModEntry !== null
        && $futureModEntry['icon'] === 'fa-solid fa-cube'
        && $futurePermFound === true
    );

    // =========================================================================
    // 6. Zero Unicode Emojis & Zero Unicode Arrows
    // =========================================================================
    $filesToScan = [
        __DIR__ . '/../src/modules/shared/permission.php',
        __DIR__ . '/../src/modules/shared/rbac_admin.php',
        __DIR__ . '/../src/upgrade_runner.php',
        __DIR__ . '/../src/header.php',
        __DIR__ . '/../public/roles.php',
        __DIR__ . '/../public/users.php',
        __DIR__ . '/../public/user_action.php',
    ];
    $emojiPattern = '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}]/u';
    $arrowPattern = '/[\x{2190}-\x{21FF}\x{2794}-\x{27BF}]/u';
    $emojiHits = [];
    $arrowHits = [];
    foreach ($filesToScan as $f) {
        if (!is_file($f)) {
            continue;
        }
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
    check('6.1 Zero Unicode emojis across all 7 RBAC admin PHP files' . ($emojiHits ? ' — FOUND: ' . implode(', ', $emojiHits) : ''), empty($emojiHits));
    check('6.2 Zero Unicode arrows across all 7 RBAC admin PHP files' . ($arrowHits ? ' — FOUND: ' . implode(', ', $arrowHits) : ''), empty($arrowHits));

} catch (RbacAdminVerifyFailed $e) {
    $exitCode = 1;
} finally {
    cleanupRbacAdminTestData($pdo);
    $remU = (int)$pdo->query("SELECT COUNT(*) FROM `users` WHERE username LIKE '__rbac_admin_test_%'")->fetchColumn();
    $remR = (int)$pdo->query("SELECT COUNT(*) FROM `roles` WHERE code LIKE '__rbac_admin_test_%'")->fetchColumn();
    $remP = (int)$pdo->query("SELECT COUNT(*) FROM `permissions` WHERE code = 'futuremod.item.view'")->fetchColumn();
    if ($remU > 0 || $remR > 0 || $remP > 0) {
        echo "FAIL - cleanup left {$remU} users / {$remR} roles / {$remP} perms\n";
        $exitCode = 1;
    } else {
        echo "PASS - cleanup removed all __rbac_admin_test_ rows & synthetic futuremod perm\n";
    }
}

echo "\n" . ($exitCode === 0 ? "ALL {$passCount} 3-TIER RBAC ADMIN CHECKS PASSED\n" : "RBAC ADMIN VERIFICATION FAILED\n");
exit($exitCode);
