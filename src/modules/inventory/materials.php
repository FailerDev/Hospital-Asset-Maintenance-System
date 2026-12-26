<?php
// src/modules/inventory/materials.php — ทะเบียนวัสดุ (materials)
//
// โมดูลนี้ดูแลเฉพาะ "ตัวตน" ของวัสดุ (รหัส ชื่อ หมวด หน่วยนับ จุดสั่งซื้อ ราคา
// มาตรฐาน ที่เก็บ สถานะใช้งาน) — ไม่ใช่ยอดคงเหลือจริง ยอดคงเหลือจริงมาจากการ
// สะสมของ stock_ledger (แผนถัดไป) ผ่านฟังก์ชัน postLedger() เท่านั้น
//
// *** กฎที่สำคัญที่สุดของไฟล์นี้ (อย่าแก้โดยไม่อ่านคอมเมนต์นี้ก่อน) ***
// materialCreate() และ materialUpdate() ห้ามรับหรือเขียนคอลัมน์ qty_on_hand
// เด็ดขาด ไม่ว่าผู้เรียกจะตั้งใจส่งมาหรือส่งมาโดยไม่ได้ตั้งใจ (เช่น ฟอร์มที่ดึง
// แถวเก่ามาทั้งแถวแล้วส่งกลับมาอัปเดตทั้งก้อน) เพราะยอดที่แท้จริงต้องคำนวณจาก
// ประวัติ (ledger) เท่านั้น ถ้าฟังก์ชันในไฟล์นี้เขียนคอลัมน์นี้ได้ จะเปิดช่องให้ยอด
// เพี้ยนได้จากทางลัดที่ไม่ทิ้งร่องรอยในบัญชีเดินสะพัด ซึ่งเป็นปัญหาเดิมที่ทั้งแผนนี้
// (B01) มีไว้แก้ (ดูหัวข้อ "ทำไมแผนนี้สำคัญที่สุดของโครงการ" ใน B01-task1-brief.md)
// เมื่อพบ ให้เพิกเฉยเงียบ ๆ (ไม่โยน exception) เพราะผู้เรียกอาจส่ง array ก้อนใหญ่
// มาโดยไม่รู้ตัวว่ามีคีย์นี้ปนอยู่ — การโยน error จะทำให้การอัปเดตฟิลด์อื่นที่ถูกต้อง
// ล้มเหลวไปด้วยอย่างไม่เป็นธรรม แต่ต้อง error_log() เตือนไว้เสมอเพื่อให้ผู้พัฒนา
// เห็นและแก้จุดที่ส่งมาผิด

/** คอลัมน์ที่ materialCreate/materialUpdate อนุญาตให้เขียนได้ (ไม่รวม code/name ซึ่งมีกติกาพิเศษ) */
function _materialWritableColumns(): array
{
    return [
        'barcode', 'category_id', 'primary_warehouse_id', 'unit_id',
        'min_qty', 'max_qty', 'default_price', 'location',
        'storage_temp', 'ven_class', 'is_active', 'note',
    ];
}

/**
 * ตัดคีย์ qty_on_hand ออกจาก $data ถ้ามี พร้อม error_log() เตือน — ดูคอมเมนต์หัวไฟล์
 * เรียกจากทั้ง materialCreate() และ materialUpdate() เป็นบรรทัดแรกของการประมวลผล $data เสมอ
 */
function _materialStripQtyOnHand(array $data, string $fn): array
{
    if (array_key_exists('qty_on_hand', $data)) {
        error_log("[materials.php] {$fn}() ได้รับคีย์ qty_on_hand ใน \$data ซึ่งไม่อนุญาต — เพิกเฉยและไม่เขียนค่านี้ "
            . "(qty_on_hand เขียนได้เฉพาะผ่าน postLedger() เท่านั้น) ค่าที่ส่งมา: " . var_export($data['qty_on_hand'], true));
        unset($data['qty_on_hand']);
    }
    return $data;
}

