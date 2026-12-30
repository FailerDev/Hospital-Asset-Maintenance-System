<?php
// src/modules/shared/permission.php — ระบบสิทธิ์ของ KNHRE (RBAC v2)
//
// แทนที่ whitelist ชื่อไฟล์แบบเดิมด้วยสิทธิ์ที่เก็บในตาราง
// ต้องมีตัวแปร $pdo อยู่แล้ว (มาจาก src/db_config.php)
//
// ชื่อสิทธิ์: <module>.<entity>.<action>   เช่น inventory.requisition.approve
// ขอบเขต:    all = ทั้งโรงพยาบาล · department = เฉพาะหน่วยงานตน · own = เฉพาะที่ตนสร้าง

/**
 * คลังแคชภายในสำหรับระบบสิทธิ์ (permissions, roles, direct_permissions, warehouses)
 * เพื่อให้ clearPermissionCache() ล้างแคชทั้งหมดได้พร้อมกันอย่างสะอาด
 */
function _permCache(string $action, string $bucket = '', int $userId = 0, $value = null)
{
    static $store = [];
    if ($action === 'clear') {
        if ($userId > 0) {
            foreach ($store as &$b) {
                unset($b[$userId]);
            }
            unset($b);
        } else {
            $store = [];
        }
        return null;
    }
    if ($action === 'clear_bucket') {
        if ($userId > 0) {
            unset($store[$bucket][$userId]);
        } else {
            unset($store[$bucket]);
        }
        return null;
    }
    if ($action === 'has') {
        return isset($store[$bucket]) && array_key_exists($userId, $store[$bucket]);
    }
    if ($action === 'get') {
        return $store[$bucket][$userId] ?? null;
    }
    if ($action === 'set') {
        $store[$bucket][$userId] = $value;
        return $value;
    }
    return null;
}

/**
 * ล้างแคชสิทธิ์ทั้งหมดใน request ปัจจุบัน (ระบุ $userId เพื่อล้างเฉพาะผู้ใช้คนนั้น หรือเว้นว่างเพื่อล้างทั้งหมด)
 */
function clearPermissionCache(?int $userId = null): void
{
    _permCache('clear', '', $userId !== null ? $userId : 0);
}

/**
 * คืนรายการสิทธิ์เฉพาะรายบุคคล (user_permissions overrides) ของผู้ใช้ map ตาม permission_code
 * รองรับกรณีตาราง user_permissions ยังไม่ถูกสร้าง (คืน [] โดยไม่ error)
 *
 * @return array<string, array{permission_id:int, effect:string, scope:string, note:?string}>
 */
function userDirectPermissions(?int $userId = null): array
{
    global $pdo;

    $userId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0);
    if ($userId <= 0) {
        return [];
    }
    if (_permCache('has', 'direct_permissions', $userId)) {
        return _permCache('get', 'direct_permissions', $userId);
    }
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        return [];
    }

    $sql = "SELECT p.id AS permission_id, p.code, up.effect, up.scope, up.note
            FROM user_permissions up
            JOIN permissions p ON p.id = up.permission_id
            WHERE up.user_id = ?";
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        // ตาราง user_permissions อาจยังไม่ได้รัน migration — คืนค่าว่างอย่างปลอดภัย
        return [];
    }

    $map = [];
    foreach ($rows as $r) {
        $map[$r['code']] = [
            'permission_id' => (int)$r['permission_id'],
            'effect'        => (string)$r['effect'],
            'scope'         => (string)$r['scope'],
            'note'          => $r['note'] !== null ? (string)$r['note'] : null,
        ];
    }

    return _permCache('set', 'direct_permissions', $userId, $map);
}

