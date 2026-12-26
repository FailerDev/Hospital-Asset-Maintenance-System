<?php
// tools/verify_docno.php — verifies src/modules/shared/doc_number.php against the real dev
// database. Check 10 is the actual lock proof: a holder/waiter pair forced to overlap
// deterministically (see the comment above check 10). Check 11 is a 50-way concurrent smoke
// test only — it cannot demonstrate locking, see the comment above it for why.
// Run: /c/xampp/php/php.exe tools/verify_docno.php
//
// ใช้ throw แทน exit(1) เมื่อเทสต์ล้ม เพราะ exit() ข้าม finally block ของ PHP ไปเลย
// (รูปแบบเดียวกับ tools/verify_2fa_functions.php) ธุรกรรมนี้ต้อง cleanup เสมอ ไม่ว่าจะ
// ล้มตรงไหนก็ตาม เพราะมันสร้างชนิดเอกสารทดสอบ __test และแถวใน doc_counters ที่ต้องลบทิ้ง
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/shared/doc_number.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const TEST_CODE = '__test';

/** ลบชนิดเอกสารทดสอบและแถวตัวนับของมันทั้งหมด — เรียกทั้งก่อนเริ่มและตอนจบ */
function cleanupTestDocType(PDO $pdo): void {
    $pdo->prepare("DELETE FROM doc_counters WHERE doc_type_code = ?")->execute([TEST_CODE]);
    $pdo->prepare("DELETE FROM doc_types WHERE code = ?")->execute([TEST_CODE]);
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupTestDocType($pdo);

$pdo->prepare(
    "INSERT INTO doc_types (code, label_th, prefix, format_pattern, number_padding, module, sort_order, is_active)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
)->execute([TEST_CODE, 'ทดสอบระบบเลขที่เอกสาร', 'จจ.', '{prefix}{no}/{year}', 3, 'test', 999, 1]);

$anyFail = false;

try {
    // ---------------------------------------------------------------
    // รูปแบบเลข (ไม่แตะตัวนับจริง)
    // ---------------------------------------------------------------
    $sampleDocType = [
        'code' => TEST_CODE,
        'prefix' => 'จจ.',
        'format_pattern' => '{prefix}{no}/{year}',
        'number_padding' => 3,
    ];

    check('1. formatDocNo padding=3 no=7 -> "007" ไม่ใช่ "7"',
        formatDocNo($sampleDocType, 7, 2569) === 'จจ.007/2569');

    check('2. รูปแบบ {prefix}{no}/{year} ประกอบถูกต้อง',
        formatDocNo($sampleDocType, 7, 2569) === 'จจ.007/2569');

    // ---------------------------------------------------------------
    // ข้อค้นพบที่ 1 — รูปแบบที่ไม่มี {no} ต้องโยน ไม่ใช่พิมพ์เลขซ้ำเงียบ ๆ
    // ---------------------------------------------------------------
    $badDocType = [
        'code' => TEST_CODE,
        'prefix' => 'จจ.',
        'format_pattern' => '{prefix}/{year}', // ไม่มี {no}
        'number_padding' => 3,
    ];

    $threwNoNo = false;
    $noNoMsg = '';
    try {
        formatDocNo($badDocType, 1, 2569);
    } catch (InvalidArgumentException $e) {
        $threwNoNo = true;
        $noNoMsg = $e->getMessage();
    }
    check('F1a. formatDocNo รูปแบบไม่มี {no} โยน InvalidArgumentException', $threwNoNo);
    check('F1b. ข้อความ error ระบุชนิดเอกสารและรูปแบบที่ผิด',
        strpos($noNoMsg, TEST_CODE) !== false && strpos($noNoMsg, '{prefix}/{year}') !== false);

    check('F1c. เลข current_no สองค่าต่างกันด้วยรูปแบบที่ถูกต้อง ต้องได้สตริงต่างกัน (คุณสมบัติที่เคยถูกละเมิด)',
        formatDocNo($sampleDocType, 1, 2569) !== formatDocNo($sampleDocType, 2, 2569));

    check('3. docTypeByCode รหัสไม่มีจริง คืน null',
        docTypeByCode('__not_exist_' . bin2hex(random_bytes(4))) === null);

    $threw = false;
    try {
        nextDocNo('__not_exist_' . bin2hex(random_bytes(4)));
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check('4. nextDocNo รหัสไม่มีจริง โยน InvalidArgumentException', $threw);

    // ---------------------------------------------------------------
    // การนับตามลำดับ — ใช้ชนิดเอกสารทดสอบ __test ปีงบปัจจุบัน (2569)
    // ---------------------------------------------------------------
    $currentFyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $currentFyId > 0);

    $n1 = nextDocNo(TEST_CODE, $currentFyId);
    check('5. เรียก nextDocNo ครั้งแรกได้เลข 1', $n1 === 'จจ.001/2569');

    $expected = [2, 3, 4, 5];
    $got = [];
    for ($i = 0; $i < 4; $i++) {
        $got[] = nextDocNo(TEST_CODE, $currentFyId);
    }
    check('6. เรียกต่ออีก 4 ครั้ง ได้ 2 3 4 5 ตามลำดับ',
        $got === ['จจ.002/2569', 'จจ.003/2569', 'จจ.004/2569', 'จจ.005/2569']);

    for ($i = 0; $i < 10; $i++) {
        $peeked = peekDocNo(TEST_CODE, $currentFyId);
    }
    check('7a. peekDocNo คืนเลขถัดไป (6) โดยไม่กินเลข', $peeked === 'จจ.006/2569');
    $afterPeek = nextDocNo(TEST_CODE, $currentFyId);
    check('7b. หลัง peek สิบครั้ง next หนึ่งครั้งได้เลขถัดไปพอดี (6) ไม่ข้ามไปสิบ',
        $afterPeek === 'จจ.006/2569');

    // ---------------------------------------------------------------
    // แยกตามปีงบ — ปีงบ 2570 (id 3) ต้องเริ่มที่ 1 ใหม่ ไม่ต่อจากปี 2569
    // ---------------------------------------------------------------
    $fy2570 = $pdo->prepare("SELECT id FROM fiscal_years WHERE year_be = 2570");
    $fy2570->execute();
    $fy2570Id = (int)$fy2570->fetchColumn();
    check('setup: มีปีงบ 2570 ในระบบ', $fy2570Id > 0);

    $n2570 = nextDocNo(TEST_CODE, $fy2570Id);
    check('8. ตัวนับของปีงบ 2570 เริ่มที่ 1 ใหม่ ไม่ต่อจากปี 2569', $n2570 === 'จจ.001/2570');

    // ---------------------------------------------------------------
    // การย้อนกลับเมื่อล้มเหลว
    // ---------------------------------------------------------------
    $stmt = $pdo->prepare("SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$currentFyId, TEST_CODE]);
    $before = (int)$stmt->fetchColumn();

    $pdo->beginTransaction();
    $rollbackNo = nextDocNo(TEST_CODE, $currentFyId); // ควรได้ before+1 ชั่วคราว
    $pdo->rollBack();

    $stmt->execute([$currentFyId, TEST_CODE]);
    $after = (int)$stmt->fetchColumn();
    check('9. rollBack แล้วตัวนับกลับไปค่าเดิม ไม่กินเลขทิ้งไป', $after === $before);

    // ---------------------------------------------------------------
    // ข้อค้นพบที่ 2 — fiscal year id ที่ไม่มีจริงต้องโยน ไม่ใช่จ่ายเลขปีงบ 0 เงียบ ๆ
    // ---------------------------------------------------------------
    $maxFyId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM fiscal_years")->fetchColumn();
    $bogusFyId = $maxFyId + 100000;

    $threwNext = false;
    try {
        nextDocNo(TEST_CODE, $bogusFyId);
    } catch (InvalidArgumentException $e) {
        $threwNext = true;
    }
    check('F2a. nextDocNo ด้วย fiscal year id ที่ไม่มีจริง โยน InvalidArgumentException', $threwNext);

    $threwPeek = false;
    try {
        peekDocNo(TEST_CODE, $bogusFyId);
    } catch (InvalidArgumentException $e) {
        $threwPeek = true;
    }
    check('F2b. peekDocNo ด้วย fiscal year id ที่ไม่มีจริง โยน InvalidArgumentException', $threwPeek);

    $stmt->execute([$bogusFyId, TEST_CODE]);
    $bogusRow = $stmt->fetchColumn();
    check('F2c. หลังโยนแล้ว doc_counters ไม่มีแถวของ fiscal year id ปลอมค้างอยู่เลย', $bogusRow === false);

    // ทดสอบ RuntimeException เดิม (ไม่มีปีงบปัจจุบัน + ไม่ส่ง id) ต้องรันเป็น subprocess แยก
    // เพราะ currentFiscalYear() ใน fiscal_year.php มี static cache ในตัวเอง เรียกครั้งแรกแล้ว
    // จะค้างค่าตลอดอายุ process — ถ้าทดสอบในโพรเซสเดียวกับสคริปต์นี้ จะไปปนเปื้อน cache ของ
    // currentFiscalYearId() ที่ check อื่น ๆ (เช่น 'setup: มีปีงบประมาณปัจจุบัน') ใช้อยู่ต่อ
    $rtRoot = str_replace('\\', '/', dirname(__DIR__));
    $rtScript =
        "require '{$rtRoot}/src/db_config.php';" .
        "require '{$rtRoot}/src/modules/shared/doc_number.php';" .
        "global \$pdo;" .
        "\$cur = \$pdo->query(\"SELECT id FROM fiscal_years WHERE is_current = 1 LIMIT 1\")->fetchColumn();" .
        "\$pdo->exec(\"UPDATE fiscal_years SET is_current = 0\");" .
        "\$threw = false;" .
        "try { nextDocNo('" . TEST_CODE . "'); }" .
        "catch (RuntimeException \$e) { \$threw = true; }" .
        "catch (Throwable \$e) { \$threw = false; }" .
        "if (\$cur !== false) { \$pdo->prepare(\"UPDATE fiscal_years SET is_current = 1 WHERE id = ?\")->execute([\$cur]); }" .
        "echo \$threw ? 'THREW' : 'NOTHROW';";

    $rtDescriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $rtProc = proc_open([PHP_BINARY, '-r', $rtScript], $rtDescriptors, $rtPipes);
    if ($rtProc === false) {
        throw new RuntimeException('proc_open ล้มเหลวสำหรับทดสอบ RuntimeException');
    }
    fclose($rtPipes[0]);
    $rtOut = trim(stream_get_contents($rtPipes[1]));
    $rtErr = trim(stream_get_contents($rtPipes[2]));
    fclose($rtPipes[1]);
    fclose($rtPipes[2]);
    $rtExit = proc_close($rtProc);
    if ($rtErr !== '') {
        echo "subprocess stderr: {$rtErr}\n";
    }
    check("F2d. ไม่มีปีงบปัจจุบัน + ไม่ส่ง id ยังโยน RuntimeException เหมือนเดิม (exit={$rtExit})",
        $rtExit === 0 && $rtOut === 'THREW');

    // ---------------------------------------------------------------
    // ข้อ 10 — การพิสูจน์ตัวล็อกจริง (deterministic, ไม่พึ่งจังหวะเวลาของ OS)
    //
    // ปัญหาของการยิง process ขนานหลายตัวเฉย ๆ (ดูข้อ 11 ด้านล่าง) คือ PHP CLI แต่ละตัวใช้เวลา
    // เริ่มโปรเซสและต่อฐานข้อมูล ~50-150ms ในขณะที่ช่วงวิกฤต (SELECT ... FOR UPDATE จนถึง UPDATE)
    // ใช้เวลาต่ำกว่า 1ms ดังนั้นโอกาสที่ transaction สองตัวจะชนกันจริงในช่วง 50 worker แทบเป็นศูนย์
    // — ลบ FOR UPDATE ออกก็ยังผ่านข้อ 10 เดิม (ซึ่งตอนนี้คือข้อ 11) ได้เหมือนเดิม เพราะไม่เคยมี
    // การชนเกิดขึ้นเลยตลอดการทดสอบ
    //
    // ข้อ 10 นี้บังคับให้ชนกันแน่นอนแทนการหวังจังหวะ: เปิด holder ให้ถือ transaction ค้างไว้
    // 2 วินาทีหลังเรียก nextDocNo() (แถวตัวนับถูกล็อกอยู่ตลอดช่วงนั้นถ้า FOR UPDATE ทำงานจริง)
    // รอ 500ms ให้แน่ใจว่า holder เข้า transaction แล้ว จากนั้นค่อยยิง waiter
    // ถ้าล็อกทำงาน waiter ต้องรอจน holder commit ก่อนถึงจะอ่านตัวนับได้ (>= 1000ms) และต้องได้
    // เลขคนละเลขกับ holder ถ้าล็อกถูกถอดออก waiter จะแล่นผ่านไปอ่านค่าเดิมได้ทันที (~0ms)
    // และมีโอกาสสูงที่จะได้เลขซ้ำกับ holder (ทั้งคู่อ่าน current_no ตัวเดียวกันก่อนใครจะ UPDATE)
    $pdo->prepare(
        "INSERT INTO doc_counters (fiscal_year_id, doc_type_code, current_no) VALUES (?, ?, 0)
         ON DUPLICATE KEY UPDATE current_no = 0"
    )->execute([$currentFyId, TEST_CODE]);

    $phpBin = PHP_BINARY;
    $lockWorkerScript = __DIR__ . '/docno_lock_worker.php';
    $lockDescriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $holderProc = proc_open([$phpBin, $lockWorkerScript, 'holder', TEST_CODE], $lockDescriptors, $holderPipes);
    if ($holderProc === false) {
        throw new RuntimeException('proc_open ล้มเหลวสำหรับ holder');
    }
    fclose($holderPipes[0]);

    usleep(500_000); // ให้ holder เข้า transaction และถือล็อกไว้แน่ ๆ ก่อนยิง waiter

    $waiterProc = proc_open([$phpBin, $lockWorkerScript, 'waiter', TEST_CODE], $lockDescriptors, $waiterPipes);
    if ($waiterProc === false) {
        throw new RuntimeException('proc_open ล้มเหลวสำหรับ waiter');
    }
    fclose($waiterPipes[0]);

    $waiterOut = stream_get_contents($waiterPipes[1]);
    $waiterErr = stream_get_contents($waiterPipes[2]);
    fclose($waiterPipes[1]);
    fclose($waiterPipes[2]);
    $waiterExit = proc_close($waiterProc);

    $holderOut = stream_get_contents($holderPipes[1]);
    $holderErr = stream_get_contents($holderPipes[2]);
    fclose($holderPipes[1]);
    fclose($holderPipes[2]);
    $holderExit = proc_close($holderProc);

    echo "----- ผลจาก holder/waiter -----\n";
    echo "holder: exit={$holderExit} stdout=" . trim($holderOut) . ($holderErr !== '' ? ' stderr=' . trim($holderErr) : '') . "\n";
    echo "waiter: exit={$waiterExit} stdout=" . trim($waiterOut) . ($waiterErr !== '' ? ' stderr=' . trim($waiterErr) : '') . "\n";
    echo "--------------------------------\n";

    check('10a. holder และ waiter ทำงานสำเร็จทั้งคู่ (exit=0)',
        $holderExit === 0 && $waiterExit === 0);

    $holderNo = null;
    $waiterNo = null;
    $waiterWaitedMs = null;

    if (preg_match('/^holder\|(.+)$/mu', trim($holderOut), $hm)) {
        $holderNo = $hm[1];
    }
    if (preg_match('/^waiter\|([^|]+)\|(\d+)$/mu', trim($waiterOut), $wm)) {
        $waiterNo = $wm[1];
        $waiterWaitedMs = (int)$wm[2];
    }

    check('10b. อ่านผลลัพธ์ของทั้งสอง process ได้ครบ (parse ได้)',
        $holderNo !== null && $waiterNo !== null && $waiterWaitedMs !== null);

    echo "waiter รอไปทั้งหมด {$waiterWaitedMs} ms ก่อนได้เลข\n";

    check('10c. waiter ได้เลขคนละเลขกับ holder (ล็อกบังคับให้อ่านตัวนับหลัง holder commit)',
        $holderNo !== null && $waiterNo !== null && $holderNo !== $waiterNo);

    check('10d. waiter รอไม่ต่ำกว่า 1000ms — พิสูจน์ว่าถูกบล็อกจริง ไม่ใช่แล่นผ่านไปเฉย ๆ',
        $waiterWaitedMs !== null && $waiterWaitedMs >= 1000);

    // ---------------------------------------------------------------
    // ข้อ 11 — smoke test: เรียกจริง 50 ครั้งพร้อมกันแล้วดูว่าผลลัพธ์สะอาด
    //
    // นี่ "ไม่ใช่" การพิสูจน์เรื่องล็อก — ดูคำอธิบายในหัวข้อข้อ 10 ด้านบนว่าทำไมการยิง
    // process ขนานเฉย ๆ ไม่มีทางจับจังหวะช่วงวิกฤตที่สั้นกว่า 1ms ได้ ข้อนี้มีไว้เป็นแค่ smoke
    // test ว่าการเรียก nextDocNo() ซ้ำ ๆ ภายใต้โหลดจริงยังได้ลำดับเลขที่สะอาด ครบ ไม่มีเลขหาย
    // ไม่มี process ไหนพัง — เป็นประโยชน์ในตัวมันเอง แต่ "ไม่ได้" แปลว่าตัวล็อกทำงานถูกต้อง
    //
    // รีเซ็ตตัวนับ __test ปีงบปัจจุบันเป็น 0 แต่ "คงแถวไว้" (UPDATE ไม่ใช่ DELETE)
    // เหตุผล: ถ้าลบแถวทิ้งแล้วปล่อยให้ worker 50 ตัวมาแข่งกัน INSERT IGNORE สร้างแถวเดียวกัน
    // พร้อมกันจริง ๆ InnoDB จะเกิด gap-lock deadlock ระหว่าง transaction ที่แย่งกันสร้างแถวใหม่
    // (พบขณะเขียนเทสต์นี้จริง) — สถานการณ์จริงคือแถวตัวนับถูกสร้างจากเอกสารแรกของปีงบไปแล้ว
    // ก่อนที่จะมีผู้ใช้ 50 คนกดพร้อมกัน จึงคงแถวไว้แล้วรีเซ็ตเป็น 0
    $pdo->prepare(
        "INSERT INTO doc_counters (fiscal_year_id, doc_type_code, current_no) VALUES (?, ?, 0)
         ON DUPLICATE KEY UPDATE current_no = 0"
    )->execute([$currentFyId, TEST_CODE]);

    $workerCount = 50;
    $phpBin = PHP_BINARY;
    $workerScript = __DIR__ . '/docno_worker.php';

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $procs = [];
    $pipes = [];

    // เปิดทั้ง 50 process ก่อน ห้ามเปิดทีละตัวแล้วรอให้จบก่อนเปิดตัวถัดไป
    // (นั่นจะกลายเป็นการทำงานเรียงลำดับ ไม่ได้ทดสอบการแย่งกันจริง)
    for ($i = 0; $i < $workerCount; $i++) {
        $p = proc_open([$phpBin, $workerScript, TEST_CODE], $descriptors, $pipesForProc);
        if ($p === false) {
            throw new RuntimeException("proc_open ล้มเหลวที่ worker #{$i}");
        }
        fclose($pipesForProc[0]); // ไม่ใช้ stdin
        $procs[$i] = $p;
        $pipes[$i] = $pipesForProc;
    }

    // อ่านผลทั้งหมดหลังจากเปิดครบทุกตัวแล้วเท่านั้น
    $stdouts = [];
    $stderrs = [];
    $exitCodes = [];
    foreach ($procs as $i => $p) {
        $stdouts[$i] = stream_get_contents($pipes[$i][1]);
        $stderrs[$i] = stream_get_contents($pipes[$i][2]);
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        $exitCodes[$i] = proc_close($p);
    }

    $numbers = [];
    $failures = [];
    foreach ($stdouts as $i => $out) {
        $line = trim($out);
        if ($exitCodes[$i] !== 0 || $line === '') {
            $failures[] = "worker #{$i} exit={$exitCodes[$i]} stderr=" . trim($stderrs[$i]);
            continue;
        }
        $numbers[] = $line;
    }

    echo "----- ผลดิบจาก worker ทั้ง 50 ตัว -----\n";
    foreach ($stdouts as $i => $out) {
        echo "worker #{$i}: exit={$exitCodes[$i]} stdout=" . trim($out) . ($stderrs[$i] !== '' ? ' stderr=' . trim($stderrs[$i]) : '') . "\n";
    }
    echo "----------------------------------------\n";

    check('11a. [smoke test ไม่ใช่หลักฐานเรื่องล็อก] worker ทั้ง 50 ตัวได้เลขครบ ไม่มีตัวใดล้มเหลว',
        count($failures) === 0 && count($numbers) === $workerCount);

    $uniqueNumbers = array_unique($numbers);
    check('11b. [smoke test ไม่ใช่หลักฐานเรื่องล็อก] ไม่มีเลขซ้ำแม้แต่คู่เดียวในการเรียกจริงชุดนี้',
        count($uniqueNumbers) === count($numbers));

    // ดึงเลขลำดับออกจากรูปแบบ จจ.XXX/2569 มาตรวจว่าครบ 1..50
    $sequenceNumbers = [];
    foreach ($numbers as $n) {
        if (preg_match('/^จจ\.(\d{3,})\/2569$/u', $n, $m)) {
            $sequenceNumbers[] = (int)$m[1];
        }
    }
    sort($sequenceNumbers);
    check('11c. [smoke test ไม่ใช่หลักฐานเรื่องล็อก] เลขที่ได้เรียงกันได้ครบ 1 ถึง 50 ไม่มีเลขหาย',
        $sequenceNumbers === range(1, $workerCount));

    $stmt->execute([$currentFyId, TEST_CODE]);
    $finalCounter = (int)$stmt->fetchColumn();
    check('11d. [smoke test ไม่ใช่หลักฐานเรื่องล็อก] current_no ในฐานเท่ากับ 50 พอดี',
        $finalCounter === $workerCount);

    echo "current_no หลังการทดสอบพร้อมกัน 50 worker = {$finalCounter}\n";

    echo "ALL PASS\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    cleanupTestDocType($pdo);
}

exit($anyFail ? 1 : 0);
