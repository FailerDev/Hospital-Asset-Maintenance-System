<?php
// tools/ledger_lock_worker.php — บังคับให้สอง process ทับเวลากันจริงเพื่อพิสูจน์ว่า
// SELECT ... FOR UPDATE บน `materials` ใน postLedger() ล็อกแถวจริง ไม่ใช่แค่ "เรียกได้"
// (รูปแบบเดียวกับ tools/docno_lock_worker.php ทุกประการ)
//
// role=holder: เปิด transaction เอง เรียก postLedger() ตัดสต็อก 10 หน่วย (module จะใช้
//              transaction ที่เปิดไว้แทนที่จะเปิดเอง จึงถือ row lock ต่อไปได้) แล้วค้าง
//              2 วินาทีก่อน commit
// role=waiter: จับเวลาก่อนเรียก postLedger() ตัดสต็อกอีก 5 หน่วยจากวัสดุตัวเดียวกัน แล้ว
//              วัดว่าต้องรอนานเท่าไรกว่าจะเสร็จ ถ้า FOR UPDATE ทำงานจริง waiter จะต้องรอ
//              จนกว่า holder commit ก่อน (~2 วินาที)
//
// Run: /c/xampp/php/php.exe tools/ledger_lock_worker.php <holder|waiter> <material_id>
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/inventory/ledger.php';

$role = $argv[1] ?? '';
$materialId = (int)($argv[2] ?? 0);

if (!in_array($role, ['holder', 'waiter'], true) || $materialId <= 0) {
    fwrite(STDERR, "usage: ledger_lock_worker.php <holder|waiter> <material_id>\n");
    exit(1);
}

try {
    if ($role === 'holder') {
        $pdo->beginTransaction();
        try {
            $id = postLedger([
                'material_id' => $materialId, 'txn_type' => 'issue', 'qty_change' => -10,
                'ref_type' => 'locktest', 'ref_id' => 1,
            ]); // ใช้ transaction ที่เปิดไว้ — ถือ row lock ต่อจนกว่าจะ commit
            usleep(2_000_000); // ค้าง 2 วินาที ให้ waiter มีเวลาชนล็อกแน่ ๆ
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $stmt = $pdo->prepare("SELECT qty_on_hand FROM materials WHERE id = ?");
        $stmt->execute([$materialId]);
        $bal = $stmt->fetchColumn();
        echo "holder|{$id}|{$bal}\n";
        exit(0);
    }

    // waiter — เปิด transaction ของตัวเองก่อนเรียก postLedger() เช่นเดียวกับ holder ด้วยเหตุผล
    // เดียวกับที่อธิบายไว้ใน tools/docno_lock_worker.php: ถ้าปล่อยให้ postLedger() เปิด
    // transaction ให้เอง การ SELECT ตรวจสอบ (materialGet ในข้อ 1) จะเกิดก่อน transaction
    // เริ่มด้วยซ้ำ ไม่ตรึง read-view ไว้ก่อนเวลาให้ตรงกับสถานการณ์จริงที่ฟังก์ชันนี้ถูกออกแบบมา
    // รองรับ (ถูกเรียกกลางทางของ transaction การบันทึกเอกสารที่เปิดไว้ก่อนแล้ว)
    $start = microtime(true);
    $pdo->beginTransaction();
    try {
        $id = postLedger([
            'material_id' => $materialId, 'txn_type' => 'issue', 'qty_change' => -5,
            'ref_type' => 'locktest', 'ref_id' => 2,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $waitedMs = (int)round((microtime(true) - $start) * 1000);
    $stmt = $pdo->prepare("SELECT qty_on_hand FROM materials WHERE id = ?");
    $stmt->execute([$materialId]);
    $bal = $stmt->fetchColumn();
    echo "waiter|{$id}|{$bal}|{$waitedMs}\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ล้มเหลว: ' . $e->getMessage() . "\n");
    exit(1);
}