/**
 * คืน map ของสิทธิ์ทั้งหมดที่ผู้ใช้มี พร้อมขอบเขตที่กว้างที่สุดของแต่ละสิทธิ์
 * ผสานสิทธิ์จากบทบาท (user_roles + role_permissions) กับสิทธิ์เฉพาะรายคน (user_permissions):
 *   - effect = 'allow': เพิ่มสิทธิ์ (หรือขยายขอบเขตให้กว้างที่สุดหากมีในบทบาทอยู่แล้ว)
 *   - effect = 'deny' : ลบสิทธิ์ออกจากแผนที่สิทธิ์สุทธิ (Explicit Deny ชนะ Role Allow เสมอ)
 * ผลลัพธ์ถูกแคชต่อ user_id ภายในหนึ่ง request (ล้างได้ด้วย clearPermissionCache())
 *
 * @return array<string,string>
 */
function userPermissions(?int $userId = null): array
{
    global $pdo;

    $userId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0);
    if ($userId <= 0) {
        return [];
    }
    if (_permCache('has', 'permissions', $userId)) {
        return _permCache('get', 'permissions', $userId);
    }
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        return [];
    }

    // ผู้ใช้หนึ่งคนอาจมีหลายบทบาท และแต่ละบทบาทให้ขอบเขตต่างกัน
    // จึงต้องเลือกขอบเขตที่กว้างที่สุดเสมอ โดยเรียงลำดับ all(1) > department(2) > own(3)
    $sql = "SELECT p.code,
                   MIN(CASE rp.scope
                         WHEN 'all'        THEN 1
                         WHEN 'department' THEN 2
                         ELSE 3
                       END) AS rank_scope
            FROM user_roles ur
            JOIN role_permissions rp ON rp.role_id = ur.role_id
            JOIN permissions p       ON p.id       = rp.permission_id
            WHERE ur.user_id = ?
            GROUP BY p.code";

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('userPermissions failed: ' . $e->getMessage());
        return [];
    }

    $names     = [1 => 'all', 2 => 'department', 3 => 'own'];
    $scopeRank = ['all' => 1, 'department' => 2, 'own' => 3];
    $map       = [];
    foreach ($rows as $r) {
        $map[$r['code']] = $names[(int)$r['rank_scope']];
    }

    // ผสาน user_permissions overrides (Allow เพิ่ม/ขยายขอบเขต, Explicit Deny ระงับสิทธิ์เสมอ)
    $overrides = userDirectPermissions($userId);
    foreach ($overrides as $code => $ov) {
        if ($ov['effect'] === 'deny') {
            unset($map[$code]);
            continue;
        }
        $ovScope = isset($scopeRank[$ov['scope']]) ? $ov['scope'] : 'all';
        if (!isset($map[$code])) {
            $map[$code] = $ovScope;
        } elseif ($scopeRank[$ovScope] < $scopeRank[$map[$code]]) {
            $map[$code] = $ovScope;
        }
    }

    return _permCache('set', 'permissions', $userId, $map);
}

/**
 * ผู้ใช้มีสิทธิ์นี้หรือไม่
 * รองรับรายการคั่นด้วย "|" แบบ OR (เช่น "asset.asset.manage|asset.disposal.approve")
 * — คงความเข้ากันได้ย้อนหลัง 100% กับรหัสสิทธิ์เดี่ยวแบบเดิม
 */
function can(string $code, ?int $userId = null): bool
{
    $perms = userPermissions($userId);
    if (strpos($code, '|') === false) {
        return isset($perms[$code]);
    }
    foreach (explode('|', $code) as $part) {
        $part = trim($part);
        if ($part !== '' && isset($perms[$part])) {
            return true;
        }
    }
    return false;
}

/** ขอบเขตที่กว้างที่สุดของสิทธิ์นี้ หรือ null เมื่อไม่มีสิทธิ์ */
function permissionScope(string $code, ?int $userId = null): ?string
{
    return userPermissions($userId)[$code] ?? null;
}

