<?php
// tools/docno_lock_worker.php — บังคับให้สอง process ทับเวลากันจริงเพื่อพิสูจน์ว่า
// SELECT ... FOR UPDATE ใน nextDocNo() ล็อกแถวตัวนับจริง ไม่ใช่แค่ "เรียกได้"
//
// role=holder: เปิด transaction เอง เรียก nextDocNo() (module จะใช้ transaction ที่เปิดไว้
//              แทนที่จะเปิดเอง จึงถือ row lock ต่อไปได้) แล้วค้าง 2 วินาทีก่อน commit
// role=waiter: จับเวลาก่อนเรียก nextDocNo() แล้ววัดว่าต้องรอนานเท่าไรกว่าจะได้เลข
//              ถ้า FOR UPDATE ทำงานจริง waiter จะต้องรอจนกว่า holder commit (~2 วินาที)
//
// Run: /c/xampp/php/php.exe tools/docno_lock_worker.php <holder|waiter> <doc_type_code>
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/shared/doc_number.php';

$role = $argv[1] ?? '';
$code = $argv[2] ?? '';

if (!in_array($role, ['holder', 'waiter'], true) || $code === '') {
    fwrite(STDERR, "usage: docno_lock_worker.php <holder|waiter> <doc_type_code>\n");
    exit(1);
}

try {
    if ($role === 'holder') {
        $pdo->beginTransaction();
        try {
            $no = nextDocNo($code); // ใช้ transaction ที่เปิดไว้ — ถือ row lock ต่อจนกว่าจะ commit
            usleep(2_000_000); // ค้าง 2 วินาที ให้ waiter มีเวลาชนล็อกแน่ ๆ
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        echo "holder|{$no}\n";
        exit(0);
    }

    // waiter
    //
    // สำคัญ: waiter ต้องเปิด transaction ของตัวเองก่อนเรียก nextDocNo() เช่นเดียวกับ holder
    // ไม่ใช่ปล่อยให้ nextDocNo() เปิด transaction ให้เอง เพราะ nextDocNo() เรียก
    // docTypeByCode() (ซึ่งมี SELECT จริงลง doc_types) เป็นบรรทัดแรกสุดของฟังก์ชัน ก่อนจะ
    // เปิด/เข้าร่วม transaction ด้วยซ้ำ ถ้าปล่อยให้ nextDocNo() เปิด transaction เอง (owns=true)
    // การ SELECT นั้นจะเกิด "ก่อน" transaction เริ่ม จึงไม่ตรึง read-view ของ REPEATABLE READ ไว้
    // ก่อนเวลา — กรณีนั้น แม้ถอด FOR UPDATE ออก เมื่อ INSERT IGNORE ของ waiter ไปติดล็อกแถวที่
    // holder ถืออยู่ (ล็อกจาก UPDATE ของ holder เอง ซึ่งเกิดไม่ว่าจะมี FOR UPDATE หรือไม่ก็ตาม)
    // แล้วรอจน holder commit เสร็จ SELECT ถัดมาของ waiter จะเห็นค่าล่าสุดหลัง commit ไปเอง
    // (เพราะเป็น consistent read ครั้งแรกของ transaction ตัวเอง ณ เวลานั้นพอดี) กลายเป็นว่า
    // ระบบดู "ปลอดภัย" เพราะ INSERT IGNORE บังเอิญไปบล็อกไว้ก่อน ไม่ใช่เพราะ FOR UPDATE เลย
    // — ทำให้เทสต์จับไม่ได้ว่า FOR UPDATE ถูกถอดออก (ยืนยันด้วยการทดลองจริงระหว่างเขียนเทสต์นี้)
    //
    // สถานการณ์จริงที่ nextDocNo() ถูกออกแบบมารองรับคือถูกเรียก "กลางทาง" ของ transaction
    // การบันทึกเอกสารที่เปิดไว้ก่อนแล้ว (มี query อื่นก่อนหน้านั้นแล้ว) ซึ่งตรึง read-view ไว้
    // ตั้งแต่ก่อนถึงบรรทัด nextDocNo() — waiter จึงต้องเปิด transaction เองก่อน เพื่อจำลอง
    // สถานการณ์จริงนั้น: docTypeByCode() จะกลายเป็น consistent read ตัวแรกของ transaction
    // ตรึง read-view ไว้ตั้งแต่ก่อน holder commit ทำให้ SELECT current_no (ถ้าไม่มี FOR UPDATE)
    // อ่านค่าเก่าที่ตรึงไว้แทนที่จะอ่านค่าล่าสุด แม้ INSERT IGNORE จะรอจน holder commit ก่อนแล้วก็ตาม
    $start = microtime(true);
    $pdo->beginTransaction();
    try {
        $no = nextDocNo($code);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $waitedMs = (int)round((microtime(true) - $start) * 1000);
    echo "waiter|{$no}|{$waitedMs}\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ล้มเหลว: ' . $e->getMessage() . "\n");
    exit(1);
}
