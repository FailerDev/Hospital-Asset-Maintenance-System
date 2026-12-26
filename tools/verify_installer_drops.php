<?php
// tools/verify_installer_drops.php — ตรวจว่า DB/install.sql มี DROP TABLE IF EXISTS
// ครบทุกตารางที่มันสร้างเอง (ไม่งั้นรันไฟล์ซ้ำหลังล้มเหลวบางส่วนจะพัง "table already exists")
// ไม่ต้องต่อฐานข้อมูล
// Run: php tools/verify_installer_drops.php

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) exit(1);
}

$sql = file_get_contents(__DIR__ . '/../DB/install.sql');
check('อ่าน DB/install.sql ได้', $sql !== false && strlen($sql) > 0);

preg_match_all('/^CREATE TABLE `([a-z_0-9]+)`/m', $sql, $createMatches);
preg_match_all('/^DROP TABLE IF EXISTS `([a-z_0-9]+)`/m', $sql, $dropMatches);

$created = $createMatches[1];
$dropped = $dropMatches[1];

check('มี CREATE TABLE อย่างน้อย 60 ตาราง', count($created) >= 60);

$missing = array_values(array_diff($created, $dropped));
check(
    'ทุกตารางที่ CREATE มี DROP TABLE IF EXISTS คู่กัน (ขาด: ' . (empty($missing) ? '-' : implode(', ', $missing)) . ')',
    empty($missing)
);

$extra = array_values(array_diff($dropped, $created));
check(
    'ไม่มี DROP TABLE ที่เกินมา (ชื่อตารางที่ไม่ตรงกับ CREATE ใด ๆ: ' . (empty($extra) ? '-' : implode(', ', $extra)) . ')',
    empty($extra)
);

echo "\nDROP TABLE ครบทุกตารางที่ install.sql สร้าง (" . count($created) . " ตาราง)\n";
exit(0);
