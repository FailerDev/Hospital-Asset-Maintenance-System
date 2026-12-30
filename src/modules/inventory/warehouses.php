<?php
// src/modules/inventory/warehouses.php — ทะเบียนคลังวัสดุ, สิทธิ์ประจำคลัง, หน่วยบรรจุ (Multi-UOM),
// ข้อมูลจำเพาะคลังยา/คลัง Lab (ISO 15189 Quarantine & Open-Vial Stability), และ KPI หน้าแรกคลังวัสดุ

require_once __DIR__ . '/../shared/permission.php';
require_once __DIR__ . '/../shared/fiscal_year.php';

function _whValidKinds(): array
{
    return ['main', 'sub', 'pcu'];
}

function _whValidProfiles(): array
{
    return ['general', 'pharmacy', 'lab', 'medical_supply', 'dental', 'maintenance', 'computer'];
}

function _whIsStrictDecimal($value): bool
{
    if ($value === null) {
        return false;
    }
    $s = trim((string)$value);
    return $s !== '' && (bool)preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $s);
}

function _whValidateCode(string $code): void
{
    if ($code === '') {
        throw new InvalidArgumentException('กรุณาระบุรหัสคลังวัสดุ');
    }
    if (mb_strlen($code) > 30) {
        throw new InvalidArgumentException('รหัสคลังวัสดุต้องยาวไม่เกิน 30 ตัวอักษร');
    }
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $code)) {
        throw new InvalidArgumentException('รหัสคลังวัสดุต้องประกอบด้วย A-Z, a-z, 0-9, _ หรือ - เท่านั้น');
    }
}

/**
 * โหลดหมวดวัสดุที่ผูกกับชุดคลังที่ระบุ คืน map warehouse_id => list<array{id,code,name_th}>
 */
function _warehouseCategoriesByIds(array $warehouseIds): array
{
    global $pdo;
    $ids = array_values(array_unique(array_filter(array_map('intval', $warehouseIds), fn($v) => $v > 0)));
    if (!$ids) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT wc.warehouse_id, mc.id, mc.code, mc.name_th
         FROM `warehouse_categories` wc
         JOIN `material_categories` mc ON mc.id = wc.category_id
         WHERE wc.warehouse_id IN ({$ph})
         ORDER BY mc.sort_order ASC, mc.id ASC"
    );
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $wid = (int)$row['warehouse_id'];
        $out[$wid][] = [
            'id'      => (int)$row['id'],
            'code'    => $row['code'],
            'name_th' => $row['name_th'],
        ];
    }
    return $out;
}

/**
 * ดึงข้อมูลคลังวัสดุ 1 คลังตาม id
 */
function warehouseGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT w.*, d.name AS department_name, pw.name_th AS parent_warehouse_name, pw.code AS parent_warehouse_code
         FROM `warehouses` w
         LEFT JOIN `departments` d ON d.id = w.department_id
         LEFT JOIN `warehouses` pw ON pw.id = w.parent_warehouse_id
         WHERE w.id = ?"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    $cats = _warehouseCategoriesByIds([(int)$row['id']])[(int)$row['id']] ?? [];
    $row['categories']   = $cats;
    $row['category_ids'] = array_map(fn($c) => (int)$c['id'], $cats);

    return $row;
}

function warehouseGetByCode(string $code): ?array
{
    global $pdo;
    $stmt = $pdo->prepare("SELECT id FROM `warehouses` WHERE code = ?");
    $stmt->execute([trim($code)]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : warehouseGet((int)$id);
}

/**
 * รายการคลังวัสดุทั้งหมด
 * filter: active_only (bool), warehouse_kind (string), profile_type (string)
 */
function warehouseList(array $filter = []): array
{
    global $pdo;

    $where = ['1=1'];
    $vals  = [];

    if (!empty($filter['active_only'])) {
        $where[] = 'w.is_active = 1';
    }
    if (!empty($filter['warehouse_kind'])) {
        $where[] = 'w.warehouse_kind = ?';
        $vals[]  = (string)$filter['warehouse_kind'];
    }
    if (!empty($filter['profile_type'])) {
        $where[] = 'w.profile_type = ?';
        $vals[]  = (string)$filter['profile_type'];
    }

    $sql = "SELECT w.*, d.name AS department_name, pw.name_th AS parent_warehouse_name, pw.code AS parent_warehouse_code
            FROM `warehouses` w
            LEFT JOIN `departments` d ON d.id = w.department_id
            LEFT JOIN `warehouses` pw ON pw.id = w.parent_warehouse_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY w.sort_order ASC, w.id ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $catMap = _warehouseCategoriesByIds(array_map(fn($r) => (int)$r['id'], $rows));
    foreach ($rows as &$r) {
        $wid = (int)$r['id'];
        $cats = $catMap[$wid] ?? [];
        $r['categories']   = $cats;
        $r['category_ids'] = array_map(fn($c) => (int)$c['id'], $cats);
    }
    unset($r);

    return $rows;
}

/**
 * ผูกหมวดวัสดุประจำคลัง
 */
function warehouseSetCategories(int $warehouseId, array $categoryIds): void
{
    global $pdo;

    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $categoryIds), fn($v) => $v > 0)));
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare("DELETE FROM `warehouse_categories` WHERE warehouse_id = ?")->execute([$warehouseId]);
        if ($cleanIds) {
            $ins = $pdo->prepare("INSERT IGNORE INTO `warehouse_categories` (warehouse_id, category_id) VALUES (?, ?)");
            foreach ($cleanIds as $cid) {
                $ins->execute([$warehouseId, $cid]);
            }
        }
        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * สร้างคลังวัสดุใหม่
 */
