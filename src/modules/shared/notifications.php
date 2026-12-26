<?php
/**
 * src/modules/shared/notifications.php
 *
 * ชั้นกฎแจ้งเตือน + คิว (notification_rules, notifications) — B06
 *
 * *** ข้อสำคัญของไฟล์นี้ ***
 * queueNotification() แค่ INSERT ลง `notifications` เท่านั้น ไม่มี network call ใด ๆ ในไฟล์นี้เลย
 * (ไม่เรียก sendTelegramNotification()/sendMophNotify() ที่นี่) การส่งจริงเกิดที่ tools/cron_notify.php
 * เท่านั้น — นี่คือใจกลางของสเปก "แยกคิวออกจาก request เป็นข้อบังคับ" ถ้าไฟล์นี้เรียก network เอง
 * จะทำให้ผู้เรียก (เช่น createRequisition()) ค้างรอ Telegram/MOPH ช้าอีกครั้ง ซึ่งเป็นปัญหาที่การ
 * ออกแบบนี้ต้องการแก้
 *
 * recipient_type/recipient_ref ใน notification_rules เป็นข้อมูลอธิบายผู้รับในเนื้อความเท่านั้น
 * ไม่ใช่ปลายทางการส่งจริง เพราะ sendTelegramNotification()/sendMophNotify() ส่งแบบ broadcast
 * ช่องทางเดียวทั้งระบบ ไฟล์นี้จึงไม่มีตรรกะ resolve ผู้ใช้รายคนใด ๆ ทั้งสิ้น
 */

/**
 * แทนค่า {key} ใน $template ด้วยค่าจาก $vars (string ↔ string, ไม่รองรับ nested)
 * $escapeForTelegramHtml = true จะ htmlspecialchars() ค่าที่แทนแต่ละตัว (ไม่ใช่ทั้ง template)
 * ก่อนแทรก เพราะ sendTelegramNotification() ส่งด้วย parse_mode=HTML — ค่าที่มาจากผู้ใช้กรอก
 * (เช่น purpose/comment ของใบเบิก) ที่มีอักขระ <, >, & ต้องไม่ทำให้ HTML ของ Telegram เพี้ยน
 */
function renderNotificationTemplate(string $template, array $vars, bool $escapeForTelegramHtml = false): string
{
    $out = $template;
    foreach ($vars as $key => $value) {
        $val = (string)$value;
        if ($escapeForTelegramHtml) {
            $val = htmlspecialchars($val, ENT_QUOTES, 'UTF-8');
        }
        $out = str_replace('{' . $key . '}', $val, $out);
    }
    return $out;
}

/**
 * เข้าคิวแจ้งเตือนหนึ่งเหตุการณ์ — หาไม่กฎที่ active สำหรับ $eventCode, เช็ค throttle, render
 * เนื้อความ แล้ว INSERT ลง `notifications` (1 แถวถ้า channel เดี่ยว, 2 แถวถ้า channel='both')
 *
 * คืน [] แบบเงียบ (ไม่ throw) เมื่อ: ไม่มีกฎ, กฎถูกปิด (is_active=0), หรือยังไม่พ้นช่วง throttle —
 * ทั้งสามกรณีเป็นสถานะปกติของระบบแจ้งเตือน ไม่ใช่ข้อผิดพลาดที่ผู้เรียกต้องจัดการ
 *
 * ผู้เรียกที่เป็นธุรกรรมทางธุรกิจ (เช่น createRequisition()) ต้องเรียกฟังก์ชันนี้ "หลัง" commit
 * สำเร็จเท่านั้น และห่อด้วย try/catch (Throwable) ที่ทำได้แค่ error_log() — ไม่โยนต่อ (ดู Task 3)
 * เพื่อไม่ให้การแจ้งเตือนที่ล้มเหลวทำให้ธุรกรรมทางธุรกิจที่สำเร็จไปแล้วดูเหมือนล้มเหลวตามไปด้วย
 */
function queueNotification(string $eventCode, array $vars, ?string $refType = null, ?int $refId = null): array
{
    global $pdo;

    $ruleStmt = $pdo->prepare("SELECT * FROM `notification_rules` WHERE event_code = ? AND is_active = 1");
    $ruleStmt->execute([$eventCode]);
    $rule = $ruleStmt->fetch(PDO::FETCH_ASSOC);
    if ($rule === false) {
        return [];
    }

    $throttleMinutes = (int)$rule['throttle_minutes'];
    if ($throttleMinutes > 0) {
        // คำนวณนาทีที่ผ่านไปด้วย MySQL เอง (TIMESTAMPDIFF เทียบ created_at กับ NOW() ของ MySQL
        // เอง) แทนการดึง created_at มาเทียบกับ time()/strtotime() ฝั่ง PHP — เพราะ php.ini ของ
        // เครื่องนี้ตั้ง date.timezone เป็น Europe/Berlin ในขณะที่ MySQL ใช้ time_zone=SYSTEM
        // (Asia/Bangkok) ถ้าใช้ strtotime() แปลงค่า created_at ที่ MySQL เขียนมา (เป็นเวลา
        // Bangkok แบบไม่มี timezone กำกับ) จะถูกตีความผิดเป็นเวลา Berlin ทำให้ผลต่างเวลาคลาดเคลื่อน
        // ไปหลายชั่วโมงทันที (พบจากการทดสอบจริงตอน Task 2) — เทียบเวลาให้จบในฝั่ง MySQL ฝั่งเดียว
        // กันปัญหานี้ทั้งหมดโดยไม่ต้องพึ่งว่า php.ini ตั้งค่าตรงกับเครื่องเซิร์ฟเวอร์ฐานข้อมูลหรือไม่
        $chk = $pdo->prepare(
            "SELECT TIMESTAMPDIFF(MINUTE, MAX(created_at), NOW()) FROM `notifications` WHERE event_code = ?"
        );
        $chk->execute([$eventCode]);
        $elapsedMinutes = $chk->fetchColumn();
        if ($elapsedMinutes !== null && $elapsedMinutes !== false && (int)$elapsedMinutes < $throttleMinutes) {
            return [];
        }
    }

    $channels = ($rule['channel'] === 'both') ? ['telegram', 'moph'] : [(string)$rule['channel']];

    $ins = $pdo->prepare(
        "INSERT INTO `notifications` (event_code, channel, ref_type, ref_id, payload, status)
         VALUES (?, ?, ?, ?, ?, 'queued')"
    );

    $ids = [];
    foreach ($channels as $channel) {
        $message = renderNotificationTemplate((string)$rule['template'], $vars, $channel === 'telegram');
        $ins->execute([$eventCode, $channel, $refType, $refId, $message]);
        $ids[] = (int)$pdo->lastInsertId();
    }

    return $ids;
}
