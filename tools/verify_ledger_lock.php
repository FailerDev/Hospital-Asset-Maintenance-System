<?php
// tools/verify_ledger_lock.php — พิสูจน์ว่า SELECT ... FOR UPDATE บน `materials` ใน
// postLedger() จำเป็นจริง (Step 4 ของ .superpowers/sdd/B01-task2-brief.md)
// รูปแบบเดียวกับ tools/verify_docno.php ข้อ 10 (holder/waiter แบบ deterministic ไม่พึ่ง
// จังหวะเวลาของ OS) ทุกประการ — ดูคอมเมนต์ยาวในไฟล์นั้นถ้าต้องการเหตุผลแบบเต็ม
//
// วิธีใช้ (รันด้วยมือ 2 รอบ ไม่ใช่ automated check ปกติ เพราะต้องแก้โค้ดระหว่างสองรอบ):
//   รอบที่ 1 (มี FOR UPDATE อยู่ตามปกติ):
//     /c/xampp/php/php.exe tools/verify_ledger_lock.php
//     คาดหวัง: PASS ทั้งหมด รวม invariant SUM(qty_change) = qty_on_hand
//   รอบที่ 2 (ถอด FOR UPDATE ออกจาก src/modules/inventory/ledger.php ชั่วคราวด้วยมือ):
//     /c/xampp/php/php.exe tools/verify_ledger_lock.php
//     คาดหวัง: waiter ไม่รอ (หรือรอน้อยกว่า 1000ms) และ/หรือ invariant SUM != qty_on_hand
//     ถ้ารอบนี้ยังผ่านหมด แปลว่าสองโปรเซสไม่ได้ชนกันจริง ต้องแก้วิธีทดสอบก่อน (ห้ามถือว่าผ่าน)
//   แล้ว restore ด้วย `git checkout -- src/modules/inventory/ledger.php` (ห้ามแก้มือ) แล้วรันซ้ำ
//   ยืนยันว่ากลับมา PASS เหมือนรอบที่ 1
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/inventory/ledger.php';

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE = '__ledtest_lock';

function cleanupLockTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM materials WHERE code = ?");
    $stmt->execute([CODE]);
    $id = $stmt->fetchColumn();
    if ($id !== false) {
        $pdo->prepare("DELETE FROM stock_ledger WHERE material_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM materials WHERE id = ?")->execute([$id]);
    }
}

cleanupLockTestData($pdo);