/** ตรวจรูปแบบ code: ไม่ว่าง ยาวไม่เกิน 40 ตัวอักษร มีเฉพาะ A-Z a-z 0-9 _ - เท่านั้น */
function _materialValidateCode(string $code): void
{
    if ($code === '') {
        throw new InvalidArgumentException('กรุณาระบุรหัสวัสดุ');
    }
    if (mb_strlen($code) > 40) {
        throw new InvalidArgumentException('รหัสวัสดุต้องยาวไม่เกิน 40 ตัวอักษร');
    }
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $code)) {
        throw new InvalidArgumentException('รหัสวัสดุต้องมีเฉพาะตัวอักษร A-Z a-z ตัวเลข 0-9 ขีดล่าง (_) และขีดกลาง (-) เท่านั้น');
    }
}

/** ตรวจสตริงตัวเลขทศนิยมอย่างเคร่งครัด (ปฏิเสธ scientific notation เช่น 1e5 ที่ทำให้ bcmath โยน ValueError ใน PHP 8.2) */
function _materialIsStrictDecimal($value): bool
{
    if ($value === null) {
        return false;
    }
    $s = trim((string)$value);
    return $s !== '' && (bool)preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $s);
}

/** บันทึก audit log แบบปลอดภัย (รองรับทั้งเว็บและ CLI test ที่อาจไม่ได้โหลด logAudit หรือระบุ userId เอง) */
function _materialLogAudit(string $action, int $id, string $description, ?int $userId = null): void
{
    if (!function_exists('logAudit')) {
        return;
    }
    $prevUserId = $_SESSION['user_id'] ?? null;
    $hadUserId  = array_key_exists('user_id', $_SESSION ?? []);
    if ($userId !== null && $prevUserId === null) {
        $_SESSION['user_id'] = $userId;
    }
    try {
        logAudit($action, 'materials', $id, $description);
    } finally {
        if ($userId !== null && $prevUserId === null) {
            if ($hadUserId) {
                $_SESSION['user_id'] = $prevUserId;
            } else {
                unset($_SESSION['user_id']);
            }
        }
    }
}

/** แปลงค่าจาก $data ให้เป็นชนิดที่ถูกต้องก่อนผูกกับ PDO ตามชื่อคอลัมน์ (มาจาก whitelist เท่านั้น) */
function _materialCastColumn(string $col, $value)
{
    switch ($col) {
        case 'barcode': {
            $v = trim((string)$value);
            if ($v === '') {
                return null;
            }
            if (mb_strlen($v) > 64) {
                throw new InvalidArgumentException('บาร์โค้ดต้องยาวไม่เกิน 64 ตัวอักษร');
            }
            return $v;
        }
        case 'category_id':
        case 'primary_warehouse_id':
        case 'unit_id':
            return ($value === null || $value === '' || (int)$value <= 0) ? null : (int)$value;
        case 'storage_temp': {
            $v = trim((string)$value);
            if ($v === '') {
                return null;
            }
            if (!in_array($v, ['RT', '2_8C', 'MINUS_20C', 'MINUS_80C', 'CONTROLLED'], true)) {
                throw new InvalidArgumentException("อุณหภูมิจัดเก็บ (storage_temp) ไม่ถูกต้อง: {$v}");
            }
            return $v;
        }
        case 'ven_class': {
            $v = strtoupper(trim((string)$value));
            if ($v === '') {
                return null;
            }
            if (!in_array($v, ['V', 'E', 'N'], true)) {
                throw new InvalidArgumentException("กลุ่ม VEN (ven_class) ต้องเป็น V, E หรือ N เท่านั้น");
            }
            return $v;
        }
        case 'min_qty':
        case 'max_qty': {
            $raw = ($value === null || trim((string)$value) === '') ? '0' : trim((string)$value);
            if (!_materialIsStrictDecimal($raw)) {
                throw new InvalidArgumentException("ค่า {$col} ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง");
            }
            $dec = bcadd($raw, '0', 3);
            if (bccomp($dec, '0', 3) < 0) {
                throw new InvalidArgumentException("ค่า {$col} ต้องไม่ติดลบ");
            }
            return $dec;
        }
        case 'default_price': {
            $raw = ($value === null || trim((string)$value) === '') ? '0' : trim((string)$value);
            if (!_materialIsStrictDecimal($raw)) {
                throw new InvalidArgumentException('ราคามาตรฐาน (default_price) ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง');
            }
            $dec = bcadd($raw, '0', 4);
            if (bccomp($dec, '0', 4) < 0) {
                throw new InvalidArgumentException('ราคามาตรฐาน (default_price) ต้องไม่ติดลบ');
            }
            return $dec;
        }
        case 'is_active':
            return $value ? 1 : 0;
        case 'location':
            $v = trim((string)$value);
            return $v === '' ? null : $v;
        case 'note':
            return ($value === null) ? null : (string)$value;
        default:
            return $value;
    }
}