function warehouseCreate(array $data, ?int $userId = null): int
{
    global $pdo;

    $code = strtoupper(trim((string)($data['code'] ?? '')));
    _whValidateCode($code);

    $nameTh = trim((string)($data['name_th'] ?? ''));
    if ($nameTh === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อคลังวัสดุ');
    }

    $kind = (string)($data['warehouse_kind'] ?? 'main');
    if (!in_array($kind, _whValidKinds(), true)) {
        throw new InvalidArgumentException("ประเภทระดับคลังไม่ถูกต้อง: {$kind}");
    }

    $profile = (string)($data['profile_type'] ?? 'general');
    if (!in_array($profile, _whValidProfiles(), true)) {
        throw new InvalidArgumentException("โปรไฟล์คลังไม่ถูกต้อง: {$profile}");
    }

    $dup = $pdo->prepare("SELECT COUNT(*) FROM `warehouses` WHERE code = ?");
    $dup->execute([$code]);
    if ((int)$dup->fetchColumn() > 0) {
        throw new RuntimeException("รหัสคลัง \"{$code}\" ซ้ำกับคลังที่มีอยู่แล้ว");
    }

    $parentId = (!empty($data['parent_warehouse_id'])) ? (int)$data['parent_warehouse_id'] : null;
    if ($parentId !== null && warehouseGet($parentId) === null) {
        throw new InvalidArgumentException("ไม่พบคลังแม่รหัส {$parentId}");
    }

    $deptId = (!empty($data['department_id'])) ? (int)$data['department_id'] : null;
    $docPrefix = isset($data['doc_prefix']) && trim((string)$data['doc_prefix']) !== '' ? mb_substr(trim((string)$data['doc_prefix']), 0, 15) : null;
    $reqLot = !empty($data['require_lot_no']) ? 1 : 0;
    $reqExp = !empty($data['require_expiry_date']) ? 1 : 0;
    $defQuar = !empty($data['default_quarantine_on_receive']) ? 1 : 0;
    $blockExp = array_key_exists('block_expired_issue', $data) ? (!empty($data['block_expired_issue']) ? 1 : 0) : ($reqExp ? 1 : 0);
    $warnCrit = max(1, (int)($data['expiry_warn_days_critical'] ?? 30));
    $warnWarn = max($warnCrit, (int)($data['expiry_warn_days_warn'] ?? 90));
    $warnNote = max($warnWarn, (int)($data['expiry_warn_days_notice'] ?? 180));
    $icon = isset($data['icon']) && trim((string)$data['icon']) !== '' ? trim((string)$data['icon']) : 'fa-solid fa-warehouse';
    $tone = isset($data['theme_tone']) && trim((string)$data['theme_tone']) !== '' ? trim((string)$data['theme_tone']) : 'brand';
    $sortOrder = (int)($data['sort_order'] ?? 50);
    $isActive = array_key_exists('is_active', $data) ? (!empty($data['is_active']) ? 1 : 0) : 1;
    $note = isset($data['note']) && trim((string)$data['note']) !== '' ? mb_substr(trim((string)$data['note']), 0, 500) : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO `warehouses`
                (code, name_th, warehouse_kind, profile_type, parent_warehouse_id, department_id, doc_prefix,
                 require_lot_no, require_expiry_date, default_quarantine_on_receive, block_expired_issue,
                 expiry_warn_days_critical, expiry_warn_days_warn, expiry_warn_days_notice,
                 icon, theme_tone, sort_order, is_active, note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $code, $nameTh, $kind, $profile, $parentId, $deptId, $docPrefix,
            $reqLot, $reqExp, $defQuar, $blockExp,
            $warnCrit, $warnWarn, $warnNote,
            $icon, $tone, $sortOrder, $isActive, $note,
        ]);
        $id = (int)$pdo->lastInsertId();

        if (isset($data['category_ids']) && is_array($data['category_ids'])) {
            warehouseSetCategories($id, $data['category_ids']);
        }

        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if (function_exists('logAudit')) {
        logAudit('warehouse_create', 'warehouses', $id, "สร้างคลังวัสดุ {$code} — {$nameTh}");
    }
    return $id;
}

/**
 * แก้ไขข้อมูลคลังวัสดุ
 */
function warehouseUpdate(int $id, array $data, ?int $userId = null): bool
{
    global $pdo;

    $existing = warehouseGet($id);
    if ($existing === null) {
        return false;
    }

    $code = array_key_exists('code', $data) ? strtoupper(trim((string)$data['code'])) : $existing['code'];
    _whValidateCode($code);

    $dup = $pdo->prepare("SELECT COUNT(*) FROM `warehouses` WHERE code = ? AND id <> ?");
    $dup->execute([$code, $id]);
    if ((int)$dup->fetchColumn() > 0) {
        throw new RuntimeException("รหัสคลัง \"{$code}\" ซ้ำกับคลังอื่น");
    }

    $nameTh = array_key_exists('name_th', $data) ? trim((string)$data['name_th']) : $existing['name_th'];
    if ($nameTh === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อคลังวัสดุ');
    }

    $kind = array_key_exists('warehouse_kind', $data) ? (string)$data['warehouse_kind'] : $existing['warehouse_kind'];
    if (!in_array($kind, _whValidKinds(), true)) {
        throw new InvalidArgumentException("ประเภทระดับคลังไม่ถูกต้อง: {$kind}");
    }

    $profile = array_key_exists('profile_type', $data) ? (string)$data['profile_type'] : $existing['profile_type'];
    if (!in_array($profile, _whValidProfiles(), true)) {
        throw new InvalidArgumentException("โปรไฟล์คลังไม่ถูกต้อง: {$profile}");
    }

    $parentId = array_key_exists('parent_warehouse_id', $data)
        ? (!empty($data['parent_warehouse_id']) ? (int)$data['parent_warehouse_id'] : null)
        : ($existing['parent_warehouse_id'] !== null ? (int)$existing['parent_warehouse_id'] : null);
    if ($parentId === $id) {
        throw new InvalidArgumentException('คลังแม่ต้องไม่ใช่คลังตัวเอง');
    }

    $deptId = array_key_exists('department_id', $data)
        ? (!empty($data['department_id']) ? (int)$data['department_id'] : null)
        : ($existing['department_id'] !== null ? (int)$existing['department_id'] : null);

    $docPrefix = array_key_exists('doc_prefix', $data)
        ? (trim((string)$data['doc_prefix']) !== '' ? mb_substr(trim((string)$data['doc_prefix']), 0, 15) : null)
        : $existing['doc_prefix'];

    $reqLot = array_key_exists('require_lot_no', $data) ? (!empty($data['require_lot_no']) ? 1 : 0) : (int)$existing['require_lot_no'];
    $reqExp = array_key_exists('require_expiry_date', $data) ? (!empty($data['require_expiry_date']) ? 1 : 0) : (int)$existing['require_expiry_date'];
    $defQuar = array_key_exists('default_quarantine_on_receive', $data) ? (!empty($data['default_quarantine_on_receive']) ? 1 : 0) : (int)$existing['default_quarantine_on_receive'];
    $blockExp = array_key_exists('block_expired_issue', $data) ? (!empty($data['block_expired_issue']) ? 1 : 0) : (int)$existing['block_expired_issue'];
    $warnCrit = max(1, (int)($data['expiry_warn_days_critical'] ?? $existing['expiry_warn_days_critical']));
    $warnWarn = max($warnCrit, (int)($data['expiry_warn_days_warn'] ?? $existing['expiry_warn_days_warn']));
    $warnNote = max($warnWarn, (int)($data['expiry_warn_days_notice'] ?? $existing['expiry_warn_days_notice']));
    $icon = array_key_exists('icon', $data) && trim((string)$data['icon']) !== '' ? trim((string)$data['icon']) : $existing['icon'];
    $tone = array_key_exists('theme_tone', $data) && trim((string)$data['theme_tone']) !== '' ? trim((string)$data['theme_tone']) : $existing['theme_tone'];
    $sortOrder = array_key_exists('sort_order', $data) ? (int)$data['sort_order'] : (int)$existing['sort_order'];
    $isActive = array_key_exists('is_active', $data) ? (!empty($data['is_active']) ? 1 : 0) : (int)$existing['is_active'];
    $note = array_key_exists('note', $data)
        ? (trim((string)$data['note']) !== '' ? mb_substr(trim((string)$data['note']), 0, 500) : null)
        : $existing['note'];

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare(
            "UPDATE `warehouses` SET
                code = ?, name_th = ?, warehouse_kind = ?, profile_type = ?, parent_warehouse_id = ?,
                department_id = ?, doc_prefix = ?, require_lot_no = ?, require_expiry_date = ?,
                default_quarantine_on_receive = ?, block_expired_issue = ?,
                expiry_warn_days_critical = ?, expiry_warn_days_warn = ?, expiry_warn_days_notice = ?,
                icon = ?, theme_tone = ?, sort_order = ?, is_active = ?, note = ?
             WHERE id = ?"
        );
        $stmt->execute([
            $code, $nameTh, $kind, $profile, $parentId, $deptId, $docPrefix,
            $reqLot, $reqExp, $defQuar, $blockExp,
            $warnCrit, $warnWarn, $warnNote,
            $icon, $tone, $sortOrder, $isActive, $note, $id,
        ]);

        if (isset($data['category_ids']) && is_array($data['category_ids'])) {
            warehouseSetCategories($id, $data['category_ids']);
        }

        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if (function_exists('logAudit')) {
        logAudit('warehouse_update', 'warehouses', $id, "แก้ไขคลังวัสดุ {$code} — {$nameTh}");
    }
    return true;
}

