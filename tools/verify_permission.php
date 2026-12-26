<?php
// tools/verify_permission.php — ตรวจตรรกะสิทธิ์ใน src/modules/shared/permission.php
// สร้างผู้ใช้ทดสอบขึ้นเองในฐานทดสอบ แล้วลบทิ้งเมื่อจบ
// Run: /c/xampp/php/php.exe tools/verify_permission.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/shared/permission.php';

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) exit(1);
}

// ---------- เตรียมผู้ใช้ทดสอบ ----------
$pdo->exec("DELETE FROM users WHERE username LIKE '__pmtest\\_%'");

function makeUser(PDO $pdo, string $username, string $roleCode, ?int $deptId): int {
    $stmt = $pdo->prepare(
        "INSERT INTO users (username, password, fullname, position, department, department_id, status)
         VALUES (?, '!', ?, '', '', ?, 'active')"
    );
    $stmt->execute([$username, $username, $deptId]);
    $uid = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare(
        "INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE code = ?"
    );
    $stmt->execute([$uid, $roleCode]);
    return $uid;
}

$deptId = (int)$pdo->query("SELECT id FROM departments ORDER BY id LIMIT 1")->fetchColumn();
check('ฐานมีข้อมูลหน่วยงานอย่างน้อยหนึ่งแถว (จำเป็นต่อการทดสอบ scope)', $deptId > 0);

$adminId   = makeUser($pdo, '__pmtest_admin', 'admin',          $deptId);
$staffId   = makeUser($pdo, '__pmtest_staff', 'staff',          $deptId);
$headId    = makeUser($pdo, '__pmtest_head',  'dept_head',      $deptId);
$storeId   = makeUser($pdo, '__pmtest_store', 'store_officer',  $deptId);
$officerId = makeUser($pdo, '__pmtest_off',   'supply_officer', $deptId);

// ---------- can() ----------
check('ผู้ดูแลระบบตั้งค่าระบบได้',
    can('system.settings.manage', $adminId) === true);
check('ผู้ใช้ทั่วไปตั้งค่าระบบไม่ได้',
    can('system.settings.manage', $staffId) === false);
check('ผู้ใช้ทั่วไปแจ้งซ่อมได้',
    can('repair.repair.create', $staffId) === true);
check('เจ้าหน้าที่คลังจ่ายวัสดุได้',
    can('inventory.requisition.issue', $storeId) === true);
check('เจ้าหน้าที่พัสดุอนุมัติใบเบิกไม่ได้ (คนสร้างกับคนอนุมัติต้องคนละคน)',
    can('inventory.requisition.approve', $officerId) === false);
check('สิทธิ์ที่ไม่มีอยู่จริง คืนค่าเท็จ',
    can('module.entity.action_ที่ไม่มี', $adminId) === false);
check('ผู้ใช้ที่ไม่มีตัวตน คืนค่าเท็จ',
    can('core.index.view', 999999) === false);

// ---------- permissionScope() ----------
check('ผู้ดูแลระบบได้ขอบเขต all',
    permissionScope('inventory.requisition.approve', $adminId) === 'all');
check('หัวหน้าหน่วยงานได้ขอบเขต department',
    permissionScope('inventory.requisition.approve', $headId) === 'department');
check('ผู้ใช้ทั่วไปสร้างใบเบิกด้วยขอบเขต own',
    permissionScope('inventory.requisition.create', $staffId) === 'own');
check('ไม่มีสิทธิ์ คืน null',
    permissionScope('system.settings.manage', $staffId) === null);

// ---------- scopeFilter() ----------
[$sqlAdmin, $pAdmin] = scopeFilter('inventory.requisition.approve', 'r.department_id', 'r.created_by', $adminId);
check('ขอบเขต all ไม่กรองอะไร',
    trim($sqlAdmin) === '1=1' && $pAdmin === []);

[$sqlHead, $pHead] = scopeFilter('inventory.requisition.approve', 'r.department_id', 'r.created_by', $headId);
check('ขอบเขต department กรองด้วย department_id ของผู้ใช้',
    strpos($sqlHead, 'r.department_id') !== false && $pHead === [$deptId]);

[$sqlStaff, $pStaff] = scopeFilter('inventory.requisition.create', 'r.department_id', 'r.created_by', $staffId);
check('ขอบเขต own กรองด้วยเจ้าของรายการ',
    strpos($sqlStaff, 'r.created_by') !== false && $pStaff === [$staffId]);

[$sqlNone, $pNone] = scopeFilter('system.settings.manage', 'r.department_id', 'r.created_by', $staffId);
check('ไม่มีสิทธิ์ คืนเงื่อนไขที่ไม่คืนแถวใดเลย',
    trim($sqlNone) === '1=0' && $pNone === []);

// ---------- pageRequiredPermission() ----------
$p = pageRequiredPermission('settings.php');
check('settings.php ต้องการสิทธิ์ system.settings.manage',
    $p['permission'] === 'system.settings.manage' && $p['is_public'] === false && $p['known'] === true);

$p = pageRequiredPermission('logout.php');
check('logout.php เป็นหน้าสาธารณะ',
    $p['is_public'] === true);