/**
 * สร้างวัสดุใหม่ คืน id ที่สร้าง
 *
 * ตรวจ code (รูปแบบ + ไม่ซ้ำ) และ name ก่อนเขียนเสมอ code ซ้ำโยน RuntimeException
 * พร้อมข้อความไทยบอกว่าซ้ำกับอะไร แทนที่จะปล่อยให้ PDO โยน unique-constraint error ดิบ
 *
 * ห้ามรับ/เขียน qty_on_hand — ดูคอมเมนต์หัวไฟล์
 */
function materialCreate(array $data, ?int $userId = null): int
{
    global $pdo;

    $data = _materialStripQtyOnHand($data, __FUNCTION__);

    $code = trim((string)($data['code'] ?? ''));
    _materialValidateCode($code);

    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อวัสดุ');
    }

    $dupChk = $pdo->prepare("SELECT COUNT(*) FROM `materials` WHERE `code` = ?");
    $dupChk->execute([$code]);
    if ((int)$dupChk->fetchColumn() > 0) {
        throw new RuntimeException("รหัสวัสดุ \"{$code}\" ซ้ำกับข้อมูลที่มีอยู่แล้วในทะเบียนวัสดุ");
    }

    if (!empty($data['barcode']) && trim((string)$data['barcode']) !== '') {
        $bc = trim((string)$data['barcode']);
        $bcChk = $pdo->prepare("SELECT COUNT(*) FROM `materials` WHERE `barcode` = ?");
        $bcChk->execute([$bc]);
        if ((int)$bcChk->fetchColumn() > 0) {
            throw new RuntimeException("บาร์โค้ด \"{$bc}\" ซ้ำกับวัสดุอื่นในทะเบียน");
        }
    }

    $cols = ['code', 'name'];
    $vals = [$code, $name];
    $castMap = [];

    foreach (_materialWritableColumns() as $col) {
        if (array_key_exists($col, $data)) {
            $cast = _materialCastColumn($col, $data[$col]);
            $cols[] = $col;
            $vals[] = $cast;
            $castMap[$col] = $cast;
        }
    }
    $minQtyChk = $castMap['min_qty'] ?? '0.000';
    $maxQtyChk = $castMap['max_qty'] ?? '0.000';
    if (bccomp($maxQtyChk, '0', 3) > 0 && bccomp($minQtyChk, $maxQtyChk, 3) > 0) {
        throw new InvalidArgumentException('จุดสั่งซื้อ (min_qty) ต้องไม่มากกว่าจำนวนสูงสุดที่เก็บ (max_qty)');
    }

    // qty_on_hand เริ่มที่ 0 เสมอเมื่อสร้างใหม่ ดังนั้น is_low_stock = (min_qty > 0 AND 0 <= min_qty)
    $cols[] = 'is_low_stock';
    $vals[] = bccomp($minQtyChk, '0', 3) > 0 ? 1 : 0;

    $colList = implode(', ', array_map(fn($c) => "`{$c}`", $cols));
    $phList  = implode(', ', array_fill(0, count($cols), '?'));
    // ไม่ระบุ qty_on_hand ใน INSERT นี้เลย — ปล่อยให้ใช้ DEFAULT '0.000' ของตาราง
    // (ดู materials.qty_on_hand ใน src/upgrade_runner.php / DB/install.sql)
    $stmt = $pdo->prepare("INSERT INTO `materials` ({$colList}) VALUES ({$phList})");
    $stmt->execute($vals);
    $id = (int)$pdo->lastInsertId();

    // ซิงก์แถวตั้งต้นใน warehouse_materials ของคลังหลักที่สังกัด (ค่าเริ่มต้นคลังพัสดุกลาง = 1)
    $targetWhId = (int)($castMap['primary_warehouse_id'] ?? ($data['warehouse_id'] ?? 1));
    if ($targetWhId <= 0) {
        $targetWhId = 1;
    }
    try {
        $wmIns = $pdo->prepare(
            "INSERT IGNORE INTO `warehouse_materials`
                (`warehouse_id`, `material_id`, `qty_on_hand`, `min_qty`, `max_qty`, `bin_location`, `is_low_stock`, `is_active`)
             VALUES (?, ?, '0.000', ?, ?, ?, ?, ?)"
        );
        $wmIns->execute([
            $targetWhId,
            $id,
            $minQtyChk,
            $maxQtyChk,
            $castMap['location'] ?? null,
            bccomp($minQtyChk, '0', 3) > 0 ? 1 : 0,
            $castMap['is_active'] ?? 1,
        ]);
    } catch (PDOException $e) {
        // ข้ามอย่างปลอดภัยถ้าตารางคลังยังไม่ได้สร้างในชุดทดสอบแยกส่วน
    }

    if (!empty($data['drug_specs']) && is_array($data['drug_specs'])) {
        require_once __DIR__ . '/warehouses.php';
        materialDrugSpecsSave($id, $data['drug_specs']);
    }
    if (!empty($data['lab_specs']) && is_array($data['lab_specs'])) {
        require_once __DIR__ . '/warehouses.php';
        materialLabSpecsSave($id, $data['lab_specs']);
    }

    _materialLogAudit('material_create', $id, "สร้างวัสดุ {$code} — {$name}", $userId);

    return $id;
}

