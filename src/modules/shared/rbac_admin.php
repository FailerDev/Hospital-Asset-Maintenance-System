<?php
// src/modules/shared/rbac_admin.php — บริการจัดการบทบาทและสิทธิ์แบบ 3 ระดับ (3-Tier Modular RBAC)
//
// รองรับ:
// 1. Dynamic permissions.module — โมดูลใหม่ที่เพิ่มเข้าตาราง permissions จะแสดงอัตโนมัติทันที
// 2. Role CRUD + Permission Matrix (clone / edit / delete custom roles พร้อมป้องกันระบบล็อกตัวเอง)
// 3. Multi-Role Assignment + User Permission Overrides (Allow / Explicit Deny + Scope)
// 4. Effective Permission Matrix Viewer

require_once __DIR__ . '/permission.php';

/**
 * เมทาดาทาของโมดูลสิทธิ์ (ชื่อภาษาไทย ไอคอน Font Awesome และลำดับการแสดงผล)
 * โมดูลในอนาคตที่ยังไม่ระบุในแผนที่จะถูกจัดรูปแบบอัตโนมัติด้วย fa-solid fa-cube โดยไม่ต้องแก้โค้ด
 *
 * @return array{code:string, label_th:string, icon:string, sort_order:int}
 */
function rbacModuleMeta(string $module): array
{
    static $known = [
        'core'        => ['label_th' => 'แกนกลางระบบ',           'icon' => 'fa-solid fa-house',              'sort_order' => 10],
        'asset'       => ['label_th' => 'ครุภัณฑ์',               'icon' => 'fa-solid fa-desktop',            'sort_order' => 20],
        'repair'      => ['label_th' => 'งานซ่อมบำรุง',          'icon' => 'fa-solid fa-screwdriver-wrench', 'sort_order' => 30],
        'inventory'   => ['label_th' => 'คลังวัสดุ',              'icon' => 'fa-solid fa-boxes-stacked',      'sort_order' => 40],
        'procurement' => ['label_th' => 'จัดซื้อจัดจ้าง',         'icon' => 'fa-solid fa-cart-shopping',      'sort_order' => 50],
        'contract'    => ['label_th' => 'สัญญาและตรวจรับ',        'icon' => 'fa-solid fa-file-signature',     'sort_order' => 60],
        'document'    => ['label_th' => 'เอกสารราชการ',           'icon' => 'fa-solid fa-file-lines',         'sort_order' => 70],
        'report'      => ['label_th' => 'รายงานและตรวจสอบ',       'icon' => 'fa-solid fa-chart-column',       'sort_order' => 80],
        'system'      => ['label_th' => 'ตั้งค่าและผู้ดูแลระบบ',  'icon' => 'fa-solid fa-sliders',            'sort_order' => 90],
    ];

    $key = trim($module);
    if (isset($known[$key])) {
        return array_merge(['code' => $key], $known[$key]);
    }

    $formatted = ucwords(str_replace(['_', '-'], ' ', $key));
    return [
        'code'       => $key,
        'label_th'   => $formatted !== '' ? $formatted : 'อื่นๆ',
        'icon'       => 'fa-solid fa-cube',
        'sort_order' => 500,
    ];
}

/**
 * ดึงรายการสิทธิ์ทั้งหมดจากตาราง permissions แบบไดนามิก แล้วจัดกลุ่มตามคอลัมน์ module
 *
 * @return array<int, array{code:string, label_th:string, icon:string, sort_order:int, permissions:array<int, array>}>
 */
