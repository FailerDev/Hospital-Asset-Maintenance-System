<?php
// tools/verify_reconcile.php — พิสูจน์ว่า tools/reconcile_stock.php จับความไม่ตรงกัน
// ระหว่าง cache (materials.qty_on_hand, material_lots.qty_remaining) กับ stock_ledger
// ได้จริง (แผน B01 Task 4, Step 3 ของ .superpowers/sdd/B01-task4-brief.md)
//
// วิธีพิสูจน์: สร้างวัสดุ+ล็อตทดสอบ ลงรายการผ่าน postLedger() ให้มียอดจริง แล้วแก้ cache
// ด้วย SQL ตรง ๆ (ข้าม postLedger() โดยตั้งใจ — จำลองบั๊กที่ทำให้ cache กับ ledger เพี้ยน)
// จากนั้นเรียก tools/reconcile_stock.php เป็น process แยก (เหมือนที่ผู้ดูแลระบบจะรันจริง)
// สามรอบ: รายงานเฉย ๆ (ต้อง exit 1), --fix (ต้อง exit 0 และมีแถวใน audit_logs), แล้วรันซ้ำ
// (ต้อง exit 0 และไม่มีอะไรให้แก้อีกแล้ว)
//
// เก็บกวาดข้อมูลทดสอบทั้งหมด (materials, material_lots, stock_ledger, audit_logs) ทุก
// exit path เสมอ — ฐานข้อมูลจริงต้อง 0 แถวในสามตารางนี้ก่อนและหลังรันสคริปต์นี้
//
// Run: /c/xampp/php/php.exe tools/verify_reconcile.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/inventory/ledger.php';
require_once __DIR__ . '/../src/modules/shared/fiscal_year.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE_PREFIX = '__recontest_';

/** ลบวัสดุ/ล็อต/แถว ledger/แถว audit_logs ของทดสอบทั้งหมด — เรียกทั้งก่อนเริ่มและตอนจบ */
function cleanupReconcileTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `materials` WHERE code LIKE ?");
    $stmt->execute([CODE_PREFIX . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM `audit_logs` WHERE entity_type = 'materials' AND entity_id IN ({$in})")->execute($ids);
        $lotIds = $pdo->prepare("SELECT id FROM `material_lots` WHERE material_id IN ({$in})");
        $lotIds->execute($ids);
        $lIds = $lotIds->fetchAll(PDO::FETCH_COLUMN);
        if ($lIds) {
            $lin = implode(',', array_fill(0, count($lIds), '?'));
            $pdo->prepare("DELETE FROM `audit_logs` WHERE entity_type = 'material_lots' AND entity_id IN ({$lin})")->execute($lIds);
        }
        $pdo->prepare("DELETE FROM `stock_ledger` WHERE material_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `material_lots` WHERE material_id IN ({$in})")->execute($ids);
        $pdo->prepare("DELETE FROM `materials` WHERE id IN ({$in})")->execute($ids);
    }
}

/** รัน tools/reconcile_stock.php เป็น process แยก คืน [exitCode, outputString] */
function runReconcile(bool $fix): array {
    $php = PHP_BINARY;
    $script = __DIR__ . '/reconcile_stock.php';
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($script) . ($fix ? ' --fix' : '') . ' 2>&1';
    $output = [];
    $exitCode = 0;
    exec($cmd, $output, $exitCode);
    return [$exitCode, implode("\n", $output)];
}

