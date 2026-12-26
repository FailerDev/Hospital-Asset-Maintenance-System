<?php
// tools/convert_charset.php — แปลงทุกตารางในฐานให้เป็น utf8mb4_unicode_ci
// รันซ้ำได้ปลอดภัย (ตารางที่เป็น utf8mb4_unicode_ci อยู่แล้วจะถูกข้าม)
// Run: /c/xampp/php/php.exe tools/convert_charset.php
require_once __DIR__ . '/../src/db_config.php';

const TARGET_CHARSET = 'utf8mb4';
const TARGET_COLLATE = 'utf8mb4_unicode_ci';

$stmt = $pdo->query(
    "SELECT TABLE_NAME FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_TYPE = 'BASE TABLE'
       AND TABLE_COLLATION <> '" . TARGET_COLLATE . "'
     ORDER BY TABLE_NAME"
);
$tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

if (!$tables) {
    echo "ทุกตารางเป็น " . TARGET_COLLATE . " อยู่แล้ว ไม่มีอะไรต้องทำ\n";
    exit(0);
}

echo "จะแปลง " . count($tables) . " ตาราง:\n";
foreach ($tables as $t) {
    echo "  - {$t}\n";
}
echo "\n";

// FK ข้ามตารางทำให้ ALTER ล้มเหลวระหว่างที่ charset ของสองฝั่งยังไม่ตรงกัน จึงต้องปิดชั่วคราว
$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
$failed = [];

try {
    foreach ($tables as $t) {
        $sql = "ALTER TABLE `{$t}` CONVERT TO CHARACTER SET " . TARGET_CHARSET
             . " COLLATE " . TARGET_COLLATE;
        try {
            $pdo->exec($sql);
            echo "OK   {$t}\n";
        } catch (PDOException $e) {
            $failed[] = $t;
            echo "FAIL {$t} — " . $e->getMessage() . "\n";
        }
    }
} finally {
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
}

echo "\n";
if ($failed) {
    echo "แปลงไม่สำเร็จ " . count($failed) . " ตาราง: " . implode(', ', $failed) . "\n";
    exit(1);
}
echo "แปลงครบทุกตารางเรียบร้อย\n";
exit(0);
