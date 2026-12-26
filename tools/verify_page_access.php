<?php
// tools/verify_page_access.php — ตรวจสิทธิ์เข้าถึงหน้าทุกคู่ (role x page) เทียบกับตารางคาดหวัง
//
// ทดสอบตรรกะเดียวกับ checkPageAccess() (src/init.php) แต่ประกอบขึ้นจาก
// pageRequiredPermission() + can() โดยตรง เพราะห้าม require src/init.php จากสคริปต์ CLI
// (ไฟล์นั้นมี session/redirect logic ที่จะทำให้สคริปต์หยุดกลางคัน)
//
// ความเสี่ยงที่เหลืออยู่: ถ้า checkPageAccess() ในอนาคตถูกแก้ให้ตรรกะเบี่ยงไปจากที่ประกอบไว้ที่นี่
// (เช่น เพิ่มเงื่อนไขพิเศษอื่นเข้าไปใน src/init.php โดยไม่แก้ที่นี่ด้วย) ชุดทดสอบนี้จะไม่จับได้
//
// Run: /c/xampp/php/php.exe tools/verify_page_access.php

$_SESSION = [];

require __DIR__ . '/../src/db_config.php';
require __DIR__ . '/../src/modules/shared/permission.php';

function check(string $label, bool $cond): bool
{
    echo ($cond ? 'PASS' : 'FAIL') . " - {$label}\n";
    return $cond;
}

/** ประกอบตรรกะเดียวกับ checkPageAccess() จาก pageRequiredPermission() + can() */
function composedAccess(string $page, int $userId): bool
{
    $r = pageRequiredPermission($page);
    if (!$r['known']) {
        return false;
    }
    if ($r['is_public']) {
        return true;
    }
    return can($r['permission'], $userId);
}

$anyFail = false;

// ---------------------------------------------------------------------
// 1) เตรียมผู้ใช้ทดสอบ — หนึ่งคนต่อหนึ่งบทบาทในตารางคาดหวัง บวกผู้ใช้ที่ไม่มีบทบาทเลย
// ---------------------------------------------------------------------

$prefix = '__patest_';

$existing = $pdo->prepare("SELECT username FROM users WHERE username LIKE ?");
$existing->execute([$prefix . '%']);
$clash = $existing->fetchAll(PDO::FETCH_COLUMN);
if ($clash) {
    echo "BLOCKED - พบผู้ใช้จริงที่ชื่อขึ้นต้นด้วย '{$prefix}' อยู่แล้ว: " . implode(', ', $clash) . "\n";
    echo "หยุดทำงานเพื่อความปลอดภัย ไม่ลบผู้ใช้ใด ๆ\n";
    exit(1);
}

$roleUsernames = [
    'admin'          => $prefix . 'admin',
    'technician'     => $prefix . 'technician',
    'staff'          => $prefix . 'staff',
    'store_officer'  => $prefix . 'store_officer',
];
$noRoleUsername = $prefix . 'norole';

$userIds = []; // role code => user id ('norole' สำหรับผู้ใช้ที่ไม่มีบทบาท)

$insUser = $pdo->prepare(
    "INSERT INTO users (username, password, fullname, position, department, status)
     VALUES (?, '!', 'ผู้ใช้ทดสอบสิทธิ์หน้า', '', '', 'active')"
);
$insRole = $pdo->prepare(
    "INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE code = ?"
);

foreach ($roleUsernames as $roleCode => $username) {
    $insUser->execute([$username]);
    $id = (int)$pdo->lastInsertId();
    $insRole->execute([$id, $roleCode]);
    $userIds[$roleCode] = $id;
}

$insUser->execute([$noRoleUsername]);
$userIds['norole'] = (int)$pdo->lastInsertId();
// ผู้ใช้คนนี้ไม่ผูกบทบาทใดเลยโดยตั้งใจ

// ---------------------------------------------------------------------
// 2) ตารางคาดหวัง (จาก brief — ห้ามคำนวณจากตาราง permission เอง)
// ---------------------------------------------------------------------