/**
 * คืน key ของหน้าปัจจุบันสำหรับตาราง page_permissions — เป็น path เทียบกับ public/
 * เสมอ ใช้ "/" คั่นแม้บน Windows เช่น "index.php", "pm/attachment.php",
 * "pm/settings/master.php"
 *
 * เดิม src/init.php ใช้ basename($_SERVER['PHP_SELF']) เป็น key ซึ่งทำให้หน้าที่ชื่อไฟล์
 * ซ้ำกันข้ามโฟลเดอร์ (เช่น pm/inventory/master.php กับ pm/settings/master.php) ใช้สิทธิ์
 * แถวเดียวกันโดยไม่ตั้งใจ — ฟังก์ชันนี้แก้โดยคำนวณ path เต็มเทียบกับ public/ แทน
 *
 * คำนวณจาก SCRIPT_FILENAME เทียบกับ realpath ของโฟลเดอร์ public/ ถ้าคำนวณไม่ได้ (เช่น
 * รันจาก CLI ที่ไม่มี SCRIPT_FILENAME ชี้ไปที่ไฟล์ใต้ public/) จะ fallback ไปที่ basename
 * ของ PHP_SELF แทน — ห้ามคืนสตริงว่างเด็ดขาด เพราะสตริงว่างจะไม่ตรงกับ key ใดในตาราง
 * page_permissions แล้ว checkPageAccess() จะปฏิเสธการเข้าถึง ซึ่งจะล็อกผู้ใช้ออกจาก
 * หน้าที่ใช้งานได้ปกติแทนที่จะปฏิเสธหน้าที่ไม่รู้จักจริง ๆ (พฤติกรรมที่ถูกต้อง)
 */
function currentPageKey(): string
{
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? '';
    $publicDir = realpath(__DIR__ . '/../../../public');
    $scriptPath = $scriptFilename !== '' ? realpath($scriptFilename) : false;

    if ($publicDir !== false && $scriptPath !== false) {
        $publicDirNorm = str_replace('\\', '/', $publicDir);
        $scriptPathNorm = str_replace('\\', '/', $scriptPath);
        $prefix = $publicDirNorm . '/';
        if (strncmp($scriptPathNorm, $prefix, strlen($prefix)) === 0) {
            $rel = substr($scriptPathNorm, strlen($prefix));
            // กันไม่ให้คืน path ที่ขึ้นต้นด้วย "/" หรือมี ".." อยู่ข้างใน (ไม่ควรเกิดได้
            // จาก realpath() ที่ resolve แล้ว แต่ตรวจซ้ำเพื่อความปลอดภัย)
            if ($rel !== '' && $rel[0] !== '/' && strpos($rel, '..') === false) {
                return $rel;
            }
        }
    }

    // Fallback: คำนวณจาก public/ ไม่ได้ (เช่นรันจาก CLI) — ใช้ basename ของ PHP_SELF
    // แต่ห้ามคืนสตริงว่างเด็ดขาด (ดูเหตุผลด้านบน)
    $fallback = basename($_SERVER['PHP_SELF'] ?? '');
    return $fallback !== '' ? $fallback : 'cli.php';
}

/**
 * คืน URL ของหน้าหลัก (public/index.php) โดยไม่ขึ้นกับว่าหน้าที่เรียกอยู่ลึกแค่ไหน
 *
 * ใช้ path แบบ absolute-path (ขึ้นต้นด้วย "/") หา prefix โดยตัดที่ตำแหน่ง "/public/"
 * ใน SCRIPT_NAME เพื่อให้ผลลัพธ์เหมือนกันไม่ว่าจะเรียกจาก public/index.php,
 * public/pm/index.php หรือ public/pm/inventory/requisition.php ก็ตาม
 *
 * ถ้าไม่พบ "/public/" เลย (เช่น production ที่ vhost DocumentRoot ชี้ตรงไปที่ public/
 * อยู่แล้ว ตามที่ระบุใน .htaccess) แสดงว่า webroot ปัจจุบันคือ public/ อยู่แล้ว
 * จึงคืน "/index.php" ตรงๆ
 */
function homeUrl(): string
{
    return publicUrl('index.php');
}