$anyFail = false;
try {
    // สร้างวัสดุทดสอบพร้อมยอดตั้งต้น 100 หน่วย — ต้อง commit ก่อนเปิด process ลูก เพราะ
    // แต่ละ process ต่อ connection ของตัวเอง เห็นเฉพาะข้อมูลที่ commit แล้วเท่านั้น
    $stmt = $pdo->prepare("INSERT INTO materials (code, name) VALUES (?, ?)");
    $stmt->execute([CODE, 'วัสดุทดสอบล็อก ledger']);
    $materialId = (int)$pdo->lastInsertId();

    postLedger([
        'material_id' => $materialId, 'txn_type' => 'receive', 'qty_change' => 100,
        'ref_type' => 'locktest_setup', 'ref_id' => 1,
    ]);

    echo "วัสดุทดสอบ id={$materialId} ยอดตั้งต้น 100\n";

    $phpBin = PHP_BINARY;
    $workerScript = __DIR__ . '/ledger_lock_worker.php';
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

    $holderProc = proc_open([$phpBin, $workerScript, 'holder', (string)$materialId], $descriptors, $holderPipes);
    if ($holderProc === false) { throw new RuntimeException('proc_open ล้มเหลวสำหรับ holder'); }
    fclose($holderPipes[0]);

    usleep(500_000); // ให้ holder เข้า transaction และถือล็อกไว้แน่ ๆ ก่อนยิง waiter

    $waiterProc = proc_open([$phpBin, $workerScript, 'waiter', (string)$materialId], $descriptors, $waiterPipes);
    if ($waiterProc === false) { throw new RuntimeException('proc_open ล้มเหลวสำหรับ waiter'); }
    fclose($waiterPipes[0]);

    $waiterOut = stream_get_contents($waiterPipes[1]);
    $waiterErr = stream_get_contents($waiterPipes[2]);
    fclose($waiterPipes[1]); fclose($waiterPipes[2]);
    $waiterExit = proc_close($waiterProc);

    $holderOut = stream_get_contents($holderPipes[1]);
    $holderErr = stream_get_contents($holderPipes[2]);
    fclose($holderPipes[1]); fclose($holderPipes[2]);
    $holderExit = proc_close($holderProc);

    echo "----- ผลจาก holder/waiter -----\n";
    echo "holder: exit={$holderExit} stdout=" . trim($holderOut) . ($holderErr !== '' ? ' stderr=' . trim($holderErr) : '') . "\n";
    echo "waiter: exit={$waiterExit} stdout=" . trim($waiterOut) . ($waiterErr !== '' ? ' stderr=' . trim($waiterErr) : '') . "\n";
    echo "--------------------------------\n";

    $ok1 = ($holderExit === 0 && $waiterExit === 0);
    echo ($ok1 ? "PASS" : "FAIL") . " - holder และ waiter ทำงานสำเร็จทั้งคู่ (exit=0)\n";
    if (!$ok1) { $anyFail = true; }

    $waiterWaitedMs = null;
    if (preg_match('/^waiter\|(\d+)\|([^|]+)\|(\d+)$/mu', trim($waiterOut), $wm)) {
        $waiterWaitedMs = (int)$wm[3];
    }
    $ok2 = ($waiterWaitedMs !== null);
    echo ($ok2 ? "PASS" : "FAIL") . " - อ่านผลลัพธ์ของ waiter ได้ (parse ได้)\n";
    if (!$ok2) { $anyFail = true; }

    if ($waiterWaitedMs !== null) {
        echo "waiter รอไปทั้งหมด {$waiterWaitedMs} ms ก่อนได้ทำรายการสำเร็จ\n";
        $ok3 = $waiterWaitedMs >= 1000;
        echo ($ok3 ? "PASS" : "FAIL") . " - waiter รอไม่ต่ำกว่า 1000ms (พิสูจน์ว่าถูกบล็อกจริง ไม่ใช่แล่นผ่านไปเฉย ๆ)\n";
        if (!$ok3) { $anyFail = true; }
    }

    // invariant หลัก: SUM(qty_change) ต้องเท่ากับ qty_on_hand เป๊ะ และต้องเท่ากับ 85 (100-10-5)
    // ทางคณิตศาสตร์จริง ไม่ใช่แค่ไม่ติดลบ — นี่คือสิ่งที่ FOR UPDATE ปกป้อง ถ้าถอดออกแล้วยัง
    // ผ่านข้อนี้ แปลว่าการทดสอบยังไม่บังคับให้สองโปรเซสชนกันจริง
    $ledgerSum = ledgerBalance($materialId);
    $cacheQty  = materialGet($materialId)['qty_on_hand'];
    $expected  = '85.000';

    echo "SUM(qty_change) = {$ledgerSum} | materials.qty_on_hand = {$cacheQty} | คาดหวัง = {$expected}\n";

    $ok4 = (bccomp($ledgerSum, $cacheQty, 3) === 0);
    echo ($ok4 ? "PASS" : "FAIL") . " - invariant: SUM(qty_change) = qty_on_hand\n";
    if (!$ok4) { $anyFail = true; }

    $ok5 = (bccomp($cacheQty, $expected, 3) === 0);
    echo ($ok5 ? "PASS" : "FAIL") . " - ยอดที่ได้ถูกต้องทางคณิตศาสตร์ (85 = 100 - 10 - 5)\n";
    if (!$ok5) { $anyFail = true; }

} finally {
    cleanupLockTestData($pdo);
}

echo $anyFail
    ? "\nมีอย่างน้อยหนึ่งข้อไม่ผ่าน — ถ้ารันตอนถอด FOR UPDATE ออก นี่คือผลที่คาดหวัง (พิสูจน์ว่าล็อกจำเป็นจริง)\n"
    : "\nทุกข้อผ่าน\n";

exit($anyFail ? 1 : 0);