/**
 * แก้ไขวัสดุที่มีอยู่ คืนจริงเมื่อพบแถวนั้น (ไม่ว่าค่าจะเปลี่ยนจริงหรือไม่ก็ตาม)
 * แก้เฉพาะคอลัมน์ที่ส่งมาใน $data และอยู่ใน whitelist เท่านั้น
 *
 * ห้ามรับ/เขียน qty_on_hand — ดูคอมเมนต์หัวไฟล์
 */
function materialUpdate(int $id, array $data, ?int $userId = null): bool
{
    global $pdo;

    $data = _materialStripQtyOnHand($data, __FUNCTION__);

    $existing = materialGet($id);
    if ($existing === null) {
        return false;
    }

    $sets = [];
    $vals = [];
    $castMap = [];

    if (array_key_exists('code', $data)) {
        $code = trim((string)$data['code']);
        _materialValidateCode($code);

        $dupChk = $pdo->prepare("SELECT COUNT(*) FROM `materials` WHERE `code` = ? AND id <> ?");
        $dupChk->execute([$code, $id]);
        if ((int)$dupChk->fetchColumn() > 0) {
            throw new RuntimeException("รหัสวัสดุ \"{$code}\" ซ้ำกับข้อมูลที่มีอยู่แล้วในทะเบียนวัสดุ");
        }

        $sets[] = "`code` = ?";
        $vals[] = $code;
    }

    if (array_key_exists('name', $data)) {
        $name = trim((string)$data['name']);
        if ($name === '') {
            throw new InvalidArgumentException('กรุณาระบุชื่อวัสดุ');
        }
        $sets[] = "`name` = ?";
        $vals[] = $name;
    }

    if (array_key_exists('barcode', $data) && trim((string)$data['barcode']) !== '') {
        $bc = trim((string)$data['barcode']);
        $bcChk = $pdo->prepare("SELECT COUNT(*) FROM `materials` WHERE `barcode` = ? AND id <> ?");
        $bcChk->execute([$bc, $id]);
        if ((int)$bcChk->fetchColumn() > 0) {
            throw new RuntimeException("บาร์โค้ด \"{$bc}\" ซ้ำกับวัสดุอื่นในทะเบียน");
        }
    }

    foreach (_materialWritableColumns() as $col) {
        if (array_key_exists($col, $data)) {
            $cast = _materialCastColumn($col, $data[$col]);
            $sets[] = "`{$col}` = ?";
            $vals[] = $cast;
            $castMap[$col] = $cast;
        }
    }

    if (array_key_exists('min_qty', $castMap) || array_key_exists('max_qty', $castMap)) {
        $minQtyChk = $castMap['min_qty'] ?? bcadd((string)$existing['min_qty'], '0', 3);
        $maxQtyChk = $castMap['max_qty'] ?? bcadd((string)$existing['max_qty'], '0', 3);
        if (bccomp($maxQtyChk, '0', 3) > 0 && bccomp($minQtyChk, $maxQtyChk, 3) > 0) {
            throw new InvalidArgumentException('จุดสั่งซื้อ (min_qty) ต้องไม่มากกว่าจำนวนสูงสุดที่เก็บ (max_qty)');
        }
    }

    if (array_key_exists('min_qty', $castMap)) {
        $sets[] = "`is_low_stock` = IF(? > 0 AND `qty_on_hand` <= ?, 1, 0)";
        $vals[] = $castMap['min_qty'];
        $vals[] = $castMap['min_qty'];
    }

    if (!$sets) {
        // ไม่มีคอลัมน์ที่รู้จักให้แก้ (เช่น $data มีแต่ qty_on_hand ที่ถูกตัดออกไปแล้ว) — ไม่ผิดพลาด แค่ไม่มีอะไรทำ
        return true;
    }

    $vals[] = $id;
    $sql  = "UPDATE `materials` SET " . implode(', ', $sets) . " WHERE id = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    // ซิงก์ค่า min_qty / max_qty / bin_location ของคลังเป้าหมายถ้ามีการส่ง warehouse_id หรือแก้คลังหลัก
    $syncWhId = isset($data['warehouse_id']) && (int)$data['warehouse_id'] > 0
        ? (int)$data['warehouse_id']
        : (int)($castMap['primary_warehouse_id'] ?? ($existing['primary_warehouse_id'] ?? 1));
    if ($syncWhId > 0 && (isset($castMap['min_qty']) || isset($castMap['max_qty']) || array_key_exists('location', $castMap) || isset($data['warehouse_id']))) {
        try {
            $wMin = $castMap['min_qty'] ?? bcadd((string)$existing['min_qty'], '0', 3);
            $wMax = $castMap['max_qty'] ?? bcadd((string)$existing['max_qty'], '0', 3);
            $wLoc = array_key_exists('location', $castMap) ? $castMap['location'] : $existing['location'];
            $wAct = $castMap['is_active'] ?? (int)$existing['is_active'];
            $wmUpd = $pdo->prepare(
                "INSERT INTO `warehouse_materials`
                    (`warehouse_id`, `material_id`, `qty_on_hand`, `min_qty`, `max_qty`, `bin_location`, `is_low_stock`, `is_active`)
                 VALUES (?, ?, '0.000', ?, ?, ?, IF(? > 0, 1, 0), ?)
                 ON DUPLICATE KEY UPDATE
                    `min_qty` = VALUES(`min_qty`),
                    `max_qty` = VALUES(`max_qty`),
                    `bin_location` = VALUES(`bin_location`),
                    `is_low_stock` = IF(VALUES(`min_qty`) > 0 AND `qty_on_hand` <= VALUES(`min_qty`), 1, 0),
                    `is_active` = VALUES(`is_active`)"
            );
            $wmUpd->execute([$syncWhId, $id, $wMin, $wMax, $wLoc, $wMin, $wAct]);
        } catch (PDOException $e) {
            // ข้ามอย่างปลอดภัย
        }
    }

    if (!empty($data['drug_specs']) && is_array($data['drug_specs'])) {
        require_once __DIR__ . '/warehouses.php';
        materialDrugSpecsSave($id, $data['drug_specs']);
    }
    if (!empty($data['lab_specs']) && is_array($data['lab_specs'])) {
        require_once __DIR__ . '/warehouses.php';
        materialLabSpecsSave($id, $data['lab_specs']);
    }

    _materialLogAudit('material_update', $id, 'แก้ไขวัสดุ', $userId);

    return true;
}

