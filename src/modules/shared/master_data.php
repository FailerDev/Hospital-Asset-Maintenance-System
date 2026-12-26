<?php
// src/modules/shared/master_data.php — โมดูลข้อมูลหลัก (master data) ใช้ร่วมกันทุกโมดูล
//
// ห้าตาราง material_categories / units / funding_sources / asset_categories /
// org_signatories มีรูปทรงเกือบเหมือนกัน (code, name_th, sort_order, is_active
// บวกคอลัมน์เพิ่มเติมเฉพาะตาราง) จึงใช้โมดูลเดียวที่รับ "ชื่อชุดข้อมูล" เป็น
// พารามิเตอร์แทนการเขียนฟังก์ชันซ้ำห้าชุด
//
// ข้อควรระวังที่สำคัญที่สุดของไฟล์นี้: ชื่อตารางและชื่อคอลัมน์ไม่สามารถ bind เป็น
// parameter ของ PDO ได้ (bind ได้เฉพาะค่า) จึงต้องประกอบชื่อตาราง/คอลัมน์ลงใน SQL
// ตรง ๆ — ถ้าปล่อยให้ชื่อชุดข้อมูลจาก request ไปโผล่ในตำแหน่งนั้นได้โดยไม่ผ่านการ
// ตรวจสอบก่อน จะเปิดช่องให้ยิง SQL injection ผ่านชื่อตารางทันที ทุกฟังก์ชันใน
// ไฟล์นี้จึงต้องเรียก _masterMeta() เป็นบรรทัดแรกเสมอ เพื่อตรวจ $set กับ
// whitelist ที่ hardcode ไว้ใน masterTables() ก่อนแตะฐานข้อมูลแม้แต่ครั้งเดียว

/**
 * Whitelist ของชุดข้อมูลหลักที่โมดูลนี้รองรับ — hardcode ไว้ในโค้ดโดยเจตนา
 *
 * นี่คือข้อยกเว้นเดียวของกฎ "เก็บข้อมูลในตารางทั้งหมด ไม่ใช้ array ใน PHP" ของ
 * โปรเจกต์นี้ เพราะเนื้อหาของ array นี้คือ "metadata ของ schema" (ชื่อตาราง
 * ชื่อคอลัมน์ กติกาการตรวจสอบ) ไม่ใช่ข้อมูลที่ผู้ดูแลระบบแก้ไขได้ — มันเปลี่ยนก็
 * ต่อเมื่อมีการแก้โครงสร้างตารางเท่านั้น ซึ่งต้องมาพร้อมการแก้โค้ดอยู่แล้ว
 *
 * โครงสร้างต่อชุด:
 *   table        ชื่อตารางจริง
 *   label        ป้ายภาษาไทยสำหรับแสดงผลและข้อความ error
 *   code_column  ชื่อคอลัมน์ที่เป็นรหัสไม่ซ้ำ (ปกติคือ 'code')
 *   name_column  ชื่อคอลัมน์ชื่อที่บังคับห้ามว่าง หรือ null ถ้าไม่มี
 *   columns      คอลัมน์ทั้งหมดที่ masterCreate/masterUpdate อนุญาตให้เขียนได้
 *                (ไม่รวม id) — คอลัมน์ใดไม่อยู่ในลิสต์นี้จะถูกเพิกเฉยแม้ส่งมาใน $data
 */
function masterTables(): array
{
    return [
        'material_categories' => [
            'table'       => 'material_categories',
            'label'       => 'หมวดวัสดุ',
            'code_column' => 'code',
            'name_column' => 'name_th',
            'columns'     => ['code', 'name_th', 'sort_order', 'is_active'],
        ],
        'units' => [
            'table'       => 'units',
            'label'       => 'หน่วยนับ',
            'code_column' => 'code',
            'name_column' => 'name_th',
            'columns'     => ['code', 'name_th', 'sort_order', 'is_active'],
        ],
        'funding_sources' => [
            'table'       => 'funding_sources',
            'label'       => 'แหล่งเงิน',
            'code_column' => 'code',
            'name_column' => 'name_th',
            'columns'     => ['code', 'name_th', 'sort_order', 'is_active'],
        ],
        'asset_categories' => [
            'table'       => 'asset_categories',
            'label'       => 'หมวดครุภัณฑ์',
            'code_column' => 'code',
            'name_column' => 'name_th',
            'columns'     => ['code', 'name_th', 'sort_order', 'is_active', 'default_life_years', 'default_salvage_rate'],
        ],
        'org_signatories' => [
            'table'       => 'org_signatories',
            'label'       => 'ผู้ลงนาม',
            'code_column' => 'role_code',
            // fullname/position_title เว้นว่างได้ตอน seed ให้ผู้ดูแลกรอกเองทีหลัง
            // จึงไม่มี name_column บังคับสำหรับชุดนี้
            'name_column' => null,
            'columns'     => ['role_code', 'fullname', 'position_title', 'signature_attachment_id', 'sort_order', 'is_active'],
        ],
        'doc_types' => [
            'table'       => 'doc_types',
            'label'       => 'ชนิดเอกสาร',
            'code_column' => 'code',
            'name_column' => 'label_th',
            // คอลัมน์ code ของตารางนี้เป็น varchar(20) ไม่ใช่ 30 เหมือนชุดข้อมูลอื่น
            // (ดู DB/install.sql) — ระบุไว้ที่นี่เพื่อให้ _masterValidateCode() และหน้าฟอร์ม
            // ใช้ค่าเดียวกัน แทนที่จะฮาร์ดโค้ด 30 ไว้คนละที่จนไม่ตรงกับ schema จริง
            'code_max_length' => 20,
            'columns'     => ['code', 'label_th', 'prefix', 'format_pattern', 'number_padding', 'module', 'sort_order', 'is_active'],
        ],
    ];
}