function rbacListPermissionsGrouped(): array
{
    global $pdo;

    $rows = $pdo->query(
        "SELECT id, code, module, label_th, sort_order
         FROM `permissions`
         ORDER BY sort_order ASC, id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $grouped = [];
    foreach ($rows as $r) {
        $mod = (string)$r['module'];
        if (!isset($grouped[$mod])) {
            $meta = rbacModuleMeta($mod);
            $meta['permissions'] = [];
            $grouped[$mod] = $meta;
        }
        $grouped[$mod]['permissions'][] = [
            'id'         => (int)$r['id'],
            'code'       => (string)$r['code'],
            'module'     => $mod,
            'label_th'   => (string)$r['label_th'],
            'sort_order' => (int)$r['sort_order'],
        ];
    }

    $list = array_values($grouped);
    usort($list, static function (array $a, array $b): int {
        if ($a['sort_order'] !== $b['sort_order']) {
            return $a['sort_order'] <=> $b['sort_order'];
        }
        return strcmp($a['code'], $b['code']);
    });

    return $list;
}

/**
 * รายชื่อบทบาททั้งหมดพร้อมจำนวนผู้ใช้และจำนวนสิทธิ์ที่ผูกอยู่
 *
 * @return array<int, array<string, mixed>>
 */
function rbacListRolesWithCounts(): array
{
    global $pdo;

    $sql = "SELECT r.id, r.code, r.name_th, r.description, r.is_system, r.sort_order,
                   (SELECT COUNT(*) FROM `user_roles` ur WHERE ur.role_id = r.id) AS user_count,
                   (SELECT COUNT(*) FROM `role_permissions` rp WHERE rp.role_id = r.id) AS perm_count
            FROM `roles` r
            ORDER BY r.sort_order ASC, r.id ASC";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id']         = (int)$r['id'];
        $r['is_system']  = (int)$r['is_system'];
        $r['sort_order'] = (int)$r['sort_order'];
        $r['user_count'] = (int)$r['user_count'];
        $r['perm_count'] = (int)$r['perm_count'];
    }
    unset($r);
    return $rows;
}

/**
 * ดึงข้อมูลบทบาท 1 แถวตาม id (พร้อม user_count และ perm_count)
 */
