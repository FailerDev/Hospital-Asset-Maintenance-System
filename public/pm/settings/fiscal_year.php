<?php
// public/pm/settings/fiscal_year.php — POST handler ของ "ปีงบประมาณ" (A08 Task 3)
//
// เดิมไฟล์นี้เป็นทั้งหน้าแสดงผล + POST handler แยกต่างหากจาก "ข้อมูลหลัก" (master.php) — ตอนนี้ UI
// ถูกย้ายไปรวมเป็นแท็บหนึ่งใน master.php แล้ว (?set=fiscal_year) เพื่อลดจำนวนเมนูแยกที่ทำหน้าที่
// คล้ายกัน (ดูคอมเมนต์ใน master.php หัวข้อ "แท็บปีงบประมาณ") ไฟล์นี้จึงเหลือแค่ POST handler เดิม
// ทุกอย่าง (ไม่แตะ createFiscalYear()/setCurrentFiscalYear()/setFiscalYearStatus() ที่ทดสอบแยกไว้แล้ว
// ใน tools/verify_fiscal_year.php) เปลี่ยนแค่ session key (fy_* -> md_* ให้ตรงกับที่ master.php อ่าน)
// และปลายทาง redirect (-> master.php?set=fiscal_year แทน fiscal_year เดิม) — คำขอ GET ตรงมาที่นี่
// (เช่น bookmark เก่า) ก็ redirect ไปที่เดียวกันทันที ไม่มีหน้าแสดงผลของตัวเองอีกต่อไป
$pageTitle = 'ปีงบประมาณ';
require __DIR__ . '/../../../src/init.php';

// กันซ้ำอีกชั้นนอกเหนือจาก checkPageAccess() ใน src/init.php (ซึ่งอ่านจาก page_permissions
// โดยใช้ path เทียบกับ public/ อยู่แล้ว ดู DB/seeds/pm_rbac.sql)
requirePermission('system.settings.manage');

require_once __DIR__ . '/../../../src/modules/shared/fiscal_year.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . publicUrl('pm/settings/master?set=fiscal_year'));
    exit;
}

// ---------------------------------------------------------------------------
// POST — เพิ่มปีใหม่ / ตั้งปีปัจจุบัน / เปลี่ยนสถานะ
// ---------------------------------------------------------------------------
if (!verifyCsrfToken()) {
    $_SESSION['md_error'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    header('Location: ' . publicUrl('pm/settings/master?set=fiscal_year'));
    exit;
}

$action = (string)($_POST['action'] ?? '');

try {
    if ($action === 'create') {
        // ข้อกำหนดที่ 2: กรอกแค่ปี พ.ศ. — ช่วงวันคำนวณจาก fiscalYearRange() ใน createFiscalYear()
        // เสมอ ไม่มีการรับช่วงวันจากฟอร์มนี้เลย
        $yearBe = (int)($_POST['year_be'] ?? 0);
        $note   = trim((string)($_POST['note'] ?? ''));
        createFiscalYear($yearBe, $note);
        $_SESSION['md_success'] = "เพิ่มปีงบประมาณ {$yearBe} เรียบร้อยแล้ว";
    } elseif ($action === 'set_current') {
        $yearBe = (int)($_POST['year_be'] ?? 0);
        setCurrentFiscalYear($yearBe);
        $_SESSION['md_success'] = "ตั้งปีงบประมาณ {$yearBe} เป็นปีปัจจุบันเรียบร้อยแล้ว";
    } elseif ($action === 'set_status') {
        $yearBe = (int)($_POST['year_be'] ?? 0);
        $status = (string)($_POST['status'] ?? '');
        setFiscalYearStatus($yearBe, $status);
        $_SESSION['md_success'] = "เปลี่ยนสถานะปีงบประมาณ {$yearBe} เป็น \"" . fyStatusLabel($status) . "\" เรียบร้อยแล้ว";
    } else {
        $_SESSION['md_error'] = 'คำสั่งไม่ถูกต้อง';
    }
} catch (PDOException $e) {
    // PDOException สืบทอดจาก RuntimeException — ต้องดักก่อน catch RuntimeException ด้านล่าง
    // ไม่งั้นข้อความ SQL ดิบ (ชื่อตาราง/คอลัมน์) จะหลุดไปแสดงผู้ใช้ผ่าน branch ถัดไป
    error_log('fiscal_year.php: ' . $e->getMessage());
    $_SESSION['md_error'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
} catch (InvalidArgumentException | RuntimeException $e) {
    // ข้อความจากโมดูลเป็นภาษาไทยที่อ่านเข้าใจได้อยู่แล้ว แสดงตรง ๆ ได้เลย
    $_SESSION['md_error'] = $e->getMessage();
} catch (Throwable $e) {
    // ห้ามแสดงข้อความ exception ดิบ (เช่นจาก PDO) ให้ผู้ใช้เห็นเด็ดขาด — เก็บรายละเอียดไว้ใน log แทน
    error_log('fiscal_year.php: ' . $e->getMessage());
    $_SESSION['md_error'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
}

header('Location: ' . publicUrl('pm/settings/master?set=fiscal_year'));
exit;
