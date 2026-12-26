<?php
// tools/verify_dashboard_widgets.php — verifies dashboardPendingWidgets()/dashboardModuleKpis()
// ใน src/modules/shared/dashboard_widgets.php
//
// ใช้ user id 1 (admin จริงในฐานข้อมูล dev ถือสิทธิ์ครบทุก permission ที่เกี่ยวข้อง) เป็นกรณี
// "เห็นทุกวิดเจ็ต" และ user id ที่ไม่มีอยู่จริง (999999999) เป็นกรณี "ไม่เห็นอะไรเลย" —
// can()/userPermissions() ปลอดภัยกับ id ที่ไม่มีอยู่จริง (คืนอาร์เรย์ว่าง ไม่ throw)
//
// Run: /c/xampp/php/php.exe tools/verify_dashboard_widgets.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/shared/dashboard_widgets.php';

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) { exit(1); }
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const NO_PERM_USER_ID = 999999999;
const ADMIN_USER_ID   = 1;

// ---- ยืนยันสมมติฐานของสคริปต์นี้เองก่อน (กัน false PASS ถ้าข้อมูล dev เปลี่ยนไป) ----
$adminRoleCheck = $pdo->prepare(
    "SELECT COUNT(DISTINCT p.code) FROM role_permissions rp
     JOIN permissions p ON p.id = rp.permission_id
     JOIN user_roles ur ON ur.role_id = rp.role_id
     WHERE ur.user_id = ? AND p.code IN (
        'asset.disposal.approve','inventory.requisition.approve','procurement.request.approve',
        'contract.inspection.perform','asset.asset.view','inventory.material.view',
        'procurement.plan.view','contract.contract.manage'
     )"
);
$adminRoleCheck->execute([ADMIN_USER_ID]);
check(
    'สมมติฐาน: user id ' . ADMIN_USER_ID . ' ถือสิทธิ์ครบทั้ง 8 permission ที่เกี่ยวข้อง',
    (int)$adminRoleCheck->fetchColumn() === 8
);

// ---- ข้อ 1: ผู้ใช้ไม่มีสิทธิ์เลย -> ทั้งสองฟังก์ชันคืนอาร์เรย์ว่าง ----
$pendingNone = dashboardPendingWidgets(NO_PERM_USER_ID);
check('1. dashboardPendingWidgets() ของผู้ใช้ไม่มีสิทธิ์ คืนอาร์เรย์ว่าง', $pendingNone === []);

$kpiNone = dashboardModuleKpis(NO_PERM_USER_ID);
check('2. dashboardModuleKpis() ของผู้ใช้ไม่มีสิทธิ์ คืนอาร์เรย์ว่าง', $kpiNone === []);

// ---- ข้อ 2: admin (มีสิทธิ์ครบ) -> เห็นวิดเจ็ตครบทั้ง 5 ตัว / KPI ครบทั้ง 4 ตัว ----
$pendingAdmin = dashboardPendingWidgets(ADMIN_USER_ID);
check('3. dashboardPendingWidgets() ของ admin มีครบ 5 วิดเจ็ต', count($pendingAdmin) === 5);

foreach ($pendingAdmin as $i => $w) {
    check("4.{$i} วิดเจ็ต pending #{$i} มีคีย์ icon/color/count/label/href ครบ และ count เป็น int ไม่ติดลบ",
        isset($w['icon'], $w['color'], $w['count'], $w['label'], $w['href'])
        && is_int($w['count']) && $w['count'] >= 0
        && is_string($w['icon']) && is_string($w['color']) && is_string($w['label']) && is_string($w['href'])
    );
}

$kpiAdmin = dashboardModuleKpis(ADMIN_USER_ID);
check('5. dashboardModuleKpis() ของ admin มีครบ 4 tile', count($kpiAdmin) === 4);

foreach ($kpiAdmin as $i => $t) {
    check("6.{$i} tile KPI #{$i} มีคีย์ icon/color/value/label/href/warn ครบ และชนิดข้อมูลถูกต้อง",
        array_key_exists('warn', $t) && isset($t['icon'], $t['color'], $t['value'], $t['label'], $t['href'])
        && is_int($t['value']) && $t['value'] >= 0
        && ($t['warn'] === null || is_string($t['warn']))
    );
}

// ---- ข้อ 3: ค่า value ของ KPI ครุภัณฑ์ต้องตรงกับ COUNT ตรงจากฐานข้อมูลจริง (cross-check) ----
$directAssetCount = (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL")->fetchColumn();
$assetTile = null;
foreach ($kpiAdmin as $t) {
    if ($t['label'] === 'ครุภัณฑ์ทั้งหมด') { $assetTile = $t; break; }
}
check('7. พบ tile "ครุภัณฑ์ทั้งหมด" ใน KPI ของ admin', $assetTile !== null);
check('8. ค่า value ของ tile ครุภัณฑ์ตรงกับ COUNT(*) FROM assets จริง (' . $directAssetCount . ')',
    $assetTile !== null && $assetTile['value'] === $directAssetCount);

// ---- ข้อ 4: กรองแยกทีละสิทธิ์จริง (ไม่ใช่ all-or-nothing) — ผู้ใช้มีแค่ asset.asset.view ----
// สร้างผู้ใช้ชั่วคราวไม่ได้ (ต้องผ่าน users/user_roles ที่มี constraint เยอะ) จึงทดสอบด้วยการเรียก
// can() ตรง ๆ ผ่านการจำลอง userId ที่ไม่มีอยู่จริงไม่ได้เพราะจะไม่มีสิทธิ์อะไรเลย — ข้อนี้จึงยืนยัน
// จากฝั่ง "ผู้ใช้จริงที่ไม่มีสิทธิ์ procurement.plan.view" แทน (หา role ที่ไม่มีสิทธิ์นี้จาก DB จริง)
$noProcUserId = $pdo->query(
    "SELECT ur.user_id FROM user_roles ur
     JOIN roles r ON r.id = ur.role_id
     WHERE r.code = 'technician'
     LIMIT 1"
)->fetchColumn();
if ($noProcUserId !== false) {
    $kpiTech = dashboardModuleKpis((int)$noProcUserId);
    $hasProcTile = false;
    foreach ($kpiTech as $t) {
        if ($t['label'] === 'คำขอซื้อ/จ้างปีนี้') { $hasProcTile = true; break; }
    }
    check('9. ผู้ใช้ role technician (ไม่มี procurement.plan.view) ไม่เห็น tile จัดซื้อจัดจ้าง', !$hasProcTile);
} else {
    echo "SKIP - 9. ไม่พบผู้ใช้ role technician ในฐานข้อมูล dev ข้ามการทดสอบนี้\n";
}

echo "ALL PASS\n";
