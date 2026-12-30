<?php
// tools/verify_phase0.php — พิสูจน์ว่าเฟส 0 ติดตั้งใหม่บนฐานเปล่าได้จริง
//
// ต่างจาก tools/verify_schema_phase0.php (ตรวจ schema ของฐาน `knhre` ที่วิวัฒนาการมาทีละแผน)
// สคริปต์นี้จำลองการติดตั้งระบบครั้งแรกบนเซิร์ฟเวอร์ใหม่ทั้งหมด:
//   1. สร้างฐานข้อมูลชั่วคราวชื่อขึ้นต้นด้วย knhre_verify_
//   2. โหลด DB/install.sql
//   3. โหลด DB/seeds/pm_*.sql ทุกไฟล์ตามลำดับตัวอักษร
//   4. ตรวจว่า dbUpgradeCheck() คืน array ว่าง — install.sql กับ _upgradeExpectedTables()
//      ต้องตรงกันทุกตาราง/คอลัมน์/settings key/seed เริ่มต้น มิฉะนั้นแปลว่า schema สองแหล่ง
//      หลุดจากกัน (คนติดตั้งใหม่จะได้ฐานที่ไม่ตรงกับที่ upgrade_runner.php คาดหวัง)
//   5. ตรวจจำนวนแถวของตารางอ้างอิงที่ seed สร้างขึ้น ว่าตรงกับที่คาดไว้เป๊ะ
//   6. โหลด seed ซ้ำอีกรอบ (จำลองการรัน seed ซ้ำโดยไม่ตั้งใจ) แล้วตรวจว่าจำนวนแถวไม่เปลี่ยน
//      (พิสูจน์ว่า INSERT IGNORE / เงื่อนไขกันซ้ำในไฟล์ seed ทำงานถูกต้อง)
//   7. ลบฐานข้อมูลชั่วคราวทิ้งเสมอไม่ว่าจะจบด้วยผลอย่างไร — ตรวจชื่อฐานซ้ำทันทีก่อน DROP
//      ทุกครั้ง เพื่อกันการลบฐานข้อมูลจริงโดยพลาดหากมี bug ที่ไหนทำให้ชื่อฐานคำนวณผิด
//
// Run: /c/xampp/php/php.exe tools/verify_phase0.php

declare(strict_types=1);

require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/upgrade_runner.php';

// ---------- helper: เหมือนรูปแบบใน tools/verify_schema_phase0.php ----------
// (ไม่ require ไฟล์นั้นตรง ๆ เพราะไฟล์นั้นรันชุดตรวจสอบทันทีที่ระดับบนสุดของสคริปต์ ต่อ
// การเชื่อมต่อฐาน `knhre` จริง — การ require จะมีผลข้างเคียงคือรันชุดตรวจนั้นไปด้วย
// จึงคัดลอกเฉพาะรูปแบบฟังก์ชันมาใช้ในสคริปต์นี้)
function check(string $label, bool $cond): void
{
    echo ($cond ? 'PASS' : 'FAIL') . " - {$label}\n";
    if (!$cond) {
        // ก่อนออกจากโปรแกรมแบบ FAIL ต้องให้ finally ของ try หลักทำงานก่อน (ลบฐานชั่วคราว)
        // จึงโยน exception แทนการ exit(1) ตรงนี้ — main() จะดักและ exit(1) เองหลัง cleanup
        throw new RuntimeException("ตรวจสอบล้มเหลว: {$label}");
    }
}