/**
 * คืน URL แบบ absolute-path ไปยังสิ่งใดก็ตามใต้ public/ โดยไม่ขึ้นกับว่าหน้าที่เรียกอยู่ลึก
 * แค่ไหน — ใช้แก้ปัญหาเดียวกับ homeUrl() แต่ทั่วไปกว่า (ปลายทางไม่ใช่แค่ index.php)
 *
 * ต้องใช้ฟังก์ชันนี้ทุกครั้งที่หน้าใน public/pm/... เขียนลิงก์หรือ Location header
 * ชี้ไปยังหน้าอื่น (รวมถึงชี้กลับมาที่ตัวเอง) เพราะ path สัมพัทธ์เดิม (เช่น href="master?set=..."
 * หรือ header("Location: login")) ถูกตีความเทียบกับ URL ของ request/ตำแหน่งไฟล์ปัจจุบัน
 * ไม่ใช่เทียบกับ <base href> จึงพังทันทีที่หน้านั้นอยู่ลึกกว่าหน้าที่ public/ ตรงๆ (ดู homeUrl())
 *
 * ตัวอย่าง: publicUrl('login') -> "/noncenter/KNHRE/public/login"
 *           publicUrl('pm/settings/master') -> "/noncenter/KNHRE/public/pm/settings/master"
 *           publicUrl() -> "/noncenter/KNHRE/public/" (มี "/" ปิดท้ายเสมอ)
 *
 * ตัด "/" นำหน้า $path ออกก่อนเสมอ เพื่อให้ publicUrl('/login') กับ publicUrl('login') ได้ผลเดียวกัน
 */
function publicUrl(string $path = ''): string
{
    $path = ltrim($path, '/');
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $pos = strpos($scriptName, '/public/');
    $base = $pos !== false ? substr($scriptName, 0, $pos) . '/public/' : '/';
    return $base . $path;
}

/**
 * ยามระดับการกระทำ — เรียกในหน้าที่ต้องการสิทธิ์เฉพาะเจาะจง
 * ไม่มีสิทธิ์แล้ว redirect กลับหน้าหลักทันที
 */
function requirePermission(string $code): void
{
    if (can($code)) {
        return;
    }
    $_SESSION['error'] = 'คุณไม่มีสิทธิ์ดำเนินการนี้';
    header('Location: ' . homeUrl());
    exit;
}

/**
 * สร้างเงื่อนไข WHERE ตามขอบเขตของผู้ใช้
 * ใช้คู่กับ prepared statement เสมอ — พารามิเตอร์ถูกคืนแยกไม่ต่อเข้า SQL
 *
 * @return array{0:string,1:array} [sqlFragment, params]
 */
function scopeFilter(string $code, string $deptColumn, string $ownerColumn, ?int $userId = null): array
{
    $scope = permissionScope($code, $userId);

    if ($scope === null) {
        return ['1=0', []];          // ไม่มีสิทธิ์ = ไม่คืนแถวใดเลย
    }
    if ($scope === 'all') {
        return ['1=1', []];
    }

    $userId = $userId ?? (int)($_SESSION['user_id'] ?? 0);

    if ($scope === 'department') {
        global $pdo;
        try {
            $stmt = $pdo->prepare("SELECT department_id FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $deptId = $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('scopeFilter failed: ' . $e->getMessage());
            return ['1=0', []];
        }
        if ($deptId === false || $deptId === null) {
            return ['1=0', []];      // ไม่ได้สังกัดหน่วยงานใด จึงไม่เห็นอะไรเลย
        }
        return ["{$deptColumn} = ?", [(int)$deptId]];
    }

    return ["{$ownerColumn} = ?", [$userId]];   // own
}

/**
 * คืนสิทธิ์ที่หน้าหนึ่งต้องการ อ่านจากตาราง page_permissions
 * โหลดทั้งตารางครั้งเดียวต่อ request เพราะตารางเล็กและถูกถามทุกครั้งที่โหลดหน้า
 *
 * known = false หมายถึงหน้านั้นยังไม่ได้ลงทะเบียน ผู้เรียกต้องปฏิเสธการเข้าถึง
 *
 * @return array{permission: ?string, is_public: bool, known: bool}
 */
function pageRequiredPermission(string $page): array
{
    global $pdo;
    static $map = null;

    if ($map === null) {
        $map = [];
        try {
            $rows = $pdo->query("SELECT page, permission_code, is_public FROM page_permissions")
                        ->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $map[$r['page']] = [
                    'permission' => $r['permission_code'],
                    'is_public'  => ((int)$r['is_public'] === 1),
                    'known'      => true,
                ];
            }
        } catch (PDOException $e) {
            error_log('pageRequiredPermission failed: ' . $e->getMessage());
        }
    }

    return $map[$page] ?? ['permission' => null, 'is_public' => false, 'known' => false];
}

