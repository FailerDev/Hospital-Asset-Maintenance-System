<?php
// src/installer.php — ตรรกะของ web install wizard (public/setup.php)
// แยกไว้ที่นี่ตามรูปแบบเดียวกับ src/upgrade_runner.php — setup.php มีหน้าที่แค่เรียกใช้ +
// render HTML เท่านั้น ไม่มี business logic

/**
 * ตัด SQL ดิบ (เนื้อหาไฟล์ DB/install.sql) เป็นรายการคำสั่งเดี่ยว ๆ ที่ $pdo->exec() ได้ทีละคำสั่ง
 *
 * ใช้วิธีตัดที่ ";\n" ตรง ๆ (ไม่ใช่ SQL parser ทั่วไป) เพราะ DB/install.sql เขียนขึ้นเองทั้งไฟล์
 * และรับประกันได้ว่าทุกคำสั่งจบด้วย ";" ตามด้วยขึ้นบรรทัดใหม่ทันที และไม่มีค่า string ใดในไฟล์
 * มีอักขระ ";" ตามด้วยขึ้นบรรทัดใหม่อยู่ข้างใน — ถ้าแก้ install.sql ในอนาคตแล้วละเมิดกติกานี้
 * ฟังก์ชันนี้จะตัดผิดจุดแบบเงียบ ๆ — ดู tools/verify_installer_split.php ที่ตรวจสิ่งนี้อัตโนมัติ
 */
function installerSplitStatements(string $sql): array
{
    $sql = str_replace("\r\n", "\n", $sql);
    $sql = rtrim($sql) . "\n";

    $statements = [];
    foreach (explode(";\n", $sql) as $chunk) {
        $hasRealSql = false;
        foreach (explode("\n", $chunk) as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '--') === 0) {
                continue;
            }
            $hasRealSql = true;
            break;
        }
        if ($hasRealSql) {
            $statements[] = trim($chunk);
        }
    }
    return $statements;
}

const INSTALLER_DEFAULT_ADMIN_HASH = '$2y$10$dmE6emtEtYjODhZAiyHvKuh14SGLEQKqP5dH7fhHMZzA.kNZdJkt2';

/**
 * true ถ้ายังไม่เคยรัน DB/install.sql สำเร็จครบถ้วน (ตาราง settings ไม่มีอยู่ หรือมีแต่ไม่มีข้อมูล)
 *
 * เช็คจำนวนแถวด้วย ไม่ใช่แค่ว่าตารางมีอยู่หรือไม่ เพราะ CREATE TABLE settings รันอยู่ราวกลางไฟล์
 * ในขณะที่ INSERT INTO settings อยู่ท้ายสุดของไฟล์ (ตั้งใจวางไว้ท้ายสุด — ดูคอมเมนต์ในไฟล์นั้น)
 * — สัญญาณนี้เชื่อถือได้จริงเพราะ installerRunSchema() รับประกันไว้อีกชั้นว่าจะล้างตาราง settings
 * ทิ้งเองถ้ามีคำสั่งใดในไฟล์ล้มเหลว ไม่ว่าคำสั่งที่ล้มเหลวจะอยู่ตำแหน่งไหนของไฟล์ก็ตาม (ดูคอมเมนต์
 * ของฟังก์ชันนั้น) — แค่ "INSERT settings อยู่ท้ายไฟล์" อย่างเดียวไม่พอ เพราะ installerRunSchema()
 * ไม่หยุดกลางคันเมื่อคำสั่งก่อนหน้าล้มเหลว (รันต่อจนจบเพื่อรวบรวม error ทั้งหมด) ถ้าไม่มีการล้าง
 * settings เมื่อมี error การติดตั้งที่ล้มเหลวบางส่วนจะยังรันไปถึง INSERT settings ตัวสุดท้ายได้อยู่ดี
 * แล้วถูกอ่านผิดว่า "เสร็จแล้ว" ทั้งที่ RBAC/เมนู/กฎแจ้งเตือนบางส่วนยังไม่ได้ถูกสร้าง
 */
function installerNeedsSchema(PDO $pdo): bool
{
    $exists = $pdo->query("SHOW TABLES LIKE 'settings'")->fetch();
    if ($exists === false) {
        return true;
    }
    $count = (int)$pdo->query("SELECT COUNT(*) FROM settings")->fetchColumn();
    return $count === 0;
}

