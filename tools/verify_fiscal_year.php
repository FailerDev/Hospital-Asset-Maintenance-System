<?php
// tools/verify_fiscal_year.php — ตรวจโมดูลปีงบประมาณ (src/modules/shared/fiscal_year.php)
// Run: /c/xampp/php/php.exe tools/verify_fiscal_year.php
session_start();
require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/shared/fiscal_year.php';

// ใช้ throw แทน exit(1) เมื่อเทสต์ล้ม เพราะ exit() ข้าม finally block ของ PHP ไปเลย
// (รูปแบบเดียวกับ tools/verify_2fa_functions.php) — เทสต์ด้านล่างเปลี่ยนธง is_current
// ของตาราง fiscal_years ชั่วคราว ถ้าเทสต์ล้มกลางคันแล้วสคริปต์ exit() ตรงจุดนั้น
// ฐานข้อมูลจริงจะค้างอยู่ในสถานะที่เทสต์ตั้งไว้ (ปี 2570 เป็นปีปัจจุบันแทน 2569)
// ไม่ใช่ค่าเดิม จึงต้องให้ finally ได้ทำงานเสมอ
class VerifyCheckFailed extends RuntimeException {}

$anyFail = false;

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

// จำสถานะ is_current เดิมของทุกปี เพื่อคืนค่ากลับให้ตรงเป๊ะเมื่อจบสคริปต์
$originalCurrentYearBe = $pdo->query("SELECT year_be FROM fiscal_years WHERE is_current = 1 LIMIT 1")->fetchColumn();
$originalCurrentYearBe = $originalCurrentYearBe !== false ? (int)$originalCurrentYearBe : null;