cleanupReconcileTestData($pdo); // เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    // -----------------------------------------------------------
    // เตรียมวัสดุทดสอบที่มีประวัติจริงผ่าน postLedger() ให้ยอด cache ถูกต้องตั้งแต่ต้น
    // -----------------------------------------------------------
    $stmt = $pdo->prepare("INSERT INTO `materials` (code, name) VALUES (?, ?)");
    $stmt->execute([CODE_PREFIX . 'A', 'วัสดุทดสอบ reconcile']);
    $matId = (int)$pdo->lastInsertId();
    check('setup: สร้างวัสดุทดสอบสำเร็จ', $matId > 0);

    postLedger(['material_id' => $matId, 'txn_type' => 'receive', 'qty_change' => 100, 'ref_type' => 'recontest', 'ref_id' => 1]);
    postLedger(['material_id' => $matId, 'txn_type' => 'issue',   'qty_change' => -40, 'ref_type' => 'recontest', 'ref_id' => 2]);
    $correctQty = materialGet($matId)['qty_on_hand'];
    check('setup: qty_on_hand ถูกต้องตั้งแต่ต้น (คาดหวัง 60)', bccomp($correctQty, '60', 3) === 0);

    // -----------------------------------------------------------
    // รอบ 0: reconcile_stock.php ต้องไม่รายงานวัสดุทดสอบนี้ว่าไม่ตรง (cache ยังถูกต้อง)
    // -----------------------------------------------------------
    [$code0, $out0] = runReconcile(false);
    check('0. ก่อนทำให้พัง: reconcile_stock.php ไม่รายงานวัสดุทดสอบนี้ว่าไม่ตรง',
        strpos($out0, CODE_PREFIX . 'A') === false);

    // -----------------------------------------------------------
    // ทำให้ cache พังด้วย SQL ตรง ๆ — ข้าม postLedger() โดยตั้งใจ จำลองบั๊กที่แผนนี้มีไว้จับ
    // -----------------------------------------------------------
    $brokenQty = '999.000';
    $pdo->prepare("UPDATE `materials` SET `qty_on_hand` = ? WHERE id = ?")->execute([$brokenQty, $matId]);
    check('setup: ทำให้ qty_on_hand พังสำเร็จ (999 แทนที่จะเป็น 60)',
        bccomp(materialGet($matId)['qty_on_hand'], $brokenQty, 3) === 0);

    // -----------------------------------------------------------
    // รอบ 1: โหมดรายงาน — ต้องจับได้และ exit 1
    // -----------------------------------------------------------
    [$code1, $out1] = runReconcile(false);
    echo "----- ผลรอบที่ 1 (รายงาน, หลังทำให้พัง) -----\n{$out1}\n----- จบผลรอบที่ 1 -----\n";
    check('1. โหมดรายงานจับความไม่ตรงได้ (exit code 1)', $code1 === 1);
    check('1. รายงานระบุวัสดุทดสอบพร้อมค่าที่ไม่ตรง (cache=999, ledger_sum=60)',
        strpos($out1, CODE_PREFIX . 'A') !== false
        && strpos($out1, '999.000') !== false
        && strpos($out1, '60.000') !== false);
    check('1. โหมดรายงานไม่แก้อะไร (qty_on_hand ยังเป็นค่าพัง)',
        bccomp(materialGet($matId)['qty_on_hand'], $brokenQty, 3) === 0);

    $auditBefore = (int)$pdo->query(
        "SELECT COUNT(*) FROM audit_logs WHERE action = 'reconcile_fix' AND entity_type = 'materials' AND entity_id = {$matId}"
    )->fetchColumn();
    check('1. ยังไม่มีแถว audit_logs สำหรับการแก้ไขนี้ (โหมดรายงานไม่ log การแก้)', $auditBefore === 0);

    // -----------------------------------------------------------
    // รอบ 2: --fix — ต้องแก้ให้ตรงและ exit 0 พร้อม log
    // -----------------------------------------------------------
    [$code2, $out2] = runReconcile(true);
    echo "----- ผลรอบที่ 2 (--fix) -----\n{$out2}\n----- จบผลรอบที่ 2 -----\n";
    check('2. --fix แก้แล้ว exit code 0', $code2 === 0);
    check('2. qty_on_hand ถูกแก้กลับเป็นค่าจริงจาก ledger (60)',
        bccomp(materialGet($matId)['qty_on_hand'], '60', 3) === 0);
    check('2. stock_ledger ไม่ถูกแตะต้องเลย (ยังมีแค่ 2 แถวเดิมของวัสดุนี้)',
        (int)$pdo->query("SELECT COUNT(*) FROM stock_ledger WHERE material_id = {$matId}")->fetchColumn() === 2);

    $auditRow = $pdo->query(
        "SELECT * FROM audit_logs WHERE action = 'reconcile_fix' AND entity_type = 'materials' AND entity_id = {$matId}
         ORDER BY id DESC LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    check('2. มีแถวใน audit_logs บันทึกการแก้ไขนี้', $auditRow !== false);
    check('2. รายละเอียด audit_logs บอกทั้งค่าเดิม (999) และค่าใหม่ (60)',
        $auditRow !== false
        && strpos($auditRow['description'], '999') !== false
        && strpos($auditRow['description'], '60') !== false);
    echo "    -> audit_logs.description: {$auditRow['description']}\n";

    // -----------------------------------------------------------
    // รอบ 3: รันซ้ำ — ต้องไม่เหลืออะไรให้แก้ และ exit 0
    // -----------------------------------------------------------
    [$code3, $out3] = runReconcile(true);
    echo "----- ผลรอบที่ 3 (--fix ซ้ำ) -----\n{$out3}\n----- จบผลรอบที่ 3 -----\n";
    check('3. รัน --fix ซ้ำแล้ว exit code 0 (ไม่มีอะไรให้แก้)', $code3 === 0);
    check('3. รอบสองไม่มีการแก้ไขเพิ่ม (จำนวนแถว audit_logs ของวัสดุนี้ยังเป็น 1 แถวเท่าเดิม)',
        (int)$pdo->query(
            "SELECT COUNT(*) FROM audit_logs WHERE action = 'reconcile_fix' AND entity_type = 'materials' AND entity_id = {$matId}"
        )->fetchColumn() === 1);

    // -----------------------------------------------------------
    // ทำซ้ำระดับล็อต — ให้แน่ใจว่า path ของ material_lots.qty_remaining ทำงานเหมือนกัน
    // -----------------------------------------------------------
    $lotStmt = $pdo->prepare(
        "INSERT INTO `material_lots`
            (material_id, lot_no, qty_received, qty_remaining, unit_cost, expiry_date, received_date, fiscal_year_id)
         VALUES (?, ?, 0, 0, 0, NULL, CURDATE(), ?)"
    );
    $lotStmt->execute([$matId, CODE_PREFIX . 'lot', $fyId]);
    $lotId = (int)$pdo->lastInsertId();

    postLedger(['material_id' => $matId, 'lot_id' => $lotId, 'txn_type' => 'receive', 'qty_change' => 30, 'ref_type' => 'recontest_lot', 'ref_id' => 3]);
    check('setup ล็อต: qty_remaining ถูกต้องตั้งแต่ต้น (คาดหวัง 30)',
        bccomp(lotGet($lotId)['qty_remaining'], '30', 3) === 0);

    $pdo->prepare("UPDATE `material_lots` SET `qty_remaining` = ? WHERE id = ?")->execute(['777.000', $lotId]);

    [$codeL1, $outL1] = runReconcile(false);
    check('4. ระดับล็อต: โหมดรายงานจับความไม่ตรงของล็อตได้ (exit 1)', $codeL1 === 1);
    check('4. รายงานระบุล็อตทดสอบพร้อมค่าที่ไม่ตรง',
        strpos($outL1, CODE_PREFIX . 'lot') !== false && strpos($outL1, '777.000') !== false);

    [$codeL2, $outL2] = runReconcile(true);
    check('5. ระดับล็อต: --fix แก้แล้ว exit 0', $codeL2 === 0);
    check('5. qty_remaining ของล็อตถูกแก้กลับเป็น 30',
        bccomp(lotGet($lotId)['qty_remaining'], '30', 3) === 0);

    $lotAuditRow = $pdo->query(
        "SELECT * FROM audit_logs WHERE action = 'reconcile_fix' AND entity_type = 'material_lots' AND entity_id = {$lotId}"
    )->fetch(PDO::FETCH_ASSOC);
    check('5. มีแถวใน audit_logs บันทึกการแก้ไขของล็อตนี้ด้วย', $lotAuditRow !== false);

    [$codeL3, $outL3] = runReconcile(true);
    check('6. ระดับล็อต: รันซ้ำแล้ว exit 0 (ไม่มีอะไรให้แก้)', $codeL3 === 0);

    echo "ALL PASS\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    cleanupReconcileTestData($pdo);
}

exit($anyFail ? 1 : 0);