$expected = [
    // page                        admin  technician  staff  store_officer
    'index.php'                 => [true,  true,  true,  true],
    'profile.php'                => [true,  true,  true,  true],
    'scan.php'                   => [true,  true,  true,  true],
    'repair.php'                 => [true,  true,  true,  false],
    'my_repairs.php'             => [true,  true,  true,  false],
    'repair_list.php'            => [true,  true,  false, false],
    'pm_schedule.php'            => [true,  true,  false, false],
    'asset_list.php'             => [true,  true,  false, false],
    'asset_form.php'             => [true,  true,  false, false],
    'dashboard.php'               => [true,  true,  false, false],
    'repair_cost_report.php'     => [true,  true,  false, false],
    'users.php'                  => [true,  false, false, false],
    'settings.php'                => [true,  false, false, false],
    'departments.php'            => [true,  false, false, false],
    'audit_log.php'              => [true,  false, false, false],
    'upgrade.php'                 => [true,  false, false, false],
    // A06 Task 3: หน้าจัดการข้อมูลหลัก — ต้องการ system.settings.manage เหมือน departments.php
    // ปัจจุบันมีเฉพาะ admin ที่ได้รับสิทธิ์นี้ (ดู DB/seeds/rbac_seed.sql)
    // A07: key เปลี่ยนจาก 'master.php' เป็น path เทียบกับ public/ เพราะหน้าอยู่ใต้ public/pm/settings/
    'pm/settings/master.php'      => [true,  false, false, false],
];
$rolesInTable = ['admin', 'technician', 'staff', 'store_officer'];

foreach ($expected as $page => $expects) {
    foreach ($rolesInTable as $i => $roleCode) {
        $want = $expects[$i];
        $got  = composedAccess($page, $userIds[$roleCode]);
        $ok   = ($got === $want);
        $ok = check(
            sprintf(
                '%s เข้า %s %s (คาดหวัง %s)',
                $roleCode,
                $page,
                $got ? 'ได้' : 'ไม่ได้',
                $want ? 'เข้าได้' : 'ถูกปฏิเสธ'
            ),
            $ok
        );
        if (!$ok) {
            $anyFail = true;
        }
    }
}

// ---------------------------------------------------------------------
// 3) สามข้อสำคัญเพิ่มเติม
// ---------------------------------------------------------------------

// (ก) หน้าที่ยังไม่ได้ลงทะเบียนต้องถูกปฏิเสธ แม้ผู้ใช้เป็น admin — พิสูจน์ว่าค่าเริ่มต้นคือปฏิเสธ
$ok = check(
    'หน้าที่ไม่ได้ลงทะเบียนใน page_permissions ถูกปฏิเสธแม้เป็น admin',
    composedAccess('__unregistered_page_xyz.php', $userIds['admin']) === false
);
if (!$ok) {
    $anyFail = true;
}

// (ข) logout.php ต้องเข้าได้ทุกบทบาท รวมถึงผู้ใช้ที่ไม่มีบทบาทเลย เพราะเป็นหน้าสาธารณะ
foreach ($userIds as $roleCode => $uid) {
    $ok = check(
        "logout.php เข้าได้สำหรับ {$roleCode} (หน้าสาธารณะ)",
        composedAccess('logout.php', $uid) === true
    );
    if (!$ok) {
        $anyFail = true;
    }
}

// (ค) ผู้ใช้ที่ไม่มีบทบาทใดเลย ต้องถูกปฏิเสธทุกหน้าที่ไม่ใช่หน้าสาธารณะ
foreach (array_keys($expected) as $page) {
    $ok = check(
        "norole ถูกปฏิเสธที่ {$page} (ไม่มีบทบาทใดเลย)",
        composedAccess($page, $userIds['norole']) === false
    );
    if (!$ok) {
        $anyFail = true;
    }
}

// ---------------------------------------------------------------------
// 3.5) A07: currentPageKey() และการแยกสิทธิ์ข้ามโฟลเดอร์ที่ชื่อไฟล์ซ้ำกัน
// ---------------------------------------------------------------------

