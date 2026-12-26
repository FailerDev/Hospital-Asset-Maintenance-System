<?php
// tools/verify_installer_split.php — ตรวจ installerSplitStatements() กับ DB/install.sql จริง
// ไม่ต้องต่อฐานข้อมูล — ตรวจแค่ตัวตัดคำสั่ง SQL ทำงานถูกต้องเท่านั้น
// Run: php tools/verify_installer_split.php
require_once __DIR__ . '/../src/installer.php';

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) exit(1);
}

$sql = file_get_contents(__DIR__ . '/../DB/install.sql');
check('อ่าน DB/install.sql ได้', $sql !== false && strlen($sql) > 0);

$statements = installerSplitStatements($sql);
check('ตัดคำสั่งได้อย่างน้อย 100 คำสั่ง', count($statements) >= 100);

function firstRealLine(string $stmt): string {
    foreach (explode("\n", $stmt) as $line) {
        $line = trim($line);
        if ($line !== '' && strpos($line, '--') !== 0) {
            return $line;
        }
    }
    return '';
}

$allowedKeywords = ['SET', 'DROP TABLE', 'CREATE TABLE', 'INSERT', 'UPDATE'];
$counts = array_fill_keys($allowedKeywords, 0);

foreach ($statements as $stmt) {
    $firstLine = strtoupper(firstRealLine($stmt));
    $matched = null;
    foreach ($allowedKeywords as $kw) {
        if (strpos($firstLine, $kw) === 0) {
            $matched = $kw;
            break;
        }
    }
    check("คำสั่งขึ้นต้นด้วยคำสั่ง SQL ที่รู้จัก: " . substr($firstLine, 0, 50), $matched !== null);
    if ($matched !== null) {
        $counts[$matched]++;
    }
}

check('พบ CREATE TABLE อย่างน้อย 60 ตาราง', $counts['CREATE TABLE'] >= 60);
check('พบ DROP TABLE อย่างน้อย 60 คำสั่ง (Task 1 ทำให้ครบ 70 แล้ว)', $counts['DROP TABLE'] >= 60);
check('พบ INSERT อย่างน้อย 20 คำสั่ง', $counts['INSERT'] >= 20);
check('พบ SET เท่ากับ 3 คำสั่ง (SET NAMES + FOREIGN_KEY_CHECKS 0/1)', $counts['SET'] === 3);

echo "\ninstallerSplitStatements() ตัดคำสั่งจาก DB/install.sql ได้ถูกต้องครบทุกคำสั่ง (" . count($statements) . " คำสั่ง)\n";
exit(0);
