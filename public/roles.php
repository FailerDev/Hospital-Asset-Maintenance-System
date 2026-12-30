<?php
// =============================================================================
// public/roles.php — จัดการบทบาทและสิทธิ์แบบโมดูล (Dynamic Roles & Permissions Matrix)
// 3-Tier Modular RBAC: โหลดกลุ่มโมดูลและสิทธิ์จากฐานข้อมูลอัตโนมัติ (Future-Proof)
// กฎเหล็ก: 0 Unicode Emojis & 0 Unicode Arrows — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Tokens
// =============================================================================

$pageTitle = 'บทบาทและสิทธิ์ (RBAC)';
require_once __DIR__ . '/../src/init.php';

requirePermission('system.user.manage');

require_once __DIR__ . '/../src/modules/shared/rbac_admin.php';

function rbacEsc(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$actorId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

// ---------------------------------------------------------------------------
// POST Handlers (CSRF-Protected)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['action'] ?? ''));
    $backRoleId = isset($_POST['role_id']) && ctype_digit((string)$_POST['role_id']) ? (int)$_POST['role_id'] : 0;
    $redirectTo = $backRoleId > 0 ? publicUrl('roles.php?role_id=' . $backRoleId) : publicUrl('roles.php');

    if (!verifyCsrfToken()) {
        $_SESSION['rbac_roles_err'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        header('Location: ' . $redirectTo);
        exit;
    }

    try {
        if ($action === 'create_role') {
            $newId = rbacCreateRole([
                'code'               => trim((string)($_POST['code'] ?? '')),
                'name_th'            => trim((string)($_POST['name_th'] ?? '')),
                'description'        => trim((string)($_POST['description'] ?? '')),
                'clone_from_role_id' => !empty($_POST['clone_from_role_id']) ? (int)$_POST['clone_from_role_id'] : null,
            ], $actorId);
            $_SESSION['rbac_roles_ok'] = 'สร้างบทบาทใหม่เรียบร้อยแล้ว';
            header('Location: ' . publicUrl('roles.php?role_id=' . $newId));
            exit;
        }

        if ($action === 'update_role') {
            if ($backRoleId <= 0) {
                throw new InvalidArgumentException('ไม่พบรหัสบทบาทที่ต้องการแก้ไข');
            }
            rbacUpdateRole($backRoleId, [
                'name_th'     => trim((string)($_POST['name_th'] ?? '')),
                'description' => trim((string)($_POST['description'] ?? '')),
            ], $actorId);
            $_SESSION['rbac_roles_ok'] = 'บันทึกข้อมูลบทบาทเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('roles.php?role_id=' . $backRoleId));
            exit;
        }

        if ($action === 'delete_role') {
            if ($backRoleId <= 0) {
                throw new InvalidArgumentException('ไม่พบรหัสบทบาทที่ต้องการลบ');
            }
            rbacDeleteRole($backRoleId, $actorId);
            $_SESSION['rbac_roles_ok'] = 'ลบบทบาทเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('roles.php'));
            exit;
        }

        if ($action === 'save_permissions') {
            if ($backRoleId <= 0) {
                throw new InvalidArgumentException('ไม่พบรหัสบทบาทที่ต้องการบันทึกสิทธิ์');
            }
            $checkedRaw = $_POST['perm_checked'] ?? [];
            $scopesRaw  = $_POST['perm_scope'] ?? [];
            $permScopes = [];
            if (is_array($checkedRaw)) {
                foreach ($checkedRaw as $pidRaw) {
                    $pid = (int)$pidRaw;
                    if ($pid <= 0) {
                        continue;
                    }
                    $sc = is_array($scopesRaw) && isset($scopesRaw[$pid]) ? trim((string)$scopesRaw[$pid]) : 'all';
                    if (!in_array($sc, ['all', 'department', 'own'], true)) {
                        $sc = 'all';
                    }
                    $permScopes[$pid] = $sc;
                }
            }
            rbacSaveRolePermissions($backRoleId, $permScopes, $actorId);
            $_SESSION['rbac_roles_ok'] = 'บันทึกตารางสิทธิ์ของบทบาทเรียบร้อยแล้ว (' . count($permScopes) . ' สิทธิ์)';
            header('Location: ' . publicUrl('roles.php?role_id=' . $backRoleId));
            exit;
        }

        $_SESSION['rbac_roles_err'] = 'คำสั่งไม่ถูกต้อง';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['rbac_roles_err'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('public/roles.php (' . $action . '): ' . $e->getMessage());
        $_SESSION['rbac_roles_err'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง';
    }

    header('Location: ' . $redirectTo);
    exit;
}

$flashOk  = $_SESSION['rbac_roles_ok'] ?? null;
$flashErr = $_SESSION['rbac_roles_err'] ?? null;
unset($_SESSION['rbac_roles_ok'], $_SESSION['rbac_roles_err']);

// ---------------------------------------------------------------------------
// Load Roles & Dynamic Grouped Permissions
// ---------------------------------------------------------------------------
$roles          = rbacListRolesWithCounts();
$groupedModules = rbacListPermissionsGrouped();

$selectedRoleId = isset($_GET['role_id']) && ctype_digit((string)$_GET['role_id']) ? (int)$_GET['role_id'] : 0;
$selectedRole   = null;
foreach ($roles as $r) {
    if ((int)$r['id'] === $selectedRoleId) {
        $selectedRole = $r;
        break;
    }
}
if ($selectedRole === null && !empty($roles)) {
    $selectedRole   = $roles[0];
    $selectedRoleId = (int)$selectedRole['id'];
}

$rolePerms = $selectedRole !== null ? rbacGetRolePermissions($selectedRoleId) : [];

$totalRoles  = count($roles);
$customRoles = count(array_filter($roles, fn($r) => (int)($r['is_system'] ?? 0) === 0));
$totalMods   = count($groupedModules);
$totalPerms  = 0;
foreach ($groupedModules as $mod) {
    $totalPerms += count($mod['permissions'] ?? []);
}

include __DIR__ . '/../src/header.php';
?>
<style>
.rbac-wrap {
    max-width: 1280px;
    margin: 0 auto;
    display: flex;
    flex-direction: column;
    gap: 20px;
}
.rbac-page-head {
    display: flex;
    flex-direction: column;
    gap: 12px;
}
@media (min-width: 640px) {
    .rbac-page-head {
        flex-direction: row;
        align-items: center;
        justify-content: space-between;
    }
}
.rbac-head-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}
.rbac-info-note {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 14px 18px;
    border-radius: 16px;
    border: 1px solid color-mix(in srgb, var(--from) 26%, var(--border));
    background: color-mix(in srgb, var(--from) 7%, var(--surface));
    font-size: 13px;
    color: var(--ink);
}
.rbac-info-note-icon {
    width: 34px;
    height: 34px;
    border-radius: 10px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    background: color-mix(in srgb, var(--from) 16%, var(--surface));
    color: var(--heading, var(--from));
}
.rbac-layout {
    display: grid;
    grid-template-columns: 1fr;
    gap: 20px;
    align-items: start;
}
@media (min-width: 1024px) {
    .rbac-layout {
        grid-template-columns: 320px minmax(0, 1fr);
    }
}
.rbac-card {
    border-radius: 18px;
    border: 1px solid var(--border);
    background: var(--surface);
    box-shadow: var(--shadow-card);
    overflow: hidden;
}
.rbac-card-head {
    padding: 16px 20px;
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
}
.rbac-card-body {
    padding: 18px 20px;
}
.rbac-role-list {
    padding: 8px;
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.rbac-role-item {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 12px 14px;
    border-radius: 12px;
    border: 1px solid transparent;
    text-decoration: none;
    color: var(--ink-strong);
    transition: background-color 0.15s ease, border-color 0.15s ease;
}
.rbac-role-item:hover {
    background: color-mix(in srgb, var(--sunken) 65%, var(--surface));
    border-color: var(--border);
}
.rbac-role-item.is-active {
    background: color-mix(in srgb, var(--from) 12%, var(--surface));
    border-color: color-mix(in srgb, var(--from) 38%, var(--border));
}
.rbac-role-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.rbac-role-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    font-size: 11.5px;
    color: var(--ink-subtle);
}
.rbac-edit-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 12px;
}
@media (min-width: 768px) {
    .rbac-edit-grid {
        grid-template-columns: 1fr 1.5fr auto;
        align-items: end;
    }
}
.rbac-toolbar {
    padding: 14px 20px;
    border-bottom: 1px solid var(--border);
    background: color-mix(in srgb, var(--sunken) 52%, var(--surface));
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
.rbac-search-wrap {
    position: relative;
    flex: 1 1 240px;
    min-width: 0;
}
.rbac-search-wrap i {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--ink-subtle);
    font-size: 12px;
    pointer-events: none;
}
.rbac-search-input {
    width: 100%;
    padding-left: 34px !important;
}
.rbac-mod-stack {
    padding: 16px 20px;
    display: flex;
    flex-direction: column;
    gap: 14px;
}
.rbac-mod-card {
    border-radius: 14px;
    border: 1px solid var(--border);
    background: var(--surface);
    overflow: hidden;
}
.rbac-mod-card.is-hidden {
    display: none;
}
.rbac-mod-head {
    padding: 12px 16px;
    background: color-mix(in srgb, var(--sunken) 58%, var(--surface));
    border-bottom: 1px solid var(--border);
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
.rbac-mod-title {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}
.rbac-mod-icon {
    width: 32px;
    height: 32px;
    border-radius: 9px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    background: color-mix(in srgb, var(--from) 14%, var(--surface));
    color: var(--heading, var(--from));
    font-size: 13px;
}
.rbac-mod-actions {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}
.rbac-perm-list {
    display: flex;
    flex-direction: column;
}
.rbac-perm-row {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 11px 16px;
    border-bottom: 1px solid color-mix(in srgb, var(--border) 65%, transparent);
    transition: background-color 0.12s ease;
}
.rbac-perm-row:last-child {
    border-bottom: 0;
}
.rbac-perm-row:hover {
    background: color-mix(in srgb, var(--sunken) 42%, var(--surface));
}
.rbac-perm-row.is-hidden {
    display: none;
}
@media (min-width: 640px) {
    .rbac-perm-row {
        flex-direction: row;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
    }
}
.rbac-perm-label {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    cursor: pointer;
    min-width: 0;
    flex: 1;
}
.rbac-perm-check {
    margin-top: 3px;
    width: 17px;
    height: 17px;
    accent-color: var(--from);
    cursor: pointer;
    flex-shrink: 0;
}
.rbac-perm-text {
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2px;
}
.rbac-perm-code {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 11.5px;
    color: var(--ink-subtle);
    word-break: break-all;
}
.rbac-scope-select {
    width: 100%;
    max-width: 195px;
    height: 34px !important;
    font-size: 12px !important;
    padding-top: 4px !important;
    padding-bottom: 4px !important;
}
.rbac-scope-select:disabled {
    opacity: 0.45;
    cursor: not-allowed;
}
.rbac-sticky-foot {
    padding: 14px 20px;
    border-top: 1px solid var(--border);
    background: color-mix(in srgb, var(--sunken) 52%, var(--surface));
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
</style>

<div class="pm-th rbac-wrap">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => publicUrl('index.php')],
        ['label' => 'จัดการผู้ใช้', 'href' => publicUrl('users.php')],
        ['label' => 'บทบาทและสิทธิ์ (RBAC)'],
    ]); ?>

    <div class="rbac-page-head">
        <div>
            <h1 class="text-xl font-bold fl-t-strong m-0">จัดการบทบาทและตารางสิทธิ์ (RBAC Matrix)</h1>
            <p class="text-sm fl-t-sub mt-1 m-0">สร้าง/ปรับแต่งบทบาท และกำหนดสิทธิ์รายโมดูลพร้อมขอบเขตข้อมูล (all / department / own)</p>
        </div>
        <div class="rbac-head-actions">
            <a href="<?php echo rbacEsc(publicUrl('users.php')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-users text-xs"></i> จัดการผู้ใช้และสิทธิ์รายคน
            </a>
            <button type="button" onclick="openCreateRoleModal()" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-plus text-xs"></i> สร้างบทบาทใหม่
            </button>
        </div>
    </div>

    <?php if ($flashOk !== null): ?>
        <?php echo renderFlash('ok', $flashOk); ?>
    <?php endif; ?>
    <?php if ($flashErr !== null): ?>
        <?php echo renderFlash('bad', $flashErr); ?>
    <?php endif; ?>

    <div class="rbac-info-note">
        <span class="rbac-info-note-icon" aria-hidden="true">
            <i class="fa-solid fa-cubes"></i>
        </span>
        <div>
            <strong class="fl-t-strong">สถาปัตยกรรมสิทธิ์แบบโมดูลอัตโนมัติ (Dynamic Modular RBAC)</strong>
            <p class="m-0 mt-0.5 fl-t-sub text-xs">
                รายการโมดูลและสิทธิ์ทั้งหมดในหน้านี้ดึงจากตาราง <code class="font-mono">permissions</code> โดยตรง
                หากในอนาคตมีการเพิ่มโมดูลใหม่เข้าสู่ระบบ ระบบจะสร้างการ์ดโมดูลและแสดงสิทธิ์ใหม่บนหน้านี้ให้อัตโนมัติทันทีโดยไม่ต้องแก้ไขโค้ดหน้าจอ
            </p>
        </div>
    </div>

    <!-- KPI Strip -->
    <div class="fl-kpis" style="margin-bottom: 0;">
        <div class="fl-kpi fl-tone-brand">
            <div class="fl-tile"><i class="fa-solid fa-user-shield"></i></div>
            <div class="fl-kpi-body">
                <small>บทบาททั้งหมด</small>
                <b class="pm-num"><?php echo number_format($totalRoles); ?></b>
            </div>
        </div>
        <div class="fl-kpi fl-tone-info">
            <div class="fl-tile"><i class="fa-solid fa-sliders"></i></div>
            <div class="fl-kpi-body">
                <small>บทบาทกำหนดเอง</small>
                <b class="pm-num"><?php echo number_format($customRoles); ?></b>
            </div>
        </div>
        <div class="fl-kpi fl-tone-ok">
            <div class="fl-tile"><i class="fa-solid fa-layer-group"></i></div>
            <div class="fl-kpi-body">
                <small>โมดูลในระบบ</small>
                <b class="pm-num"><?php echo number_format($totalMods); ?></b>
            </div>
        </div>
        <div class="fl-kpi fl-tone-neutral">
            <div class="fl-tile"><i class="fa-solid fa-key"></i></div>
            <div class="fl-kpi-body">
                <small>สิทธิ์ทั้งหมด</small>
                <b class="pm-num"><?php echo number_format($totalPerms); ?></b>
            </div>
        </div>
    </div>

    <!-- 2-Column Roles & Matrix Workspace -->
    <div class="rbac-layout">
        <!-- LEFT COLUMN: Role List -->
        <aside class="rbac-card" aria-label="รายการบทบาทในระบบ">
            <div class="rbac-card-head">
                <strong class="text-sm font-bold fl-t-strong">
                    <i class="fa-solid fa-list-ul fl-t-brand mr-1"></i> รายการบทบาท (<?php echo number_format($totalRoles); ?>)
                </strong>
                <button type="button" onclick="openCreateRoleModal()" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-plus text-[10px]"></i> เพิ่ม
                </button>
            </div>
            <div class="rbac-role-list">
                <?php foreach ($roles as $r):
                    $rid    = (int)$r['id'];
                    $isAct  = ($rid === $selectedRoleId);
                    $isSys  = ((int)($r['is_system'] ?? 0) === 1);
                ?>
                <a href="<?php echo rbacEsc(publicUrl('roles.php?role_id=' . $rid)); ?>"
                   class="rbac-role-item<?php echo $isAct ? ' is-active' : ''; ?>">
                    <div class="rbac-role-top">
                        <span class="text-sm font-semibold fl-t-strong truncate"><?php echo rbacEsc($r['name_th']); ?></span>
                        <?php if ($isSys): ?>
                            <span class="fl-status fl-tone-info" style="font-size: 10.5px;">ระบบ</span>
                        <?php else: ?>
                            <span class="fl-status fl-tone-brand" style="font-size: 10.5px;">กำหนดเอง</span>
                        <?php endif; ?>
                    </div>
                    <div class="rbac-role-meta pm-num">
                        <span class="font-mono"><?php echo rbacEsc($r['code']); ?></span>
                        <span>·</span>
                        <span><i class="fa-solid fa-users text-[10px]"></i> <?php echo number_format((int)$r['user_count']); ?></span>
                        <span>·</span>
                        <span><i class="fa-solid fa-key text-[10px]"></i> <?php echo number_format((int)$r['perm_count']); ?> สิทธิ์</span>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>
        </aside>

        <!-- RIGHT COLUMN: Selected Role Details & Dynamic Permissions Matrix -->
        <div style="display: flex; flex-direction: column; gap: 18px; min-width: 0;">
            <?php if ($selectedRole === null): ?>
                <div class="rbac-card">
                    <div class="fl-empty" style="padding: 48px 24px;">
                        <i class="fa-solid fa-user-shield"></i>
                        <b>ไม่พบบทบาทในระบบ</b>
                        <p>กรุณาสร้างบทบาทใหม่เพื่อเริ่มต้นกำหนดสิทธิ์</p>
                    </div>
                </div>
            <?php else:
                $isSystemRole = ((int)($selectedRole['is_system'] ?? 0) === 1);
                $isAdminRole  = ((string)$selectedRole['code'] === 'admin');
            ?>
            <!-- Role Metadata & Edit/Delete Card -->
            <section class="rbac-card">
                <div class="rbac-card-head">
                    <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px;">
                        <h2 class="text-base font-bold fl-t-strong m-0"><?php echo rbacEsc($selectedRole['name_th']); ?></h2>
                        <span class="fl-status fl-tone-neutral font-mono"><?php echo rbacEsc($selectedRole['code']); ?></span>
                        <?php if ($isSystemRole): ?>
                            <span class="fl-status fl-tone-info"><i class="fa-solid fa-shield-halved"></i> บทบาทระบบ</span>
                        <?php else: ?>
                            <span class="fl-status fl-tone-brand"><i class="fa-solid fa-sliders"></i> บทบาทกำหนดเอง</span>
                        <?php endif; ?>
                        <span class="fl-status fl-tone-ok pm-num">
                            <i class="fa-solid fa-users"></i> <?php echo number_format((int)$selectedRole['user_count']); ?> ผู้ใช้
                        </span>
                    </div>

                    <?php if (!$isSystemRole && !$isAdminRole): ?>
                    <form method="POST" action="<?php echo rbacEsc(publicUrl('roles.php')); ?>"
                          onsubmit="return confirm('ยืนยันลบบทบาทนี้? หากยังมีผู้ใช้ถือบทบาทนี้เพียงบทบาทเดียวระบบจะป้องกันไม่ให้ลบ');">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="delete_role">
                        <input type="hidden" name="role_id" value="<?php echo $selectedRoleId; ?>">
                        <button type="submit" class="cc-btn cc-btn-danger cc-btn-sm">
                            <i class="fa-solid fa-trash-can text-[11px]"></i> ลบบทบาท
                        </button>
                    </form>
                    <?php endif; ?>
                </div>

                <div class="rbac-card-body">
                    <form method="POST" action="<?php echo rbacEsc(publicUrl('roles.php')); ?>" class="rbac-edit-grid">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="update_role">
                        <input type="hidden" name="role_id" value="<?php echo $selectedRoleId; ?>">

                        <div class="fl-field">
                            <label for="editRoleNameTh" class="cc-label">ชื่อบทบาท (ภาษาไทย)</label>
                            <input type="text" id="editRoleNameTh" name="name_th" class="cc-input" required maxlength="100"
                                   value="<?php echo rbacEsc($selectedRole['name_th']); ?>">
                        </div>

                        <div class="fl-field">
                            <label for="editRoleDesc" class="cc-label">คำอธิบายบทบาท</label>
                            <input type="text" id="editRoleDesc" name="description" class="cc-input" maxlength="255"
                                   value="<?php echo rbacEsc($selectedRole['description'] ?? ''); ?>"
                                   placeholder="ระบุหน้าที่ความรับผิดชอบของบทบาทนี้">
                        </div>

                        <div>
                            <button type="submit" class="cc-btn cc-btn-ghost">
                                <i class="fa-solid fa-floppy-disk text-xs"></i> บันทึกชื่อ/คำอธิบาย
                            </button>
                        </div>
                    </form>
                </div>
            </section>

            <!-- Dynamic Permissions Matrix Card -->
            <section class="rbac-card">
                <form method="POST" action="<?php echo rbacEsc(publicUrl('roles.php')); ?>" id="rolePermsForm">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="save_permissions">
                    <input type="hidden" name="role_id" value="<?php echo $selectedRoleId; ?>">

                    <div class="rbac-toolbar">
                        <div class="rbac-search-wrap">
                            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                            <input type="search" id="permSearchInput" class="cc-input rbac-search-input"
                                   placeholder="ค้นหาสิทธิ์ด้วยชื่อไทย, รหัสสิทธิ์ หรือชื่อโมดูล...">
                        </div>

                        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px;">
                            <span class="fl-status fl-tone-brand pm-num" id="selectedPermCounter">
                                เลือกแล้ว <?php echo count($rolePerms); ?> / <?php echo $totalPerms; ?> สิทธิ์
                            </span>
                            <button type="button" onclick="rbacToggleAll(true)" class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-check-double text-[10px]"></i> เลือกทั้งหมด
                            </button>
                            <button type="button" onclick="rbacToggleAll(false)" class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-eraser text-[10px]"></i> ล้างทั้งหมด
                            </button>
                            <button type="submit" class="cc-btn cc-btn-primary cc-btn-sm">
                                <i class="fa-solid fa-floppy-disk text-[11px]"></i> บันทึกสิทธิ์บทบาทนี้
                            </button>
                        </div>
                    </div>

                    <div class="rbac-mod-stack" id="rbacModulesContainer">
                        <?php foreach ($groupedModules as $mod):
                            $modCode  = (string)$mod['code'];
                            $modLabel = (string)$mod['label_th'];
                            $modIcon  = (string)$mod['icon'];
                            $modPerms = $mod['permissions'] ?? [];
                            $modCheckedCount = 0;
                            foreach ($modPerms as $mp) {
                                if (isset($rolePerms[(int)$mp['id']])) {
                                    $modCheckedCount++;
                                }
                            }
                        ?>
                        <div class="rbac-mod-card" data-mod-card="<?php echo rbacEsc($modCode); ?>"
                             data-mod-search="<?php echo rbacEsc(mb_strtolower($modCode . ' ' . $modLabel, 'UTF-8')); ?>">
                            <div class="rbac-mod-head">
                                <div class="rbac-mod-title">
                                    <span class="rbac-mod-icon" aria-hidden="true">
                                        <i class="<?php echo rbacEsc($modIcon); ?>"></i>
                                    </span>
                                    <div style="min-width: 0;">
                                        <strong class="text-sm font-bold fl-t-strong"><?php echo rbacEsc($modLabel); ?></strong>
                                        <span class="text-xs fl-t-sub font-mono ml-1.5"><?php echo rbacEsc($modCode); ?></span>
                                    </div>
                                </div>
                                <div class="rbac-mod-actions">
                                    <span class="fl-status fl-tone-neutral pm-num rbac-mod-counter" data-mod-counter="<?php echo rbacEsc($modCode); ?>">
                                        <?php echo $modCheckedCount; ?> / <?php echo count($modPerms); ?>
                                    </span>
                                    <button type="button" onclick="rbacToggleModule('<?php echo rbacEsc($modCode); ?>', true)" class="cc-btn cc-btn-ghost cc-btn-sm">
                                        เลือกทั้งหมด
                                    </button>
                                    <button type="button" onclick="rbacToggleModule('<?php echo rbacEsc($modCode); ?>', false)" class="cc-btn cc-btn-ghost cc-btn-sm">
                                        ล้าง
                                    </button>
                                </div>
                            </div>

                            <div class="rbac-perm-list">
                                <?php foreach ($modPerms as $p):
                                    $pid        = (int)$p['id'];
                                    $pCode      = (string)$p['code'];
                                    $pLabel     = (string)$p['label_th'];
                                    $isChecked  = isset($rolePerms[$pid]);
                                    $scopeVal   = $isChecked ? (string)$rolePerms[$pid]['scope'] : 'all';
                                    $isLocked   = ($isAdminRole && $pCode === 'system.user.manage');
                                    $rowSearch  = mb_strtolower($pCode . ' ' . $pLabel . ' ' . $modCode . ' ' . $modLabel, 'UTF-8');
                                ?>
                                <div class="rbac-perm-row" data-perm-row data-search="<?php echo rbacEsc($rowSearch); ?>">
                                    <label class="rbac-perm-label">
                                        <input type="checkbox"
                                               class="rbac-perm-check"
                                               name="perm_checked[]"
                                               value="<?php echo $pid; ?>"
                                               data-mod="<?php echo rbacEsc($modCode); ?>"
                                               data-locked="<?php echo $isLocked ? '1' : '0'; ?>"
                                               <?php echo $isChecked ? 'checked' : ''; ?>
                                               <?php echo $isLocked ? 'onclick="return false;"' : ''; ?>
                                               onchange="rbacOnCheckChange(this)">
                                        <span class="rbac-perm-text">
                                            <span class="text-sm font-semibold fl-t-strong">
                                                <?php echo rbacEsc($pLabel); ?>
                                                <?php if ($isLocked): ?>
                                                    <span class="fl-status fl-tone-warn" style="font-size: 10px; margin-left: 4px;">
                                                        <i class="fa-solid fa-lock"></i> ป้องกันการล็อกตัวเอง
                                                    </span>
                                                <?php endif; ?>
                                            </span>
                                            <span class="rbac-perm-code"><?php echo rbacEsc($pCode); ?></span>
                                        </span>
                                    </label>

                                    <select name="perm_scope[<?php echo $pid; ?>]"
                                            class="cc-select rbac-scope-select"
                                            data-scope-for="<?php echo $pid; ?>"
                                            <?php echo $isChecked ? '' : 'disabled'; ?>
                                            aria-label="ขอบเขตสิทธิ์ <?php echo rbacEsc($pCode); ?>">
                                        <option value="all" <?php echo $scopeVal === 'all' ? 'selected' : ''; ?>>ทั้งโรงพยาบาล (all)</option>
                                        <option value="department" <?php echo $scopeVal === 'department' ? 'selected' : ''; ?>>เฉพาะแผนก (department)</option>
                                        <option value="own" <?php echo $scopeVal === 'own' ? 'selected' : ''; ?>>เฉพาะของตนเอง (own)</option>
                                    </select>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="rbac-sticky-foot">
                        <span class="text-xs fl-t-sub">
                            <i class="fa-solid fa-circle-info mr-1"></i>
                            การเปลี่ยนแปลงสิทธิ์บทบาทจะมีผลทันทีกับผู้ใช้ทุกคนที่ถือบทบาท <strong><?php echo rbacEsc($selectedRole['name_th']); ?></strong>
                        </span>
                        <button type="submit" class="cc-btn cc-btn-primary">
                            <i class="fa-solid fa-floppy-disk text-xs"></i> บันทึกสิทธิ์บทบาทนี้
                        </button>
                    </div>
                </form>
            </section>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ============= MODAL: สร้างบทบาทใหม่ ============= -->