/**
 * อนุมัติเอกสารฉบับนี้ได้หรือไม่
 *
 * ต่างจาก can() ตรงที่บวกกฎ "ห้ามอนุมัติเอกสารของตัวเอง" เข้าไปด้วย
 *
 * บทบาท supply_head ได้สิทธิ์ทั้งโมดูลตามที่เจ้าของงานตัดสินใจ จึงถือทั้งสิทธิ์สร้าง
 * และสิทธิ์อนุมัติพร้อมกัน ส่วน dept_head ก็ถือทั้งสองอย่างเช่นกัน
 * การแยกหน้าที่ของสองบทบาทนี้จึงบังคับที่นี่ ไม่ใช่ที่ข้อมูลในตาราง
 *
 * @param ?int $createdBy ผู้สร้างเอกสาร — null เมื่อไม่ทราบ ซึ่งไม่ถือเป็นการอนุมัติตัวเอง
 */
function canApprove(string $code, ?int $createdBy, ?int $userId = null): bool
{
    if (!can($code, $userId)) {
        return false;
    }
    if ($createdBy === null) {
        return true;
    }
    $userId = $userId ?? (int)($_SESSION['user_id'] ?? 0);
    return (int)$createdBy !== (int)$userId;
}

/**
 * คืนรหัสบทบาททั้งหมดที่ผู้ใช้ถืออยู่ เช่น ['technician','supply_officer']
 *
 * ต่างจาก userPermissions() ที่คืนสิทธิ์ — ฟังก์ชันนี้คืนบทบาท ใช้ในที่ที่
 * นโยบายอ้างถึงบทบาทโดยตรง เช่น การบังคับ 2FA ตามบทบาท
 */
function userRoleCodes(?int $userId = null): array
{
    global $pdo;

    $userId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0);
    if ($userId <= 0) {
        return [];
    }
    if (_permCache('has', 'roles', $userId)) {
        return _permCache('get', 'roles', $userId);
    }
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        return [];
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?"
        );
        $stmt->execute([$userId]);
        $codes = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return _permCache('set', 'roles', $userId, $codes);
    } catch (PDOException $e) {
        error_log('userRoleCodes failed: ' . $e->getMessage());
        return [];
    }
}

/**
 * ผูกบทบาทให้ผู้ใช้จากชื่อบทบาทแบบเดิมที่หน้าจัดการผู้ใช้ยังส่งมา
 *
 * ลบบทบาทเดิมทั้งหมดของผู้ใช้คนนั้นก่อน แล้วผูกชุดใหม่ จึงใช้ได้ทั้งตอนสร้าง
 * ผู้ใช้ใหม่และตอนเปลี่ยนสิทธิ์ผู้ใช้เดิม
 *
 * ค่าที่ไม่รู้จักจะได้บทบาท staff ซึ่งมีสิทธิ์ต่ำสุด ไม่ใช่ปล่อยให้ไม่มีบทบาทเลย
 * เพราะผู้ใช้ที่ไม่มีบทบาทจะล็อกอินได้แต่ใช้งานอะไรไม่ได้ ซึ่งดูเหมือนระบบพัง
 */
