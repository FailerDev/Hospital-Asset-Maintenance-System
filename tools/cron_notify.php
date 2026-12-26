<?php
// tools/cron_notify.php — ตรวจงวดบัญชีค้างปิด + ส่งคิวแจ้งเตือนจริงทุก 15 นาที (B06 Task 4)
//
// (1) เช็คว่าวันนี้ >= วันที่ 3 ของเดือน และงวดเดือนก่อนหน้ายังไม่ปิด — ถ้าใช่เข้าคิว
//     'inventory.period_not_closed' (throttle_minutes=1440 ในกฎกันไม่ให้เข้าคิวซ้ำทุก 15 นาที)
// (2) ดึงทุกแถวใน `notifications` ที่ status='queued' แล้วส่งจริงผ่าน sendTelegramNotification()/
//     sendMophNotify() ตาม channel ของแต่ละแถว อัปเดต status/attempts/sent_at/error
//
// สคริปต์นี้เป็นผู้ส่งจริงของทั้งเหตุการณ์ instant (จาก createRequisition()/decideRequisition())
// และเหตุการณ์ digest (จาก tools/cron_digest.php ที่แค่เข้าคิวเหมือนกันทุกประการ ไม่ส่งเอง)
//
// วิธีตั้งให้รันอัตโนมัติทุก 15 นาที
// -----------------------------------------------------------------------------
// Windows (Task Scheduler):
//   schtasks /create /tn "KNHRE Notify" /tr "\"C:\xampp\php\php.exe\" \"C:\xampp\htdocs\noncenter\KNHRE\tools\cron_notify.php\"" /sc minute /mo 15
//   หรือสร้างผ่าน GUI: Task Scheduler > Create Basic Task > Trigger: Daily > Repeat task every: 15 minutes
//   > Action: Start a program > Program: C:\xampp\php\php.exe
//   > Arguments: "C:\xampp\htdocs\noncenter\KNHRE\tools\cron_notify.php"
//
// Linux (crontab -e):
//   */15 * * * * /usr/bin/php /var/www/knhre/tools/cron_notify.php >> /var/log/knhre_notify.log 2>&1
// -----------------------------------------------------------------------------
// Run manually: /c/xampp/php/php.exe tools/cron_notify.php

require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/shared/notifications.php';
require_once __DIR__ . '/../src/modules/inventory/monthly_summary.php';

echo "=== KNHRE cron_notify — ตรวจงวดค้างปิด + ส่งคิวแจ้งเตือน ===\n";
echo "เวลาเริ่มรัน: " . date('Y-m-d H:i:s') . "\n";

if (!isset($pdo) || !($pdo instanceof PDO)) {
    fwrite(STDERR, "เชื่อมต่อฐานข้อมูลไม่ได้ — หยุดการทำงาน\n");
    exit(1);
}

// ---- (1) ตรวจงวดบัญชีค้างปิด (วันที่ 3 ของเดือนเป็นต้นไป) ----
try {
    $today = date('Y-m-d');
    $dayOfMonth = (int)date('j', strtotime($today));
    if ($dayOfMonth >= 3) {
        $thisMonthYm = periodYmFromDate($today);
        // งวดที่ "ควรจะปิดไปแล้ว" คือเดือนก่อนหน้าเดือนปัจจุบันเสมอ (เดือนปัจจุบันเองยังไม่จบ)
        $d = DateTime::createFromFormat('Y-m-d', $thisMonthYm . '-01');
        $d->modify('-1 month');
        $expectedClosedThrough = $d->format('Y-m');

        $latest = latestClosedPeriod();
        if ($latest === null || $latest < $expectedClosedThrough) {
            $ids = queueNotification('inventory.period_not_closed', [
                'period_ym' => $latest === null ? $expectedClosedThrough : nextPeriodYm($latest),
            ], 'stock_monthly_summary', null);
            echo "ตรวจงวดค้างปิด: " . (empty($ids) ? "ไม่เข้าคิว (throttle หรือไม่มีกฎ)" : "เข้าคิวแล้ว " . count($ids) . " แถว") . "\n";
        } else {
            echo "ตรวจงวดค้างปิด: ปิดครบถึง {$latest} แล้ว ไม่ต้องแจ้งเตือน\n";
        }
    } else {
        echo "ตรวจงวดค้างปิด: วันที่ {$dayOfMonth} ของเดือน ยังไม่ถึงเกณฑ์ตรวจ (วันที่ 3)\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, "ตรวจงวดค้างปิดล้มเหลว: " . $e->getMessage() . "\n");
}

// ---- (2) ส่งคิวที่ status='queued' ทั้งหมดจริง ----
$queued = $pdo->query("SELECT * FROM notifications WHERE status = 'queued' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
echo "พบคิวรอส่ง: " . count($queued) . " แถว\n";

$sentCount = 0;
$failedCount = 0;

foreach ($queued as $row) {
    $id = (int)$row['id'];
    $channel = $row['channel'];
    $message = (string)$row['payload'];

    if ($channel === 'telegram') {
        $result = sendTelegramNotification($message);
        $ok = ($result === true);
        $errorMsg = $ok ? null : 'sendTelegramNotification() คืนค่าไม่สำเร็จ (ปิดใช้งานอยู่ หรือไม่ได้ตั้งค่า)';
    } elseif ($channel === 'moph') {
        $result = sendMophNotify($message);
        $ok = ($result === true);
        $errorMsg = $ok ? null : (is_string($result) ? $result : 'sendMophNotify() คืนค่าไม่สำเร็จ');
    } else {
        $ok = false;
        $errorMsg = "channel ไม่รู้จัก: {$channel}";
    }

    $upd = $pdo->prepare(
        "UPDATE notifications SET status = ?, attempts = attempts + 1, sent_at = ?, error = ? WHERE id = ?"
    );
    $upd->execute([
        $ok ? 'sent' : 'failed',
        $ok ? date('Y-m-d H:i:s') : null,
        $errorMsg,
        $id,
    ]);

    if ($ok) {
        $sentCount++;
        echo "  [ส่งสำเร็จ] #{$id} ({$channel}) {$row['event_code']}\n";
    } else {
        $failedCount++;
        echo "  [ล้มเหลว]   #{$id} ({$channel}) {$row['event_code']}: {$errorMsg}\n";
    }
}

echo "สรุป: ส่งสำเร็จ {$sentCount} · ล้มเหลว {$failedCount}\n";
exit(0);