/**
 * true ถ้าบัญชี admin ยังใช้รหัสผ่านเริ่มต้นจาก install.sql อยู่ (ยังไม่เคยเปลี่ยน)
 * false ถ้าไม่มีแถว admin เลย (แปลว่ายังไม่ได้รัน installerRunSchema() — ต้องทำ schema ก่อน)
 */
function installerNeedsAdminPassword(PDO $pdo): bool
{
    $stmt = $pdo->prepare("SELECT password FROM users WHERE username = 'admin'");
    $stmt->execute();
    $hash = $stmt->fetchColumn();
    if ($hash === false) {
        return false;
    }
    return hash_equals(INSTALLER_DEFAULT_ADMIN_HASH, $hash);
}

/**
 * รัน DB/install.sql ทั้งไฟล์ทีละคำสั่ง — ไม่หยุดกลางคันเมื่อมีคำสั่งใดล้มเหลว (รวบรวม error
 * ทั้งหมดไว้ให้ผู้ใช้เห็นภาพรวม) เหมือนรูปแบบ dbUpgradeApply() ใน src/upgrade_runner.php
 *
 * เช็ค installerNeedsSchema() ซ้ำก่อนรันเสมอ — ป้องกันการกดซ้ำ/เปิดสองแท็บแล้วส่งฟอร์มพร้อมกัน
 * มาล้างฐานข้อมูลที่ติดตั้งไปแล้วและมีข้อมูลจริงอยู่ (DROP TABLE ใน install.sql ทำลายข้อมูลจริง
 * ได้แม้ตัว SQL เองจะรันไม่พังก็ตาม)
 *
 * ถ้ามีคำสั่งใดล้มเหลวแม้แต่คำสั่งเดียว จะล้างตาราง settings ทิ้งก่อนคืนค่า (ไม่ว่า INSERT settings
 * เองจะรันสำเร็จไปแล้วหรือไม่ก็ตาม) เพื่อให้ installerNeedsSchema() รายงาน "ยังไม่เสร็จ" อย่าง
 * ถูกต้องเสมอเมื่อมี error — มิฉะนั้นการรันต่อจนจบไฟล์แม้เจอ error กลางทาง (ตั้งใจให้ทำแบบนี้ เพื่อ
 * รวบรวม error ทั้งหมดในครั้งเดียว) จะทำให้ INSERT settings ท้ายไฟล์ยังรันถึงอยู่ดี แล้วถูกอ่านผิด
 * ว่า "เสร็จแล้ว" ทั้งที่มีตารางอื่นที่ยังสร้างไม่สำเร็จ — การล้างนี้เป็น best-effort เอง (ครอบ
 * PDOException กันพัง เผื่อแม้แต่ตาราง settings ก็ยังสร้างไม่สำเร็จ)
 */
function installerRunSchema(PDO $pdo): array
{
    $applied = [];
    $errors  = [];

    if (!installerNeedsSchema($pdo)) {
        $errors[] = 'ฐานข้อมูลนี้ติดตั้งไปแล้ว (ตาราง settings มีข้อมูลอยู่) — ปฏิเสธการรันซ้ำเพื่อป้องกันข้อมูลหาย';
        return ['applied' => $applied, 'errors' => $errors];
    }

    $sql = file_get_contents(__DIR__ . '/../DB/install.sql');
    if ($sql === false) {
        $errors[] = 'อ่านไฟล์ DB/install.sql ไม่ได้';
        return ['applied' => $applied, 'errors' => $errors];
    }

    foreach (installerSplitStatements($sql) as $i => $statement) {
        try {
            $pdo->exec($statement);
            $applied[] = 'คำสั่งที่ ' . ($i + 1) . ' สำเร็จ';
        } catch (PDOException $e) {
            $errors[] = 'คำสั่งที่ ' . ($i + 1) . ' ล้มเหลว: ' . $e->getMessage()
                . ' — เนื้อหา: ' . substr($statement, 0, 120);
        }
    }

    if (!empty($errors)) {
        try {
            $pdo->exec("DELETE FROM `settings`");
        } catch (PDOException $e) {
            // ตาราง settings เองอาจยังสร้างไม่สำเร็จด้วยซ้ำ — installerNeedsSchema() จะเห็นว่า
            // ตารางไม่มีอยู่แล้วรายงาน "ยังไม่เสร็จ" ถูกต้องอยู่ดีโดยไม่ต้องมีแถวให้ล้าง
        }
    }

    return ['applied' => $applied, 'errors' => $errors];
}

