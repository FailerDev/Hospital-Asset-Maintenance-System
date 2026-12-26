<?php
// tools/verify_user_provisioning.php — ตรวจ assignRoleByLegacyName() ที่ผูกบทบาทให้ผู้ใช้
// ใหม่/ผู้ใช้ที่ถูกเปลี่ยนสิทธิ์ ให้ตรงกับชื่อบทบาทแบบเดิมที่หน้าจัดการผู้ใช้ยังส่งมา
//
// Run: /c/xampp/php/php.exe tools/verify_user_provisioning.php

require __DIR__ . '/../src/db_config.php';
require __DIR__ . '/../src/modules/shared/permission.php';

function check(string $label, bool $cond): bool
{
    echo ($cond ? 'PASS' : 'FAIL') . " - {$label}\n";
    return $cond;
}

/** @return string[] รายชื่อ role code ปัจจุบันของผู้ใช้ เรียงตามตัวอักษรเพื่อเทียบง่าย */
function rolesOf(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        "SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? ORDER BY r.code"
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

$anyFail = false;
$prefix  = '__provtest_';

// ---------------------------------------------------------------------
// เตรียมผู้ใช้ทดสอบ
// ---------------------------------------------------------------------

$existing = $pdo->prepare("SELECT username FROM users WHERE username LIKE ?");
$existing->execute([$prefix . '%']);
$clash = $existing->fetchAll(PDO::FETCH_COLUMN);
if ($clash) {
    echo "BLOCKED - พบผู้ใช้จริงที่ชื่อขึ้นต้นด้วย '{$prefix}' อยู่แล้ว: " . implode(', ', $clash) . "\n";
    echo "หยุดทำงานเพื่อความปลอดภัย ไม่ลบผู้ใช้ใด ๆ\n";
    exit(1);
}

$username = $prefix . 'user1';
$insUser  = $pdo->prepare(
    "INSERT INTO users (username, password, fullname, position, department, status)
     VALUES (?, '!', 'ผู้ใช้ทดสอบการผูกบทบาท', '', '', 'active')"
);
$insUser->execute([$username]);
$userId = (int)$pdo->lastInsertId();

// ---------------------------------------------------------------------
// 1) 'admin' -> บทบาท admin หนึ่งตัว
// ---------------------------------------------------------------------
assignRoleByLegacyName($pdo, $userId, 'admin');
$roles = rolesOf($pdo, $userId);
if (!check("assignRoleByLegacyName('admin') ได้บทบาท admin หนึ่งตัว (ได้: " . implode(',', $roles) . ")", $roles === ['admin'])) {
    $anyFail = true;
}

// ---------------------------------------------------------------------
// 2) 'editor' -> technician + supply_officer สองบทบาท (และบทบาทเก่าต้องหายไป)
// ---------------------------------------------------------------------
assignRoleByLegacyName($pdo, $userId, 'editor');
$roles = rolesOf($pdo, $userId);
if (!check("assignRoleByLegacyName('editor') ได้ technician + supply_officer (ได้: " . implode(',', $roles) . ")", $roles === ['supply_officer', 'technician'])) {
    $anyFail = true;
}

// ---------------------------------------------------------------------
// 3) 'user' -> บทบาท staff หนึ่งตัว (และบทบาทเก่าต้องหายไป ไม่สะสมทับ)
// ---------------------------------------------------------------------
assignRoleByLegacyName($pdo, $userId, 'user');
$roles = rolesOf($pdo, $userId);
if (!check("assignRoleByLegacyName('user') ได้บทบาท staff หนึ่งตัว ไม่สะสมทับของเก่า (ได้: " . implode(',', $roles) . ")", $roles === ['staff'])) {
    $anyFail = true;
}

// ---------------------------------------------------------------------
// 4) เรียกซ้ำด้วยค่าอื่นบนผู้ใช้คนเดิม — ยืนยันอีกครั้งว่าบทบาทเก่าหายไปจริง ไม่สะสม
// ---------------------------------------------------------------------
assignRoleByLegacyName($pdo, $userId, 'admin');
$roles = rolesOf($pdo, $userId);
if (!check("เรียกซ้ำด้วย 'admin' บนผู้ใช้เดิม ได้ admin เพียงตัวเดียว ไม่มี staff ค้าง (ได้: " . implode(',', $roles) . ")", $roles === ['admin'])) {
    $anyFail = true;
}

// ---------------------------------------------------------------------
// 5) ค่าที่ไม่รู้จัก -> ต้องได้ staff (ไม่ใช่ไม่มีบทบาทเลย)
// ---------------------------------------------------------------------
assignRoleByLegacyName($pdo, $userId, 'ไม่มีบทบาทนี้');
$roles = rolesOf($pdo, $userId);
if (!check("ค่าที่ไม่รู้จัก ('ไม่มีบทบาทนี้') ได้บทบาท staff แทนการไม่มีบทบาทเลย (ได้: " . implode(',', $roles) . ")", $roles === ['staff'])) {
    $anyFail = true;
}

// ---------------------------------------------------------------------
// 6) assignRoleByCode() ด้วยรหัสที่ถูกต้อง -> ได้บทบาทนั้นตัวเดียว
// ---------------------------------------------------------------------
assignRoleByCode($pdo, $userId, 'dept_head');
$roles = rolesOf($pdo, $userId);
if (!check("assignRoleByCode('dept_head') ได้บทบาท dept_head หนึ่งตัว (ได้: " . implode(',', $roles) . ")", $roles === ['dept_head'])) {
    $anyFail = true;
}

// ---------------------------------------------------------------------
// 7) assignRoleByCode() เรียกซ้ำด้วยรหัสอื่น -> บทบาทเก่าหายไป ไม่สะสมทับ
// ---------------------------------------------------------------------
assignRoleByCode($pdo, $userId, 'inspector');
$roles = rolesOf($pdo, $userId);
if (!check("assignRoleByCode('inspector') แทนที่ dept_head เดิม ไม่สะสมทับ (ได้: " . implode(',', $roles) . ")", $roles === ['inspector'])) {
    $anyFail = true;
}

// ---------------------------------------------------------------------
// 8) assignRoleByCode() ด้วยรหัสที่ไม่มีจริง -> ต้องโยน InvalidArgumentException
//    ไม่ใช่ปล่อยให้ผู้ใช้ไม่มีบทบาทเลย — บทบาทเดิม (inspector) ต้องยังอยู่ครบหลังโยน exception
// ---------------------------------------------------------------------
$threw = false;
try {
    assignRoleByCode($pdo, $userId, 'ไม่มีรหัสบทบาทนี้');
} catch (InvalidArgumentException $e) {
    $threw = true;
}
if (!check('assignRoleByCode() กับรหัสที่ไม่มีจริงโยน InvalidArgumentException', $threw)) {
    $anyFail = true;
}
$roles = rolesOf($pdo, $userId);
if (!check("บทบาทเดิม (inspector) ยังอยู่ครบหลังโยน exception ไม่หายไป (ได้: " . implode(',', $roles) . ")", $roles === ['inspector'])) {
    $anyFail = true;
}

// ---------------------------------------------------------------------
// 9) จำลองเส้นทางสมัครสมาชิก: เปิดธุรกรรมเอง -> INSERT user -> assignRoleByCode()
//    ด้วยรหัสที่ไม่มีจริง -> จับ exception -> rollback ทั้งหมด ต้องไม่เหลือแถวผู้ใช้ค้าง
//    (สถานการณ์ orphan-account ที่ Finding 2 ตั้งใจแก้)
// ---------------------------------------------------------------------
$orphanUsername = $prefix . 'orphan1';
$rolledBackOk = false;
try {
    $pdo->beginTransaction();
    $insOrphan = $pdo->prepare(
        "INSERT INTO users (username, password, fullname, position, department, status)
         VALUES (?, '!', 'ผู้ใช้ทดสอบ orphan', '', '', 'active')"
    );
    $insOrphan->execute([$orphanUsername]);
    assignRoleByCode($pdo, (int)$pdo->lastInsertId(), 'ไม่มีรหัสบทบาทนี้');
    $pdo->commit(); // ไม่ควรถึงบรรทัดนี้
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $rolledBackOk = true;
}
if (!check('จำลองเส้นทางสมัครสมาชิก: จับ exception และ rollback ได้', $rolledBackOk)) {
    $anyFail = true;
}
$orphanCheck = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
$orphanCheck->execute([$orphanUsername]);
if (!check('rollback แล้วไม่เหลือแถวผู้ใช้ orphan ค้างในตาราง users', (int)$orphanCheck->fetchColumn() === 0)) {
    $anyFail = true;
}

// ---------------------------------------------------------------------
// 10) assignRoleByLegacyName('editor') ที่เรียกภายในธุรกรรมที่ caller เปิดเอง ต้องยังได้
//     ทั้ง technician + supply_officer ครบ (ไม่ commit/rollback ธุรกรรมของ caller เอง)
// ---------------------------------------------------------------------
$pdo->beginTransaction();
assignRoleByLegacyName($pdo, $userId, 'editor');
$stillInTxAfterCall = $pdo->inTransaction();
$pdo->commit();
$roles = rolesOf($pdo, $userId);
if (!check('assignRoleByLegacyName() ไม่ commit/rollback ธุรกรรมของ caller (ยังอยู่ในธุรกรรมหลังเรียก)', $stillInTxAfterCall)) {
    $anyFail = true;
}
if (!check("assignRoleByLegacyName('editor') ภายในธุรกรรมของ caller ได้ technician + supply_officer ครบ (ได้: " . implode(',', $roles) . ")", $roles === ['supply_officer', 'technician'])) {
    $anyFail = true;
}

// ---------------------------------------------------------------------
// ล้างผู้ใช้ทดสอบ
// ---------------------------------------------------------------------
$del = $pdo->prepare("DELETE FROM users WHERE username LIKE ?");
$del->execute([$prefix . '%']);

echo $anyFail ? "\nมีข้อทดสอบล้มเหลว\n" : "\nALL PASS\n";
exit($anyFail ? 1 : 0);