/**
 * ตรวจ $set กับ whitelist แล้วคืน metadata — จุดเดียวที่ทุกฟังก์ชันสาธารณะต้องผ่าน
 * ก่อนประกอบ SQL ใด ๆ โยน InvalidArgumentException ทันทีถ้าไม่พบ (ไม่รันคำสั่งใด ๆ ก่อนหน้านี้)
 */
function _masterMeta(string $set): array
{
    $tables = masterTables();
    if (!isset($tables[$set])) {
        throw new InvalidArgumentException("ไม่พบชุดข้อมูลหลัก: {$set}");
    }
    return $tables[$set];
}

/**
 * ตรวจว่าค่า $set อยู่ใน whitelist ของ masterTables() หรือไม่ — เป็นการตรวจแบบ pure (ไม่มี
 * global $pdo ไม่แตะฐานข้อมูลเลยแม้แต่ครั้งเดียว) ให้หน้า public/pm/settings/master.php เรียก
 * ใช้ตอนอ่าน $_GET['set'] แทนการเขียนตรรกะ whitelist ซ้ำในไฟล์หน้า (ซึ่งจะทดสอบด้วย CLI ไม่ได้)
 */
function masterIsValidSet(string $set): bool
{
    return array_key_exists($set, masterTables());
}

/**
 * ตรวจรูปแบบรหัส (code/role_code): ไม่ว่าง ยาวไม่เกิน $maxLen ตัวอักษร มีเฉพาะ a-z 0-9 _ -
 * $maxLen มาจาก meta['code_max_length'] ของแต่ละชุด (ค่าปริยาย 30) เพื่อให้ตรงกับความยาว
 * คอลัมน์จริงในฐานข้อมูลของชุดนั้น — ชุดส่วนใหญ่เป็น varchar(30) แต่ doc_types เป็น varchar(20)
 */
function _masterValidateCode(string $code, int $maxLen = 30): void
{
    if ($code === '') {
        throw new InvalidArgumentException('กรุณาระบุรหัส');
    }
    if (mb_strlen($code) > $maxLen) {
        throw new InvalidArgumentException("รหัสต้องยาวไม่เกิน {$maxLen} ตัวอักษร");
    }
    if (!preg_match('/^[a-z0-9_-]+$/', $code)) {
        throw new InvalidArgumentException('รหัสต้องมีเฉพาะตัวอักษร a-z ตัวเลข 0-9 ขีดล่าง (_) และขีดกลาง (-) เท่านั้น');
    }
}

/** ตรวจช่วงค่าเฉพาะของ asset_categories เมื่อคอลัมน์นั้นถูกส่งมาใน $data */
function _masterValidateAssetCategoryNumbers(array $data): void
{
    if (array_key_exists('default_life_years', $data)) {
        $v = $data['default_life_years'];
        if (!is_numeric($v) || (int)$v < 0 || (int)$v > 100) {
            throw new InvalidArgumentException('อายุใช้งานมาตรฐานต้องเป็นตัวเลขระหว่าง 0 ถึง 100 ปี');
        }
    }
    if (array_key_exists('default_salvage_rate', $data)) {
        $v = $data['default_salvage_rate'];
        if (!is_numeric($v) || (float)$v < 0 || (float)$v > 100) {
            throw new InvalidArgumentException('ร้อยละมูลค่าซากต้องเป็นตัวเลขระหว่าง 0 ถึง 100');
        }
    }
}