// =========================================================================
// สิทธิ์ประจำคลัง (User-Warehouse RBAC) & Sticky Session Context
// =========================================================================

/**
 * รายการคลังที่เปิดใช้งานซึ่งผู้ใช้มีสิทธิ์ดำเนินการตาม $permCode
 */
function userAllowedWarehouses(?int $userId = null, string $permCode = 'inventory.material.view'): array
{
    $all = warehouseList(['active_only' => true]);
    return array_values(array_filter($all, fn($w) => canOnWarehouse($permCode, (int)$w['id'], $userId)));
}

/**
 * รายชื่อผู้ใช้ที่ได้รับมอบหมายดูแลคลังนี้
 */
function warehouseUsersList(int $warehouseId): array
{
    global $pdo;
    $stmt = $pdo->prepare(
        "SELECT uw.*, u.username, u.fullname, u.position, u.department, d.name AS department_name
         FROM `user_warehouses` uw
         JOIN `users` u ON u.id = uw.user_id
         LEFT JOIN `departments` d ON d.id = u.department_id
         WHERE uw.warehouse_id = ?
         ORDER BY FIELD(uw.access_level, 'manager','approver','operator','viewer'), u.fullname ASC"
    );
    $stmt->execute([$warehouseId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * กำหนดหรือแก้ไขสิทธิ์ผู้ใช้ประจำคลัง
 */
function userWarehouseAssign(int $userId, int $warehouseId, array $perms = [], ?int $actorId = null): void
{
    global $pdo;

    if (warehouseGet($warehouseId) === null) {
        throw new InvalidArgumentException("ไม่พบคลังวัสดุรหัส {$warehouseId}");
    }
    $uChk = $pdo->prepare("SELECT COUNT(*) FROM `users` WHERE id = ?");
    $uChk->execute([$userId]);
    if ((int)$uChk->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบผู้ใช้รหัส {$userId}");
    }

    $level = (string)($perms['access_level'] ?? 'operator');
    if (!in_array($level, ['viewer', 'operator', 'approver', 'manager'], true)) {
        throw new InvalidArgumentException("ระดับสิทธิ์ประจำคลังไม่ถูกต้อง: {$level}");
    }

    $canReceive = array_key_exists('can_receive', $perms) ? (!empty($perms['can_receive']) ? 1 : 0) : ($level !== 'viewer' ? 1 : 0);
    $canIssue   = array_key_exists('can_issue', $perms)   ? (!empty($perms['can_issue']) ? 1 : 0)   : ($level !== 'viewer' ? 1 : 0);
    $canApprove = array_key_exists('can_approve', $perms) ? (!empty($perms['can_approve']) ? 1 : 0) : (in_array($level, ['approver', 'manager'], true) ? 1 : 0);
    $canCount   = array_key_exists('can_count', $perms)   ? (!empty($perms['can_count']) ? 1 : 0)   : ($level !== 'viewer' ? 1 : 0);
    $canClose   = array_key_exists('can_close_period', $perms) ? (!empty($perms['can_close_period']) ? 1 : 0) : ($level === 'manager' ? 1 : 0);
    $isDefault  = !empty($perms['is_default']) ? 1 : 0;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        if ($isDefault === 1) {
            $pdo->prepare("UPDATE `user_warehouses` SET is_default = 0 WHERE user_id = ?")->execute([$userId]);
        }
        $stmt = $pdo->prepare(
            "INSERT INTO `user_warehouses`
                (user_id, warehouse_id, access_level, can_receive, can_issue, can_approve, can_count, can_close_period, is_default)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                access_level = VALUES(access_level),
                can_receive = VALUES(can_receive),
                can_issue = VALUES(can_issue),
                can_approve = VALUES(can_approve),
                can_count = VALUES(can_count),
                can_close_period = VALUES(can_close_period),
                is_default = VALUES(is_default)"
        );
        $stmt->execute([$userId, $warehouseId, $level, $canReceive, $canIssue, $canApprove, $canCount, $canClose, $isDefault]);

        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    userWarehouseGrants($userId, true);
    if (function_exists('logAudit')) {
        logAudit('user_warehouse_assign', 'user_warehouses', $warehouseId, "กำหนดสิทธิ์ผู้ใช้ #{$userId} บนคลัง #{$warehouseId} ({$level})");
    }
}

function userWarehouseRevoke(int $userId, int $warehouseId, ?int $actorId = null): bool
{
    global $pdo;
    $stmt = $pdo->prepare("DELETE FROM `user_warehouses` WHERE user_id = ? AND warehouse_id = ?");
    $stmt->execute([$userId, $warehouseId]);
    $ok = $stmt->rowCount() > 0;
    userWarehouseGrants($userId, true);
    if ($ok && function_exists('logAudit')) {
        logAudit('user_warehouse_revoke', 'user_warehouses', $warehouseId, "เพิกถอนสิทธิ์ผู้ใช้ #{$userId} จากคลัง #{$warehouseId}");
    }
    return $ok;
}

/**
 * หาคลังหลักเริ่มต้นของผู้ใช้ตามสิทธิ์ Strict Whitelist:
 * 1. คลังที่ตั้ง is_default = 1 ใน user_warehouses (และยังเปิดใช้งาน + มีสิทธิ์)
 * 2. คลังที่ตรงกับ department_id ของผู้ใช้ (เฉพาะที่อยู่ในรายการที่ผู้ใช้มีสิทธิ์)
 * 3. คลังแรกที่ผู้ใช้มีสิทธิ์
 * 4. คืน 0 เมื่อผู้ใช้ไม่มีคลังที่ได้รับอนุญาตเลย
 */
function defaultWarehouseIdForUser(?int $userId = null): int
{
    global $pdo;

    $userId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0);
    if ($userId <= 0) {
        return 0;
    }

    $allowed = userAllowedWarehouses($userId, 'inventory.material.view');
    if (empty($allowed)) {
        return 0;
    }
    $allowedIds = array_map(fn($w) => (int)$w['id'], $allowed);
    $allowedSet = array_flip($allowedIds);

    $grants = userWarehouseGrants($userId);
    foreach ($grants as $wid => $g) {
        $widInt = (int)$wid;
        if ((int)($g['is_default'] ?? 0) === 1 && isset($allowedSet[$widInt])) {
            return $widInt;
        }
    }

    try {
        $uStmt = $pdo->prepare("SELECT department_id FROM `users` WHERE id = ?");
        $uStmt->execute([$userId]);
        $deptId = $uStmt->fetchColumn();
        if ($deptId !== false && $deptId !== null) {
            $wStmt = $pdo->prepare(
                "SELECT id FROM `warehouses`
                 WHERE department_id = ? AND is_active = 1
                 ORDER BY FIELD(warehouse_kind, 'main','sub','pcu'), sort_order ASC, id ASC"
            );
            $wStmt->execute([(int)$deptId]);
            foreach ($wStmt->fetchAll(PDO::FETCH_COLUMN) as $matchedWh) {
                $matchedId = (int)$matchedWh;
                if (isset($allowedSet[$matchedId])) {
                    return $matchedId;
                }
            }
        }
    } catch (Throwable $e) {
        // fallback ด้านล่าง
    }

    return $allowedIds[0];
}

/**
 * ตั้งค่าคลังปัจจุบันใน session
 * ส่ง null หรือ 0 เพื่อเลือกโหมด "ภาพรวมทุกคลัง (All Warehouses)"
 */
function setActiveWarehouse(?int $warehouseId): bool
{
    if ($warehouseId === null || $warehouseId === 0) {
        $_SESSION['active_warehouse_id'] = 0;
        return true;
    }
    $wh = warehouseGet($warehouseId);
    if ($wh === null || (int)$wh['is_active'] !== 1) {
        return false;
    }
    $_SESSION['active_warehouse_id'] = (int)$wh['id'];
    return true;
}

/**
 * อ่านค่าคลังที่เลือกจาก query string (?switch_wh=, ?wh= หรือ ?warehouse_id=) แล้วซิงก์เข้า session อัตโนมัติ
 * ปฏิเสธคลังที่ผู้ใช้ไม่มีสิทธิ์ และอนุญาตโหมดภาพรวมทุกคลัง (null) เฉพาะผู้ที่มีสิทธิ์ global หรือมีสิทธิ์มากกว่า 1 คลังเท่านั้น
 * คืน ?int (null = ภาพรวมทุกคลัง, >0 = เฉพาะคลังนั้น, 0 = ไม่มีสิทธิ์เข้าคลังใดเลย)
 */
function activeWarehouseSelection(?int $userId = null, bool $syncFromGet = true): ?int
{
    $allowed    = userAllowedWarehouses($userId, 'inventory.material.view');
    $allowedIds = array_map(fn($w) => (int)$w['id'], $allowed);
    $canAll     = hasGlobalWarehouseAccess($userId) || count($allowedIds) > 1;

    if ($syncFromGet) {
        $raw = $_GET['switch_wh'] ?? ($_GET['wh'] ?? ($_GET['warehouse_id'] ?? null));
        if ($raw !== null && $raw !== '') {
            $rawStr = (string)$raw;
            if ($rawStr === 'all' || $rawStr === '0') {
                if ($canAll) {
                    setActiveWarehouse(0);
                }
            } elseif (ctype_digit($rawStr) && (int)$rawStr > 0) {
                $reqId = (int)$rawStr;
                if (in_array($reqId, $allowedIds, true)) {
                    setActiveWarehouse($reqId);
                }
            }
        }
    }

    if (isset($_SESSION['active_warehouse_id'])) {
        $v = (int)$_SESSION['active_warehouse_id'];
        if ($v === 0) {
            if ($canAll) {
                return null;
            }
        } elseif ($v > 0 && in_array($v, $allowedIds, true)) {
            return $v;
        }
    }

    // สำหรับ admin / supply_head ค่าเริ่มต้นบน Hub คือดูภาพรวมทุกคลัง (null) ส่วนเจ้าหน้าที่คลังเฉพาะทางเข้าคลังหลักของตนทันที
    if (hasGlobalWarehouseAccess($userId)) {
        return null;
    }
    if (empty($allowedIds)) {
        return 0;
    }
    return defaultWarehouseIdForUser($userId);
}

/**
 * คืน warehouse_id ที่เป็นตัวเลข > 0 เสมอ (สำหรับฟอร์มบันทึกเอกสาร เช่น รับเข้า/ตรวจนับ/ขอเบิก)
 */
function activeWarehouseId(?int $userId = null): int
{
    $sel = activeWarehouseSelection($userId, true);
    return ($sel !== null && $sel > 0) ? $sel : defaultWarehouseIdForUser($userId);
}

// =========================================================================
// Multi-UOM (material_units), Per-Warehouse Stock Config & Drug/Lab Specs
// =========================================================================

function materialUnitsList(int $materialId): array
{
    global $pdo;
    $stmt = $pdo->prepare(
        "SELECT mu.*, u.code AS unit_code, u.name_th AS unit_name
         FROM `material_units` mu
         JOIN `units` u ON u.id = mu.unit_id
         WHERE mu.material_id = ?
         ORDER BY mu.conversion_factor ASC, mu.id ASC"
    );
    $stmt->execute([$materialId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function materialUnitSave(int $materialId, array $data): int
{
    global $pdo;

    $unitId = (int)($data['unit_id'] ?? 0);
    if ($unitId <= 0) {
        throw new InvalidArgumentException('กรุณาระบุหน่วยบรรจุ');
    }

    $factorRaw = $data['conversion_factor'] ?? null;
    if (!_whIsStrictDecimal($factorRaw)) {
        throw new InvalidArgumentException('ตัวคูณแปลงหน่วย (conversion_factor) ต้องเป็นตัวเลขทศนิยม');
    }
    $factor = bcadd(trim((string)$factorRaw), '0', 4);
    if (bccomp($factor, '0', 4) <= 0) {
        throw new InvalidArgumentException('ตัวคูณแปลงหน่วยต้องมากกว่า 0');
    }

    $barcode = isset($data['barcode']) && trim((string)$data['barcode']) !== '' ? trim((string)$data['barcode']) : null;
    if ($barcode !== null) {
        $dup = $pdo->prepare("SELECT material_id FROM `material_units` WHERE barcode = ? AND NOT (material_id = ? AND unit_id = ?)");
        $dup->execute([$barcode, $materialId, $unitId]);
        if ($dup->fetchColumn() !== false) {
            throw new RuntimeException("บาร์โค้ดหน่วยบรรจุ \"{$barcode}\" ซ้ำกับรายการอื่น");
        }
    }

    $lastPackCost = null;
    if (isset($data['last_pack_cost']) && trim((string)$data['last_pack_cost']) !== '') {
        if (!_whIsStrictDecimal($data['last_pack_cost'])) {
            throw new InvalidArgumentException('ราคาต่อแพ็คล่าสุดต้องเป็นตัวเลข');
        }
        $lastPackCost = bcadd(trim((string)$data['last_pack_cost']), '0', 4);
    }

    $defRcv = !empty($data['is_default_receive']) ? 1 : 0;
    $defIss = !empty($data['is_default_issue']) ? 1 : 0;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        if ($defRcv === 1) {
            $pdo->prepare("UPDATE `material_units` SET is_default_receive = 0 WHERE material_id = ?")->execute([$materialId]);
        }
        if ($defIss === 1) {
            $pdo->prepare("UPDATE `material_units` SET is_default_issue = 0 WHERE material_id = ?")->execute([$materialId]);
        }

        $stmt = $pdo->prepare(
            "INSERT INTO `material_units`
                (material_id, unit_id, conversion_factor, barcode, last_pack_cost, is_default_receive, is_default_issue)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                conversion_factor = VALUES(conversion_factor),
                barcode = VALUES(barcode),
                last_pack_cost = COALESCE(VALUES(last_pack_cost), last_pack_cost),
                is_default_receive = VALUES(is_default_receive),
                is_default_issue = VALUES(is_default_issue)"
        );
        $stmt->execute([$materialId, $unitId, $factor, $barcode, $lastPackCost, $defRcv, $defIss]);

        $idStmt = $pdo->prepare("SELECT id FROM `material_units` WHERE material_id = ? AND unit_id = ?");
        $idStmt->execute([$materialId, $unitId]);
        $id = (int)$idStmt->fetchColumn();

        if ($owns) {
            $pdo->commit();
        }
        return $id;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function materialUnitDelete(int $id): bool
{
    global $pdo;
    $stmt = $pdo->prepare("DELETE FROM `material_units` WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->rowCount() > 0;
}

/**
 * ค้นหาวัสดุด้วยรหัส / ชื่อ / ชื่อสามัญทางยา / บาร์โค้ดชิ้น / บาร์โค้ดกล่อง สำหรับ Search & Barcode Scanner
 */
function materialLookupByCodeOrBarcode(string $query, ?int $warehouseId = null, int $limit = 30): array
{
    global $pdo;

    $q = trim($query);
    if ($q === '') {
        return [];
    }

    $whJoin = '';
    $vals = [];
    if ($warehouseId !== null && $warehouseId > 0) {
        $whJoin = 'LEFT JOIN `warehouse_materials` wm ON wm.material_id = m.id AND wm.warehouse_id = ?';
        $vals[] = $warehouseId;
    } else {
        $whJoin = 'LEFT JOIN `warehouse_materials` wm ON wm.material_id = m.id AND wm.warehouse_id = 1';
    }

    $like = '%' . $q . '%';
    array_push($vals, $q, $q, $q, $like, $like, $like, $like);

    $limit = max(1, min(100, $limit));
    $sql = "SELECT DISTINCT m.*,
                   u.name_th AS base_unit_name,
                   COALESCE(wm.qty_on_hand, '0.000') AS wh_qty_on_hand,
                   wm.bin_location AS wh_bin_location,
                   ds.generic_name, ds.trade_name, ds.strength, ds.is_high_alert, ds.is_narcotic,
                   ls.tests_per_unit, ls.open_vial_stability_days, ls.require_lot_qc,
                   mu_exact.unit_id AS matched_pack_unit_id,
                   mu_exact.conversion_factor AS matched_conversion_factor,
                   mu_exact.last_pack_cost AS matched_pack_cost
            FROM `materials` m
            LEFT JOIN `units` u ON u.id = m.unit_id
            {$whJoin}
            LEFT JOIN `material_drug_specs` ds ON ds.material_id = m.id
            LEFT JOIN `material_lab_specs` ls ON ls.material_id = m.id
            LEFT JOIN `material_units` mu_exact ON mu_exact.material_id = m.id AND mu_exact.barcode = ?
            WHERE m.deleted_at IS NULL AND m.is_active = 1
              AND (m.code = ? OR m.barcode = ?
                   OR mu_exact.id IS NOT NULL
                   OR m.code LIKE ? OR m.name LIKE ?
                   OR ds.generic_name LIKE ? OR ds.trade_name LIKE ?)
            ORDER BY (m.code = " . $pdo->quote($q) . " OR m.barcode = " . $pdo->quote($q) . " OR mu_exact.id IS NOT NULL) DESC,
                     m.code ASC
            LIMIT {$limit}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$r) {
        $r['units'] = materialUnitsList((int)$r['id']);
    }
    unset($r);

    return $rows;
}

function warehouseMaterialGet(int $warehouseId, int $materialId): ?array
{
    global $pdo;
    $stmt = $pdo->prepare("SELECT * FROM `warehouse_materials` WHERE warehouse_id = ? AND material_id = ?");
    $stmt->execute([$warehouseId, $materialId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function warehouseMaterialSaveConfig(int $warehouseId, int $materialId, array $cfg): void
{
    global $pdo;

    $minRaw = $cfg['min_qty'] ?? '0';
    $maxRaw = $cfg['max_qty'] ?? '0';
    if (!_whIsStrictDecimal($minRaw) || !_whIsStrictDecimal($maxRaw)) {
        throw new InvalidArgumentException('ค่า min_qty และ max_qty ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง');
    }
    $minQty = bcadd(trim((string)$minRaw), '0', 3);
    $maxQty = bcadd(trim((string)$maxRaw), '0', 3);
    if (bccomp($minQty, '0', 3) < 0 || bccomp($maxQty, '0', 3) < 0) {
        throw new InvalidArgumentException('ค่า min_qty และ max_qty ต้องไม่ติดลบ');
    }
    if (bccomp($maxQty, '0', 3) > 0 && bccomp($minQty, $maxQty, 3) > 0) {
        throw new InvalidArgumentException('จุดสั่งซื้อ (min_qty) ต้องไม่มากกว่าจำนวนสูงสุด (max_qty)');
    }

    $bin = isset($cfg['bin_location']) && trim((string)$cfg['bin_location']) !== ''
        ? mb_substr(trim((string)$cfg['bin_location']), 0, 150) : null;
    $isActive = array_key_exists('is_active', $cfg) ? (!empty($cfg['is_active']) ? 1 : 0) : 1;

    $stmt = $pdo->prepare(
        "INSERT INTO `warehouse_materials`
            (warehouse_id, material_id, qty_on_hand, min_qty, max_qty, bin_location, is_low_stock, is_active)
         VALUES (?, ?, '0.000', ?, ?, ?, IF(? > 0, 1, 0), ?)
         ON DUPLICATE KEY UPDATE
            min_qty = VALUES(min_qty),
            max_qty = VALUES(max_qty),
            bin_location = VALUES(bin_location),
            is_low_stock = IF(VALUES(min_qty) > 0 AND `qty_on_hand` <= VALUES(min_qty), 1, 0),
            is_active = VALUES(is_active)"
    );
    $stmt->execute([$warehouseId, $materialId, $minQty, $maxQty, $bin, $minQty, $isActive]);
}

function materialSpecsGet(int $materialId): array
{
    global $pdo;
    $dStmt = $pdo->prepare("SELECT * FROM `material_drug_specs` WHERE material_id = ?");
    $dStmt->execute([$materialId]);
    $drug = $dStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $lStmt = $pdo->prepare("SELECT * FROM `material_lab_specs` WHERE material_id = ?");
    $lStmt->execute([$materialId]);
    $lab = $lStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    return ['drug' => $drug, 'lab' => $lab];
}

function materialDrugSpecsSave(int $materialId, array $data): void
{
    global $pdo;
    $edType = isset($data['ed_type']) && in_array($data['ed_type'], ['ED', 'NED'], true) ? $data['ed_type'] : null;
    $stmt = $pdo->prepare(
        "INSERT INTO `material_drug_specs`
            (material_id, generic_name, trade_name, strength, dosage_form, ed_type, drug_account, is_high_alert, is_narcotic, tmt_code, hosxp_icode)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            generic_name = VALUES(generic_name),
            trade_name = VALUES(trade_name),
            strength = VALUES(strength),
            dosage_form = VALUES(dosage_form),
            ed_type = VALUES(ed_type),
            drug_account = VALUES(drug_account),
            is_high_alert = VALUES(is_high_alert),
            is_narcotic = VALUES(is_narcotic),
            tmt_code = VALUES(tmt_code),
            hosxp_icode = VALUES(hosxp_icode)"
    );
    $clean = fn($k, $len) => (isset($data[$k]) && trim((string)$data[$k]) !== '') ? mb_substr(trim((string)$data[$k]), 0, $len) : null;
    $stmt->execute([
        $materialId,
        $clean('generic_name', 255),
        $clean('trade_name', 255),
        $clean('strength', 100),
        $clean('dosage_form', 100),
        $edType,
        $clean('drug_account', 10),
        !empty($data['is_high_alert']) ? 1 : 0,
        !empty($data['is_narcotic']) ? 1 : 0,
        $clean('tmt_code', 30),
        $clean('hosxp_icode', 30),
    ]);
}

function materialLabSpecsSave(int $materialId, array $data): void
{
    global $pdo;
    $clean = fn($k, $len) => (isset($data[$k]) && trim((string)$data[$k]) !== '') ? mb_substr(trim((string)$data[$k]), 0, $len) : null;
    $tests = (!empty($data['tests_per_unit']) && (int)$data['tests_per_unit'] > 0) ? (int)$data['tests_per_unit'] : null;
    $stab  = (!empty($data['open_vial_stability_days']) && (int)$data['open_vial_stability_days'] > 0) ? (int)$data['open_vial_stability_days'] : null;
    $reqQc = array_key_exists('require_lot_qc', $data) ? (!empty($data['require_lot_qc']) ? 1 : 0) : 1;

    $stmt = $pdo->prepare(
        "INSERT INTO `material_lab_specs`
            (material_id, analyzer_model, tests_per_unit, open_vial_stability_days, require_lot_qc, storage_note)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            analyzer_model = VALUES(analyzer_model),
            tests_per_unit = VALUES(tests_per_unit),
            open_vial_stability_days = VALUES(open_vial_stability_days),
            require_lot_qc = VALUES(require_lot_qc),
            storage_note = VALUES(storage_note)"
    );
    $stmt->execute([$materialId, $clean('analyzer_model', 150), $tests, $stab, $reqQc, $clean('storage_note', 255)]);
}

// =========================================================================
// ISO 15189 Lab Lot Quarantine / QC Release & Open-Vial Stability
// =========================================================================

/**
 * ปลดล็อกล็อตกักกัน (Quarantine -> Available) หรือสั่งระงับ/เรียกคืนล็อต (Hold / Recall)
 * $decision: 'pass' | 'hold' | 'recall' | 'quarantine'
 */
function releaseLotQc(int $lotId, string $decision, ?string $qcNote = null, ?int $userId = null): void
{
    global $pdo;

    $statusMap = [
        'pass'       => 'available',
        'available'  => 'available',
        'hold'       => 'hold',
        'recall'     => 'recalled',
        'recalled'   => 'recalled',
        'quarantine' => 'quarantine',
    ];
    if (!isset($statusMap[$decision])) {
        throw new InvalidArgumentException("ผลการพิจารณา QC ของล็อตไม่ถูกต้อง: {$decision}");
    }
    $newStatus = $statusMap[$decision];
    $noteClean = ($qcNote !== null && trim($qcNote) !== '') ? mb_substr(trim($qcNote), 0, 255) : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $lock = $pdo->prepare("SELECT id, warehouse_id, material_id, lot_no, qty_remaining FROM `material_lots` WHERE id = ? FOR UPDATE");
        $lock->execute([$lotId]);
        $lot = $lock->fetch(PDO::FETCH_ASSOC);
        if ($lot === false) {
            throw new InvalidArgumentException("ไม่พบล็อตรหัส {$lotId}");
        }

        $hasQty = bccomp(bcadd((string)$lot['qty_remaining'], '0', 3), '0', 3) > 0;
        $isAvail = ($hasQty && $newStatus === 'available') ? 1 : 0;

        $upd = $pdo->prepare(
            "UPDATE `material_lots`
             SET lot_status = ?, is_available = ?,
                 qc_passed_at = IF(? = 'available', NOW(), qc_passed_at),
                 qc_passed_by = IF(? = 'available', ?, qc_passed_by),
                 qc_note = COALESCE(?, qc_note)
             WHERE id = ?"
        );
        $upd->execute([$newStatus, $isAvail, $newStatus, $newStatus, $userId, $noteClean, $lotId]);

        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if (function_exists('logAudit')) {
        logAudit('lot_qc_status', 'material_lots', $lotId, "เปลี่ยนสถานะล็อต #{$lotId} เป็น {$newStatus}" . ($noteClean ? " ({$noteClean})" : ''));
    }
}

/**
 * บันทึกเปิดขวดน้ำยา Lab (Open-Vial Stability) พร้อมคำนวณวันหมดอายุหลังเปิดใช้ (in_use_expiry_date)
 */
function markLotVialOpened(int $lotId, ?string $openedDate = null, ?int $stabilityDaysOverride = null, ?int $userId = null): array
{
    global $pdo;

    $openYmd = ($openedDate !== null && trim($openedDate) !== '') ? trim($openedDate) : date('Y-m-d');
    $dt = DateTime::createFromFormat('!Y-m-d', $openYmd);
    if (!$dt || $dt->format('Y-m-d') !== $openYmd) {
        throw new InvalidArgumentException("รูปแบบวันที่เปิดใช้งานไม่ถูกต้อง: {$openYmd}");
    }

    $stmt = $pdo->prepare(
        "SELECT ml.*, ls.open_vial_stability_days
         FROM `material_lots` ml
         LEFT JOIN `material_lab_specs` ls ON ls.material_id = ml.material_id
         WHERE ml.id = ?"
    );
    $stmt->execute([$lotId]);
    $lot = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($lot === false) {
        throw new InvalidArgumentException("ไม่พบล็อตรหัส {$lotId}");
    }

    $days = $stabilityDaysOverride ?? ($lot['open_vial_stability_days'] !== null ? (int)$lot['open_vial_stability_days'] : 30);
    $days = max(1, (int)$days);

    $inUseDt = clone $dt;
    $inUseDt->modify("+{$days} days");
    $inUseYmd = $inUseDt->format('Y-m-d');

    if (!empty($lot['expiry_date']) && $lot['expiry_date'] < $inUseYmd) {
        $inUseYmd = $lot['expiry_date'];
    }

    $openedAt = $openYmd . ' ' . date('H:i:s');
    $upd = $pdo->prepare("UPDATE `material_lots` SET opened_at = ?, in_use_expiry_date = ? WHERE id = ?");
    $upd->execute([$openedAt, $inUseYmd, $lotId]);

    if (function_exists('logAudit')) {
        logAudit('lot_vial_opened', 'material_lots', $lotId, "บันทึกเปิดใช้น้ำยาล็อต #{$lotId} (หมดอายุหลังเปิด: {$inUseYmd})");
    }

    return [
        'lot_id'             => $lotId,
        'opened_at'          => $openedAt,
        'in_use_expiry_date' => $inUseYmd,
        'stability_days'     => $days,
    ];
}

// =========================================================================
// Dashboard & Multi-Warehouse Hub Metrics + Action Queues
// =========================================================================

/**
 * คำนวณ KPI ของคลังวัสดุ (รองรับทั้งภาพรวมทุกคลัง $warehouseId=null และเจาะจงรายคลัง)
 * มูลค่าคงคลังคำนวณจากต้นทุนล็อตจริง SUM(qty_remaining * unit_cost)
 */
function warehouseHubMetrics(?int $warehouseId = null): array
{
    global $pdo;

    $warehouses = warehouseList(['active_only' => true]);
    $byWh = [];
    foreach ($warehouses as $w) {
        $wid = (int)$w['id'];
        $byWh[$wid] = [
            'warehouse'            => $w,
            'sku_count'            => 0,
            'low_stock_count'      => 0,
            'stock_value'          => '0.00',
            'expiring_critical'    => 0,
            'expiring_warn'        => 0,
            'expired_count'        => 0,
            'quarantine_count'     => 0,
            'pending_req_approve'  => 0,
            'pending_req_issue'    => 0,
            'draft_receipt_count'  => 0,
            'pending_transfer_in'  => 0,
            'pending_transfer_out' => 0,
        ];
    }

    // 1. SKU count & low stock count per warehouse
    $wmRows = $pdo->query(
        "SELECT wm.warehouse_id,
                COUNT(*) AS sku_count,
                SUM(CASE WHEN wm.is_low_stock = 1 THEN 1 ELSE 0 END) AS low_count
         FROM `warehouse_materials` wm
         JOIN `materials` m ON m.id = wm.material_id
         WHERE wm.is_active = 1 AND m.deleted_at IS NULL AND m.is_active = 1
           AND (wm.qty_on_hand > 0 OR wm.min_qty > 0 OR wm.warehouse_id = COALESCE(m.primary_warehouse_id, 1))
         GROUP BY wm.warehouse_id"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($wmRows as $r) {
        $wid = (int)$r['warehouse_id'];
        if (isset($byWh[$wid])) {
            $byWh[$wid]['sku_count']       = (int)$r['sku_count'];
            $byWh[$wid]['low_stock_count'] = (int)$r['low_count'];
        }
    }

    // 2. True lot valuation, expiry tiers, and quarantine counts per warehouse
    $lotRows = $pdo->query(
        "SELECT ml.warehouse_id,
                COALESCE(SUM(ml.qty_remaining * ml.unit_cost), 0) AS total_val,
                SUM(CASE WHEN ml.lot_status = 'quarantine' THEN 1 ELSE 0 END) AS quar_cnt,
                SUM(CASE WHEN COALESCE(ml.in_use_expiry_date, ml.expiry_date) IS NOT NULL
                          AND COALESCE(ml.in_use_expiry_date, ml.expiry_date) < CURDATE() THEN 1 ELSE 0 END) AS exp_cnt,
                SUM(CASE WHEN COALESCE(ml.in_use_expiry_date, ml.expiry_date) >= CURDATE()
                          AND DATEDIFF(COALESCE(ml.in_use_expiry_date, ml.expiry_date), CURDATE()) <= w.expiry_warn_days_critical THEN 1 ELSE 0 END) AS crit_cnt,
                SUM(CASE WHEN COALESCE(ml.in_use_expiry_date, ml.expiry_date) >= CURDATE()
                          AND DATEDIFF(COALESCE(ml.in_use_expiry_date, ml.expiry_date), CURDATE()) > w.expiry_warn_days_critical
                          AND DATEDIFF(COALESCE(ml.in_use_expiry_date, ml.expiry_date), CURDATE()) <= w.expiry_warn_days_warn THEN 1 ELSE 0 END) AS warn_cnt
         FROM `material_lots` ml
         JOIN `warehouses` w ON w.id = ml.warehouse_id
         WHERE ml.qty_remaining > 0
         GROUP BY ml.warehouse_id"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($lotRows as $r) {
        $wid = (int)$r['warehouse_id'];
        if (isset($byWh[$wid])) {
            $byWh[$wid]['stock_value']       = bcadd((string)$r['total_val'], '0', 2);
            $byWh[$wid]['quarantine_count']  = (int)$r['quar_cnt'];
            $byWh[$wid]['expired_count']     = (int)$r['exp_cnt'];
            $byWh[$wid]['expiring_critical'] = (int)$r['crit_cnt'];
            $byWh[$wid]['expiring_warn']     = (int)$r['warn_cnt'];
        }
    }

    // 3. Requisition queues per warehouse
    $fyId = viewingFiscalYearId();
    $rqStmt = $pdo->prepare(
        "SELECT warehouse_id,
                SUM(status = 'pending') AS pending_cnt,
                SUM(status IN ('approved','partially_issued')) AS issue_cnt
         FROM `requisitions`
         WHERE fiscal_year_id = ?
         GROUP BY warehouse_id"
    );
    $rqStmt->execute([$fyId]);
    foreach ($rqStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $wid = (int)$r['warehouse_id'];
        if (isset($byWh[$wid])) {
            $byWh[$wid]['pending_req_approve'] = (int)$r['pending_cnt'];
            $byWh[$wid]['pending_req_issue']   = (int)$r['issue_cnt'];
        }
    }

    // 4. Draft receipts per warehouse
    $drRows = $pdo->query(
        "SELECT warehouse_id, COUNT(*) AS cnt FROM `stock_receipts` WHERE status = 'draft' GROUP BY warehouse_id"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($drRows as $r) {
        $wid = (int)$r['warehouse_id'];
        if (isset($byWh[$wid])) {
            $byWh[$wid]['draft_receipt_count'] = (int)$r['cnt'];
        }
    }

    // 5. Pending transfers
    $trRows = $pdo->query(
        "SELECT from_warehouse_id, to_warehouse_id, COUNT(*) AS cnt
         FROM `stock_transfers`
         WHERE status IN ('draft','pending')
         GROUP BY from_warehouse_id, to_warehouse_id"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($trRows as $r) {
        $from = (int)$r['from_warehouse_id'];
        $to   = (int)$r['to_warehouse_id'];
        if (isset($byWh[$from])) {
            $byWh[$from]['pending_transfer_out'] += (int)$r['cnt'];
        }
        if (isset($byWh[$to])) {
            $byWh[$to]['pending_transfer_in'] += (int)$r['cnt'];
        }
    }

    $totals = [
        'sku_count'            => 0,
        'low_stock_count'      => 0,
        'stock_value'          => '0.00',
        'expiring_critical'    => 0,
        'expiring_warn'        => 0,
        'expired_count'        => 0,
        'quarantine_count'     => 0,
        'pending_req_approve'  => 0,
        'pending_req_issue'    => 0,
        'draft_receipt_count'  => 0,
        'pending_transfer_in'  => 0,
        'pending_transfer_out' => 0,
    ];

    foreach ($byWh as $wid => $m) {
        if ($warehouseId !== null && $warehouseId > 0 && $wid !== $warehouseId) {
            continue;
        }
        $totals['sku_count']            += $m['sku_count'];
        $totals['low_stock_count']      += $m['low_stock_count'];
        $totals['stock_value']           = bcadd($totals['stock_value'], $m['stock_value'], 2);
        $totals['expiring_critical']    += $m['expiring_critical'];
        $totals['expiring_warn']        += $m['expiring_warn'];
        $totals['expired_count']        += $m['expired_count'];
        $totals['quarantine_count']     += $m['quarantine_count'];
        $totals['pending_req_approve']  += $m['pending_req_approve'];
        $totals['pending_req_issue']    += $m['pending_req_issue'];
        $totals['draft_receipt_count']  += $m['draft_receipt_count'];
        $totals['pending_transfer_in']  += $m['pending_transfer_in'];
        $totals['pending_transfer_out'] += $m['pending_transfer_out'];
    }

    return [
        'selected_warehouse_id' => $warehouseId,
        'totals'                => $totals,
        'by_warehouse'          => $byWh,
    ];
}

/**
 * รายการคิวงานและแจ้งเตือนสำหรับหน้าแรกคลังวัสดุ (กรองรายคลังหรือรวมทุกคลังได้)
 */
function warehouseActionQueues(?int $warehouseId = null, int $limit = 10): array
{
    global $pdo;
    $limit = max(1, min(50, $limit));
    $whFilter = ($warehouseId !== null && $warehouseId > 0);

    // 1. Low stock items
    $lowSql = "SELECT wm.*, m.code, m.name, m.ven_class, u.name_th AS unit_name,
                      w.code AS warehouse_code, w.name_th AS warehouse_name
               FROM `warehouse_materials` wm
               JOIN `materials` m ON m.id = wm.material_id
               JOIN `warehouses` w ON w.id = wm.warehouse_id
               LEFT JOIN `units` u ON u.id = m.unit_id
               WHERE wm.is_low_stock = 1 AND wm.is_active = 1 AND m.deleted_at IS NULL AND m.is_active = 1"
             . ($whFilter ? " AND wm.warehouse_id = ?" : "")
             . " ORDER BY FIELD(COALESCE(m.ven_class,'N'), 'V','E','N'), wm.qty_on_hand ASC, m.code ASC LIMIT {$limit}";
    $lowStmt = $pdo->prepare($lowSql);
    $lowStmt->execute($whFilter ? [$warehouseId] : []);

    // 2. Expiring & expired lots
    $expSql = "SELECT ml.*, m.code AS material_code, m.name AS material_name, u.name_th AS unit_name,
                      w.code AS warehouse_code, w.name_th AS warehouse_name,
                      w.expiry_warn_days_critical, w.expiry_warn_days_warn,
                      COALESCE(ml.in_use_expiry_date, ml.expiry_date) AS effective_expiry,
                      DATEDIFF(COALESCE(ml.in_use_expiry_date, ml.expiry_date), CURDATE()) AS days_left
               FROM `material_lots` ml
               JOIN `materials` m ON m.id = ml.material_id
               JOIN `warehouses` w ON w.id = ml.warehouse_id
               LEFT JOIN `units` u ON u.id = m.unit_id
               WHERE ml.qty_remaining > 0
                 AND COALESCE(ml.in_use_expiry_date, ml.expiry_date) IS NOT NULL
                 AND DATEDIFF(COALESCE(ml.in_use_expiry_date, ml.expiry_date), CURDATE()) <= w.expiry_warn_days_warn"
             . ($whFilter ? " AND ml.warehouse_id = ?" : "")
             . " ORDER BY effective_expiry ASC, ml.id ASC LIMIT {$limit}";
    $expStmt = $pdo->prepare($expSql);
    $expStmt->execute($whFilter ? [$warehouseId] : []);

    // 3. Quarantined lots awaiting QC
    $quarSql = "SELECT ml.*, m.code AS material_code, m.name AS material_name, u.name_th AS unit_name,
                       w.code AS warehouse_code, w.name_th AS warehouse_name
                FROM `material_lots` ml
                JOIN `materials` m ON m.id = ml.material_id
                JOIN `warehouses` w ON w.id = ml.warehouse_id
                LEFT JOIN `units` u ON u.id = m.unit_id
                WHERE ml.qty_remaining > 0 AND ml.lot_status IN ('quarantine','hold')"
              . ($whFilter ? " AND ml.warehouse_id = ?" : "")
              . " ORDER BY ml.received_date DESC, ml.id DESC LIMIT {$limit}";
    $quarStmt = $pdo->prepare($quarSql);
    $quarStmt->execute($whFilter ? [$warehouseId] : []);

    // 4. Draft receipts
    $drSql = "SELECT sr.*, w.code AS warehouse_code, w.name_th AS warehouse_name, v.name AS vendor_name,
                     u.fullname AS creator_name,
                     (SELECT COUNT(*) FROM `stock_receipt_items` sri WHERE sri.receipt_id = sr.id) AS item_count
              FROM `stock_receipts` sr
              JOIN `warehouses` w ON w.id = sr.warehouse_id
              LEFT JOIN `vendors` v ON v.id = sr.vendor_id
              LEFT JOIN `users` u ON u.id = sr.created_by
              WHERE sr.status = 'draft'"
            . ($whFilter ? " AND sr.warehouse_id = ?" : "")
            . " ORDER BY sr.created_at DESC LIMIT {$limit}";
    $drStmt = $pdo->prepare($drSql);
    $drStmt->execute($whFilter ? [$warehouseId] : []);

    // 5. Recent posted receipts
    $fyId = viewingFiscalYearId();
    $rcSql = "SELECT sr.*, w.code AS warehouse_code, w.name_th AS warehouse_name, v.name AS vendor_name
              FROM `stock_receipts` sr
              JOIN `warehouses` w ON w.id = sr.warehouse_id
              LEFT JOIN `vendors` v ON v.id = sr.vendor_id
              WHERE sr.status = 'posted' AND sr.fiscal_year_id = ?"
            . ($whFilter ? " AND sr.warehouse_id = ?" : "")
            . " ORDER BY sr.receipt_date DESC, sr.id DESC LIMIT {$limit}";
    $rcStmt = $pdo->prepare($rcSql);
    $rcStmt->execute($whFilter ? [$fyId, $warehouseId] : [$fyId]);

    // 6. Pending requisitions
    $rqSql = "SELECT r.*, w.code AS warehouse_code, w.name_th AS warehouse_name,
                     d.name AS department_name, u.fullname AS creator_name,
                     (SELECT COUNT(*) FROM `requisition_items` ri WHERE ri.requisition_id = r.id) AS item_count
              FROM `requisitions` r
              JOIN `warehouses` w ON w.id = r.warehouse_id
              LEFT JOIN `departments` d ON d.id = r.department_id
              LEFT JOIN `users` u ON u.id = r.created_by
              WHERE r.fiscal_year_id = ? AND r.status IN ('pending','approved','partially_issued')"
            . ($whFilter ? " AND r.warehouse_id = ?" : "")
            . " ORDER BY FIELD(r.status, 'approved','partially_issued','pending'), r.requested_date DESC, r.id DESC LIMIT {$limit}";
    $rqStmt = $pdo->prepare($rqSql);
    $rqStmt->execute($whFilter ? [$fyId, $warehouseId] : [$fyId]);

    return [
        'low_stock'            => $lowStmt->fetchAll(PDO::FETCH_ASSOC),
        'expiring_lots'        => $expStmt->fetchAll(PDO::FETCH_ASSOC),
        'quarantine_lots'      => $quarStmt->fetchAll(PDO::FETCH_ASSOC),
        'draft_receipts'       => $drStmt->fetchAll(PDO::FETCH_ASSOC),
        'recent_receipts'      => $rcStmt->fetchAll(PDO::FETCH_ASSOC),
        'pending_requisitions' => $rqStmt->fetchAll(PDO::FETCH_ASSOC),
    ];
}