<dialog id="createRoleModal" class="fl-modal fl-modal-sm" aria-labelledby="createRoleModalTitle">
    <form method="POST" action="<?php echo rbacEsc(publicUrl('roles.php')); ?>" class="fl-modal-shell">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="create_role">

        <div class="fl-modal-head">
            <span id="createRoleModalTitle"><i class="fa-solid fa-user-shield fl-t-brand"></i> สร้างบทบาทใหม่</span>
            <button type="button" onclick="document.getElementById('createRoleModal').close()" class="fl-iconbtn" style="width: 32px; height: 32px;" aria-label="ปิดหน้าต่าง">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="fl-modal-body space-y-4">
            <div class="fl-field">
                <label for="newRoleCode" class="cc-label">รหัสบทบาท (ภาษาอังกฤษพิมพ์เล็ก)</label>
                <input type="text" id="newRoleCode" name="code" class="cc-input font-mono" required
                       pattern="[a-z0-9_]+" maxlength="50"
                       placeholder="เช่น pharmacy_head หรือ lab_officer">
                <span class="text-xs fl-t-sub">ใช้เฉพาะ a-z, 0-9 และ _ (ขีดล่าง) เท่านั้น</span>
            </div>

            <div class="fl-field">
                <label for="newRoleNameTh" class="cc-label">ชื่อบทบาท (ภาษาไทย)</label>
                <input type="text" id="newRoleNameTh" name="name_th" class="cc-input" required maxlength="100"
                       placeholder="เช่น หัวหน้าคลังยา">
            </div>

            <div class="fl-field">
                <label for="newRoleDesc" class="cc-label">คำอธิบาย (ถ้ามี)</label>
                <input type="text" id="newRoleDesc" name="description" class="cc-input" maxlength="255"
                       placeholder="ระบุหน้าที่ความรับผิดชอบของบทบาทนี้">
            </div>

            <div class="fl-field">
                <label for="newRoleClone" class="cc-label">คัดลอกสิทธิ์จากบทบาทที่มีอยู่ (ไม่บังคับ)</label>
                <select id="newRoleClone" name="clone_from_role_id" class="cc-select">
                    <option value="">-- เริ่มจากบทบาทว่าง (ไม่คัดลอก) --</option>
                    <?php foreach ($roles as $r): ?>
                        <option value="<?php echo (int)$r['id']; ?>">
                            <?php echo rbacEsc($r['name_th'] . ' (' . $r['code'] . ' — ' . (int)$r['perm_count'] . ' สิทธิ์)'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="fl-modal-foot">
            <button type="button" onclick="document.getElementById('createRoleModal').close()" class="cc-btn cc-btn-ghost">ยกเลิก</button>
            <button type="submit" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-plus text-xs"></i> สร้างบทบาท
            </button>
        </div>
    </form>
</dialog>

<script>
function openCreateRoleModal() {
    var modal = document.getElementById('createRoleModal');
    if (modal && !modal.open) {
        modal.showModal();
    }
}

function rbacUpdateCounters() {
    var allChecks = document.querySelectorAll('.rbac-perm-check');
    var checkedTotal = 0;
    var modStats = {};

    allChecks.forEach(function (chk) {
        var mod = chk.getAttribute('data-mod') || '';
        if (!modStats[mod]) {
            modStats[mod] = { total: 0, checked: 0 };
        }
        modStats[mod].total++;
        if (chk.checked) {
            checkedTotal++;
            modStats[mod].checked++;
        }
    });

    var mainCounter = document.getElementById('selectedPermCounter');
    if (mainCounter) {
        mainCounter.textContent = 'เลือกแล้ว ' + checkedTotal + ' / ' + allChecks.length + ' สิทธิ์';
    }

    Object.keys(modStats).forEach(function (mod) {
        var badge = document.querySelector('[data-mod-counter="' + mod + '"]');
        if (badge) {
            badge.textContent = modStats[mod].checked + ' / ' + modStats[mod].total;
        }
    });
}

function rbacOnCheckChange(chk) {
    var pid = chk.value;
    var sel = document.querySelector('[data-scope-for="' + pid + '"]');
    if (sel) {
        sel.disabled = !chk.checked;
    }
    rbacUpdateCounters();
}

function rbacToggleModule(modCode, state) {
    var checks = document.querySelectorAll('.rbac-perm-check[data-mod="' + modCode + '"]');
    checks.forEach(function (chk) {
        if (chk.getAttribute('data-locked') === '1') {
            chk.checked = true;
        } else {
            chk.checked = state;
        }
        var sel = document.querySelector('[data-scope-for="' + chk.value + '"]');
        if (sel) {
            sel.disabled = !chk.checked;
        }
    });
    rbacUpdateCounters();
}

function rbacToggleAll(state) {
    var checks = document.querySelectorAll('.rbac-perm-check');
    checks.forEach(function (chk) {
        var row = chk.closest('[data-perm-row]');
        if (row && row.classList.contains('is-hidden')) {
            return;
        }
        if (chk.getAttribute('data-locked') === '1') {
            chk.checked = true;
        } else {
            chk.checked = state;
        }
        var sel = document.querySelector('[data-scope-for="' + chk.value + '"]');
        if (sel) {
            sel.disabled = !chk.checked;
        }
    });
    rbacUpdateCounters();
}

(function () {
    var searchInput = document.getElementById('permSearchInput');
    if (!searchInput) return;

    searchInput.addEventListener('input', function () {
        var q = String(searchInput.value || '').trim().toLowerCase();
        var cards = document.querySelectorAll('[data-mod-card]');

        cards.forEach(function (card) {
            var rows = card.querySelectorAll('[data-perm-row]');
            var visibleInCard = 0;

            rows.forEach(function (row) {
                var blob = row.getAttribute('data-search') || '';
                var hit = (q === '' || blob.indexOf(q) !== -1);
                row.classList.toggle('is-hidden', !hit);
                if (hit) visibleInCard++;
            });

            card.classList.toggle('is-hidden', visibleInCard === 0);
        });
    });
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
