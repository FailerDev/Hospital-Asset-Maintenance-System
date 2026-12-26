<?php
// tools/verify_notifications.php — verifies renderNotificationTemplate()/queueNotification() ใน
// src/modules/shared/notifications.php ครอบคลุม 8 กรณีตาม .superpowers/sdd/B06-task2-brief.md
//
// ห้ามเรียก sendTelegramNotification()/sendMophNotify() จริงในสคริปต์นี้เด็ดขาด — ทดสอบเฉพาะชั้นคิว
// (queueNotification(), การคำนวณ throttle, เนื้อหาข้อความ) ไม่ทดสอบการยิงเครือข่ายจริง
//
// Run: /c/xampp/php/php.exe tools/verify_notifications.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/shared/notifications.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const EVENT_PREFIX = 'test.';

/**
 * ลบข้อมูลทดสอบทั้งหมด (event_code LIKE 'test.%') เรียกทั้งก่อนเริ่มและตอนจบ
 * ลบ notifications ก่อน (ไม่มี FK ไปยัง notification_rules แต่ล้างเพื่อความสะอาด) แล้วลบ
 * notification_rules
 */
function cleanupNotificationTestData(PDO $pdo): void {
    $pdo->prepare("DELETE FROM `notifications` WHERE event_code LIKE ?")->execute([EVENT_PREFIX . '%']);
    $pdo->prepare("DELETE FROM `notification_rules` WHERE event_code LIKE ?")->execute([EVENT_PREFIX . '%']);
}

/**
 * สร้างกฎแจ้งเตือนทดสอบตรง ๆ ด้วย SQL
 */