/**
 * ตั้งรหัสผ่านใหม่ให้บัญชี admin — คืน false เฉย ๆ ถ้าเปลี่ยนไปแล้วก่อนหน้านี้ (กันกดซ้ำ)
 * ไม่ throw เพราะการเรียกซ้ำไม่ใช่ข้อผิดพลาดที่ผู้เรียกต้องจัดการเป็นพิเศษ
 */
function installerSetAdminPassword(PDO $pdo, string $password): bool
{
    if (!installerNeedsAdminPassword($pdo)) {
        return false;
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE username = 'admin'");
    $stmt->execute([$hash]);
    return true;
}

/**
 * ตรวจสอบความพร้อมของสภาพแวดล้อมเซิร์ฟเวอร์ก่อนติดตั้ง (Pre-flight Environment Check)
 *
 * คืนค่ารายการตรวจสอบแต่ละข้อในรูปแบบ:
 *   ['key' => string, 'label' => string, 'status' => 'ok'|'warn'|'error',
 *    'current' => string, 'required' => string, 'detail' => string]
 */
function installerCheckEnvironment(?PDO $pdo = null): array
{
    $checks = [];

    // 1. PHP version
    $phpVer = PHP_VERSION;
    if (version_compare($phpVer, '8.0.0', '>=')) {
        $phpStatus = 'ok';
        $phpDetail = 'รองรับการทำงานเต็มรูปแบบ';
    } elseif (version_compare($phpVer, '7.4.0', '>=')) {
        $phpStatus = 'warn';
        $phpDetail = 'ใช้งานได้ (แนะนำอัปเกรดเป็น PHP 8.0 ขึ้นไป)';
    } else {
        $phpStatus = 'error';
        $phpDetail = 'เวอร์ชัน PHP ต่ำกว่าที่ระบบต้องการ';
    }
    $checks[] = [
        'key'      => 'php_version',
        'label'    => 'เวอร์ชัน PHP',
        'status'   => $phpStatus,
        'current'  => $phpVer,
        'required' => 'PHP >= 7.4 (แนะนำ 8.0+)',
        'detail'   => $phpDetail,
    ];

    // 2. Required PHP extensions
    $requiredExts = ['pdo_mysql', 'mbstring', 'fileinfo', 'bcmath'];
    $missingExts  = [];
    foreach ($requiredExts as $ext) {
        if (!extension_loaded($ext)) {
            $missingExts[] = $ext;
        }
    }
    $checks[] = [
        'key'      => 'ext_required',
        'label'    => 'PHP Extensions ที่จำเป็น',
        'status'   => empty($missingExts) ? 'ok' : 'error',
        'current'  => empty($missingExts) ? 'ครบทั้ง ' . count($requiredExts) . ' รายการ' : 'ขาด: ' . implode(', ', $missingExts),
        'required' => implode(', ', $requiredExts),
        'detail'   => empty($missingExts) ? 'พร้อมใช้งาน' : 'กรุณาเปิดใช้งาน extension ที่ขาดใน php.ini',
    ];

    // 3. Optional PHP extension: gd
    $hasGd = extension_loaded('gd');
    $checks[] = [
        'key'      => 'ext_gd',
        'label'    => 'PHP Extension: gd (เสริม)',
        'status'   => $hasGd ? 'ok' : 'warn',
        'current'  => $hasGd ? 'เปิดใช้งานแล้ว' : 'ยังไม่ได้เปิดใช้งาน',
        'required' => 'gd (ไม่บังคับ)',
        'detail'   => $hasGd
            ? 'รองรับการบีบอัดรูปภาพที่อัปโหลดอัตโนมัติ'
            : 'แนะนำให้เปิดใช้สำหรับบีบอัดรูปภาพที่อัปโหลดอัตโนมัติ',
    ];

    // 4. Writable directories: logs/
    $logsDir = __DIR__ . '/../logs';
    if (is_dir($logsDir) && is_writable($logsDir)) {
        $logsStatus  = 'ok';
        $logsCurrent = 'เขียนได้';
        $logsDetail  = 'พร้อมบันทึก log ของระบบ';
    } elseif (!is_dir($logsDir)) {
        $logsStatus  = 'warn';
        $logsCurrent = 'ไม่พบโฟลเดอร์';
        $logsDetail  = 'ยังไม่มีโฟลเดอร์ logs/ ที่ root ของโปรเจกต์';
    } else {
        $logsStatus  = 'warn';
        $logsCurrent = 'ไม่สามารถเขียนได้';
        $logsDetail  = 'กรุณาตั้งสิทธิ์เขียน (writable) ให้โฟลเดอร์ logs/';
    }
    $checks[] = [
        'key'      => 'dir_logs',
        'label'    => 'สิทธิ์เขียนโฟลเดอร์ logs/',
        'status'   => $logsStatus,
        'current'  => $logsCurrent,
        'required' => 'เขียนได้ (writable)',
        'detail'   => $logsDetail,
    ];

    // 5 & 6. Database checks (when $pdo is connected)
    if ($pdo !== null) {
        // 5. DB version
        try {
            $rawVer    = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
            $isMariaDb = stripos($rawVer, 'mariadb') !== false;
            $verNum    = preg_match('/(\d+\.\d+\.\d+)/', $rawVer, $m) ? $m[1] : '0.0.0';
            $minVer    = $isMariaDb ? '10.0.1' : '5.6.5';
            $dbLabel   = $isMariaDb ? 'MariaDB' : 'MySQL';
            $verOk     = version_compare($verNum, $minVer, '>=');

            $checks[] = [
                'key'      => 'db_version',
                'label'    => 'เวอร์ชันฐานข้อมูล',
                'status'   => $verOk ? 'ok' : 'error',
                'current'  => $rawVer,
                'required' => $dbLabel . ' >= ' . $minVer,
                'detail'   => $verOk ? 'รองรับการทำงาน' : 'เวอร์ชันฐานข้อมูลต่ำกว่าที่ระบบต้องการ',
            ];
        } catch (Throwable $e) {
            $checks[] = [
                'key'      => 'db_version',
                'label'    => 'เวอร์ชันฐานข้อมูล',
                'status'   => 'warn',
                'current'  => 'ตรวจสอบไม่ได้',
                'required' => 'MySQL >= 5.6.5 / MariaDB >= 10.0.1',
                'detail'   => $e->getMessage(),
            ];
        }

        // 6. @@max_allowed_packet
        try {
            $packetBytes = (int)$pdo->query('SELECT @@max_allowed_packet')->fetchColumn();
            $packetMb    = round($packetBytes / 1048576, 1);
            $packetLabel = ($packetMb == (int)$packetMb ? (string)(int)$packetMb : (string)$packetMb) . ' MB';

            if ($packetBytes >= 16 * 1048576) {
                $pktStatus = 'ok';
                $pktDetail = 'เพียงพอสำหรับเก็บไฟล์แนบและรูปภาพในฐานข้อมูล';
            } elseif ($packetBytes >= 4 * 1048576) {
                $pktStatus = 'warn';
                $pktDetail = 'ใช้งานได้ แนะนำตั้งค่าอย่างน้อย 16 MB สำหรับไฟล์แนบขนาดใหญ่';
            } else {
                $pktStatus = 'error';
                $pktDetail = 'ต่ำเกินไป กรุณาเพิ่ม max_allowed_packet ใน my.cnf / my.ini เป็นอย่างน้อย 16M';
            }

            $checks[] = [
                'key'      => 'db_max_allowed_packet',
                'label'    => 'ขนาด max_allowed_packet',
                'status'   => $pktStatus,
                'current'  => $packetLabel,
                'required' => '>= 16 MB',
                'detail'   => $pktDetail,
            ];
        } catch (Throwable $e) {
            $checks[] = [
                'key'      => 'db_max_allowed_packet',
                'label'    => 'ขนาด max_allowed_packet',
                'status'   => 'warn',
                'current'  => 'ตรวจสอบไม่ได้',
                'required' => '>= 16 MB',
                'detail'   => $e->getMessage(),
            ];
        }
    }

    return $checks;
}
