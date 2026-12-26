<?php
/**
 * src/modules/procurement/vendors.php
 *
 * ทะเบียนผู้ขาย + ประเมินผลงานผู้ขาย (vendors / vendor_evaluations) — D01, แผนแรกของเฟส 3
 *
 * รูปแบบ CRUD ยึดตาม materialCreate()/materialUpdate()/materialGet()/materialList()/
 * materialSoftDelete() ของ src/modules/inventory/materials.php (B01) เป๊ะทุกประการ
 */
require_once __DIR__ . '/../shared/fiscal_year.php';

function _vendorWritableColumns(): array
{
    return ['tax_id', 'vendor_type', 'address', 'phone', 'email', 'contact_person', 'is_active', 'note'];
}

function _vendorCastColumn(string $col, $value)
{
    if ($col === 'is_active') {
        return ((int)$value === 1) ? 1 : 0;
    }
    $value = is_string($value) ? trim($value) : $value;
    return ($value === '') ? null : $value;
}

function _vendorValidateCode(string $code): void
{
    if ($code === '') {
        throw new InvalidArgumentException('กรุณาระบุรหัสผู้ขาย');
    }
    if (mb_strlen($code) > 40) {
        throw new InvalidArgumentException('รหัสผู้ขายต้องไม่เกิน 40 ตัวอักษร');
    }
}

function vendorCreate(array $data, ?int $userId = null): int
{
    global $pdo;

    $code = trim((string)($data['vendor_code'] ?? ''));
    _vendorValidateCode($code);

    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อผู้ขาย');
    }

    $dupChk = $pdo->prepare("SELECT COUNT(*) FROM `vendors` WHERE `vendor_code` = ?");
    $dupChk->execute([$code]);
    if ((int)$dupChk->fetchColumn() > 0) {
        throw new RuntimeException("รหัสผู้ขาย \"{$code}\" ซ้ำกับข้อมูลที่มีอยู่แล้วในทะเบียนผู้ขาย");
    }

    $cols = ['vendor_code', 'name', 'created_by'];
    $vals = [$code, $name, $userId];
    foreach (_vendorWritableColumns() as $col) {
        if (array_key_exists($col, $data)) {
            $cols[] = $col;
            $vals[] = _vendorCastColumn($col, $data[$col]);
        }
    }

    $colList = implode(', ', array_map(fn($c) => "`{$c}`", $cols));
    $phList  = implode(', ', array_fill(0, count($cols), '?'));
    $stmt = $pdo->prepare("INSERT INTO `vendors` ({$colList}) VALUES ({$phList})");
    $stmt->execute($vals);
    $id = (int)$pdo->lastInsertId();

    logAudit('vendor_create', 'vendors', $id, "สร้างผู้ขาย {$code} — {$name}");

    return $id;
}

function vendorUpdate(int $id, array $data, ?int $userId = null): bool
{
    global $pdo;

    if (vendorGet($id) === null) {
        return false;
    }

    $sets = [];
    $vals = [];

    if (array_key_exists('vendor_code', $data)) {
        $code = trim((string)$data['vendor_code']);
        _vendorValidateCode($code);

        $dupChk = $pdo->prepare("SELECT COUNT(*) FROM `vendors` WHERE `vendor_code` = ? AND id <> ?");
        $dupChk->execute([$code, $id]);
        if ((int)$dupChk->fetchColumn() > 0) {
            throw new RuntimeException("รหัสผู้ขาย \"{$code}\" ซ้ำกับข้อมูลที่มีอยู่แล้วในทะเบียนผู้ขาย");
        }
        $sets[] = "`vendor_code` = ?";
        $vals[] = $code;
    }

    if (array_key_exists('name', $data)) {
        $name = trim((string)$data['name']);
        if ($name === '') {
            throw new InvalidArgumentException('กรุณาระบุชื่อผู้ขาย');
        }
        $sets[] = "`name` = ?";
        $vals[] = $name;
    }

    foreach (_vendorWritableColumns() as $col) {
        if (array_key_exists($col, $data)) {
            $sets[] = "`{$col}` = ?";
            $vals[] = _vendorCastColumn($col, $data[$col]);
        }
    }

    if (!$sets) {
        return true;
    }

    $vals[] = $id;
    $stmt = $pdo->prepare("UPDATE `vendors` SET " . implode(', ', $sets) . " WHERE id = ?");
    $stmt->execute($vals);

    logAudit('vendor_update', 'vendors', $id, 'แก้ไขผู้ขาย');

    return true;
}

/**
 * แถวเดียวตาม id หรือ null ถ้าไม่พบ — อ่านได้แม้ถูก soft delete แล้ว (เอกสารเก่าที่อ้างอิงผู้ขายนี้
 * ต้องแสดงผลย้อนหลังได้เสมอ เหมือน materialGet())
 */
function vendorGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT * FROM `vendors` WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/**
 * รายการผู้ขาย — filter: active_only(bool), search(string ค้นรหัส/ชื่อ/tax_id)
 * ไม่แสดงแถวที่ถูก soft delete แล้วเสมอ (ต่างจาก vendorGet() ที่ query ตรงด้วย id ยังอ่านได้)
 */