function makeTestRule(
    PDO $pdo,
    string $eventCode,
    string $channel,
    string $mode,
    int $throttleMinutes,
    bool $isActive,
    string $template
): void {
    $stmt = $pdo->prepare(
        "INSERT INTO `notification_rules`
            (event_code, channel, recipient_type, recipient_ref, template, mode, throttle_minutes, is_active)
         VALUES (?, ?, 'role', 'test_role', ?, ?, ?, ?)"
    );
    $stmt->execute([$eventCode, $channel, $template, $mode, $throttleMinutes, $isActive ? 1 : 0]);
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupNotificationTestData($pdo);

$anyFail = false;

try {
    // =====================================================================
    // ข้อ 1: renderNotificationTemplate() แทนค่าธรรมดา ไม่ escape
    // =====================================================================
    $r1 = renderNotificationTemplate('เลขที่ {doc_no} จำนวน {qty}', ['doc_no' => 'บก.1/2569', 'qty' => 5]);
    check('1. renderNotificationTemplate() แทนค่าธรรมดาถูกต้อง', $r1 === 'เลขที่ บก.1/2569 จำนวน 5');

    // =====================================================================
    // ข้อ 2: renderNotificationTemplate() escape เฉพาะค่าที่แทรก ไม่ escape ส่วนของ template เอง
    // =====================================================================
    $r2 = renderNotificationTemplate('<script>{x}</script>', ['x' => '<b>a&b</b>'], true);
    check('2. renderNotificationTemplate() escape เฉพาะค่าที่แทรก (escapeForTelegramHtml=true)',
        $r2 === '<script>&lt;b&gt;a&amp;b&lt;/b&gt;</script>');

    // =====================================================================
    // ข้อ 3: กฎ channel เดี่ยว (moph) → คืน 1 id, แถวตรงตามที่คาด
    // =====================================================================
    makeTestRule($pdo, 'test.instant_single', 'moph', 'instant', 0, true, 'ทดสอบ {x}');
    $ids3 = queueNotification('test.instant_single', ['x' => 'ok'], 'test_ref', 999);
    check('3. queueNotification() กฎ channel เดี่ยว คืน 1 id', count($ids3) === 1);

    $row3 = $pdo->prepare("SELECT * FROM `notifications` WHERE id = ?");
    $row3->execute([$ids3[0]]);
    $r3 = $row3->fetch(PDO::FETCH_ASSOC);
    check('3. แถวที่เข้าคิว channel=moph', $r3 !== false && $r3['channel'] === 'moph');
    check('3. แถวที่เข้าคิว payload="ทดสอบ ok"', $r3['payload'] === 'ทดสอบ ok');
    check('3. แถวที่เข้าคิว status=queued', $r3['status'] === 'queued');
    check('3. แถวที่เข้าคิว ref_type=test_ref', $r3['ref_type'] === 'test_ref');
    check('3. แถวที่เข้าคิว ref_id=999', (int)$r3['ref_id'] === 999);

    // =====================================================================
    // ข้อ 4: กฎ channel='both' → คืน 2 id (telegram + moph) ข้อความ telegram ต้องถูก escape
    // =====================================================================
    makeTestRule($pdo, 'test.instant_both', 'both', 'instant', 0, true, 'ทดสอบ {x}');
    $ids4 = queueNotification('test.instant_both', ['x' => 'a<b']);
    check('4. queueNotification() กฎ channel=both คืน 2 id', count($ids4) === 2);

    $in4 = implode(',', array_fill(0, count($ids4), '?'));
    $rows4Stmt = $pdo->prepare("SELECT * FROM `notifications` WHERE id IN ({$in4})");
    $rows4Stmt->execute($ids4);
    $rows4 = $rows4Stmt->fetchAll(PDO::FETCH_ASSOC);

    $telegramRow4 = null;
    $mophRow4 = null;
    foreach ($rows4 as $row) {
        if ($row['channel'] === 'telegram') $telegramRow4 = $row;
        if ($row['channel'] === 'moph') $mophRow4 = $row;
    }
    check('4. มีแถว channel=telegram หนึ่งแถว', $telegramRow4 !== null);
    check('4. มีแถว channel=moph หนึ่งแถว', $mophRow4 !== null);
    check('4. ข้อความแถว telegram ผ่านการ escape (a&lt;b)', $telegramRow4 !== null && $telegramRow4['payload'] === 'ทดสอบ a&lt;b');
    check('4. ข้อความแถว moph ไม่ถูก escape (a<b)', $mophRow4 !== null && $mophRow4['payload'] === 'ทดสอบ a<b');

    // =====================================================================
    // ข้อ 5: event_code ที่ไม่มีกฎเลย → คืน [] และไม่มีแถวใหม่ถูกเขียน
    // =====================================================================
    $ids5 = queueNotification('test.no_such_rule', ['x' => '1']);
    check('5. queueNotification() event_code ที่ไม่มีกฎ คืน []', $ids5 === []);

    $cnt5 = $pdo->prepare("SELECT COUNT(*) FROM `notifications` WHERE event_code = ?");
    $cnt5->execute(['test.no_such_rule']);
    check('5. ไม่มีแถวใหม่ถูกเขียนลง notifications', (int)$cnt5->fetchColumn() === 0);

    // =====================================================================
    // ข้อ 6: กฎที่ is_active=0 → คืน []
    // =====================================================================
    makeTestRule($pdo, 'test.inactive', 'moph', 'instant', 0, false, 'ทดสอบ');
    $ids6 = queueNotification('test.inactive', []);
    check('6. queueNotification() กฎที่ is_active=0 คืน []', $ids6 === []);

    // =====================================================================
    // ข้อ 7: throttle — เรียกครั้งแรกสำเร็จ, เรียกซ้ำทันทีถูก throttle คืน []
    // =====================================================================
    makeTestRule($pdo, 'test.throttled', 'moph', 'instant', 60, true, 'ทดสอบ throttle');
    $ids7a = queueNotification('test.throttled', []);
    check('7. เรียกครั้งแรกสำเร็จ คืน 1 id', count($ids7a) === 1);

    $ids7b = queueNotification('test.throttled', []);
    check('7. เรียกซ้ำทันที ยังไม่พ้น throttle คืน []', $ids7b === []);

    $cnt7 = $pdo->prepare("SELECT COUNT(*) FROM `notifications` WHERE event_code = ?");
    $cnt7->execute(['test.throttled']);
    check('7. มีแถวของ test.throttled แค่ 1 แถวเท่านั้น', (int)$cnt7->fetchColumn() === 1);

    // =====================================================================
    // ข้อ 8: จำลองพ้นช่วง throttle (created_at ย้อนหลังไป 61 นาที) → เรียกอีกครั้งต้องสำเร็จ
    //
    // queueNotification() เทียบ throttle ด้วย TIMESTAMPDIFF(MINUTE, created_at, NOW()) ทั้งหมด
    // ในฝั่ง MySQL (แก้หลัง Task 2 พบว่าเดิมใช้ time()/strtotime() ฝั่ง PHP ผสมกับ created_at ที่
    // MySQL เขียน ซึ่งพังเมื่อ php.ini ตั้ง date.timezone ไม่ตรงกับ time_zone ของ MySQL) การจำลอง
    // "ย้อนหลัง 61 นาที" ในสคริปต์นี้จึงต้องคำนวณสัมพัทธ์กับนาฬิกาของ MySQL เองด้วย
    // (DATE_SUB(NOW(), INTERVAL 61 MINUTE) ของ MySQL) ไม่ใช้ time()/date() ฝั่ง PHP อีกต่อไป
    // เพื่อให้ทดสอบถูกต้องไม่ว่า php.ini ของเครื่องที่รันจะตั้ง timezone ตรงกับ MySQL หรือไม่
    // =====================================================================
    $throttleBackdated = $pdo->query("SELECT DATE_SUB(NOW(), INTERVAL 61 MINUTE)")->fetchColumn();
    $pdo->prepare(
        "UPDATE `notifications` SET created_at = ? WHERE event_code = ?"
    )->execute([$throttleBackdated, 'test.throttled']);

    $ids8 = queueNotification('test.throttled', []);
    check('8. หลังพ้น throttle เรียกอีกครั้งสำเร็จ คืน 1 id ใหม่', count($ids8) === 1);

    $cnt8 = $pdo->prepare("SELECT COUNT(*) FROM `notifications` WHERE event_code = ?");
    $cnt8->execute(['test.throttled']);
    check('8. มีแถวของ test.throttled รวม 2 แถวแล้ว', (int)$cnt8->fetchColumn() === 2);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    cleanupNotificationTestData($pdo);

    $stmtChkRules = $pdo->prepare("SELECT COUNT(*) FROM `notification_rules` WHERE event_code LIKE ?");
    $stmtChkRules->execute([EVENT_PREFIX . '%']);
    $leftoverRules = (int)$stmtChkRules->fetchColumn();
    echo ($leftoverRules === 0 ? "PASS" : "FAIL")
        . " - cleanup: ไม่มีกฎทดสอบ (event_code LIKE 'test.%') เหลืออยู่ในตาราง notification_rules\n";
    if ($leftoverRules !== 0) { $anyFail = true; }

    $stmtChkNotif = $pdo->prepare("SELECT COUNT(*) FROM `notifications` WHERE event_code LIKE ?");
    $stmtChkNotif->execute([EVENT_PREFIX . '%']);
    $leftoverNotif = (int)$stmtChkNotif->fetchColumn();
    echo ($leftoverNotif === 0 ? "PASS" : "FAIL")
        . " - cleanup: ไม่มีแถวทดสอบ (event_code LIKE 'test.%') เหลืออยู่ในตาราง notifications\n";
    if ($leftoverNotif !== 0) { $anyFail = true; }
}

exit($anyFail ? 1 : 0);
