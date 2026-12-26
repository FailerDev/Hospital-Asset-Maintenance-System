<?php
// tools/cron_digest.php — สรุปวัสดุต่ำกว่าจุดสั่งซื้อ + ล็อตใกล้หมดอายุ รายวัน (B06 Task 5)
//
// คำนวณสถานะปัจจุบันสด ๆ ทุกครั้งที่รัน (ไม่ใช่สะสมเหตุการณ์ย่อยตลอดวัน) แล้วเข้าคิวผ่าน
// queueNotification() เหมือนเหตุการณ์ instant ทุกประการ — ไม่เรียก sendTelegramNotification()/
// sendMophNotify() เอง ปล่อยให้ tools/cron_notify.php (รันทุก 15 นาที) เป็นผู้ส่งจริงในรอบถัดไป
// (ไม่เกิน 15 นาทีหลังจากรันสคริปต์นี้)
//
// วิธีตั้งให้รันอัตโนมัติทุกวัน 08:00
// -----------------------------------------------------------------------------
// Windows (Task Scheduler):
//   schtasks /create /tn "KNHRE Digest" /tr "\"C:\xampp\php\php.exe\" \"C:\xampp\htdocs\noncenter\KNHRE\tools\cron_digest.php\"" /sc daily /st 08:00
//   หรือสร้างผ่าน GUI: Task Scheduler > Create Basic Task > Trigger: Daily 08:00
//   > Action: Start a program > Program: C:\xampp\php\php.exe
//   > Arguments: "C:\xampp\htdocs\noncenter\KNHRE\tools\cron_digest.php"
//
// Linux (crontab -e):
//   0 8 * * * /usr/bin/php /var/www/knhre/tools/cron_digest.php >> /var/log/knhre_digest.log 2>&1
// -----------------------------------------------------------------------------
// Run manually: /c/xampp/php/php.exe tools/cron_digest.php

require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/shared/notifications.php';

echo "=== KNHRE cron_digest — สรุปวัสดุต่ำกว่าจุดสั่งซื้อ + ล็อตใกล้หมดอายุ ===\n";
echo "เวลาเริ่มรัน: " . date('Y-m-d H:i:s') . "\n";

if (!isset($pdo) || !($pdo instanceof PDO)) {
    fwrite(STDERR, "เชื่อมต่อฐานข้อมูลไม่ได้ — หยุดการทำงาน\n");
    exit(1);
}

$reportDate = date('Y-m-d');

// ---- วัสดุต่ำกว่าจุดสั่งซื้อ ----
try {
    $low = $pdo->query(
        "SELECT code, name, qty_on_hand, min_qty FROM materials
         WHERE is_low_stock = 1 AND deleted_at IS NULL AND is_active = 1
         ORDER BY code"
    )->fetchAll(PDO::FETCH_ASSOC);

    $lines = [];
    foreach ($low as $m) {
        $lines[] = "- {$m['code']} {$m['name']}: คงเหลือ {$m['qty_on_hand']} (จุดสั่งซื้อ {$m['min_qty']})";
    }

    $ids = queueNotification('inventory.low_stock', [
        'report_date' => $reportDate,
        'count'       => count($low),
        'list'        => $lines ? implode("\n", $lines) : '(ไม่มีรายการ)',
    ], 'materials', null);
    echo "วัสดุต่ำกว่าจุดสั่งซื้อ: พบ " . count($low) . " รายการ — " . (empty($ids) ? "ไม่เข้าคิว (ไม่มีรายการหรือกฎถูกปิด)" : "เข้าคิวแล้ว " . count($ids) . " แถว") . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "สรุปวัสดุต่ำกว่าจุดสั่งซื้อล้มเหลว: " . $e->getMessage() . "\n");
}

// ---- ล็อตใกล้หมดอายุ 7/30/90 วัน ----
try {
    $buildExpiryList = function (int $days) use ($pdo, $reportDate): array {
        $limit = date('Y-m-d', strtotime($reportDate . " +{$days} days"));
        $stmt = $pdo->prepare(
            "SELECT ml.lot_no, ml.expiry_date, ml.qty_remaining, m.code, m.name
             FROM material_lots ml
             JOIN materials m ON m.id = ml.material_id
             WHERE ml.is_available = 1 AND ml.expiry_date IS NOT NULL
               AND ml.expiry_date BETWEEN ? AND ?
             ORDER BY ml.expiry_sort"
        );
        $stmt->execute([$reportDate, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };

    $lots7 = $buildExpiryList(7);
    $lots30 = $buildExpiryList(30);
    $lots90 = $buildExpiryList(90);

    $fmt = function (array $lots): string {
        if (!$lots) {
            return '(ไม่มีรายการ)';
        }
        $lines = [];
        foreach ($lots as $l) {
            $lines[] = "- {$l['code']} {$l['name']} ล็อต {$l['lot_no']}: หมดอายุ {$l['expiry_date']} (คงเหลือ {$l['qty_remaining']})";
        }
        return implode("\n", $lines);
    };

    $ids = queueNotification('inventory.lot_expiring', [
        'report_date' => $reportDate,
        'count7'      => count($lots7),
        'list7'       => $fmt($lots7),
        'count30'     => count($lots30),
        'list30'      => $fmt($lots30),
        'count90'     => count($lots90),
        'list90'      => $fmt($lots90),
    ], 'material_lots', null);
    echo "ล็อตใกล้หมดอายุ: 7 วัน=" . count($lots7) . " · 30 วัน=" . count($lots30) . " · 90 วัน=" . count($lots90)
        . " — " . (empty($ids) ? "ไม่เข้าคิว" : "เข้าคิวแล้ว " . count($ids) . " แถว") . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "สรุปล็อตใกล้หมดอายุล้มเหลว: " . $e->getMessage() . "\n");
}

echo "เสร็จสิ้น\n";
exit(0);