/**
 * ตรวจกฎเฉพาะของ doc_types เมื่อคอลัมน์นั้นถูกส่งมาใน $data — ใช้กติกาเดียวกับที่
 * formatDocNo() (src/modules/shared/doc_number.php) บังคับอยู่แล้วตอนออกเอกสารจริง
 *
 * ข้อ {no} สำคัญที่สุด: ถ้าปล่อยให้บันทึก format_pattern ที่ไม่มี {no} ได้ ผู้ดูแลจะไม่รู้ตัว
 * จนกว่าจะมีคนพยายามออกเอกสารจริงแล้ว formatDocNo() โยน exception กลางงาน จึงต้องดักซ้ำ
 * ที่นี่ตั้งแต่ตอนบันทึกฟอร์ม แทนที่จะรอให้ formatDocNo() เป็นด่านเดียว
 */
function _masterValidateDocType(array $data, bool $isCreate = false): void
{
    // prefix ไม่มีค่า default ในฐานข้อมูล (NOT NULL ไม่มี DEFAULT) ต่างจาก format_pattern
    // และ number_padding ที่มี DEFAULT กำหนดไว้แล้วในตาราง (ดู DB/install.sql) จึงบังคับ
    // ตรวจตอนสร้างแถวใหม่เสมอแม้ผู้เรียกจะไม่ได้ส่งคีย์นี้มาเลยก็ตาม ไม่งั้น INSERT จะโยน
    // PDOException ดิบเรื่อง NOT NULL แทนข้อความภาษาไทยที่อ่านเข้าใจได้
    if ($isCreate || array_key_exists('prefix', $data)) {
        $prefix = trim((string)($data['prefix'] ?? ''));
        if ($prefix === '') {
            throw new InvalidArgumentException('กรุณาระบุคำนำหน้าเลขที่เอกสาร (prefix)');
        }
        if (mb_strlen($prefix) > 20) {
            throw new InvalidArgumentException('คำนำหน้าเลขที่เอกสาร (prefix) ต้องยาวไม่เกิน 20 ตัวอักษร');
        }
    }
    if (array_key_exists('format_pattern', $data)) {
        $pattern = trim((string)$data['format_pattern']);
        if (strpos($pattern, '{no}') === false) {
            throw new InvalidArgumentException(
                'รูปแบบเลขที่เอกสาร (format_pattern) ต้องมี {no} อยู่ในรูปแบบเสมอ '
                . 'มิฉะนั้นเอกสารคนละฉบับจะได้เลขที่พิมพ์เหมือนกัน'
            );
        }
    }
    if (array_key_exists('number_padding', $data)) {
        $v = $data['number_padding'];
        if (!is_numeric($v) || (int)$v < 1 || (int)$v > 10) {
            throw new InvalidArgumentException('จำนวนหลักเลขที่ (number_padding) ต้องเป็นตัวเลขระหว่าง 1 ถึง 10');
        }
    }
}

/** แปลงค่าจาก $data ให้เป็นชนิดที่ถูกต้องก่อนผูกกับ PDO ตามชื่อคอลัมน์ (มาจาก whitelist เท่านั้น) */
function _masterCastColumn(string $col, $value)
{
    switch ($col) {
        case 'sort_order':
        case 'default_life_years':
        case 'number_padding':
            return (int)$value;
        case 'is_active':
            return $value ? 1 : 0;
        case 'default_salvage_rate':
            return (string)(float)$value;
        case 'signature_attachment_id':
            return ($value === null || $value === '') ? null : (int)$value;
        case 'prefix':
        case 'format_pattern':
        case 'module':
            return trim((string)$value);
        default:
            return $value;
    }
}

