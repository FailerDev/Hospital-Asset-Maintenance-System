<?php
// src/modules/shared/metrics.php — ตัววัดการเติบโตของระบบ (A08 Task 1)
//
// สเปกหัวข้อ 5.7 ระบุเกณฑ์ว่าเมื่อไรควรพิจารณา partition ตาราง (stock_ledger เกิน
// 2 ล้านแถว หรือรายงานเดือนช้ากว่า 1 วินาที) แต่เกณฑ์นั้นไร้ประโยชน์ถ้าไม่มีใครวัด
// โมดูลนี้จึงทำหน้าที่วัดจริงทุกวัน เก็บลงตาราง system_metrics แล้วเปรียบเทียบกับ
// เกณฑ์ที่ hardcode ไว้ในโค้ด (metricThresholds()) เพื่อเตือนผู้ดูแลก่อนถึงจุดวิกฤต
//
// ต้องมีตัวแปร $pdo อยู่แล้ว (มาจาก src/db_config.php)

/**
 * รายชื่อตารางที่นับจำนวนแถวเป็นตัววัด — บางตารางเป็นของเฟสถัดไปที่ยังไม่ถูกสร้าง
 * (เช่น stock_ledger ของเฟส 1) จึงต้องเช็คว่าตารางมีอยู่จริงก่อนนับเสมอ ห้าม error
 * เมื่อไม่มี เพราะ captureMetrics() ต้องรันได้ทุกวันไม่ว่าเฟสไหนของระบบกำลังทำงานอยู่
 *
 * key ที่ใช้เก็บใน system_metrics คือ "rows_<table>" เช่น "rows_audit_logs"
 */
function _metricRowCountTables(): array
{
    return [
        'audit_logs',
        'assets',
        'repairs',
        'attachments',
        'approvals',
        'users',
        // ตารางเฟส 1 — ยังไม่มีในฐานข้อมูลตอนนี้ แต่เมื่อ A0x ของเฟส 1 สร้างตารางนี้ขึ้นมา
        // captureMetrics() จะเริ่มเก็บอัตโนมัติทันทีโดยไม่ต้องแก้โค้ดไฟล์นี้เลย
        'stock_ledger',
    ];
}

/** ตารางมีอยู่จริงในฐานข้อมูลปัจจุบันหรือไม่ */
function _metricTableExists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
    );
    $stmt->execute([$table]);
    return ((int)$stmt->fetchColumn()) > 0;
}

/**
 * วัดเวลาจริงของ query รายการแจ้งซ่อมล่าสุด (หน่วยมิลลิวินาที)
 *
 * ใช้ query เดียวกับที่ public/repair_list.php ใช้แสดงหน้าแรก (เรียงตามความเร่งด่วน
 * แล้วตามวันที่สร้าง, LIMIT 20) เพราะนี่คือ query ที่ผู้ใช้จริงรอทุกครั้งที่เปิดหน้ารายการแจ้งซ่อม
 * ไม่ใช่ query ที่ประมาณขึ้นมาเอง — วัดด้วย microtime(true) คร่อม query จริงเท่านั้น
 * เป็นตัววัดเดียวในไฟล์นี้ที่สะท้อนประสบการณ์ผู้ใช้โดยตรง ตัววัดอื่นเป็นขนาด/จำนวนแถว
 */
function _metricRepairListDurationMs(PDO $pdo): int
{
    $sql = "SELECT r.*, a.name AS computer_model, a.location AS computer_location
            FROM repairs r LEFT JOIN assets a ON r.asset_id = a.id
            ORDER BY CASE r.urgency WHEN 'ด่วนมาก' THEN 1 WHEN 'ด่วน' THEN 2 ELSE 3 END, r.created_at DESC
            LIMIT 20";
    $start = microtime(true);
    $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $elapsedMs = (microtime(true) - $start) * 1000;
    return (int)round($elapsedMs);
}

/**
 * ขนาดข้อมูลและขนาด index รวมของทั้งฐาน (หน่วยไบต์) อ่านจาก information_schema.TABLES
 *
 * @return array{data_bytes:int, index_bytes:int, table_count:int}
 */
function _metricDatabaseSize(PDO $pdo): array
{
    $stmt = $pdo->query(
        "SELECT COALESCE(SUM(DATA_LENGTH), 0) AS data_bytes,
                COALESCE(SUM(INDEX_LENGTH), 0) AS index_bytes,
                COUNT(*) AS table_count
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()"
    );
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return [
        'data_bytes'  => (int)$row['data_bytes'],
        'index_bytes' => (int)$row['index_bytes'],
        'table_count' => (int)$row['table_count'],
    ];
}