$p = pageRequiredPermission('หน้าที่ยังไม่ได้ลงทะเบียน.php');
check('หน้าที่ไม่รู้จักถูกทำเครื่องหมายว่าไม่รู้จัก (ค่าเริ่มต้นคือปฏิเสธ)',
    $p['known'] === false && $p['is_public'] === false);

// ---------- canApprove() — กฎห้ามอนุมัติเอกสารของตัวเอง ----------
$headId = makeUser($pdo, '__pmtest_sup', 'supply_head', $deptId);

check('หัวหน้าเจ้าหน้าที่พัสดุถือทั้งสิทธิ์สร้างและสิทธิ์อนุมัติ (ตามที่เจ้าของงานตัดสินใจ)',
    can('inventory.requisition.create', $headId) === true
    && can('inventory.requisition.approve', $headId) === true);

check('อนุมัติใบที่คนอื่นสร้างได้',
    canApprove('inventory.requisition.approve', $staffId, $headId) === true);

check('อนุมัติใบที่ตัวเองสร้างไม่ได้ แม้จะมีสิทธิ์อนุมัติ',
    canApprove('inventory.requisition.approve', $headId, $headId) === false);

check('ไม่มีสิทธิ์อนุมัติ ก็อนุมัติไม่ได้อยู่แล้ว แม้ผู้สร้างเป็นคนอื่น',
    canApprove('inventory.requisition.approve', $headId, $staffId) === false);

check('ไม่ทราบผู้สร้าง (null) ถือว่าอนุมัติได้ถ้ามีสิทธิ์',
    canApprove('inventory.requisition.approve', null, $headId) === true);

// ---------- homeUrl() — ต้องได้ URL หน้าหลักเดียวกันไม่ว่าหน้าที่เรียกจะอยู่ลึกแค่ไหน ----------
$originalScriptName = $_SERVER['SCRIPT_NAME'] ?? null;

$_SERVER['SCRIPT_NAME'] = '/noncenter/KNHRE/public/index.php';
$homeFromRoot = homeUrl();
check('homeUrl() จากหน้า public/index.php',
    $homeFromRoot === '/noncenter/KNHRE/public/index.php');

$_SERVER['SCRIPT_NAME'] = '/noncenter/KNHRE/public/pm/index.php';
$homeFromPm = homeUrl();
check('homeUrl() จากหน้า public/pm/index.php ได้ URL เดียวกับหน้าหลัก',
    $homeFromPm === $homeFromRoot);

$_SERVER['SCRIPT_NAME'] = '/noncenter/KNHRE/public/pm/inventory/requisition.php';
$homeFromNested = homeUrl();
check('homeUrl() จากหน้าที่ซ้อนลึก (public/pm/inventory/requisition.php) ได้ URL เดียวกับหน้าหลัก',
    $homeFromNested === $homeFromRoot);

if ($originalScriptName === null) {
    unset($_SERVER['SCRIPT_NAME']);
} else {
    $_SERVER['SCRIPT_NAME'] = $originalScriptName;
}

// ---------- publicUrl() — ต้องได้ URL เดียวกันไม่ว่าหน้าที่เรียกจะอยู่ลึกแค่ไหน ----------
$originalScriptName = $_SERVER['SCRIPT_NAME'] ?? null;

$_SERVER['SCRIPT_NAME'] = '/noncenter/KNHRE/public/index.php';
$loginFromRoot = publicUrl('login');
check('publicUrl(\'login\') จากหน้า public/index.php',
    $loginFromRoot === '/noncenter/KNHRE/public/login');

$_SERVER['SCRIPT_NAME'] = '/noncenter/KNHRE/public/pm/index.php';
check('publicUrl(\'login\') จากหน้า public/pm/index.php ได้สตริงเดียวกับหน้าหลัก',
    publicUrl('login') === $loginFromRoot);

$_SERVER['SCRIPT_NAME'] = '/noncenter/KNHRE/public/pm/settings/master.php';
check('publicUrl(\'login\') จากหน้าที่ซ้อนลึก (public/pm/settings/master.php) ได้สตริงเดียวกับหน้าหลัก',
    publicUrl('login') === $loginFromRoot);

check('publicUrl(\'/login\') กับ publicUrl(\'login\') ได้ผลเดียวกัน (ตัด "/" นำหน้าออก)',
    publicUrl('/login') === publicUrl('login'));

check('publicUrl() ไม่มีอาร์กิวเมนต์ ลงท้ายด้วย "/" เสมอ',
    substr(publicUrl(), -1) === '/');

if ($originalScriptName === null) {
    unset($_SERVER['SCRIPT_NAME']);
} else {
    $_SERVER['SCRIPT_NAME'] = $originalScriptName;
}

// ---------- เก็บกวาด ----------
$pdo->exec("DELETE FROM users WHERE username LIKE '__pmtest\\_%'");
$left = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE username LIKE '__pmtest\\_%'")->fetchColumn();
check('ลบผู้ใช้ทดสอบออกหมดแล้ว', $left === 0);

echo "\nตรรกะสิทธิ์ทำงานถูกต้องทุกกรณี\n";
exit(0);
