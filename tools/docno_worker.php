<?php
// tools/docno_worker.php — ขอเลขที่เอกสารหนึ่งเลขแล้วพิมพ์ออกมา
// ใช้โดย tools/verify_docno.php ที่เรียกสคริปต์นี้หลายตัวพร้อมกัน
// เพื่อทดสอบว่าการล็อกแถวกันเลขซ้ำได้จริงในสภาพที่มีการแย่งกันจริง
// Run: /c/xampp/php/php.exe tools/docno_worker.php <doc_type_code>
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/shared/doc_number.php';

$code = $argv[1] ?? '';
if ($code === '') {
    fwrite(STDERR, "ต้องระบุรหัสชนิดเอกสาร\n");
    exit(1);
}

// ลองใหม่เมื่อเจอ deadlock (MySQL error 1213 / SQLSTATE 40001) — InnoDB ตรวจพบ circular wait
// ได้เมื่อ transaction จำนวนมากแย่งแถวเดียวกันพร้อมกันจริง ๆ (พบระหว่างทดสอบขนาน 50 ตัว —
// วัดได้ว่าโอกาสชนต่อครั้งภายใต้การแย่งกัน 50 ทางสูงถึงระดับหลักสิบเปอร์เซ็นต์)
// นี่คือพฤติกรรมปกติของ InnoDB ไม่ใช่เลขซ้ำหรือเลขหาย — มาตรฐานคือให้ caller ลองใหม่
// เดิมจำกัดไว้ 5 ครั้งกับ backoff คงที่ 10-50ms ซึ่งไม่พอในกรณีชนซ้ำหลายครั้งติดกัน
// (พบ exit=1 หลังลองครบ 5 ครั้งจริงระหว่างรัน stability sample) จึงเพิ่มจำนวนครั้งและ
// ขยาย backoff ให้กว้างขึ้นตามจำนวนครั้งที่ลอง (exponential + jitter, มีเพดาน)
$maxAttempts = 10;
for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
    try {
        echo nextDocNo($code), "\n";
        exit(0);
    } catch (PDOException $e) {
        $sqlState  = $e->getCode();
        $mysqlCode = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
        $isDeadlock = $sqlState === '40001' || $mysqlCode === 1213;

        if ($isDeadlock && $attempt < $maxAttempts) {
            // backoff แบบ exponential + jitter แต่มีเพดานไว้ไม่ให้รอนานเกินไป
            $capUs = min(20000 * (2 ** ($attempt - 1)), 300000); // เพดาน 300ms
            usleep(random_int(5000, $capUs));
            continue;
        }
        fwrite(STDERR, 'ล้มเหลว: ' . $e->getMessage() . "\n");
        exit(1);
    } catch (Throwable $e) {
        fwrite(STDERR, 'ล้มเหลว: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