/** รายการของชุดข้อมูลที่ระบุ เรียงตาม sort_order แล้ว id ไม่ปนชุดอื่น */
function masterList(string $set, bool $activeOnly = false): array
{
    global $pdo;
    $meta  = _masterMeta($set);
    $table = $meta['table'];

    $sql = "SELECT * FROM `{$table}`";
    if ($activeOnly) {
        $sql .= " WHERE is_active = 1";
    }
    $sql .= " ORDER BY sort_order ASC, id ASC";

    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/** แถวเดียวตาม id หรือ null ถ้าไม่พบ — อ่านได้แม้แถวนั้นถูกปิดใช้งานแล้ว */
function masterGet(string $set, int $id): ?array
{
    global $pdo;
    $meta  = _masterMeta($set);
    $table = $meta['table'];

    $stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * สร้างแถวใหม่ในชุดข้อมูล คืน id ที่สร้าง
 *
 * ตรวจ code (รูปแบบ + ไม่ซ้ำ) และ name_th (ถ้าชุดนั้นมีคอลัมน์นี้) ก่อนเขียนเสมอ
 * code ซ้ำโยน RuntimeException พร้อมข้อความไทยบอกว่าซ้ำกับอะไร แทนที่จะปล่อยให้
 * PDO โยน unique-constraint error ดิบซึ่งอ่านไม่รู้เรื่องสำหรับผู้ใช้ปลายทาง
 */
function masterCreate(string $set, array $data, ?int $userId = null): int
{
    global $pdo;
    $meta    = _masterMeta($set);
    $table   = $meta['table'];
    $codeCol = $meta['code_column'];
    $nameCol = $meta['name_column'];

    $code = trim((string)($data[$codeCol] ?? ''));
    _masterValidateCode($code, $meta['code_max_length'] ?? 30);

    $name = null;
    if ($nameCol !== null) {
        $name = trim((string)($data[$nameCol] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException("กรุณาระบุชื่อสำหรับ{$meta['label']}");
        }
    }

    if ($set === 'asset_categories') {
        _masterValidateAssetCategoryNumbers($data);
    }
    if ($set === 'doc_types') {
        _masterValidateDocType($data, true);
    }

    $dupChk = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$codeCol}` = ?");
    $dupChk->execute([$code]);
    if ((int)$dupChk->fetchColumn() > 0) {
        throw new RuntimeException("รหัส \"{$code}\" ซ้ำกับข้อมูลที่มีอยู่แล้วใน{$meta['label']}");
    }

    $cols = [$codeCol];
    $vals = [$code];
    if ($nameCol !== null) {
        $cols[] = $nameCol;
        $vals[] = $name;
    }
    foreach ($meta['columns'] as $col) {
        if ($col === $codeCol || $col === $nameCol) {
            continue;
        }
        if (array_key_exists($col, $data)) {
            $cols[] = $col;
            $vals[] = _masterCastColumn($col, $data[$col]);
        }
    }

    $colList = implode(', ', array_map(fn($c) => "`{$c}`", $cols));
    $phList  = implode(', ', array_fill(0, count($cols), '?'));
    $stmt    = $pdo->prepare("INSERT INTO `{$table}` ({$colList}) VALUES ({$phList})");
    $stmt->execute($vals);
    $id = (int)$pdo->lastInsertId();

    logAudit('master_create', $set, $id, "สร้างข้อมูลหลัก {$meta['label']} รหัส {$code}");

    return $id;
}

/**
 * แก้ไขแถวที่มีอยู่ คืนจริงเมื่อพบแถวนั้น (ไม่ว่าค่าจะเปลี่ยนจริงหรือไม่ก็ตาม)
 * แก้เฉพาะคอลัมน์ที่ส่งมาใน $data และอยู่ใน whitelist ของชุดข้อมูลนั้นเท่านั้น
 * ใช้กติกาตรวจสอบเดียวกับ masterCreate() สำหรับ code/name_th/ตัวเลขของ asset_categories
 */
function masterUpdate(string $set, int $id, array $data, ?int $userId = null): bool
{
    global $pdo;
    $meta    = _masterMeta($set);
    $table   = $meta['table'];
    $codeCol = $meta['code_column'];
    $nameCol = $meta['name_column'];

    if (masterGet($set, $id) === null) {
        return false;
    }

    if ($set === 'asset_categories') {
        _masterValidateAssetCategoryNumbers($data);
    }
    if ($set === 'doc_types') {
        _masterValidateDocType($data);
    }

    $sets = [];
    $vals = [];

    if (array_key_exists($codeCol, $data)) {
        $code = trim((string)$data[$codeCol]);
        _masterValidateCode($code, $meta['code_max_length'] ?? 30);

        $dupChk = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$codeCol}` = ? AND id <> ?");
        $dupChk->execute([$code, $id]);
        if ((int)$dupChk->fetchColumn() > 0) {
            throw new RuntimeException("รหัส \"{$code}\" ซ้ำกับข้อมูลที่มีอยู่แล้วใน{$meta['label']}");
        }

        $sets[] = "`{$codeCol}` = ?";
        $vals[] = $code;
    }

    if ($nameCol !== null && array_key_exists($nameCol, $data)) {
        $name = trim((string)$data[$nameCol]);
        if ($name === '') {
            throw new InvalidArgumentException("กรุณาระบุชื่อสำหรับ{$meta['label']}");
        }
        $sets[] = "`{$nameCol}` = ?";
        $vals[] = $name;
    }

    foreach ($meta['columns'] as $col) {
        if ($col === $codeCol || $col === $nameCol) {
            continue;
        }
        if (array_key_exists($col, $data)) {
            $sets[] = "`{$col}` = ?";
            $vals[] = _masterCastColumn($col, $data[$col]);
        }
    }

    if (!$sets) {
        // ไม่มีคอลัมน์ที่รู้จักให้แก้ — ถือว่าไม่ผิดพลาด แค่ไม่มีอะไรทำ
        return true;
    }

    $vals[] = $id;
    $sql = "UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE id = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    logAudit('master_update', $set, $id, "แก้ไขข้อมูลหลัก {$meta['label']}");

    return true;
}

/**
 * เปิด/ปิดการใช้งานแถว คืนจริงเมื่อพบแถวนั้น
 *
 * ไม่มีฟังก์ชันลบข้อมูลหลักในโมดูลนี้โดยเจตนา — ข้อมูลหลักเช่นหมวดวัสดุหรือ
 * แหล่งเงินอาจถูกอ้างถึงอยู่ในเอกสารที่ออกไปแล้ว (ใบขอซื้อ ใบเบิก ทะเบียนครุภัณฑ์)
 * การลบแถวจะทำให้เอกสารเก่าเหล่านั้นอ่านไม่ออกหรือแสดงผลผิดพลาดถาวร ถ้าข้อมูลนั้น
 * เลิกใช้แล้วให้ปิดใช้งานผ่านฟังก์ชันนี้แทน — แถวยังอยู่ครบ อ่านย้อนหลังได้เสมอ
 * ผ่าน masterGet() เพียงแต่จะไม่ปรากฏใน masterList(activeOnly: true) และ dropdown
 * สำหรับสร้างเอกสารใหม่อีกต่อไป
 */
function masterToggleActive(string $set, int $id, bool $active, ?int $userId = null): bool
{
    global $pdo;
    $meta  = _masterMeta($set);
    $table = $meta['table'];

    if (masterGet($set, $id) === null) {
        return false;
    }

    $stmt = $pdo->prepare("UPDATE `{$table}` SET is_active = ? WHERE id = ?");
    $stmt->execute([$active ? 1 : 0, $id]);

    logAudit('master_toggle_active', $set, $id, ($active ? 'เปิดใช้งาน' : 'ปิดใช้งาน') . "ข้อมูลหลัก {$meta['label']}");

    return true;
}

/**
 * ข้อมูลหลักแถวนี้ถูกอ้างถึงจากตารางอื่นอยู่หรือไม่ (ใช้ตัดสินใจว่าจะให้ปิดใช้งาน
 * ได้อย่างปลอดภัยหรือควรเตือนผู้ดูแลก่อน)
 */
function masterInUse(string $set, int $id): bool
{
    global $pdo;
    _masterMeta($set); // ตรวจ whitelist ก่อนเสมอ

    $countQueries = [];
    switch ($set) {
        case 'material_categories':
            $countQueries = [
                'SELECT COUNT(*) FROM `materials` WHERE `category_id` = ? AND `deleted_at` IS NULL',
                'SELECT COUNT(*) FROM `warehouse_categories` WHERE `category_id` = ?',
            ];
            break;
        case 'units':
            $countQueries = [
                'SELECT COUNT(*) FROM `materials` WHERE `unit_id` = ? AND `deleted_at` IS NULL',
                'SELECT COUNT(*) FROM `material_units` WHERE `unit_id` = ?',
            ];
            break;
        case 'funding_sources':
            $countQueries = [
                'SELECT COUNT(*) FROM `assets` WHERE `funding_source_id` = ? AND `deleted_at` IS NULL',
                'SELECT COUNT(*) FROM `stock_receipts` WHERE `funding_source_id` = ?',
                'SELECT COUNT(*) FROM `procurement_plans` WHERE `funding_source_id` = ?',
            ];
            break;
        case 'asset_categories':
            $countQueries = [
                'SELECT COUNT(*) FROM `assets` WHERE `category_id` = ? AND `deleted_at` IS NULL',
            ];
            break;
        case 'org_signatories':
        case 'doc_types':
        default:
            return false;
    }

    foreach ($countQueries as $sql) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$id]);
            if ((int)$stmt->fetchColumn() > 0) {
                return true;
            }
        } catch (PDOException $e) {
            // เผื่อบางตารางยังไม่มีในฐานทดสอบย่อย — ข้ามอย่างปลอดภัย
            error_log('masterInUse check skipped (' . $set . '): ' . $e->getMessage());
        }
    }

    return false;
}