try {
    // ==========================================================================
    // การคำนวณ (ไม่แตะฐานข้อมูล)
    // ==========================================================================
    check("fiscalYearFromDate('2025-10-01') = 2569 (ขอบล่างของปีงบ)", fiscalYearFromDate('2025-10-01') === 2569);
    check("fiscalYearFromDate('2026-09-30') = 2569 (ขอบบนของปีงบ)", fiscalYearFromDate('2026-09-30') === 2569);
    check("fiscalYearFromDate('2025-09-30') = 2568 (หนึ่งวันก่อนขอบล่าง)", fiscalYearFromDate('2025-09-30') === 2568);
    check("fiscalYearFromDate('2026-10-01') = 2570 (หนึ่งวันหลังขอบบน)", fiscalYearFromDate('2026-10-01') === 2570);
    check("fiscalYearFromDate('2026-01-15') = 2569 (กลางปีงบ ฝั่งเดือนต้นปี ค.ศ.)", fiscalYearFromDate('2026-01-15') === 2569);
    check("fiscalYearFromDate('2025-12-31') = 2569 (กลางปีงบ ฝั่งเดือนปลายปี ค.ศ.)", fiscalYearFromDate('2025-12-31') === 2569);

    $threw = false;
    try {
        fiscalYearFromDate('ไม่ใช่วันที่');
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check("fiscalYearFromDate('ไม่ใช่วันที่') โยน InvalidArgumentException", $threw === true);

    // ==========================================================================
    // ช่วงวัน
    // ==========================================================================
    $range2569 = fiscalYearRange(2569);
    check("fiscalYearRange(2569) = ['start' => '2025-10-01', 'end' => '2026-09-30']",
        $range2569 === ['start' => '2025-10-01', 'end' => '2026-09-30']);

    // ข้อ 9: ทุกปีในตาราง fiscal_years มี date_start/date_end ตรงกับ fiscalYearRange(year_be)
    // ข้อนี้สำคัญที่สุดในไฟล์นี้ — จับได้ทั้ง seed ที่ผิดและสูตรที่ผิด ห้ามลดความเข้มข้น
    $allRows = $pdo->query("SELECT year_be, date_start, date_end FROM fiscal_years ORDER BY year_be")->fetchAll(PDO::FETCH_ASSOC);
    check("มีแถวในตาราง fiscal_years อย่างน้อย 1 แถว เพื่อให้ข้อ 9 มีความหมาย", count($allRows) > 0);
    foreach ($allRows as $row) {
        $yearBe = (int)$row['year_be'];
        $expected = fiscalYearRange($yearBe);
        check(
            "ปีงบ {$yearBe}: date_start/date_end ในตาราง ({$row['date_start']} .. {$row['date_end']}) ตรงกับ fiscalYearRange() ({$expected['start']} .. {$expected['end']})",
            $row['date_start'] === $expected['start'] && $row['date_end'] === $expected['end']
        );
    }

    // ==========================================================================
    // ฐานข้อมูล
    // ==========================================================================
    $fy = currentFiscalYear();
    check("currentFiscalYear() คืนปี 2569", $fy !== null && (int)$fy['year_be'] === 2569);

    $currentCount = (int)$pdo->query("SELECT COUNT(*) FROM fiscal_years WHERE is_current = 1")->fetchColumn();
    check("มีปีที่ is_current = 1 เพียงปีเดียวเท่านั้น (ก่อนทดสอบ setCurrentFiscalYear)", $currentCount === 1);

    // currentFiscalYear() แคชผลไว้ใน static $cache ต่อหนึ่ง request (ดูตัวฟังก์ชันใน
    // fiscal_year.php) การเรียกฟังก์ชันซ้ำหลังเปลี่ยนปีปัจจุบันจะได้ค่าเก่าที่แคชไว้
    // ไม่ใช่ค่าจริงในฐาน จึงต้อง query ตรงจากฐานข้อมูลแทนการเรียก currentFiscalYear() ซ้ำ
    setCurrentFiscalYear(2570);
    $dbCurrentRow = $pdo->query("SELECT year_be FROM fiscal_years WHERE is_current = 1")->fetch(PDO::FETCH_ASSOC);
    check("setCurrentFiscalYear(2570) แล้ว query ตรงจากฐานเห็นปีปัจจุบันเป็น 2570", $dbCurrentRow !== false && (int)$dbCurrentRow['year_be'] === 2570);
    $currentCountAfter = (int)$pdo->query("SELECT COUNT(*) FROM fiscal_years WHERE is_current = 1")->fetchColumn();
    check("หลัง setCurrentFiscalYear(2570) ยังมีปีเดียวเท่านั้นที่ is_current = 1", $currentCountAfter === 1);

    $threwInvalidYear = false;
    try {
        setCurrentFiscalYear(9999); // ปีที่ไม่มีอยู่จริงในระบบ
    } catch (InvalidArgumentException $e) {
        $threwInvalidYear = true;
    }
    check("setCurrentFiscalYear(9999) โยน InvalidArgumentException", $threwInvalidYear === true);
    $dbCurrentAfterFail = $pdo->query("SELECT year_be FROM fiscal_years WHERE is_current = 1")->fetch(PDO::FETCH_ASSOC);
    check("ธงเดิม (2570) ไม่เปลี่ยนหลัง setCurrentFiscalYear ล้มเหลว", $dbCurrentAfterFail !== false && (int)$dbCurrentAfterFail['year_be'] === 2570);

    // คืนค่า is_current กลับไปที่ 2569 — ทำในบล็อก try เพื่อให้ยัง check ได้ว่าคืนค่าสำเร็จ
    // (การคืนค่าจริงแบบไม่มีเงื่อนไขอยู่ใน finally ด้านล่างอีกชั้นเพื่อความปลอดภัย)
    setCurrentFiscalYear(2569);
    $dbCurrentRestored = $pdo->query("SELECT year_be FROM fiscal_years WHERE is_current = 1")->fetch(PDO::FETCH_ASSOC);
    check("คืนค่า is_current กลับไปที่ 2569 สำเร็จ", $dbCurrentRestored !== false && (int)$dbCurrentRestored['year_be'] === 2569);

    // setViewingFiscalYear กับ id ที่ไม่มีจริง
    unset($_SESSION['viewing_fiscal_year_id']);
    $bogusId = 999999;
    $setResult = setViewingFiscalYear($bogusId);
    check("setViewingFiscalYear ด้วย id ที่ไม่มีจริง คืนเท็จ", $setResult === false);
    check("setViewingFiscalYear ด้วย id ที่ไม่มีจริง ไม่เปลี่ยนค่าใน session", !isset($_SESSION['viewing_fiscal_year_id']));

    // ==========================================================================
    // A08 Task 3: หน้าจัดการปีงบประมาณ — สามกฎที่สำคัญที่สุดของหน้านั้น
    // ทดสอบผ่านฐานข้อมูลจริง ด้วยปี 2569 (ปีปัจจุบันตอนนี้) และ 2570 (ปีอื่นที่มีอยู่แล้ว)
    // ==========================================================================

    // ข้อ 1: ปิดปีที่เป็นปีปัจจุบันอยู่ ถูกปฏิเสธ
    // ณ จุดนี้ปีปัจจุบันคือ 2569 (ยืนยันแล้วด้านบน) — พยายามปิดปีนี้ตรง ๆ ต้องโดนปฏิเสธ
    $closeCurrentThrew = false;
    $closeCurrentMessage = '';
    try {
        setFiscalYearStatus(2569, 'closed');
    } catch (InvalidArgumentException $e) {
        $closeCurrentThrew = true;
        $closeCurrentMessage = $e->getMessage();
    }
    check("ข้อ 1: setFiscalYearStatus(2569, 'closed') ขณะ 2569 เป็นปีปัจจุบัน ถูกปฏิเสธด้วย InvalidArgumentException — ข้อความ: \"{$closeCurrentMessage}\"", $closeCurrentThrew === true);
    $statusAfterRejectedClose = $pdo->query("SELECT status FROM fiscal_years WHERE year_be = 2569")->fetchColumn();
    check("หลังถูกปฏิเสธ สถานะปี 2569 ไม่เปลี่ยน (ยังเป็น 'open')", $statusAfterRejectedClose === 'open');

    // ข้อ 2: ย้ายธงไปปีอื่นก่อนแล้วปิดได้
    setCurrentFiscalYear(2570); // ย้ายธงไปปี 2570 ก่อน
    $closeAfterMoveThrew = false;
    try {
        setFiscalYearStatus(2569, 'closed');
    } catch (Throwable $e) {
        $closeAfterMoveThrew = true;
    }
    check("ข้อ 2: หลังย้ายธงปีปัจจุบันไป 2570 แล้ว ปิดปี 2569 (ไม่ใช่ปีปัจจุบันแล้ว) สำเร็จโดยไม่โยน exception", $closeAfterMoveThrew === false);
    $statusAfterClose = $pdo->query("SELECT status FROM fiscal_years WHERE year_be = 2569")->fetchColumn();
    check("หลังปิดสำเร็จ สถานะปี 2569 เป็น 'closed' จริง", $statusAfterClose === 'closed');
    // คืนสถานะปี 2569 กลับเป็น 'open' ทันที เพื่อไม่ให้กระทบเทสต์อื่นที่รันหลังไฟล์นี้ (verify_all.php)
    setFiscalYearStatus(2569, 'open');
    setCurrentFiscalYear(2569); // คืนธงปีปัจจุบันกลับที่เดิมก่อนไปทดสอบข้อ 3

    // ข้อ 3: เพิ่มปีใหม่ได้ ช่วงวันตรงกับ fiscalYearRange() เสมอ (ไม่มีทางกรอกช่วงวันเองได้
    // เพราะ createFiscalYear() รับแค่ปี พ.ศ. แล้วคำนวณช่วงวันจากสูตรภายในเท่านั้น)
    $testYearBe = 2599; // ปีที่ไม่ควรมีอยู่จริงในฐานข้อมูลทดสอบ
    $pdo->prepare("DELETE FROM fiscal_years WHERE year_be = ?")->execute([$testYearBe]); // เผื่อรันครั้งก่อนล้มค้างไว้
    $newFyId = createFiscalYear($testYearBe, 'แถวทดสอบจาก verify_fiscal_year.php');
    check("ข้อ 3: createFiscalYear({$testYearBe}) คืน id เป็นจำนวนเต็มบวก", $newFyId > 0);
    $newFyRow = $pdo->prepare("SELECT date_start, date_end FROM fiscal_years WHERE id = ?");
    $newFyRow->execute([$newFyId]);
    $newFyRow = $newFyRow->fetch(PDO::FETCH_ASSOC);
    $expectedNewRange = fiscalYearRange($testYearBe);
    check(
        "ข้อ 3: ช่วงวันของปี {$testYearBe} ที่สร้างใหม่ ({$newFyRow['date_start']} .. {$newFyRow['date_end']}) ตรงกับ fiscalYearRange() ({$expectedNewRange['start']} .. {$expectedNewRange['end']}) เป๊ะ",
        $newFyRow['date_start'] === $expectedNewRange['start'] && $newFyRow['date_end'] === $expectedNewRange['end']
    );
    // ล้างแถวทดสอบทิ้งทันที ไม่รอ finally เพราะปีนี้ไม่ใช่ปีที่ finally ด้านล่างดูแล (มันดูแลแค่ธง is_current)
    $pdo->prepare("DELETE FROM fiscal_years WHERE id = ?")->execute([$newFyId]);

    // เพิ่มปีซ้ำ ต้องโยน RuntimeException (ปี 2569 มีอยู่แล้ว)
    $dupYearThrew = false;
    try {
        createFiscalYear(2569);
    } catch (RuntimeException $e) {
        $dupYearThrew = true;
    }
    check("createFiscalYear(2569) ปีที่มีอยู่แล้ว โยน RuntimeException", $dupYearThrew === true);

    echo "ALL PASS\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // คืนสถานะฐานข้อมูลกลับให้เหมือนเดิมเสมอ ไม่ว่าจะผ่านหรือโยน exception กลางคัน
    if ($originalCurrentYearBe !== null) {
        $pdo->exec("UPDATE fiscal_years SET is_current = 0 WHERE is_current = 1");
        $restore = $pdo->prepare("UPDATE fiscal_years SET is_current = 1 WHERE year_be = ?");
        $restore->execute([$originalCurrentYearBe]);
    }
    unset($_SESSION['viewing_fiscal_year_id']);
}

exit(!empty($anyFail) ? 1 : 0);