function vendorList(array $filter = []): array
{
    global $pdo;

    $where = ['deleted_at IS NULL'];
    $vals  = [];

    if (!empty($filter['active_only'])) {
        $where[] = 'is_active = 1';
    }
    if (!empty($filter['search'])) {
        $where[] = '(vendor_code LIKE ? OR name LIKE ? OR tax_id LIKE ?)';
        $term = '%' . trim((string)$filter['search']) . '%';
        $vals[] = $term;
        $vals[] = $term;
        $vals[] = $term;
    }

    $sql = "SELECT * FROM `vendors` WHERE " . implode(' AND ', $where) . " ORDER BY name";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ปิดใช้งานผู้ขาย (soft delete) — ไม่ลบแถวจริงเพราะเอกสารเก่าอาจอ้างอิงอยู่ คืน false ถ้าไม่พบ
 * หรือถูกปิดไปแล้ว
 */
function vendorSoftDelete(int $id, ?int $userId = null): bool
{
    global $pdo;

    $vendor = vendorGet($id);
    if ($vendor === null || $vendor['deleted_at'] !== null) {
        return false;
    }

    $stmt = $pdo->prepare("UPDATE `vendors` SET deleted_at = NOW(), is_active = 0 WHERE id = ?");
    $stmt->execute([$id]);

    logAudit('vendor_delete', 'vendors', $id, 'ปิดใช้งานผู้ขาย (soft delete)');

    return true;
}

/**
 * บันทึกผลการประเมินผู้ขายหนึ่งครั้ง — คะแนน 0-100 พร้อมหมายเหตุประกอบอิสระ
 */
function recordVendorEvaluation(array $data, ?int $userId = null): int
{
    global $pdo;

    $vendorId = (int)($data['vendor_id'] ?? 0);
    $vendor = vendorGet($vendorId);
    if ($vendor === null) {
        throw new InvalidArgumentException("ไม่พบผู้ขายรหัส {$vendorId}");
    }
    if ($vendor['deleted_at'] !== null) {
        throw new InvalidArgumentException("ผู้ขายรหัส {$vendorId} ถูกปิดใช้งานถาวรแล้ว ไม่สามารถบันทึกผลประเมินใหม่ได้");
    }

    $scoreRaw = $data['score'] ?? null;
    $scoreStr = is_scalar($scoreRaw) ? trim((string)$scoreRaw) : '';
    if ($scoreStr === '' || !preg_match('/^-?\d+(\.\d+)?$/', $scoreStr)) {
        throw new InvalidArgumentException('กรุณาระบุคะแนนประเมิน (score) เป็นตัวเลข');
    }
    $score = bcadd($scoreStr, '0', 2);
    if (bccomp($score, '0', 2) < 0 || bccomp($score, '100', 2) > 0) {
        throw new InvalidArgumentException("คะแนนประเมินต้องอยู่ระหว่าง 0-100 (ได้รับ {$score})");
    }

    $evaluatedDate = trim((string)($data['evaluated_date'] ?? ''));
    if ($evaluatedDate === '' || strtotime($evaluatedDate) === false) {
        throw new InvalidArgumentException('กรุณาระบุวันที่ประเมิน (evaluated_date) ให้ถูกต้อง');
    }

    $fiscalYearId = (isset($data['fiscal_year_id']) && $data['fiscal_year_id'] !== null && $data['fiscal_year_id'] !== '')
        ? (int)$data['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อน');
    }
    $fyChk = $pdo->prepare("SELECT COUNT(*) FROM `fiscal_years` WHERE id = ?");
    $fyChk->execute([$fiscalYearId]);
    if ((int)$fyChk->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    $criteriaNote = (isset($data['criteria_note']) && trim((string)$data['criteria_note']) !== '')
        ? trim((string)$data['criteria_note']) : null;
    $refType = (isset($data['ref_type']) && trim((string)$data['ref_type']) !== '') ? trim((string)$data['ref_type']) : null;
    $refId = (isset($data['ref_id']) && $data['ref_id'] !== null && $data['ref_id'] !== '') ? (int)$data['ref_id'] : null;

    $stmt = $pdo->prepare(
        "INSERT INTO `vendor_evaluations`
            (vendor_id, fiscal_year_id, ref_type, ref_id, score, criteria_note, evaluated_date, evaluated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$vendorId, $fiscalYearId, $refType, $refId, $score, $criteriaNote, $evaluatedDate, $userId]);

    return (int)$pdo->lastInsertId();
}

/**
 * ประวัติการประเมินทั้งหมดของผู้ขายหนึ่งราย เรียงวันที่ประเมินล่าสุดก่อน
 */
function vendorEvaluationsFor(int $vendorId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT * FROM `vendor_evaluations` WHERE vendor_id = ? ORDER BY evaluated_date DESC, id DESC"
    );
    $stmt->execute([$vendorId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * คะแนนเฉลี่ยของผู้ขายหนึ่งราย (ทศนิยม 2 ตำแหน่ง) หรือ null ถ้ายังไม่เคยมีการประเมินเลย
 */
function vendorAverageScore(int $vendorId): ?string
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT AVG(score) FROM `vendor_evaluations` WHERE vendor_id = ?");
    $stmt->execute([$vendorId]);
    $avg = $stmt->fetchColumn();

    return ($avg === null || $avg === false) ? null : bcadd((string)$avg, '0', 2);
}
