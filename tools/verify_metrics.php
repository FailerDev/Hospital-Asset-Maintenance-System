<?php
// tools/verify_metrics.php — ตรวจโมดูลตัววัด (src/modules/shared/metrics.php)
// Run: /c/xampp/php/php.exe tools/verify_metrics.php
session_start();
require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/shared/metrics.php';

// ใช้ throw แทน exit(1) เมื่อเทสต์ล้ม เพราะ exit() ข้าม finally block ของ PHP ไปเลย
// (รูปแบบเดียวกับ tools/verify_master_data.php) — เทสต์ด้านล่างแทรกแถวทดสอบใน
// system_metrics ด้วยวันที่ปลอมสองวัน (__mtest_day1__, __mtest_day2__ ผ่านตัวแปร
// $testDate1/$testDate2) ถ้าเทสต์ล้มกลางคันแล้วสคริปต์ exit() ตรงจุดนั้น แถวทดสอบจะ
// ค้างอยู่ในฐานข้อมูลจริงถาวร จึงต้องให้ finally ได้ทำงานเสมอเพื่อลบทิ้งไม่ว่าผลจะเป็นอย่างไร
class VerifyCheckFailed extends RuntimeException {}

$anyFail = false;

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

// ใช้วันที่ในอดีตไกลๆ ที่ไม่ชนกับข้อมูลจริงที่ cron เก็บทุกวัน (uniq_metric_day บังคับ
// หนึ่งค่าต่อวันต่อตัววัดอยู่แล้ว แต่เลือกวันในอดีตเพื่อไม่ปนกับตัววัดของวันนี้ที่ cron
// อาจรันไปแล้วในการทดสอบ end-to-end อื่น)
const MTEST_DAY1 = '2000-01-01';
const MTEST_DAY2 = '2000-01-02';

function cleanupTestRows(PDO $pdo): void {
    $pdo->prepare("DELETE FROM system_metrics WHERE captured_on IN (?, ?)")
        ->execute([MTEST_DAY1, MTEST_DAY2]);
}

// เผื่อรันครั้งก่อนล้มกลางคันแล้วเหลือแถวทดสอบค้างอยู่ ล้างก่อนเริ่มด้วย
cleanupTestRows($pdo);
$rowCountBefore = (int)$pdo->query("SELECT COUNT(*) FROM system_metrics")->fetchColumn();