/**
 * เก็บตัววัดทั้งหมดของวันที่กำหนด (ค่าเริ่มต้น = วันนี้) ลงตาราง system_metrics
 *
 * ใช้ INSERT ... ON DUPLICATE KEY UPDATE เสมอ ไม่ใช่ INSERT IGNORE — เพราะถ้ารันซ้ำใน
 * วันเดียวกัน (เช่น ผู้ดูแลกดปุ่ม "เก็บตัววัดเดี๋ยวนี้" หลัง cron รันไปแล้ว) ต้องได้ค่าล่าสุด
 * ของวันนั้นแทนที่ค่าแรก ไม่ใช่ทิ้งการรันครั้งหลังไปเฉยๆ
 *
 * ตารางที่ยังไม่มีอยู่จริง (เช่น stock_ledger ก่อนเฟส 1) ถูกข้ามอย่างเงียบๆ — ไม่ error
 * และไม่บันทึกค่าใดสำหรับตัววัดนั้นในวันนั้น เมื่อตารางถูกสร้างขึ้นในอนาคต การรันครั้งถัดไป
 * จะเริ่มเก็บตัววัดนั้นเองโดยอัตโนมัติโดยไม่ต้องแก้โค้ดไฟล์นี้
 *
 * @return array<string,int> map ของ metric_key => ค่าที่บันทึกไปจริง (เฉพาะที่บันทึกสำเร็จ)
 */
function captureMetrics(?string $date = null): array
{
    global $pdo;

    $capturedOn = $date ?? date('Y-m-d');
    $saved = [];

    $upsert = $pdo->prepare(
        "INSERT INTO system_metrics (captured_on, metric_key, metric_value)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE metric_value = VALUES(metric_value)"
    );

    $save = function (string $key, int $value) use ($upsert, $capturedOn, &$saved) {
        $upsert->execute([$capturedOn, $key, $value]);
        $saved[$key] = $value;
    };

    // 1. จำนวนแถวของตารางหลัก + ตารางเฟส 1 ที่อาจยังไม่มี (ข้ามเงียบๆ ถ้าไม่มีตาราง)
    foreach (_metricRowCountTables() as $table) {
        if (!_metricTableExists($pdo, $table)) {
            continue;
        }
        // ชื่อตารางมาจากรายการ hardcode ในโค้ด (_metricRowCountTables()) ไม่ใช่จาก request
        // จึงไม่มีช่องโหว่ SQL injection แม้จะประกอบชื่อตารางลง SQL ตรงๆ ที่นี่
        $count = (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        $save("rows_{$table}", $count);
    }

    // 2. ขนาดข้อมูล/index รวมของฐาน + จำนวนตารางทั้งหมด
    $size = _metricDatabaseSize($pdo);
    $save('db_data_bytes', $size['data_bytes']);
    $save('db_index_bytes', $size['index_bytes']);
    $save('table_count', $size['table_count']);

    // 3. เวลาจริงของ query รายการแจ้งซ่อมล่าสุด — เฉพาะเมื่อตาราง repairs/assets มีอยู่
    if (_metricTableExists($pdo, 'repairs') && _metricTableExists($pdo, 'assets')) {
        $save('repair_list_query_ms', _metricRepairListDurationMs($pdo));
    }

    return $saved;
}

/**
 * ประวัติของตัววัดหนึ่งตัวย้อนหลัง $days วัน เรียงตามวันจากเก่าไปใหม่
 *
 * @return array<int, array{captured_on:string, metric_value:int}>
 */
function metricHistory(string $key, int $days = 90): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT captured_on, metric_value FROM system_metrics
         WHERE metric_key = ? AND captured_on >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
         ORDER BY captured_on ASC"
    );
    $stmt->execute([$key, $days]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$row) {
        $row['metric_value'] = (int)$row['metric_value'];
    }
    unset($row);

    return $rows;
}

/**
 * ค่าล่าสุดของทุกตัววัดที่เคยถูกบันทึก (แถวล่าสุดต่อ metric_key หนึ่งตัว)
 *
 * @return array<string, array{value:int, captured_on:string}>
 */
function metricLatest(): array
{
    global $pdo;

    // เทคนิค: join ตารางกับตัวเองที่หา captured_on ล่าสุดต่อ metric_key มาก่อน
    // ปลอดภัยกว่าการ GROUP BY metric_key แล้วหวังว่า MySQL คืนแถวคู่กับ MAX(captured_on)
    // ให้ถูกต้อง (ซึ่งไม่รับประกันตาม SQL มาตรฐาน)
    $sql = "SELECT m.metric_key, m.metric_value, m.captured_on
            FROM system_metrics m
            INNER JOIN (
                SELECT metric_key, MAX(captured_on) AS max_date
                FROM system_metrics
                GROUP BY metric_key
            ) latest ON latest.metric_key = m.metric_key AND latest.max_date = m.captured_on";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    $result = [];
    foreach ($rows as $row) {
        $result[$row['metric_key']] = [
            'value'       => (int)$row['metric_value'],
            'captured_on' => $row['captured_on'],
        ];
    }
    return $result;
}

