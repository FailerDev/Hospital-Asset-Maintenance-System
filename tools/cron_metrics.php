<?php
// tools/cron_metrics.php — เก็บตัววัดการเติบโตของระบบประจำวัน (A08 Task 1)
//
// เรียก captureMetrics() แล้วพิมพ์สรุปตัววัดที่บันทึกไป คืน exit code 0 เมื่อสำเร็จ
// exit code 1 เมื่อเกิดข้อผิดพลาด (เช่นเชื่อมต่อฐานข้อมูลไม่ได้) — ใช้เป็นเกณฑ์ตรวจสอบ
// ในระบบ monitoring ภายนอกได้ด้วย
//
// วิธีตั้งให้รันอัตโนมัติทุกวัน
// -----------------------------------------------------------------------------
// Windows (Task Scheduler):
//   schtasks /create /tn "KNHRE Metrics" /tr "\"C:\xampp\php\php.exe\" \"C:\xampp\htdocs\noncenter\KNHRE\tools\cron_metrics.php\"" /sc daily /st 23:55
//   หรือสร้างผ่าน GUI: Task Scheduler > Create Basic Task > Trigger: Daily 23:55
//   > Action: Start a program > Program: C:\xampp\php\php.exe
//   > Arguments: "C:\xampp\htdocs\noncenter\KNHRE\tools\cron_metrics.php"
//
// Linux (crontab -e):
//   55 23 * * * /usr/bin/php /var/www/knhre/tools/cron_metrics.php >> /var/log/knhre_metrics.log 2>&1
// -----------------------------------------------------------------------------
// Run manually: /c/xampp/php/php.exe tools/cron_metrics.php

require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/shared/metrics.php';

echo "=== KNHRE cron_metrics — เก็บตัววัดการเติบโตของระบบ ===\n";
echo "เวลาเริ่มรัน: " . date('Y-m-d H:i:s') . "\n";

if (!isset($pdo) || !($pdo instanceof PDO)) {
    fwrite(STDERR, "เชื่อมต่อฐานข้อมูลไม่ได้ — หยุดการเก็บตัววัด\n");
    exit(1);
}

try {
    $saved = captureMetrics();
} catch (Throwable $e) {
    fwrite(STDERR, "captureMetrics() ล้มเหลว: " . $e->getMessage() . "\n");
    exit(1);
}

if (empty($saved)) {
    echo "ไม่มีตัววัดใดถูกบันทึก (อาจเป็นเพราะตารางหลักยังไม่มีในฐานข้อมูล)\n";
} else {
    echo "บันทึกตัววัด " . count($saved) . " รายการ:\n";
    foreach ($saved as $key => $value) {
        echo "  - {$key} = " . number_format($value) . "\n";
    }
}

$warnings = metricWarnings();
if ($warnings) {
    echo "\nพบคำเตือน " . count($warnings) . " รายการ:\n";
    foreach ($warnings as $w) {
        echo "  [เตือน] {$w['message']}\n";
    }
} else {
    echo "\nไม่มีตัววัดใดชนเกณฑ์ในขณะนี้\n";
}

echo "เสร็จสิ้น\n";
exit(0);