// (1) currentPageKey ต้องไม่คืนสตริงว่างไม่ว่ากรณีใด — ทดสอบทั้งกรณีมี/ไม่มี
//     SCRIPT_FILENAME และ PHP_SELF เพื่อจำลองสภาพแวดล้อมต่าง ๆ ที่อาจเจอ (รวมถึง CLI นี้เอง)
$savedScriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
$savedPhpSelf        = $_SERVER['PHP_SELF'] ?? null;

// กรณี CLI จริง (ค่าที่สคริปต์นี้รันอยู่ตอนนี้ — ไม่มี SCRIPT_FILENAME ใต้ public/)
$ok = check('currentPageKey ไม่คืนสตริงว่างเมื่อรันจาก CLI (SCRIPT_FILENAME ไม่อยู่ใต้ public/)', currentPageKey() !== '');
if (!$ok) { $anyFail = true; }

// กรณีไม่มี SCRIPT_FILENAME และไม่มี PHP_SELF เลย
unset($_SERVER['SCRIPT_FILENAME'], $_SERVER['PHP_SELF']);
$ok = check('currentPageKey ไม่คืนสตริงว่างเมื่อไม่มีทั้ง SCRIPT_FILENAME และ PHP_SELF', currentPageKey() !== '');
if (!$ok) { $anyFail = true; }

// คืนค่าเดิม
if ($savedScriptFilename !== null) { $_SERVER['SCRIPT_FILENAME'] = $savedScriptFilename; }
if ($savedPhpSelf !== null) { $_SERVER['PHP_SELF'] = $savedPhpSelf; }

// (2) หน้า pm/settings/master.php ต้องการ system.settings.manage
$rule = pageRequiredPermission('pm/settings/master.php');
$ok = check(
    'pm/settings/master.php ต้องการสิทธิ์ system.settings.manage',
    $rule['known'] === true && $rule['permission'] === 'system.settings.manage'
);
if (!$ok) { $anyFail = true; }

// (3) หน้า pm/attachment.php ต้องการ core.index.view
$rule = pageRequiredPermission('pm/attachment.php');
$ok = check(
    'pm/attachment.php ต้องการสิทธิ์ core.index.view',
    $rule['known'] === true && $rule['permission'] === 'core.index.view'
);
if (!$ok) { $anyFail = true; }

// (4) หัวใจของเทสต์ชุดนี้: key ที่ไม่มีในตาราง เช่น pm/inventory/master.php ต้องถูกปฏิเสธ
//     แม้ว่า 'master.php' (ชื่อไฟล์เดียวกัน คนละโฟลเดอร์) จะมีสิทธิ์อยู่จริงในตารางในชื่อ
//     pm/settings/master.php ก็ตาม — พิสูจน์ว่าชื่อไฟล์ซ้ำข้ามโฟลเดอร์ไม่แชร์สิทธิ์กันอีกต่อไป
//     (ถ้า currentPageKey() ยังคำนวณจาก basename เหมือนเดิม เทสต์นี้จะเข้าใจผิดว่าผ่าน เพราะ
//     'master.php' มีแถวอยู่จริง — จุดสำคัญคือ pm/inventory/master.php ไม่มีแถวของตัวเองเลย)
$ok = check(
    'pm/inventory/master.php ถูกปฏิเสธแม้ pm/settings/master.php มีสิทธิ์อยู่จริง (ชื่อไฟล์ซ้ำข้ามโฟลเดอร์ไม่แชร์สิทธิ์กัน)',
    composedAccess('pm/inventory/master.php', $userIds['admin']) === false
);
if (!$ok) { $anyFail = true; }

// (5) ผู้ใช้บทบาท staff ต้องไม่ผ่าน pm/settings/master.php
$ok = check(
    'staff ไม่ผ่าน pm/settings/master.php',
    composedAccess('pm/settings/master.php', $userIds['staff']) === false
);
if (!$ok) { $anyFail = true; }

// ---------------------------------------------------------------------
// 4) ล้างผู้ใช้ทดสอบ
// ---------------------------------------------------------------------

$del = $pdo->prepare("DELETE FROM users WHERE username LIKE ?");
$del->execute([$prefix . '%']);

echo $anyFail ? "\nมีข้อทดสอบล้มเหลว\n" : "\nALL PASS\n";
exit($anyFail ? 1 : 0);