function assignRoleByLegacyName(PDO $pdo, int $userId, string $legacyRole): void
{
    static $map = [
        'admin'  => ['admin'],
        'editor' => ['technician', 'supply_officer'],
        'user'   => ['staff'],
    ];
    $codes = $map[$legacyRole] ?? ['staff'];

    // แปลงรหัสบทบาทเป็น id ทั้งหมดก่อนแตะฐานข้อมูล — ถ้ารหัสใดไม่มีจริง (ซึ่งไม่ควรเกิด
    // เพราะ $map ด้านบนคงที่และคุมเอง) จะโยนตั้งแต่ก่อนเริ่มธุรกรรม ไม่ทิ้งผู้ใช้ไว้กลางทาง
    $roleIds = [];
    foreach ($codes as $c) {
        $roleIds[] = findRoleIdOrFail($pdo, $c);
    }

    // ธุรกรรม-รับรู้: ถ้า caller เปิดธุรกรรมไว้ก่อนแล้ว (เช่น ครอบ INSERT user +
    // assign role ไว้ด้วยกัน) ฟังก์ชันนี้จะไม่เปิด/ปิดธุรกรรมซ้อน (PDO/MySQL ไม่รองรับ
    // การซ้อนธุรกรรม) แต่จะปล่อยให้ caller เป็นผู้ commit/rollback เองทั้งหมด
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $del = $pdo->prepare("DELETE FROM user_roles WHERE user_id = ?");
        $del->execute([$userId]);

        $ins = $pdo->prepare("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)");
        foreach ($roleIds as $roleId) {
            $ins->execute([$userId, $roleId]);
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (PDOException $e) {
        if ($ownsTransaction) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * คืน id ของบทบาทตามรหัส หรือโยน InvalidArgumentException ถ้าไม่มีอยู่จริงในตาราง roles
 */
function findRoleIdOrFail(PDO $pdo, string $roleCode): int
{
    $find = $pdo->prepare("SELECT id FROM roles WHERE code = ?");
    $find->execute([$roleCode]);
    $roleId = $find->fetchColumn();
    if ($roleId === false) {
        throw new InvalidArgumentException("ไม่พบรหัสบทบาท '{$roleCode}' ในตาราง roles");
    }
    return (int)$roleId;
}

/**
 * ผูกบทบาทเดียวให้ผู้ใช้ด้วยรหัสบทบาทจริงจากตาราง roles (ไม่ใช่ชื่อบทบาทแบบเก่า)
 *
 * ลบบทบาทเดิมทั้งหมดของผู้ใช้ก่อน แล้วผูกตัวใหม่ จึงใช้ได้ทั้งตอนสร้างและตอนแก้
 *
 * โยน InvalidArgumentException ถ้ารหัสบทบาทไม่มีอยู่จริงในตาราง roles ก่อนเริ่มธุรกรรมใด ๆ
 * เพื่อไม่ให้ผู้ใช้ลงเอยด้วยการไม่มีบทบาทเลยจากการพิมพ์ผิด
 *
 * หมายเหตุ: ผู้ใช้หนึ่งคนถือได้หลายบทบาทในตาราง user_roles (ดู assignRoleByLegacyName()
 * ที่ผูกได้มากกว่าหนึ่ง) แต่ฟังก์ชันนี้ตั้งใจให้ถือทีละบทบาทเดียวต่อการเรียกหนึ่งครั้ง
 * เพราะเป็นฟังก์ชันที่ UI แบบ dropdown เลือกได้ทีละตัวเรียกใช้ — การให้ผู้ใช้ถือหลายบทบาท
 * พร้อมกันผ่านหน้าจอต้องรอหน้าจัดการบทบาทเต็มรูปแบบในแผนถัดไป
 */
function assignRoleByCode(PDO $pdo, int $userId, string $roleCode): void
{
    $roleId = findRoleIdOrFail($pdo, $roleCode);

    // ธุรกรรม-รับรู้: เช่นเดียวกับ assignRoleByLegacyName() ด้านบน — ถ้า caller เปิด
    // ธุรกรรมไว้ก่อนแล้ว (เช่น ครอบ INSERT user + assign role ไว้ด้วยกันเพื่อไม่ให้เหลือ
    // ผู้ใช้ที่ไม่มีบทบาทเมื่อ assign ล้มเหลว) ฟังก์ชันนี้จะไม่เปิด/ปิดธุรกรรมซ้อน
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $del = $pdo->prepare("DELETE FROM user_roles WHERE user_id = ?");
        $del->execute([$userId]);

        $ins = $pdo->prepare("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)");
        $ins->execute([$userId, $roleId]);

        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (PDOException $e) {
        if ($ownsTransaction) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * คืนรายการสิทธิ์ประจำคลัง (user_warehouses) ของผู้ใช้ map ตาม warehouse_id => row
 * แคชต่อ user_id ภายในหนึ่ง request (ล้างแคชได้ด้วย clearUserWarehouseGrantsCache())
 *
 * @return array<int, array<string, mixed>>
 */
function userWarehouseGrants(?int $userId = null, bool $refresh = false): array
{
    global $pdo;

    $userId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0);
    if ($userId <= 0) {
        return [];
    }
    if ($refresh) {
        _permCache('clear_bucket', 'warehouses', $userId);
    }
    if (_permCache('has', 'warehouses', $userId)) {
        return _permCache('get', 'warehouses', $userId);
    }
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        return [];
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM `user_warehouses` WHERE `user_id` = ?");
        $stmt->execute([$userId]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int)$row['warehouse_id']] = $row;
        }
        return _permCache('set', 'warehouses', $userId, $map);
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * ผู้ใช้มีสิทธิ์ดูแลข้ามทุกคลังหรือไม่ (admin หรือ supply_head)
 */
function hasGlobalWarehouseAccess(?int $userId = null): bool
{
    $roles = userRoleCodes($userId);
    return in_array('admin', $roles, true) || in_array('supply_head', $roles, true);
}

/**
 * ผู้ใช้มีสิทธิ์เข้าถึงหน้าศูนย์รวมคลังวัสดุ (Warehouse Hub / มุมมองรวมทุกคลัง) หรือไม่
 * คืน true เมื่อเป็น admin / supply_head หรือได้รับมอบหมายสิทธิ์ใน user_warehouses มากกว่า 1 คลัง
 */
function canAccessWarehouseHub(?int $userId = null): bool
{
    if (hasGlobalWarehouseAccess($userId)) {
        return true;
    }
    return count(userWarehouseGrants($userId)) > 1;
}

/**
 * ตรวจสิทธิ์ระดับคลังแบบ Strict Whitelist (Warehouse-Scoped RBAC)
 *
 * กติกา:
 * 1. ต้องมีสิทธิ์ระดับระบบ ($permCode) ผ่าน can() ก่อนเสมอ
 * 2. admin และ supply_head ผ่านได้ทุกคลัง
 * 3. รองรับสิทธิ์แบบ OR คั่นด้วย "|" (เช่น "inventory.receipt.create|inventory.material.manage")
 * 4. การสร้างใบเบิกวัสดุ (inventory.requisition.create) เปิดให้ผู้ใช้ทุกแผนกที่มีสิทธิ์ยื่นขอเบิกไปยังคลังปลายทางได้
 * 5. หัวหน้าหน่วยงานที่มีสิทธิ์อนุมัติใบเบิกระดับแผนก (inventory.requisition.approve, scope=department) อนุมัติใบเบิกของแผนกตนเองได้
 * 6. นอกเหนือจากข้อ 2, 4, 5 ใช้ Strict Whitelist จากตาราง user_warehouses เท่านั้น — หากไม่มีแถวสำหรับ $warehouseId จะคืน false เสมอ
 */
function canOnWarehouse(string $permCode, int $warehouseId, ?int $userId = null): bool
{
    if ($warehouseId <= 0) {
        return false;
    }
    if (!can($permCode, $userId)) {
        return false;
    }
    if (hasGlobalWarehouseAccess($userId)) {
        return true;
    }

    if (strpos($permCode, '|') !== false) {
        foreach (explode('|', $permCode) as $part) {
            $part = trim($part);
            if ($part !== '' && canOnWarehouse($part, $warehouseId, $userId)) {
                return true;
            }
        }
        return false;
    }

    // การสร้างใบเบิกวัสดุเป็นการขอเบิก "จาก" คลังปลายทาง ผู้ใช้ทุกแผนกที่มีสิทธิ์สร้างใบเบิกย่อมเลือกคลังปลายทางได้
    if ($permCode === 'inventory.requisition.create') {
        return true;
    }

    // หัวหน้าหน่วยงานที่อนุมัติใบเบิกของแผนกตนเอง (scope=department) อนุมัติใบเบิกของแผนกตนได้ไม่ว่าจะเบิกจากคลังไหน
    if ($permCode === 'inventory.requisition.approve' && permissionScope($permCode, $userId) === 'department') {
        return true;
    }

    $grants = userWarehouseGrants($userId);
    if (!isset($grants[$warehouseId])) {
        return false;
    }

    $g = $grants[$warehouseId];
    $level = (string)($g['access_level'] ?? 'viewer');
    if ($level === 'manager') {
        return true;
    }

    switch ($permCode) {
        case 'inventory.material.view':
            return true;
        case 'inventory.receipt.create':
            return (int)($g['can_receive'] ?? 0) === 1;
        case 'inventory.requisition.issue':
            return (int)($g['can_issue'] ?? 0) === 1;
        case 'inventory.requisition.approve':
            return (int)($g['can_approve'] ?? 0) === 1 || $level === 'approver';
        case 'inventory.material.manage':
            return (int)($g['can_count'] ?? 0) === 1;
        case 'inventory.period.close':
            return (int)($g['can_close_period'] ?? 0) === 1;
        default:
            return false;
    }
}

/**
 * ยามระดับคลัง — หากผู้ใช้ไม่มีสิทธิ์ดำเนินการในคลังที่ระบุ จะส่ง HTTP 403 พร้อมหน้าแจ้งปฏิเสธการเข้าถึงแล้วหยุดการทำงานทันที
 */
function requireWarehousePermission(string $permCode, int $warehouseId, ?int $userId = null): void
{
    if (canOnWarehouse($permCode, $warehouseId, $userId)) {
        return;
    }
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
    }
    $home = htmlspecialchars(homeUrl(), ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="th"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
       . '<title>403 — ไม่มีสิทธิ์เข้าถึงคลังวัสดุ</title>'
       . '<style>body{font-family:system-ui,-apple-system,sans-serif;background:#f8fafc;color:#0f172a;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:1rem}'
       . '.box{background:#fff;border:1px solid #e2e8f0;border-radius:12px;max-width:460px;width:100%;padding:2rem;text-align:center;box-shadow:0 4px 16px rgba(15,23,42,.06)}'
       . 'h1{margin:0 0 .5rem;font-size:1.25rem;color:#b91c1c}p{margin:0 0 1.25rem;color:#475569;font-size:.95rem;line-height:1.5}'
       . 'a{display:inline-block;padding:.55rem 1.1rem;border-radius:8px;background:#14626b;color:#fff;text-decoration:none;font-weight:600;font-size:.9rem}</style>'
       . '</head><body><div class="box"><h1>403 — ไม่มีสิทธิ์เข้าถึงคลังวัสดุนี้</h1>'
       . '<p>บัญชีของคุณไม่ได้รับมอบหมายสิทธิ์ดำเนินการในคลังวัสดุที่ร้องขอ กรุณาติดต่อผู้ดูแลระบบหรือหัวหน้าเจ้าหน้าที่พัสดุ</p>'
       . '<a href="' . $home . '">กลับหน้าหลัก</a></div></body></html>';
    exit;
}