/**
 * แถวเดียวตาม id หรือ null ถ้าไม่พบ — อ่านได้แม้แถวนั้นถูก soft delete แล้ว (deleted_at IS NOT NULL)
 * เพราะเอกสารเก่า/รายการใน ledger ที่เคยอ้างถึงวัสดุนี้ต้องแสดงผลย้อนหลังได้เสมอ
 */
function materialGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT * FROM `materials` WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * รายการวัสดุ เรียงตาม code เสมอ ไม่รวมแถวที่ถูก soft delete (deleted_at IS NOT NULL)
 * เพราะนี่คือรายการสำหรับใช้งานประจำวัน (เลือกวัสดุตอนตั้งเบิก/ตั้งซื้อ) ไม่ใช่
 * ทะเบียนตรวจสอบย้อนหลัง — ต้องการดูแถวที่ถูกลบให้เรียก materialGet() ตรง ๆ ด้วย id
 *
 * ตัวกรองที่รองรับใน $filter:
 *   category_id  int    กรองตามหมวดวัสดุ
 *   is_active    bool   กรองตามสถานะใช้งาน
 *   low_stock    bool   true = คืนเฉพาะวัสดุที่ใกล้หมด — ใช้คอลัมน์ is_low_stock
 *                        (generated column) ตรง ๆ ไม่ใช่คำนวณ min_qty/qty_on_hand ในเงื่อนไข
 *                        เพื่อให้ query ใช้ index ix_mat_low ได้ (ดูคอมเมนต์ที่ประกาศตาราง
 *                        ใน src/upgrade_runner.php ว่าทำไมเปรียบเทียบคอลัมน์กับคอลัมน์ตรง ๆ
 *                        ใน WHERE ถึงใช้ index ไม่ได้)
 *   search       string ค้นหาใน code หรือ name (LIKE แบบ %คำ%)
 */