/**
 * เกณฑ์เตือนตามสเปกหัวข้อ 5.7 — เก็บเป็นค่าคงที่ในโค้ดโดยเจตนา ไม่ใช่ข้อมูลในตาราง
 *
 * นี่คือ metadata ของการตัดสินใจเชิงสถาปัตยกรรมที่ทีมออกแบบระบบกำหนดไว้ล่วงหน้า
 * (ดูสเปกหัวข้อ 5.7: "stock_ledger เกิน 2 ล้านแถว หรือรายงานเดือนช้ากว่า 1 วินาที
 * ควรพิจารณา partition") ไม่ใช่ค่าที่ผู้ดูแลระบบควรปรับเองผ่านหน้าจอ เพราะการเปลี่ยน
 * เกณฑ์เหล่านี้ควรมาพร้อมการทบทวนสถาปัตยกรรม ไม่ใช่การคลิกปุ่ม
 *
 * @return array<string, array{limit:int, label:string, unit:string}>
 */
function metricThresholds(): array
{
    return [
        // สเปกหัวข้อ 5.7: stock_ledger เกิน 2,000,000 แถว ควรพิจารณา partition ตามปีงบประมาณ
        'rows_stock_ledger' => [
            'limit' => 2000000,
            'label' => 'จำนวนแถวตาราง stock_ledger',
            'unit'  => 'แถว',
        ],
        // สเปกหัวข้อ 5.7: audit_logs เกิน 5,000,000 แถว ควรพิจารณา partition ตามช่วงเวลา
        'rows_audit_logs' => [
            'limit' => 5000000,
            'label' => 'จำนวนแถวตาราง audit_logs',
            'unit'  => 'แถว',
        ],
        // สเปกหัวข้อ 5.7: รายงานเดือนช้ากว่า 1,000 มิลลิวินาที ควรพิจารณา partition/index เพิ่ม
        'repair_list_query_ms' => [
            'limit' => 1000,
            'label' => 'เวลา query รายการแจ้งซ่อมล่าสุด',
            'unit'  => 'มิลลิวินาที',
        ],
    ];
}

/**
 * ตัววัดที่ชนเกณฑ์แล้ว (ตามค่าล่าสุด) พร้อมข้อความภาษาไทยที่บอก "สิ่งที่ควรทำ" ไม่ใช่แค่บอกว่าเกิน
 *
 * คืน array ว่างเมื่อไม่มีตัววัดใดชนเกณฑ์ — หน้า health.php ใช้ผลนี้ตัดสินว่าจะแสดงแถบ
 * สถานะ danger หรือ ok
 *
 * @return array<int, array{key:string, value:int, limit:int, message:string}>
 */
function metricWarnings(): array
{
    $latest     = metricLatest();
    $thresholds = metricThresholds();
    $warnings   = [];

    foreach ($thresholds as $key => $rule) {
        if (!isset($latest[$key])) {
            continue; // ยังไม่เคยเก็บตัววัดนี้ (เช่น stock_ledger ยังไม่มีตาราง) — ไม่มีอะไรให้เตือน
        }
        $value = $latest[$key]['value'];
        if ($value <= $rule['limit']) {
            continue;
        }

        $message = _metricWarningMessage($key, $value, $rule);
        $warnings[] = [
            'key'     => $key,
            'value'   => $value,
            'limit'   => $rule['limit'],
            'message' => $message,
        ];
    }

    return $warnings;
}

/**
 * ประกอบข้อความคำเตือนภาษาไทยที่บอกสิ่งที่ควรทำ พร้อมอ้างอิงสเปก — แยกออกมาเป็นฟังก์ชัน
 * ของตัวเองเพื่อให้ปรับคำแนะนำต่อตัววัดได้โดยไม่ต้องแตะ metricWarnings()
 */
function _metricWarningMessage(string $key, int $value, array $rule): string
{
    $formatted = number_format($value);

    switch ($key) {
        case 'rows_stock_ledger':
            $millions = round($value / 1000000, 1);
            return "stock_ledger ถึง {$millions} ล้านแถว ({$formatted} แถว) "
                 . "ควรพิจารณา partition ตามปีงบประมาณ (ดูสเปกหัวข้อ 5.7)";

        case 'rows_audit_logs':
            $millions = round($value / 1000000, 1);
            return "audit_logs ถึง {$millions} ล้านแถว ({$formatted} แถว) "
                 . "ควรพิจารณา partition ตามช่วงเวลา หรือย้ายข้อมูลเก่าไป archive (ดูสเปกหัวข้อ 5.7)";

        case 'repair_list_query_ms':
            return "query รายการแจ้งซ่อมล่าสุดใช้เวลา {$formatted} มิลลิวินาที เกิน {$rule['limit']} มิลลิวินาที "
                 . "ควรตรวจ index ของตาราง repairs/assets หรือพิจารณา partition ตามสเปกหัวข้อ 5.7";

        default:
            return "{$rule['label']} ถึง {$formatted} {$rule['unit']} เกินเกณฑ์ {$rule['limit']} {$rule['unit']} "
                 . "ควรทบทวนตามสเปกหัวข้อ 5.7";
    }
}