try {
    // ==========================================================================
    // ข้อ 1: captureMetrics บันทึกตัววัดครบทุกตัวที่ประกาศไว้ (ตารางที่มีอยู่จริงตอนนี้)
    // ==========================================================================
    $saved1 = captureMetrics(MTEST_DAY1);

    // เดิม stock_ledger ยังไม่มีตารางตอนเขียนเทสต์นี้ (ก่อน B01 Task 2) จึงไม่อยู่ในรายการ
    // ตัววัดที่คาดหวัง ตอนนี้ B01 Task 2 สร้างตารางนี้ไปแล้ว metrics.php (ซึ่งประกาศ
    // 'stock_ledger' ไว้ในรายการตารางที่ติดตามล่วงหน้าอยู่แล้ว — ดูคอมเมนต์หัวไฟล์นั้น)
    // จึงเริ่มบันทึก 'rows_stock_ledger' ทันทีที่ตารางมีอยู่จริง รายการนี้จึงต้องสลับตาม
    // สภาพจริงของฐานข้อมูลแทนที่จะ hardcode ไว้ตายตัว (รูปแบบเดียวกับข้อ 7 ด้านล่าง)
    $stockLedgerExistsNow = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_ledger'"
    )->fetchColumn() > 0;

    $expectedKeys = [
        'rows_audit_logs', 'rows_assets', 'rows_repairs', 'rows_attachments',
        'rows_approvals', 'rows_users',
        'db_data_bytes', 'db_index_bytes', 'table_count',
        'repair_list_query_ms',
    ];
    if ($stockLedgerExistsNow) {
        $expectedKeys[] = 'rows_stock_ledger';
    }
    foreach ($expectedKeys as $key) {
        check("captureMetrics บันทึกตัววัด '{$key}'", array_key_exists($key, $saved1));
    }
    check(
        $stockLedgerExistsNow
            ? "captureMetrics บันทึก 'rows_stock_ledger' เพราะตารางมีอยู่แล้ว (ตั้งแต่ B01 Task 2)"
            : "captureMetrics ไม่บันทึก 'rows_stock_ledger' เพราะตารางยังไม่มี",
        array_key_exists('rows_stock_ledger', $saved1) === $stockLedgerExistsNow
    );

    $dbRowAfterFirst = $pdo->prepare("SELECT metric_value FROM system_metrics WHERE captured_on = ? AND metric_key = 'rows_users'");
    $dbRowAfterFirst->execute([MTEST_DAY1]);
    check("ค่าที่บันทึกในตารางจริงตรงกับที่ captureMetrics คืนมา", (int)$dbRowAfterFirst->fetchColumn() === $saved1['rows_users']);

    // ==========================================================================
    // ข้อ 2: รัน captureMetrics ซ้ำวันเดียวกัน จำนวนแถวไม่เพิ่ม แต่ค่าถูกอัปเดต
    // ==========================================================================
    // แทรกค่าปลอมทับตัววัดหนึ่งตัวโดยตรง (จำลอง "ค่าของวันนั้นเปลี่ยนไปแล้ว") แล้วรัน
    // captureMetrics ซ้ำ ต้องได้ค่าจริงกลับมาแทนที่ค่าปลอม ไม่ใช่ยังคงค่าปลอมไว้
    // (พิสูจน์ว่าใช้ ON DUPLICATE KEY UPDATE ไม่ใช่ INSERT IGNORE ซึ่งจะเก็บค่าแรกไว้เฉยๆ)
    $pdo->prepare("UPDATE system_metrics SET metric_value = 999999999 WHERE captured_on = ? AND metric_key = 'rows_users'")
        ->execute([MTEST_DAY1]);
    $fakeCheck = $pdo->prepare("SELECT metric_value FROM system_metrics WHERE captured_on = ? AND metric_key = 'rows_users'");
    $fakeCheck->execute([MTEST_DAY1]);
    check("เตรียมข้อ 2: ค่าถูกสลับเป็นค่าปลอม 999999999 สำเร็จ", (int)$fakeCheck->fetchColumn() === 999999999);

    $saved2 = captureMetrics(MTEST_DAY1);
    $countAfterSecond = (int)$pdo->query("SELECT COUNT(*) FROM system_metrics WHERE captured_on = '" . MTEST_DAY1 . "'")->fetchColumn();

    check("รัน captureMetrics ซ้ำวันเดียวกัน จำนวนแถวของวันนั้นไม่เพิ่ม (ก่อน " . count($expectedKeys) . " หลัง {$countAfterSecond})", $countAfterSecond === count($expectedKeys));

    $realCheck = $pdo->prepare("SELECT metric_value FROM system_metrics WHERE captured_on = ? AND metric_key = 'rows_users'");
    $realCheck->execute([MTEST_DAY1]);
    $realValue = (int)$realCheck->fetchColumn();
    check("รันซ้ำแล้วค่าถูกอัปเดตกลับเป็นค่าจริง ({$realValue}) ไม่ใช่ค่าปลอม 999999999 ที่ค้างอยู่", $realValue === $saved2['rows_users'] && $realValue !== 999999999);

    // ==========================================================================
    // ข้อ 3-4: metricHistory คืนข้อมูลเรียงตามวัน (เก่าไปใหม่) และ metricLatest คืนค่า
    // ของวันล่าสุด ไม่ใช่วันแรก
    //
    // ใช้ metric_key สังเคราะห์ของทดสอบเอง (ไม่ใช่ 'rows_users' หรือ key จริงอื่นๆ)
    // เพราะฐานข้อมูลนี้มีข้อมูลจริงที่ cron เก็บของ "วันนี้" อยู่แล้วซึ่งใหม่กว่า
    // MTEST_DAY1/MTEST_DAY2 (ปี 2000) เสมอ ถ้าทดสอบด้วย key จริงจะเจอค่าของวันนี้
    // ปนมาด้วยและทำให้ผลทดสอบสับสนกับข้อมูลจริงที่ไม่เกี่ยวกับเทสต์นี้เลย
    // ==========================================================================
    define('MTEST_METRIC_KEY', '__mtest_metric__');
    $insertMetric = $pdo->prepare(
        "INSERT INTO system_metrics (captured_on, metric_key, metric_value) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE metric_value = VALUES(metric_value)"
    );
    $insertMetric->execute([MTEST_DAY1, MTEST_METRIC_KEY, 100]);
    $insertMetric->execute([MTEST_DAY2, MTEST_METRIC_KEY, 200]);

    $history = metricHistory(MTEST_METRIC_KEY, 36500); // days กว้างมากให้ครอบคลุมปี 2000 แน่นอน
    $day1Index = null;
    $day2Index = null;
    foreach ($history as $i => $row) {
        if ($row['captured_on'] === MTEST_DAY1) $day1Index = $i;
        if ($row['captured_on'] === MTEST_DAY2) $day2Index = $i;
    }
    check("metricHistory คืนทั้งสองวันทดสอบ", $day1Index !== null && $day2Index !== null);
    check("metricHistory เรียงจากวันเก่าไปใหม่ (day1 มาก่อน day2)", $day1Index < $day2Index);

    $latest = metricLatest();
    check("metricLatest มี key '" . MTEST_METRIC_KEY . "'", isset($latest[MTEST_METRIC_KEY]));
    check("metricLatest คืนค่าของวันล่าสุด (MTEST_DAY2 = 200) ไม่ใช่ค่าของวันแรก (100)", $latest[MTEST_METRIC_KEY]['value'] === 200);
    check("metricLatest บอก captured_on ตรงกับวันล่าสุด", $latest[MTEST_METRIC_KEY]['captured_on'] === MTEST_DAY2);

    // ==========================================================================
    // ข้อ 5: metricWarnings คืน array ว่างเมื่อยังไม่มีตัววัดใดเกินเกณฑ์
    // ==========================================================================
    // ค่าจริงของระบบตอนนี้ (repairs/assets/audit_logs ในเฟสนี้) ต่ำกว่าเกณฑ์ทุกตัวแน่นอน
    // (เกณฑ์ต่ำสุดคือ 1,000 มิลลิวินาทีของ repair_list_query_ms และหลักล้านของแถว)
    $warningsBefore = metricWarnings();
    check("metricWarnings คืน array ว่างเมื่อยังไม่มีตัววัดใดเกินเกณฑ์จริง (พบ " . count($warningsBefore) . " รายการ)", $warningsBefore === []);

    // ==========================================================================
    // ข้อ 6 (สำคัญที่สุด): แทรกค่าปลอมที่เกินเกณฑ์ แล้ว metricWarnings คืนคำเตือน
    // พร้อมข้อความที่บอกสิ่งที่ควรทำ — ข้อนี้พิสูจน์ว่าระบบเตือนได้จริง ไม่ใช่แค่เก็บ
    // ตัวเลขเงียบๆ
    // ==========================================================================
    $today = date('Y-m-d');
    $overLimitValue = 2100000; // เกิน 2,000,000 ตามสเปกหัวข้อ 5.7
    $pdo->prepare(
        "INSERT INTO system_metrics (captured_on, metric_key, metric_value) VALUES (?, 'rows_stock_ledger', ?)
         ON DUPLICATE KEY UPDATE metric_value = VALUES(metric_value)"
    )->execute([$today, $overLimitValue]);

    $warningsAfter = metricWarnings();
    $stockWarning = null;
    foreach ($warningsAfter as $w) {
        if ($w['key'] === 'rows_stock_ledger') { $stockWarning = $w; break; }
    }
    check("ข้อ 6: metricWarnings คืนคำเตือนสำหรับ rows_stock_ledger หลังแทรกค่าเกินเกณฑ์", $stockWarning !== null);
    if ($stockWarning !== null) {
        check("ข้อ 6: ข้อความคำเตือนเป็นภาษาไทยและบอกสิ่งที่ควรทำ (มีคำว่า 'ควรพิจารณา partition')", str_contains($stockWarning['message'], 'ควรพิจารณา partition'));
        check("ข้อ 6: ข้อความคำเตือนอ้างอิงสเปกหัวข้อ 5.7", str_contains($stockWarning['message'], '5.7'));
        check("ข้อ 6: ข้อความคำเตือนไม่ใช่แค่บอกตัวเลขเฉยๆ (มีคำอธิบายมากกว่าคำว่า 'เกิน' คำเดียว)", mb_strlen($stockWarning['message']) > 20);
        echo "ข้อความคำเตือนจริงจาก metricWarnings(): \"{$stockWarning['message']}\"\n";
    }

    // ลบค่าปลอมของวันนี้ทิ้งทันทีหลังตรวจสอบ ไม่รอ finally เพราะแถวนี้ไม่ได้อยู่ใน
    // MTEST_DAY1/MTEST_DAY2 ที่ cleanupTestRows() รู้จัก
    $pdo->prepare("DELETE FROM system_metrics WHERE captured_on = ? AND metric_key = 'rows_stock_ledger'")
        ->execute([$today]);

    $warningsAfterCleanup = metricWarnings();
    check("ลบค่าปลอมออกแล้ว metricWarnings กลับมาว่างเปล่าอีกครั้ง", $warningsAfterCleanup === []);

    // ==========================================================================
    // ข้อ 7: ตารางที่ยังไม่มีอยู่ ไม่ทำให้ captureMetrics ล้มเหลว
    // ==========================================================================
    // ยืนยันก่อนว่า stock_ledger ยังไม่มีอยู่จริงในฐานข้อมูลนี้ (ถ้าเฟส 1 สร้างตารางนี้ไปแล้ว
    // การทดสอบข้อนี้จะข้ามอย่างสุภาพแทนที่จะ FAIL เพราะสมมติฐานของเทสต์ไม่ตรงกับสภาพจริงแล้ว)
    $stockLedgerExists = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_ledger'"
    )->fetchColumn() > 0;

    if ($stockLedgerExists) {
        echo "ข้าม - ข้อ 7: ตาราง stock_ledger มีอยู่แล้วในฐานข้อมูลนี้ (เฟส 1 อาจสร้างไปแล้ว) ไม่สามารถทดสอบสมมติฐาน 'ตารางยังไม่มี' ได้อีกต่อไป\n";
    } else {
        $threwError = false;
        try {
            $saved7 = captureMetrics(MTEST_DAY1);
        } catch (Throwable $e) {
            $threwError = true;
        }
        check("ข้อ 7: captureMetrics ไม่โยน exception แม้ตาราง stock_ledger ไม่มีอยู่จริง", $threwError === false);
        check("ข้อ 7: captureMetrics ยังบันทึกตัววัดอื่นที่มีตารางอยู่ได้ตามปกติ (พบ 'rows_users')", isset($saved7['rows_users']));
    }

    echo "ALL PASS\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // ==========================================================================
    // ลบข้อมูลทดสอบทุกเส้นทางออก — จำนวนแถวของ system_metrics กลับเท่าเดิมเสมอ
    // ==========================================================================
    cleanupTestRows($pdo);
    // เผื่อข้อ 6 ล้มกลางคันก่อนถึงบรรทัดลบค่าปลอม (เช่น check() ใน try โยนออกมาก่อน)
    $pdo->prepare("DELETE FROM system_metrics WHERE metric_key = 'rows_stock_ledger' AND metric_value = 2100000")->execute();

    $rowCountAfter = (int)$pdo->query("SELECT COUNT(*) FROM system_metrics")->fetchColumn();
    $ok = $rowCountBefore === $rowCountAfter;
    echo ($ok ? "PASS" : "FAIL") . " - จำนวนแถว system_metrics กลับเท่าเดิม (ก่อน {$rowCountBefore} หลัง {$rowCountAfter})\n";
    if (!$ok) $anyFail = true;
}

exit(!empty($anyFail) ? 1 : 0);