function rbacGetRole(int $roleId): ?array
{
    global $pdo;

    if ($roleId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare(
        "SELECT r.id, r.code, r.name_th, r.description, r.is_system, r.sort_order,
                (SELECT COUNT(*) FROM `user_roles` ur WHERE ur.role_id = r.id) AS user_count,
                (SELECT COUNT(*) FROM `role_permissions` rp WHERE rp.role_id = r.id) AS perm_count
         FROM `roles` r
         WHERE r.id = ?"
    );
    $stmt->execute([$roleId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }
    $row['id']         = (int)$row['id'];
    $row['is_system']  = (int)$row['is_system'];
    $row['sort_order'] = (int)$row['sort_order'];
    $row['user_count'] = (int)$row['user_count'];
    $row['perm_count'] = (int)$row['perm_count'];
    return $row;
}

/**
 * ดึงสิทธิ์ทั้งหมดของบทบาทที่ระบุ คืน map permission_id => ['code' => string, 'scope' => string]
 *
 * @return array<int, array{code:string, scope:string}>
 */
function rbacGetRolePermissions(int $roleId): array
{
    global $pdo;

    if ($roleId <= 0) {
        return [];
    }
    $stmt = $pdo->prepare(
        "SELECT rp.permission_id, p.code, rp.scope
         FROM `role_permissions` rp
         JOIN `permissions` p ON p.id = rp.permission_id
         WHERE rp.role_id = ?"
    );
    $stmt->execute([$roleId]);
    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[(int)$r['permission_id']] = [
            'code'  => (string)$r['code'],
            'scope' => (string)$r['scope'],
        ];
    }
    return $map;
}

/**
 * สร้างบทบาทใหม่ (รองรับการโคลนสิทธิ์จากบทบาทเดิมผ่าน clone_from_role_id)
 */
function rbacCreateRole(array $data, ?int $actorId = null): int
{
    global $pdo;

    $code = strtolower(trim((string)($data['code'] ?? '')));
    if ($code === '' || !preg_match('/^[a-z0-9_]{2,40}$/', $code)) {
        throw new InvalidArgumentException('รหัสบทบาทต้องเป็นตัวอักษรพิมพ์เล็ก a-z, ตัวเลข 0-9 หรือ _ ความยาว 2-40 ตัวอักษร');
    }

    $nameTh = trim((string)($data['name_th'] ?? ''));
    if ($nameTh === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อบทบาทภาษาไทย');
    }
    if (mb_strlen($nameTh) > 100) {
        $nameTh = mb_substr($nameTh, 0, 100);
    }

    $desc = isset($data['description']) && trim((string)$data['description']) !== ''
        ? mb_substr(trim((string)$data['description']), 0, 255)
        : null;
    $sortOrder = isset($data['sort_order']) ? (int)$data['sort_order'] : 100;
    $cloneFromId = !empty($data['clone_from_role_id']) ? (int)$data['clone_from_role_id'] : 0;

    $dup = $pdo->prepare("SELECT COUNT(*) FROM `roles` WHERE code = ?");
    $dup->execute([$code]);
    if ((int)$dup->fetchColumn() > 0) {
        throw new RuntimeException("รหัสบทบาท '{$code}' มีอยู่ในระบบแล้ว");
    }

    if ($cloneFromId > 0 && rbacGetRole($cloneFromId) === null) {
        throw new InvalidArgumentException("ไม่พบบทบาทต้นแบบรหัส {$cloneFromId}");
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO `roles` (code, name_th, description, is_system, sort_order)
             VALUES (?, ?, ?, 0, ?)"
        );
        $stmt->execute([$code, $nameTh, $desc, $sortOrder]);
        $newRoleId = (int)$pdo->lastInsertId();

        if ($cloneFromId > 0) {
            $cloneStmt = $pdo->prepare(
                "INSERT IGNORE INTO `role_permissions` (role_id, permission_id, scope)
                 SELECT ?, permission_id, scope FROM `role_permissions` WHERE role_id = ?"
            );
            $cloneStmt->execute([$newRoleId, $cloneFromId]);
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
        $msg = "สร้างบทบาท '{$code}' ({$nameTh})" . ($cloneFromId > 0 ? " โดยคัดลอกสิทธิ์จากบทบาท #{$cloneFromId}" : '');
        logAudit('rbac_role_create', 'roles', $newRoleId, $msg);
    }

    return $newRoleId;
}

/**
 * แก้ไขชื่อ/คำอธิบาย/ลำดับของบทบาท (ไม่อนุญาตให้แก้รหัสของบทบาทระบบ)
 */
function rbacUpdateRole(int $roleId, array $data, ?int $actorId = null): bool
{
    global $pdo;

    $existing = rbacGetRole($roleId);
    if ($existing === null) {
        return false;
    }

    $nameTh = array_key_exists('name_th', $data) ? trim((string)$data['name_th']) : $existing['name_th'];
    if ($nameTh === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อบทบาทภาษาไทย');
    }
    if (mb_strlen($nameTh) > 100) {
        $nameTh = mb_substr($nameTh, 0, 100);
    }

    $desc = array_key_exists('description', $data)
        ? (trim((string)$data['description']) !== '' ? mb_substr(trim((string)$data['description']), 0, 255) : null)
        : $existing['description'];
    $sortOrder = array_key_exists('sort_order', $data) ? (int)$data['sort_order'] : (int)$existing['sort_order'];

    $code = $existing['code'];
    if ((int)$existing['is_system'] === 0 && array_key_exists('code', $data)) {
        $newCode = strtolower(trim((string)$data['code']));
        if ($newCode === '' || !preg_match('/^[a-z0-9_]{2,40}$/', $newCode)) {
            throw new InvalidArgumentException('รหัสบทบาทต้องเป็นตัวอักษรพิมพ์เล็ก a-z, ตัวเลข 0-9 หรือ _ ความยาว 2-40 ตัวอักษร');
        }
        $dup = $pdo->prepare("SELECT COUNT(*) FROM `roles` WHERE code = ? AND id <> ?");
        $dup->execute([$newCode, $roleId]);
        if ((int)$dup->fetchColumn() > 0) {
            throw new RuntimeException("รหัสบทบาท '{$newCode}' ซ้ำกับบทบาทอื่น");
        }
        $code = $newCode;
    }

    $stmt = $pdo->prepare(
        "UPDATE `roles` SET code = ?, name_th = ?, description = ?, sort_order = ? WHERE id = ?"
    );
    $stmt->execute([$code, $nameTh, $desc, $sortOrder, $roleId]);

    clearPermissionCache();
    if (function_exists('logAudit')) {
        logAudit('rbac_role_update', 'roles', $roleId, "แก้ไขบทบาท '{$code}' ({$nameTh})");
    }

    return true;
}

/**
 * ลบบทบาทที่ผู้ใช้สร้างเอง (ห้ามลบบทบาทระบบ is_system = 1 หรือ admin
 * และป้องกันไม่ให้ผู้ใช้คนใดเหลือ 0 บทบาท)
 */
function rbacDeleteRole(int $roleId, ?int $actorId = null): bool
{
    global $pdo;

    $existing = rbacGetRole($roleId);
    if ($existing === null) {
        return false;
    }
    if ((int)$existing['is_system'] === 1 || $existing['code'] === 'admin') {
        throw new RuntimeException("ไม่สามารถลบบทบาทมาตรฐานของระบบ '{$existing['code']}' ได้");
    }

    // ตรวจว่ามีผู้ใช้ที่ถือบทบาทนี้เพียงบทบาทเดียวหรือไม่
    $soleStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM `user_roles` ur
         WHERE ur.role_id = ?
           AND NOT EXISTS (
               SELECT 1 FROM `user_roles` ur2
               WHERE ur2.user_id = ur.user_id AND ur2.role_id <> ur.role_id
           )"
    );
    $soleStmt->execute([$roleId]);
    $soleUsers = (int)$soleStmt->fetchColumn();
    if ($soleUsers > 0) {
        throw new RuntimeException("ไม่สามารถลบบทบาทนี้ได้ เนื่องจากมีผู้ใช้ {$soleUsers} คนที่ถือบทบาทนี้เพียงบทบาทเดียว กรุณากำหนดบทบาทอื่นให้ผู้ใช้ก่อน");
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare("DELETE FROM `user_roles` WHERE role_id = ?")->execute([$roleId]);
        $pdo->prepare("DELETE FROM `role_permissions` WHERE role_id = ?")->execute([$roleId]);
        $pdo->prepare("DELETE FROM `roles` WHERE id = ?")->execute([$roleId]);
        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    clearPermissionCache();
    if (function_exists('logAudit')) {
        logAudit('rbac_role_delete', 'roles', $roleId, "ลบบทบาท '{$existing['code']}' ({$existing['name_th']})");
    }

    return true;
}

/**
 * บันทึกชุดสิทธิ์ของบทบาท ($permScopes: map permission_id => 'all'|'department'|'own')
 * ป้องกันบทบาท admin สูญเสียสิทธิ์ system.user.manage
 */
function rbacSaveRolePermissions(int $roleId, array $permScopes, ?int $actorId = null): void
{
    global $pdo;

    $role = rbacGetRole($roleId);
    if ($role === null) {
        throw new InvalidArgumentException("ไม่พบบทบาทรหัส {$roleId}");
    }

    $validScopes = ['all', 'department', 'own'];
    $allPerms = $pdo->query("SELECT id, code FROM `permissions`")->fetchAll(PDO::FETCH_KEY_PAIR);

    $clean = [];
    foreach ($permScopes as $pid => $val) {
        $permId = (int)$pid;
        if ($permId <= 0 || !isset($allPerms[$permId])) {
            continue;
        }
        $scope = is_array($val) ? (string)($val['scope'] ?? 'all') : (string)$val;
        if (!in_array($scope, $validScopes, true)) {
            $scope = 'all';
        }
        $clean[$permId] = $scope;
    }

    // ป้องกัน admin สูญเสียสิทธิ์ system.user.manage
    if ($role['code'] === 'admin') {
        $managePermId = array_search('system.user.manage', $allPerms, true);
        if ($managePermId !== false && !isset($clean[(int)$managePermId])) {
            throw new RuntimeException('ไม่สามารถถอดสิทธิ์ system.user.manage ออกจากบทบาทผู้ดูแลระบบ (admin) ได้');
        }
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare("DELETE FROM `role_permissions` WHERE role_id = ?")->execute([$roleId]);
        if (!empty($clean)) {
            $ins = $pdo->prepare(
                "INSERT INTO `role_permissions` (role_id, permission_id, scope) VALUES (?, ?, ?)"
            );
            foreach ($clean as $permId => $scope) {
                $ins->execute([$roleId, $permId, $scope]);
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

    clearPermissionCache();
    if (function_exists('logAudit')) {
        logAudit('rbac_role_perms_save', 'roles', $roleId, "บันทึกสิทธิ์ของบทบาท '{$role['code']}' จำนวน " . count($clean) . ' สิทธิ์');
    }
}

/**
 * ตรวจสอบจำนวนผู้ดูแลระบบ (admin) ที่ยังใช้งานอยู่ ยกเว้น $excludeUserId
 */
function _rbacCountOtherActiveAdmins(int $excludeUserId): int
{
    global $pdo;
    $stmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT ur.user_id)
         FROM `user_roles` ur
         JOIN `roles` r ON r.id = ur.role_id
         JOIN `users` u ON u.id = ur.user_id
         WHERE r.code = 'admin' AND u.status = 'active' AND u.id <> ?"
    );
    $stmt->execute([$excludeUserId]);
    return (int)$stmt->fetchColumn();
}

/**
 * กำหนดบทบาทให้ผู้ใช้แบบหลายบทบาท (Multi-Role)
 * - ต้องมีอย่างน้อย 1 บทบาท
 * - ป้องกันการถอดบทบาท admin จากตนเอง หรือจากผู้ดูแลระบบที่ใช้งานอยู่คนสุดท้าย
 * - ซิงก์คอลัมน์ users.role แบบเดิมโดยอัตโนมัติหากตาราง users ยังมีคอลัมน์นี้อยู่
 */
function rbacSetUserRoles(int $userId, array $roleCodes, ?int $actorId = null): void
{
    global $pdo;

    if ($userId <= 0) {
        throw new InvalidArgumentException('รหัสผู้ใช้ไม่ถูกต้อง');
    }
    $uChk = $pdo->prepare("SELECT id, status FROM `users` WHERE id = ?");
    $uChk->execute([$userId]);
    if ($uChk->fetch(PDO::FETCH_ASSOC) === false) {
        throw new InvalidArgumentException("ไม่พบผู้ใช้รหัส {$userId}");
    }

    $cleanCodes = [];
    foreach ($roleCodes as $c) {
        $c = trim((string)$c);
        if ($c !== '' && !in_array($c, $cleanCodes, true)) {
            $cleanCodes[] = $c;
        }
    }
    if (empty($cleanCodes)) {
        throw new InvalidArgumentException('ผู้ใช้ต้องมีบทบาทอย่างน้อย 1 บทบาท');
    }

    $roleIds = [];
    foreach ($cleanCodes as $c) {
        $roleIds[] = findRoleIdOrFail($pdo, $c);
    }

    // ป้องกันการถอดบทบาท admin ออกจากตนเองหรือผู้ดูแลระบบคนสุดท้าย
    $currentRoles = userRoleCodes($userId);
    $removingAdmin = in_array('admin', $currentRoles, true) && !in_array('admin', $cleanCodes, true);
    if ($removingAdmin) {
        if ($actorId !== null && $actorId === $userId) {
            throw new RuntimeException('ไม่สามารถถอดบทบาทผู้ดูแลระบบ (admin) ออกจากบัญชีของตนเองได้');
        }
        if (_rbacCountOtherActiveAdmins($userId) === 0) {
            throw new RuntimeException('ไม่สามารถถอดบทบาทผู้ดูแลระบบออกจากผู้ดูแลระบบคนสุดท้ายของระบบได้');
        }
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare("DELETE FROM `user_roles` WHERE user_id = ?")->execute([$userId]);
        $ins = $pdo->prepare("INSERT INTO `user_roles` (user_id, role_id) VALUES (?, ?)");
        foreach ($roleIds as $rid) {
            $ins->execute([$userId, $rid]);
        }

        // ซิงก์คอลัมน์ users.role เดิมเฉพาะเมื่อคอลัมน์ยังคงมีอยู่ในฐานข้อมูล
        static $hasLegacyRoleCol = null;
        if ($hasLegacyRoleCol === null) {
            $colChk = $pdo->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'"
            );
            $hasLegacyRoleCol = ((int)$colChk->fetchColumn() > 0);
        }
        if ($hasLegacyRoleCol) {
            $legacyRole = in_array('admin', $cleanCodes, true)
                ? 'admin'
                : (in_array('technician', $cleanCodes, true) || in_array('supply_officer', $cleanCodes, true) ? 'editor' : 'user');
            $pdo->prepare("UPDATE `users` SET role = ? WHERE id = ?")->execute([$legacyRole, $userId]);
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

    clearPermissionCache($userId);
    if (function_exists('logAudit')) {
        logAudit('rbac_user_roles_set', 'users', $userId, 'กำหนดบทบาทผู้ใช้ #' . $userId . ': ' . implode(', ', $cleanCodes));
    }
}

/**
 * บันทึกสิทธิ์เฉพาะรายบุคคล (user_permissions overrides) ของผู้ใช้
 * $overrides: permission_id => ['effect' => 'allow'|'deny', 'scope' => 'own'|'department'|'all', 'note' => ?string]
 * (รองรับรูปแบบ array list ที่มีคีย์ permission_id ด้วย)
 * ป้องกันการระงับ (deny) สิทธิ์ system.user.manage บนตนเองหรือผู้ดูแลระบบคนสุดท้าย
 */
function rbacSaveUserOverrides(int $userId, array $overrides, ?int $actorId = null): void
{
    global $pdo;

    if ($userId <= 0) {
        throw new InvalidArgumentException('รหัสผู้ใช้ไม่ถูกต้อง');
    }
    $uChk = $pdo->prepare("SELECT id, status FROM `users` WHERE id = ?");
    $uChk->execute([$userId]);
    $userRow = $uChk->fetch(PDO::FETCH_ASSOC);
    if ($userRow === false) {
        throw new InvalidArgumentException("ไม่พบผู้ใช้รหัส {$userId}");
    }

    $validEffects = ['allow', 'deny'];
    $validScopes  = ['own', 'department', 'all'];
    $allPerms     = $pdo->query("SELECT id, code FROM `permissions`")->fetchAll(PDO::FETCH_KEY_PAIR);

    $clean = [];
    foreach ($overrides as $k => $item) {
        if (!is_array($item)) {
            continue;
        }
        $permId = isset($item['permission_id']) ? (int)$item['permission_id'] : (int)$k;
        if ($permId <= 0 || !isset($allPerms[$permId])) {
            continue;
        }
        $effect = strtolower(trim((string)($item['effect'] ?? '')));
        if ($effect === '' || $effect === 'inherit' || $effect === 'default' || $effect === 'none') {
            continue;
        }
        if (!in_array($effect, $validEffects, true)) {
            throw new InvalidArgumentException("ค่า effect ไม่ถูกต้องสำหรับสิทธิ์ #{$permId}: {$effect}");
        }
        $scope = strtolower(trim((string)($item['scope'] ?? 'all')));
        if (!in_array($scope, $validScopes, true)) {
            $scope = 'all';
        }
        $note = isset($item['note']) && trim((string)$item['note']) !== ''
            ? mb_substr(trim((string)$item['note']), 0, 255)
            : null;
        $clean[$permId] = [
            'effect' => $effect,
            'scope'  => $scope,
            'note'   => $note,
        ];
    }

    // ป้องกันการระงับสิทธิ์ system.user.manage บนตนเองหรือผู้ดูแลระบบคนสุดท้าย
    $managePermId = array_search('system.user.manage', $allPerms, true);
    if ($managePermId !== false && isset($clean[(int)$managePermId]) && $clean[(int)$managePermId]['effect'] === 'deny') {
        if ($actorId !== null && $actorId === $userId) {
            throw new RuntimeException('ไม่สามารถระงับสิทธิ์ system.user.manage ของบัญชีตนเองได้');
        }
        if (in_array('admin', userRoleCodes($userId), true) && _rbacCountOtherActiveAdmins($userId) === 0) {
            throw new RuntimeException('ไม่สามารถระงับสิทธิ์ system.user.manage ของผู้ดูแลระบบคนสุดท้ายได้');
        }
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare("DELETE FROM `user_permissions` WHERE user_id = ?")->execute([$userId]);
        if (!empty($clean)) {
            $ins = $pdo->prepare(
                "INSERT INTO `user_permissions` (user_id, permission_id, effect, scope, note, granted_by)
                 VALUES (?, ?, ?, ?, ?, ?)"
            );
            foreach ($clean as $permId => $ov) {
                $ins->execute([$userId, $permId, $ov['effect'], $ov['scope'], $ov['note'], $actorId]);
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

    clearPermissionCache($userId);
    if (function_exists('logAudit')) {
        $allowCnt = count(array_filter($clean, static fn($x) => $x['effect'] === 'allow'));
        $denyCnt  = count(array_filter($clean, static fn($x) => $x['effect'] === 'deny'));
        logAudit('rbac_user_overrides_save', 'users', $userId, "บันทึกสิทธิ์เฉพาะรายคนผู้ใช้ #{$userId} (allow={$allowCnt}, deny={$denyCnt})");
    }
}

/**
 * คำนวณตารางสิทธิ์สุทธิ (Effective Permissions Matrix) ของผู้ใช้รายคน แยกตามโมดูล
 * แสดงแหล่งที่มาของแต่ละสิทธิ์ชัดเจน (role / override_allow / override_deny / none)
 *
 * @return array{roles:array, overrides:array, modules:array}
 */
function rbacGetUserEffectiveMatrix(int $userId): array
{
    global $pdo;

    $scopeRank = ['all' => 1, 'department' => 2, 'own' => 3];

    // 1. บทบาททั้งหมดที่ผู้ใช้ถืออยู่
    $rStmt = $pdo->prepare(
        "SELECT r.id, r.code, r.name_th, r.description, r.is_system
         FROM `user_roles` ur
         JOIN `roles` r ON r.id = ur.role_id
         WHERE ur.user_id = ?
         ORDER BY r.sort_order ASC, r.id ASC"
    );
    $rStmt->execute([$userId]);
    $userRoles = $rStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($userRoles as &$ur) {
        $ur['id']        = (int)$ur['id'];
        $ur['is_system'] = (int)$ur['is_system'];
    }
    unset($ur);

    // 2. แหล่งสิทธิ์จากแต่ละบทบาท map ตาม permission_id
    $rpStmt = $pdo->prepare(
        "SELECT rp.permission_id, r.id AS role_id, r.code AS role_code, r.name_th AS role_name_th, rp.scope
         FROM `user_roles` ur
         JOIN `roles` r ON r.id = ur.role_id
         JOIN `role_permissions` rp ON rp.role_id = ur.role_id
         WHERE ur.user_id = ?
         ORDER BY r.sort_order ASC, r.id ASC"
    );
    $rpStmt->execute([$userId]);
    $roleSourcesByPermId = [];
    foreach ($rpStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $pid = (int)$row['permission_id'];
        $roleSourcesByPermId[$pid][] = [
            'role_id'      => (int)$row['role_id'],
            'role_code'    => (string)$row['role_code'],
            'role_name_th' => (string)$row['role_name_th'],
            'scope'        => (string)$row['scope'],
        ];
    }

    // 3. สิทธิ์เฉพาะรายคน (user_permissions)
    $overridesByCode = userDirectPermissions($userId);
    $overridesById   = [];
    foreach ($overridesByCode as $code => $ov) {
        $overridesById[(int)$ov['permission_id']] = [
            'permission_id' => (int)$ov['permission_id'],
            'code'          => $code,
            'effect'        => $ov['effect'],
            'scope'         => $ov['scope'],
            'note'          => $ov['note'],
        ];
    }

    // 4. ประกอบผลลัพธ์แยกตามโมดูล
    $modules = rbacListPermissionsGrouped();
    foreach ($modules as &$mod) {
        foreach ($mod['permissions'] as &$p) {
            $pid         = (int)$p['id'];
            $roleSources = $roleSourcesByPermId[$pid] ?? [];
            $roleScope   = null;
            foreach ($roleSources as $rs) {
                $sc = $rs['scope'];
                if ($roleScope === null || ($scopeRank[$sc] ?? 99) < ($scopeRank[$roleScope] ?? 99)) {
                    $roleScope = $sc;
                }
            }

            $override = $overridesById[$pid] ?? null;
            if ($override !== null && $override['effect'] === 'deny') {
                $effAllowed = false;
                $effScope   = null;
                $source     = 'override_deny';
            } elseif ($override !== null && $override['effect'] === 'allow') {
                $effAllowed = true;
                $ovScope    = isset($scopeRank[$override['scope']]) ? $override['scope'] : 'all';
                if ($roleScope === null || $scopeRank[$ovScope] < $scopeRank[$roleScope]) {
                    $effScope = $ovScope;
                } else {
                    $effScope = $roleScope;
                }
                $source = 'override_allow';
            } elseif ($roleScope !== null) {
                $effAllowed = true;
                $effScope   = $roleScope;
                $source     = 'role';
            } else {
                $effAllowed = false;
                $effScope   = null;
                $source     = 'none';
            }

            $p['role_sources']      = $roleSources;
            $p['role_scope']        = $roleScope;
            $p['override']          = $override;
            $p['effective_allowed'] = $effAllowed;
            $p['effective_scope']   = $effScope;
            $p['source']            = $source;
        }
        unset($p);
    }
    unset($mod);

    return [
        'roles'     => $userRoles,
        'overrides' => $overridesByCode,
        'modules'   => $modules,
    ];
}