function tableRowCount(PDO $pdo, string $table): int
{
    return (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
}

// ---------- guard: ชื่อฐานข้อมูลต้องขึ้นต้นด้วย knhre_verify_ เท่านั้น ----------
// เรียกซ้ำทุกครั้งก่อน DROP DATABASE จริง ๆ ไม่ใช่แค่ตอนสร้างชื่อ — ถ้าที่ไหนใน
// โปรแกรมนี้มี bug ทำให้ตัวแปรชื่อฐานถูกเปลี่ยนไปเป็นค่าอื่น (เช่น 'knhre' ฐานจริง)
// ฟังก์ชันนี้ต้องจับได้และปฏิเสธการลบทันที ไม่ทำอะไรต่อ
function assertSafeToDropVerifyDb(?PDO $serverPdo, ?string $dbName): void
{
    if ($dbName === null || $serverPdo === null) {
        return; // ยังไม่เคยสร้างฐาน ไม่มีอะไรต้องลบ
    }
    if (!preg_match('/^knhre_verify_[A-Za-z0-9_]+$/', $dbName)) {
        fwrite(STDERR, "ปฏิเสธการลบฐานข้อมูล: ชื่อ \"{$dbName}\" ไม่ขึ้นต้นด้วย knhre_verify_ — " .
            "อาจเป็น bug ที่ทำให้ชื่อฐานคำนวณผิด หยุดทันทีโดยไม่ลบอะไร\n");
        exit(2);
    }
    echo "ยืนยันชื่อฐานก่อนลบ: \"{$dbName}\" ขึ้นต้นด้วย knhre_verify_ ถูกต้อง — ดำเนินการลบ\n";
    $serverPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    echo "ลบฐานข้อมูลชั่วคราว \"{$dbName}\" แล้ว\n";
}

// ---------- โหลดไฟล์ .sql เข้าฐานข้อมูลด้วย MariaDB client ----------
// เหตุผลที่ไม่ใช้ PDO แล้วแยกคำสั่งด้วยการ split(';'): ไฟล์ install.sql และ seed ทุกไฟล์
// มีข้อมูลภาษาไทยและคอมเมนต์ -- ปนอยู่จำนวนมาก การ split ตัวอักษร ';' อย่างไร้เดียงสา
// เสี่ยงตัดกลางคำสั่งถ้ามี ';' ในสตริง/คอมเมนต์ (ตรวจแล้วว่าไฟล์ชุดนี้ไม่มี แต่ไม่คุ้มเสี่ยง
// เขียน parser เอง) ใช้ mysql.exe client ของ MariaDB "source" ไฟล์ตรง ๆ ผ่าน stdin แทน
// ปลอดภัยกว่าและเป็นวิธีเดียวกับที่ทีมใช้รันจริงตอน deploy อยู่แล้ว (ดูคอมเมนต์ในไฟล์ seed)
function loadSqlFile(string $mysqlBin, string $host, string $port, string $user, string $pass, string $db, string $file): void
{
    if (!is_file($file)) {
        throw new RuntimeException("ไม่พบไฟล์ SQL: {$file}");
    }

    $descriptors = [
        0 => ['file', $file, 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    // ส่ง env เป็น null (สืบทอด environment ปัจจุบันทั้งหมด) แล้วตั้ง MYSQL_PWD ด้วย putenv()
    // ก่อนเรียก — ถ้าประกอบ array env เองแทนการสืบทอด จะขาดตัวแปรระบบที่ Winsock บน Windows
    // ต้องใช้ (เช่น SystemRoot) ทำให้ mysql.exe ต่อ TCP/IP ไม่ได้ (ERROR 2004)
    $prevPwd = getenv('MYSQL_PWD');
    putenv("MYSQL_PWD={$pass}");

    $cmd = [$mysqlBin, '-u', $user, '-h', $host, '-P', $port, $db];

    $proc = proc_open($cmd, $descriptors, $pipes, null, null);

    if ($prevPwd === false) {
        putenv('MYSQL_PWD');
    } else {
        putenv("MYSQL_PWD={$prevPwd}");
    }
    if (!is_resource($proc)) {
        throw new RuntimeException("เรียก mysql.exe ไม่สำเร็จสำหรับไฟล์ {$file}");
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    if ($exitCode !== 0) {
        throw new RuntimeException(
            "โหลดไฟล์ {$file} ล้มเหลว (exit={$exitCode})\n" .
            "stdout: {$stdout}\nstderr: {$stderr}"
        );
    }
    if (trim($stderr) !== '') {
        // mysql.exe คืน exit 0 แต่บางกรณี (เช่น warning) ยังพิมพ์ stderr — แสดงไว้เผื่อสังเกต
        echo "  (stderr จาก mysql.exe ระหว่างโหลด " . basename($file) . "): {$stderr}\n";
    }
}

// ---------- จำนวนแถวอ้างอิงที่คาดหวังจาก install.sql + DB/seeds/pm_*.sql ----------
// ค่าเหล่านี้ยืนยันแล้วจริงจากการโหลดครั้งหนึ่งบนฐานทดสอบก่อนเขียนสคริปต์นี้ (ดูรายงาน
// tools/../.superpowers/sdd/A08-task5-report.md) หากตัวเลขไม่ตรง แปลว่าเนื้อหา seed
// เปลี่ยนไปจากที่รู้จัก ต้องตรวจว่าตั้งใจเปลี่ยนจริงหรือเป็นข้อมูลซ้ำ/ขาดหาย
function expectedReferenceCounts(): array
{
    return [
        'departments'         => 24,  // install.sql
        'users'               => 1,   // install.sql (admin คนเดียว)
        'settings'            => 33,  // install.sql
        'permissions'         => 38,  // pm_rbac.sql (+ report.audit.manage + admin.role.manage)
        'roles'               => 9,   // pm_rbac.sql
        'role_permissions'    => 142, // pm_rbac.sql (+ admin.role.manage & 3-tier RBAC defaults)
        'page_permissions'    => 86,  // pm_rbac.sql (+ roles.php, pm/inventory/warehouse.php, Multi-Warehouse & Asset 360)
        'user_roles'          => 1,   // pm_rbac.sql (admin ได้บทบาท admin โดยตรง ไม่ใช่ staff)
        'fiscal_years'        => 3,   // pm_fiscal_docs.sql
        'doc_types'           => 22,  // pm_fiscal_docs.sql (14 แกนหลัก + trn, rep, pwo, cal, atr, aln, mdsp, mln)
        'material_categories' => 13,  // pm_master.sql (+ drug, thai_herb, dental)
        'units'               => 20,  // pm_master.sql (+ tablet, capsule, vial, ampoule, test)
        'funding_sources'     => 6,   // pm_master.sql
        'asset_categories'    => 12,  // pm_master.sql
        'org_signatories'     => 4,   // pm_master.sql
        'nav_items'           => 46,  // pm_nav.sql (+ อนุมัติ/จ่ายใบเบิก, Multi-Warehouse 68-69, Modules A-F 70-74)
        'notification_rules'  => 5,   // pm_notification_rules.sql (B06 Task 1)
    ];
}

function snapshotCounts(PDO $pdo, array $tables): array
{
    $counts = [];
    foreach ($tables as $t) {
        $counts[$t] = tableRowCount($pdo, $t);
    }
    return $counts;
}

// ---------- main ----------
function main(): int
{
    $host = (string)env('DB_HOST', '127.0.0.1');
    $port = (string)env('DB_PORT', '3306');
    $user = (string)env('DB_USER', 'root');
    $pass = (string)env('DB_PASS', '');

    $mysqlBin = 'C:\\Program Files\\MariaDB 10.11\\bin\\mysql.exe';
    if (!is_file($mysqlBin)) {
        fwrite(STDERR, "ไม่พบ MariaDB client ที่ {$mysqlBin}\n");
        return 1;
    }

    // ชื่อฐานชั่วคราว: knhre_verify_ + timestamp + random suffix กันชนกันถ้ารันซ้อนกัน
    $dbName = 'knhre_verify_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    check('ชื่อฐานชั่วคราวขึ้นต้นด้วย knhre_verify_', str_starts_with($dbName, 'knhre_verify_'));

    // เชื่อมระดับ server (ไม่ระบุ dbname) ไว้สร้าง/ลบฐานชั่วคราว — ไม่แตะฐาน knhre จริงเลย
    $serverPdo = new PDO(
        "mysql:host={$host};port={$port};charset=utf8mb4",
        $user,
        $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $installFile = __DIR__ . '/../DB/install.sql';
    $seedFiles   = glob(__DIR__ . '/../DB/seeds/pm_*.sql');
    sort($seedFiles, SORT_STRING);
    check('พบไฟล์ install.sql', is_file($installFile));
    check('พบไฟล์ seed อย่างน้อยหนึ่งไฟล์ (DB/seeds/pm_*.sql)', count($seedFiles) > 0);

    echo "ฐานข้อมูลชั่วคราว: {$dbName}\n";
    echo "ไฟล์ seed ตามลำดับที่จะโหลด:\n";
    foreach ($seedFiles as $f) {
        echo "  - " . basename($f) . "\n";
    }

    try {
        // 1) สร้างฐานชั่วคราว
        $serverPdo->exec(
            "CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
        echo "\nสร้างฐานข้อมูล {$dbName} แล้ว\n";

        // 2) โหลด install.sql
        loadSqlFile($mysqlBin, $host, $port, $user, $pass, $dbName, $installFile);
        check('โหลด DB/install.sql สำเร็จ', true);

        // 3) โหลด seed ทุกไฟล์ตามลำดับตัวอักษร (รอบแรก)
        foreach ($seedFiles as $f) {
            loadSqlFile($mysqlBin, $host, $port, $user, $pass, $dbName, $f);
        }
        check('โหลด seed ทุกไฟล์รอบแรกสำเร็จ', true);

        // เชื่อมเข้าฐานชั่วคราวโดยเฉพาะสำหรับขั้นตอนตรวจสอบที่เหลือ — ย้ำว่าไม่ใช่ฐาน knhre จริง
        $verifyPdo = new PDO(
            "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4",
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        $currentDb = (string)$verifyPdo->query('SELECT DATABASE()')->fetchColumn();
        check(
            "dbUpgradeCheck() จะรันกับฐาน {$dbName} จริง ไม่ใช่ฐานอื่น (DATABASE() = {$currentDb})",
            $currentDb === $dbName
        );

        // 4) หลังโหลด SQL ล้วน ต้องไม่มี missing_table หรือ missing_column เลย
        //    (ส่วน doc_templates และ audit_checklist เป็น PHP seed ที่เติมผ่าน dbUpgradeRun() ด้านล่าง)
        $preUpgradeIssues = dbUpgradeCheck($verifyPdo);
        $structuralIssues = array_values(array_filter(
            $preUpgradeIssues,
            static fn(array $iss): bool => in_array($iss['type'] ?? '', ['missing_table', 'missing_column'], true)
        ));
        if ($structuralIssues !== []) {
            echo "\nพบความไม่ตรงกันของโครงสร้างตาราง/คอลัมน์ระหว่าง DB/install.sql กับ _upgradeExpectedTables():\n";
            foreach ($structuralIssues as $issue) {
                echo "  - [{$issue['type']}] {$issue['label']}\n";
            }
        }
        check(
            'หลังโหลด install.sql + seeds ไม่พบ missing_table หรือ missing_column เลย',
            $structuralIssues === []
        );

        // รัน dbUpgradeRun() บนฐานชั่วคราวเพื่อเติม PHP seeds (เช่น doc_templates, audit_checklist)
        // หมายเหตุ: seedDocumentTemplates()/seedAuditChecklistItems() อ่าน global $pdo จึงชี้ $GLOBALS['pdo'] ไปที่ $verifyPdo ชั่วคราว
        $prevGlobalPdo = $GLOBALS['pdo'] ?? null;
        $GLOBALS['pdo'] = $verifyPdo;
        try {
            $upgradeRes = dbUpgradeRun($verifyPdo);
        } finally {
            $GLOBALS['pdo'] = $prevGlobalPdo;
        }
        if (!empty($upgradeRes['errors'])) {
            echo "\nพบข้อผิดพลาดระหว่างรัน dbUpgradeRun() บนฐานชั่วคราว:\n";
            foreach ($upgradeRes['errors'] as $err) {
                echo "  - {$err}\n";
            }
        }
        check('dbUpgradeRun() บนฐานชั่วคราวทำงานสำเร็จโดยไม่มี error', empty($upgradeRes['errors']));

        $issues = dbUpgradeCheck($verifyPdo);
        if ($issues !== []) {
            echo "\nพบรายการคงค้างจาก dbUpgradeCheck() หลังรัน dbUpgradeRun():\n";
            foreach ($issues as $issue) {
                echo "  - [{$issue['type']}] {$issue['label']}\n";
            }
        }
        check(
            'dbUpgradeCheck() บนฐานที่ติดตั้งใหม่ + dbUpgradeRun() คืน array ว่าง',
            $issues === []
        );

        // 5) จำนวนแถวของตารางอ้างอิงตรงตามที่ seed ควรสร้าง (รอบแรก)
        $expected = expectedReferenceCounts();
        $firstCounts = snapshotCounts($verifyPdo, array_keys($expected));
        echo "\nจำนวนแถวหลังโหลดรอบแรก:\n";
        foreach ($expected as $table => $expectedCount) {
            $actual = $firstCounts[$table];
            echo "  {$table}: คาดหวัง {$expectedCount} จริง {$actual}\n";
        }
        foreach ($expected as $table => $expectedCount) {
            $actual = $firstCounts[$table];
            check("{$table} มี {$expectedCount} แถวตามที่ seed ควรสร้าง (รอบแรก)", $actual === $expectedCount);
        }

        // 5b) A08 Task 5: บัญชี admin (จาก install.sql) ต้องได้บทบาท admin จริง ไม่ใช่ staff
        // — นี่คือจุดที่บั๊กเดิมจะโดนจับ: ถ้า pm_rbac.sql ไม่ได้ให้บทบาท admin แก่บัญชีนี้ก่อน
        // fallback ทำงาน บัญชีนี้จะเหลือแค่ staff (หรือไม่มีบทบาทเลย) และ assertion นี้จะ FAIL
        $adminRoles = $verifyPdo->query(
            "SELECT r.code FROM `users` u
             JOIN `user_roles` ur ON ur.user_id = u.id
             JOIN `roles` r ON r.id = ur.role_id
             WHERE u.username = 'admin'"
        )->fetchAll(PDO::FETCH_COLUMN);
        echo "\nบทบาทของบัญชี admin: " . (empty($adminRoles) ? '(ไม่มีเลย)' : implode(', ', $adminRoles)) . "\n";
        check('บัญชี admin ถือบทบาท admin', in_array('admin', $adminRoles, true));

        // isAdmin() ต้องอาศัยสองสิทธิ์นี้ — ตรวจว่า admin เข้าถึงได้จริงผ่าน role_permissions
        $adminPermCodes = $verifyPdo->query(
            "SELECT DISTINCT p.code FROM `users` u
             JOIN `user_roles` ur ON ur.user_id = u.id
             JOIN `role_permissions` rp ON rp.role_id = ur.role_id
             JOIN `permissions` p ON p.id = rp.permission_id
             WHERE u.username = 'admin'
               AND p.code IN ('system.settings.manage', 'system.user.manage')"
        )->fetchAll(PDO::FETCH_COLUMN);
        echo "สิทธิ์ที่จำเป็นสำหรับ isAdmin() ที่บัญชี admin เข้าถึงได้: " .
            (empty($adminPermCodes) ? '(ไม่มีเลย)' : implode(', ', $adminPermCodes)) . "\n";
        check('บัญชี admin เข้าถึง system.settings.manage ได้', in_array('system.settings.manage', $adminPermCodes, true));
        check('บัญชี admin เข้าถึง system.user.manage ได้', in_array('system.user.manage', $adminPermCodes, true));

        // ไม่มีผู้ใช้คนไหนในฐานที่เพิ่งติดตั้งใหม่ตกหล่นไม่มีบทบาทเลย (fallback ต้องจับครบทุกคน)
        $usersWithoutRole = (int)$verifyPdo->query(
            "SELECT COUNT(*) FROM `users` u
             WHERE NOT EXISTS (SELECT 1 FROM `user_roles` ur WHERE ur.user_id = u.id)"
        )->fetchColumn();
        echo "จำนวนผู้ใช้ที่ไม่มีบทบาทเลย: {$usersWithoutRole}\n";
        check('ไม่มีผู้ใช้ที่ไม่มีบทบาทเลยในฐานที่เพิ่งติดตั้งใหม่', $usersWithoutRole === 0);

        // 6) โหลด seed ซ้ำอีกรอบ — จำนวนแถวต้องไม่เปลี่ยน (พิสูจน์ INSERT IGNORE ทำงานถูกต้อง)
        foreach ($seedFiles as $f) {
            loadSqlFile($mysqlBin, $host, $port, $user, $pass, $dbName, $f);
        }
        check('โหลด seed ทุกไฟล์รอบสองสำเร็จ', true);

        $secondCounts = snapshotCounts($verifyPdo, array_keys($expected));
        echo "\nจำนวนแถวหลังโหลดรอบสอง (ต้องเท่าเดิม):\n";
        foreach ($expected as $table => $expectedCount) {
            $actual = $secondCounts[$table];
            echo "  {$table}: รอบแรก {$firstCounts[$table]} รอบสอง {$actual}\n";
            check("{$table} จำนวนแถวไม่เปลี่ยนหลังโหลด seed ซ้ำ", $actual === $firstCounts[$table]);
        }

        echo "\nการติดตั้งใหม่จากศูนย์ผ่านการตรวจสอบทั้งหมด\n";
        $exitCode = 0;
    } catch (Throwable $e) {
        fwrite(STDERR, "\nล้มเหลว: " . $e->getMessage() . "\n");
        $exitCode = 1;
    } finally {
        // ต้องลบฐานชั่วคราวทุกเส้นทางออก ไม่ว่าจะสำเร็จหรือ error ระหว่างทาง
        assertSafeToDropVerifyDb($serverPdo, $dbName);
    }

    return $exitCode;
}

exit(main());