function materialList(array $filter = []): array
{
    global $pdo;

    $whId = (!empty($filter['warehouse_id']) && (int)$filter['warehouse_id'] > 0)
        ? (int)$filter['warehouse_id']
        : null;

    $where = ['m.deleted_at IS NULL'];
    $vals  = [];
    $joins = 'LEFT JOIN `material_drug_specs` ds ON ds.material_id = m.id
              LEFT JOIN `material_lab_specs` ls ON ls.material_id = m.id';
    $selectExtra = ", ds.generic_name, ds.trade_name, ds.strength, ds.dosage_form, ds.ed_type,
                      ds.drug_account, ds.is_high_alert, ds.is_narcotic, ds.tmt_code, ds.hosxp_icode,
                      ls.analyzer_model, ls.tests_per_unit, ls.open_vial_stability_days, ls.require_lot_qc";

    if ($whId !== null) {
        $joins = "LEFT JOIN `warehouse_materials` wm ON wm.material_id = m.id AND wm.warehouse_id = ?\n" . $joins;
        $vals[] = $whId;
        $selectExtra .= ", COALESCE(wm.qty_on_hand, '0.000') AS wh_qty_on_hand,
                           COALESCE(wm.min_qty, m.min_qty) AS wh_min_qty,
                           COALESCE(wm.max_qty, m.max_qty) AS wh_max_qty,
                           COALESCE(wm.bin_location, m.location) AS wh_bin_location,
                           COALESCE(wm.is_low_stock, 0) AS wh_is_low_stock";

        if (!empty($filter['stocked_only'])) {
            $where[] = '(wm.qty_on_hand > 0)';
        } elseif (empty($filter['include_all_catalog'])) {
            $where[] = '(wm.material_id IS NOT NULL OR m.primary_warehouse_id = ? OR m.category_id IN (SELECT category_id FROM `warehouse_categories` WHERE warehouse_id = ?))';
            $vals[] = $whId;
            $vals[] = $whId;
        }
    }

    if (array_key_exists('category_id', $filter) && $filter['category_id'] !== '' && $filter['category_id'] !== null) {
        $where[] = 'm.category_id = ?';
        $vals[]  = (int)$filter['category_id'];
    }

    if (array_key_exists('is_active', $filter) && $filter['is_active'] !== '' && $filter['is_active'] !== null) {
        $where[] = 'm.is_active = ?';
        $vals[]  = $filter['is_active'] ? 1 : 0;
    }

    if (!empty($filter['low_stock'])) {
        if ($whId !== null) {
            $where[] = 'wm.is_low_stock = 1';
        } else {
            $where[] = 'm.is_low_stock = 1';
        }
    }

    if (!empty($filter['ven_class'])) {
        $where[] = 'm.ven_class = ?';
        $vals[]  = strtoupper((string)$filter['ven_class']);
    }

    if (!empty($filter['search'])) {
        $where[] = '(m.code LIKE ? OR m.name LIKE ? OR m.barcode LIKE ? OR ds.generic_name LIKE ? OR ds.trade_name LIKE ?)';
        $like    = '%' . $filter['search'] . '%';
        array_push($vals, $like, $like, $like, $like, $like);
    }

    $sql = "SELECT m.*{$selectExtra}
            FROM `materials` m
            {$joins}
            WHERE " . implode(' AND ', $where) . "
            ORDER BY m.code ASC, m.id ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ปิดใช้งานวัสดุแบบถาวร (soft delete): ตั้ง deleted_at = NOW() และ is_active = 0
 * คืนจริงเมื่อพบแถวนั้นและยังไม่เคยถูกลบมาก่อน
 *
 * *** ไม่มีฟังก์ชันลบวัสดุถาวร (hard delete) ในโมดูลนี้โดยเจตนา ***
 * วัสดุที่เคยถูกเบิก/รับเข้าแม้แต่ครั้งเดียวจะถูกอ้างถึงใน stock_ledger และ
 * material_lots (ผ่าน material_id, FK เป็น ON DELETE RESTRICT) ตลอดไป — ถ้าลบแถว
 * วัสดุจริง เอกสารเก่าทุกใบที่เคยอ้างถึงวัสดุนี้จะอ่านชื่อ/รหัสไม่ได้อีกต่อไป ซึ่ง
 * ขัดกับข้อกำหนดตรวจสอบย้อนหลังของบัญชีวัสดุราชการ (ดูหัวข้อ "ทำไมแผนนี้สำคัญ
 * ที่สุดของโครงการ" ใน B01-task1-brief.md) วัสดุที่เลิกใช้แล้วให้ปิดผ่านฟังก์ชันนี้
 * แทน — แถวยังอยู่ครบ อ่านย้อนหลังผ่าน materialGet() ได้เสมอ เพียงแต่จะไม่ปรากฏใน
 * materialList() อีกต่อไป
 */
function materialSoftDelete(int $id, ?int $userId = null): bool
{
    global $pdo;

    $mat = materialGet($id);
    if ($mat === null || $mat['deleted_at'] !== null) {
        return false;
    }

    if (bccomp(bcadd((string)$mat['qty_on_hand'], '0', 3), '0', 3) > 0) {
        throw new RuntimeException(
            "ไม่สามารถลบวัสดุ \"{$mat['code']}\" ได้ เนื่องจากยังมียอดคงเหลือในคลังอยู่ {$mat['qty_on_hand']} "
            . "(กรุณาเบิกจ่ายหรือปรับยอดคงเหลือให้เป็น 0 ก่อน)"
        );
    }

    $reqChk = $pdo->prepare(
        "SELECT COUNT(*) FROM `requisition_items` ri
         JOIN `requisitions` r ON r.id = ri.requisition_id
         WHERE ri.material_id = ? AND r.status IN ('pending', 'approved')"
    );
    $reqChk->execute([$id]);
    if ((int)$reqChk->fetchColumn() > 0) {
        throw new RuntimeException(
            "ไม่สามารถลบวัสดุ \"{$mat['code']}\" ได้ เนื่องจากมีใบเบิกที่รออนุมัติหรืออนุมัติแล้วรอจ่ายค้างอยู่"
        );
    }

    $stmt = $pdo->prepare(
        "UPDATE `materials` SET deleted_at = NOW(), is_active = 0 WHERE id = ? AND deleted_at IS NULL"
    );
    $stmt->execute([$id]);
    $ok = $stmt->rowCount() > 0;

    if ($ok) {
        _materialLogAudit('material_soft_delete', $id, "ปิดใช้งานวัสดุถาวร (soft delete): {$mat['code']}", $userId);
    }

    return $ok;
}
