<?php
$pageTitle = "จัดการผู้ใช้";
require_once __DIR__ . '/../src/init.php';
require_once __DIR__ . '/../src/modules/shared/rbac_admin.php';
require_once __DIR__ . '/../src/modules/inventory/warehouses.php';

if (!isLoggedIn() || (!can('system.user.manage') && !isAdmin())) {
    $_SESSION['error'] = "คุณไม่มีสิทธิ์เข้าถึงหน้านี้";
    header("Location: index");
    exit;
}

$csrf_token = generateCsrfToken();
$current_user_id = (int)$_SESSION['user_id'];

include __DIR__ . '/../src/header.php';

$stmt = $pdo->query("SELECT * FROM users ORDER BY created_at DESC");
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

$departments = getActiveDepartments();

$overrideCountsByUser = [];
try {
    $ovStmt = $pdo->query(
        "SELECT user_id,
                SUM(CASE WHEN effect = 'allow' THEN 1 ELSE 0 END) AS allow_cnt,
                SUM(CASE WHEN effect = 'deny' THEN 1 ELSE 0 END) AS deny_cnt
         FROM `user_permissions`
         GROUP BY user_id"
    );
    foreach ($ovStmt->fetchAll(PDO::FETCH_ASSOC) as $ovr) {
        $overrideCountsByUser[(int)$ovr['user_id']] = [
            'allow' => (int)$ovr['allow_cnt'],
            'deny'  => (int)$ovr['deny_cnt'],
        ];
    }
} catch (Throwable $e) {
    $overrideCountsByUser = [];
}

$warehouseCountsByUser = [];
try {
    $whStmt = $pdo->query("SELECT user_id, COUNT(*) AS cnt FROM `user_warehouses` GROUP BY user_id");
    foreach ($whStmt->fetchAll(PDO::FETCH_ASSOC) as $whr) {
        $warehouseCountsByUser[(int)$whr['user_id']] = (int)$whr['cnt'];
    }
} catch (Throwable $e) {
    $warehouseCountsByUser = [];
}

$stats = [
    'total'    => count($users),
    'active'   => count(array_filter($users, fn($u) => $u['status'] === 'active')),
    'pending'  => count(array_filter($users, fn($u) => $u['status'] === 'pending')),
    'inactive' => count(array_filter($users, fn($u) => $u['status'] === 'inactive')),
];
?>
<style>
    .uam-dialog {
        width: min(960px, calc(100vw - 24px));
        max-width: 960px;
        max-height: calc(100vh - 32px);
        padding: 0;
        border: 1px solid var(--card-border);
        border-radius: 18px;
        background: var(--surface);
        color: var(--ink);
        box-shadow: var(--shadow-hover);
        overflow: hidden;
    }
    .uam-dialog::backdrop {
        background: rgba(15, 23, 42, 0.55);
        backdrop-filter: blur(2px);
    }
    .uam-shell {
        display: flex;
        flex-direction: column;
        max-height: calc(100vh - 32px);
    }
    .uam-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 16px 22px;
        border-bottom: 1px solid var(--border);
        background: var(--surface);
    }
    .uam-tabs-bar {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        padding: 10px 22px;
        border-bottom: 1px solid var(--border);
        background: var(--sunken);
    }
    .uam-tab-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 8px 14px;
        border-radius: 10px;
        border: 1px solid transparent;
        background: transparent;
        color: var(--ink-subtle);
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.14s ease;
    }
    .uam-tab-btn:hover {
        background: var(--surface);
        color: var(--ink-strong);
    }
    .uam-tab-btn.is-active {
        background: var(--surface);
        color: var(--from);
        border-color: var(--card-border);
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.06);
    }
    .uam-body {
        flex: 1 1 auto;
        overflow-y: auto;
        padding: 20px 22px;
        background: var(--surface);
    }
    .uam-foot {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 14px 22px;
        border-top: 1px solid var(--border);
        background: var(--sunken);
    }
    .uam-panel { display: none; }
    .uam-panel.is-active { display: block; }
    .uam-role-grid {
        display: grid;
        grid-template-columns: repeat(1, minmax(0, 1fr));
        gap: 10px;
    }
    @media (min-width: 640px) {
        .uam-role-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    .uam-role-card {
        display: flex;
        align-items: flex-start;
        gap: 12px;
        padding: 14px 16px;
        border-radius: 12px;
        border: 1.5px solid var(--border);
        background: var(--surface);
        cursor: pointer;
        transition: border-color 0.15s ease, background-color 0.15s ease;
    }
    .uam-role-card:hover { background: var(--sunken); }
    .uam-role-card.is-checked {
        border-color: var(--from);
        background: color-mix(in srgb, var(--from) 7%, var(--surface));
    }
    .uam-mod-box {
        border: 1px solid var(--border);
        border-radius: 12px;
        overflow: hidden;
        margin-bottom: 14px;
        background: var(--surface);
    }
    .uam-mod-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 10px 14px;
        background: var(--sunken);
        border-bottom: 1px solid var(--border);
        font-size: 13px;
        font-weight: 700;
        color: var(--ink-strong);
    }
    .uam-perm-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 10px 14px;
        border-bottom: 1px solid var(--border);
        font-size: 13px;
    }
    .uam-perm-row:last-child { border-bottom: 0; }
    .uam-perm-row.is-allow { background: color-mix(in srgb, var(--ok-soft-bg) 45%, var(--surface)); }
    .uam-perm-row.is-deny  { background: color-mix(in srgb, var(--danger-soft-bg) 45%, var(--surface)); }
    .uam-wh-card {
        border: 1.5px solid var(--border);
        border-radius: 12px;
        padding: 14px 16px;
        margin-bottom: 12px;
        background: var(--surface);
    }
    .uam-wh-card.is-enabled {
        border-color: var(--from);
        background: color-mix(in srgb, var(--from) 5%, var(--surface));
    }
    .uam-wh-flags {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        margin-top: 12px;
        padding-top: 10px;
        border-top: 1px solid var(--border);
        font-size: 12.5px;
    }
    .uam-loading {
        padding: 48px 16px;
        text-align: center;
        color: var(--ink-subtle);
        font-size: 14px;
    }
</style>

<div class="space-y-6 max-w-7xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'จัดการผู้ใช้'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">จัดการผู้ใช้</h2>
            <p class="text-sm fl-t-sub mt-0.5">อนุมัติผู้ใช้ใหม่ จัดการสิทธิ์ แผนก 2FA และสถานะการใช้งาน</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="roles.php" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-user-shield text-xs"></i> จัดการบทบาทและสิทธิ์
            </a>
            <button type="button" onclick="createUser()" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-user-plus text-xs"></i> เพิ่มผู้ใช้
            </button>
        </div>
    </div>

    <div class="fl-kpis" style="margin-bottom:0;">
        <div class="fl-kpi fl-tone-brand">
            <div class="fl-tile"><i class="fa-solid fa-users"></i></div>
            <div class="fl-kpi-body">
                <small>ผู้ใช้ทั้งหมด</small>
                <b class="pm-num"><?php echo number_format($stats['total']); ?></b>
            </div>
        </div>
        <div class="fl-kpi fl-tone-ok">
            <div class="fl-tile"><i class="fa-solid fa-user-check"></i></div>
            <div class="fl-kpi-body">
                <small>ใช้งาน</small>
                <b class="pm-num"><?php echo number_format($stats['active']); ?></b>
            </div>
        </div>
        <div class="fl-kpi fl-tone-warn">
            <div class="fl-tile"><i class="fa-solid fa-user-clock"></i></div>
            <div class="fl-kpi-body">
                <small>รออนุมัติ</small>
                <b class="pm-num"><?php echo number_format($stats['pending']); ?></b>
            </div>
        </div>
        <div class="fl-kpi fl-tone-neutral">
            <div class="fl-tile"><i class="fa-solid fa-user-slash"></i></div>
            <div class="fl-kpi-body">
                <small>ปิดใช้งาน</small>
                <b class="pm-num"><?php echo number_format($stats['inactive']); ?></b>
            </div>
        </div>
    </div>

    <!-- Quick Filter Bar -->
    <div class="fl-box">
        <div class="fl-box-body grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
            <div class="fl-field sm:col-span-2">
                <label for="userSearchInput" class="cc-label">ค้นหาผู้ใช้</label>
                <input type="search" id="userSearchInput" class="cc-input" placeholder="ค้นหาชื่อ-สกุล, username, ตำแหน่ง หรือแผนก...">
            </div>
            <div class="fl-field">
                <label for="userStatusFilter" class="cc-label">สถานะ</label>
                <select id="userStatusFilter" class="cc-select">
                    <option value="">ทุกสถานะ</option>
                    <option value="active">ใช้งาน</option>
                    <option value="pending">รออนุมัติ</option>
                    <option value="inactive">ปิดใช้งาน</option>
                </select>
            </div>
        </div>
    </div>

    <?php
    $roleStyle = [
        'admin'          => ['fl-tone-brand',   'fa-shield-halved'],
        'supply_head'    => ['fl-tone-brand',   'fa-user-tie'],
        'dept_head'      => ['fl-tone-brand',   'fa-user-tie'],
        'approver'       => ['fl-tone-brand',   'fa-stamp'],
        'inspector'      => ['fl-tone-brand',   'fa-clipboard-check'],
        'supply_officer' => ['fl-tone-info',    'fa-boxes-stacked'],
        'store_officer'  => ['fl-tone-info',    'fa-warehouse'],
        'technician'     => ['fl-tone-info',    'fa-screwdriver-wrench'],
        'staff'          => ['fl-tone-neutral', 'fa-user'],
    ];
    $allRoles  = $pdo->query("SELECT code, name_th FROM roles ORDER BY sort_order")->fetchAll(PDO::FETCH_ASSOC);
    $roleNames = array_column($allRoles, 'name_th', 'code');
    $statusMeta = [
        'active'   => ['fl-tone-ok',      'ใช้งาน'],
        'pending'  => ['fl-tone-warn',    'รออนุมัติ'],
        'inactive' => ['fl-tone-neutral', 'ปิดใช้งาน'],
    ];
    ?>

    <!-- ============= Desktop table view (md+) ============= -->
    <div class="hidden md:block fl-box">
        <div class="fl-table-wrap">
            <table class="fl-table">
                <thead>
                    <tr>
                        <th>ผู้ใช้</th>
                        <th>ตำแหน่ง / แผนก</th>
                        <th>เบอร์โทร</th>
                        <th>สิทธิ์</th>
                        <th>สถานะ</th>
                        <th class="text-right">การจัดการ</th>
                    </tr>
                </thead>
                <tbody id="usersTableBody">
                    <?php if (empty($users)): ?>
                    <tr>
                        <td colspan="6" class="py-12 text-center fl-t-sub">ยังไม่มีผู้ใช้ในระบบ</td>
                    </tr>
                    <?php else: foreach ($users as $u):
                        $isSelf    = ((int)$u['id'] === $current_user_id);
                        $userRoles = userRoleCodes((int)$u['id']) ?: ['staff'];
                        $sm = $statusMeta[$u['status']] ?? ['fl-tone-neutral', $u['status']];
                        $searchBlob = mb_strtolower(($u['fullname'] ?? '') . ' ' . ($u['username'] ?? '') . ' ' . ($u['position'] ?? '') . ' ' . ($u['department'] ?? ''), 'UTF-8');
                        $uAvatarUrl = userAvatarUrl($u['avatar_path'] ?? null);
                    ?>
                    <tr class="user-row" data-search="<?php echo htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8'); ?>" data-status="<?php echo htmlspecialchars($u['status'], ENT_QUOTES, 'UTF-8'); ?>">
                        <td class="whitespace-nowrap">
                            <div class="flex items-center gap-3">
                                <?php if ($uAvatarUrl !== ''): ?>
                                <img src="<?php echo htmlspecialchars($uAvatarUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" class="w-9 h-9 rounded-full object-cover flex-shrink-0 border fl-bd">
                                <?php else: ?>
                                <div class="w-9 h-9 rounded-full fl-grad flex items-center justify-center text-xs font-bold flex-shrink-0">
                                    <?php echo htmlspecialchars(mb_substr($u['fullname'] ?? '?', 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>
                                </div>
                                <?php endif; ?>
                                <div class="min-w-0">
                                    <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($u['fullname'], ENT_QUOTES, 'UTF-8'); ?></p>
                                    <p class="text-xs fl-t-sub truncate">@<?php echo htmlspecialchars($u['username'], ENT_QUOTES, 'UTF-8'); ?></p>
                                </div>
                            </div>
                        </td>
                        <td>
                            <p class="text-sm fl-t-strong"><?php echo htmlspecialchars($u['position'], ENT_QUOTES, 'UTF-8'); ?></p>
                            <p class="text-xs fl-t-sub"><?php echo htmlspecialchars($u['department'], ENT_QUOTES, 'UTF-8'); ?></p>
                        </td>
                        <td class="text-sm fl-t font-mono"><?php echo htmlspecialchars($u['phone'] ?: '—', ENT_QUOTES, 'UTF-8'); ?></td>
                        <td>
                            <div class="flex flex-wrap gap-1">
                            <?php foreach ($userRoles as $rc): $style = $roleStyle[$rc] ?? ['fl-tone-neutral', 'fa-user']; ?>
                            <span class="fl-status <?php echo $style[0]; ?>">
                                <i class="fa-solid <?php echo $style[1]; ?> text-[10px]"></i> <?php echo htmlspecialchars($roleNames[$rc] ?? $rc, ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <?php endforeach; ?>
                            <?php
                            $uOv = $overrideCountsByUser[(int)$u['id']] ?? ['allow' => 0, 'deny' => 0];
                            $uWhCnt = $warehouseCountsByUser[(int)$u['id']] ?? 0;
                            if ($uOv['allow'] > 0 || $uOv['deny'] > 0):
                                $ovParts = [];
                                if ($uOv['allow'] > 0) { $ovParts[] = '+' . $uOv['allow']; }
                                if ($uOv['deny'] > 0)  { $ovParts[] = '-' . $uOv['deny']; }
                            ?>
                            <span class="fl-status <?php echo $uOv['deny'] > 0 ? 'fl-tone-warn' : 'fl-tone-info'; ?> pm-num" title="สิทธิ์เฉพาะรายบุคคล (Override)">
                                <i class="fa-solid fa-sliders text-[10px]"></i> Override: <?php echo htmlspecialchars(implode(' / ', $ovParts), ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <?php endif; ?>
                            <?php if ($uWhCnt > 0): ?>
                            <span class="fl-status fl-tone-ok pm-num" title="จำนวนคลังวัสดุที่ได้รับมอบสิทธิ์">
                                <i class="fa-solid fa-warehouse text-[10px]"></i> คลัง: <?php echo (int)$uWhCnt; ?>
                            </span>
                            <?php endif; ?>
                            <?php if (($u['twofa_force'] ?? 'default') === 'require'): ?>
                            <span class="fl-status fl-tone-warn" title="บังคับ 2FA"><i class="fa-solid fa-shield-halved text-[10px]"></i> บังคับ 2FA</span>
                            <?php elseif (($u['twofa_force'] ?? 'default') === 'exempt'): ?>
                            <span class="fl-status fl-tone-neutral" title="ยกเว้น 2FA">ยกเว้น 2FA</span>
                            <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <span class="fl-status <?php echo $sm[0]; ?>">
                                <?php echo htmlspecialchars($sm[1], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </td>
                        <td class="text-right">
                            <div class="flex justify-end flex-wrap gap-1.5">
                                <?php
                                $editPayload = json_encode([
                                    'id'            => (int)$u['id'],
                                    'username'      => (string)($u['username'] ?? ''),
                                    'fullname'      => (string)($u['fullname'] ?? ''),
                                    'position'      => (string)($u['position'] ?? ''),
                                    'department_id' => (int)($u['department_id'] ?? 0),
                                    'phone'         => (string)($u['phone'] ?? ''),
                                    'has_cid'       => !empty($u['hash_cid']),
                                    'avatar_url'    => $uAvatarUrl,
                                ], JSON_UNESCAPED_UNICODE);
                                ?>
                                <button type="button"
                                        data-user="<?php echo htmlspecialchars($editPayload, ENT_QUOTES, 'UTF-8'); ?>"
                                        onclick="editUserFromBtn(this)"
                                        class="cc-btn cc-btn-ghost cc-btn-sm">
                                    <i class="fa-solid fa-pen text-[10px]"></i> แก้ไข
                                </button>
                                <?php if ($isSelf): ?>
                                    <button type="button" onclick="openUserAccessModal(<?php echo (int)$u['id']; ?>, <?php echo htmlspecialchars(json_encode((string)$u['fullname'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>)"
                                            class="cc-btn cc-btn-ghost cc-btn-sm">
                                        <i class="fa-solid fa-user-gear text-[10px]"></i> สิทธิ์
                                    </button>
                                    <span class="text-xs fl-t-sub italic px-1" style="align-self:center;">— บัญชีของคุณ —</span>
                                <?php else: ?>
                                    <?php if ($u['status'] === 'pending'): ?>
                                    <button type="button" onclick="updateUserStatus(<?php echo (int)$u['id']; ?>, 'active')"
                                            class="cc-btn cc-btn-primary cc-btn-sm">
                                        <i class="fa-solid fa-check text-[10px]"></i> อนุมัติ
                                    </button>
                                    <?php endif; ?>

                                    <?php if ($u['status'] === 'active'): ?>
                                    <button type="button"
                                            data-user-id="<?php echo (int)$u['id']; ?>"
                                            data-dept-id="<?php echo (int)($u['department_id'] ?? 0); ?>"
                                            data-fullname="<?php echo htmlspecialchars((string)$u['fullname'], ENT_QUOTES, 'UTF-8'); ?>"
                                            onclick="updateUserDepartmentFromBtn(this)"
                                            class="cc-btn cc-btn-ghost cc-btn-sm">
                                        <i class="fa-solid fa-sitemap text-[10px]"></i> แผนก
                                    </button>
                                    <button type="button" onclick="openUserAccessModal(<?php echo (int)$u['id']; ?>, <?php echo htmlspecialchars(json_encode((string)$u['fullname'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>)"
                                            class="cc-btn cc-btn-ghost cc-btn-sm">
                                        <i class="fa-solid fa-user-gear text-[10px]"></i> สิทธิ์
                                    </button>
                                    <button type="button" onclick="updateUser2fa(<?php echo (int)$u['id']; ?>, '<?php echo htmlspecialchars($u['twofa_force'] ?? 'default', ENT_QUOTES, 'UTF-8'); ?>', <?php echo htmlspecialchars(json_encode((string)$u['fullname'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>)"
                                            class="cc-btn cc-btn-ghost cc-btn-sm">
                                        <i class="fa-solid fa-shield-halved text-[10px]"></i> 2FA
                                    </button>
                                    <button type="button" onclick="updateUserStatus(<?php echo (int)$u['id']; ?>, 'inactive')"
                                            class="cc-btn cc-btn-danger cc-btn-sm">
                                        <i class="fa-solid fa-ban text-[10px]"></i> ปิดใช้งาน
                                    </button>
                                    <?php endif; ?>

                                    <?php if ($u['status'] === 'inactive'): ?>
                                    <button type="button" onclick="updateUserStatus(<?php echo (int)$u['id']; ?>, 'active')"
                                            class="cc-btn cc-btn-primary cc-btn-sm">
                                        <i class="fa-solid fa-arrow-rotate-left text-[10px]"></i> เปิดใช้งาน
                                    </button>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ============= Mobile card view (< md) ============= -->
    <div class="md:hidden space-y-3" id="usersMobileList">
        <?php foreach ($users as $u):
            $isSelf    = ((int)$u['id'] === $current_user_id);
            $userRoles = userRoleCodes((int)$u['id']) ?: ['staff'];
            $sm = $statusMeta[$u['status']] ?? ['fl-tone-neutral', $u['status']];
            $searchBlob = mb_strtolower(($u['fullname'] ?? '') . ' ' . ($u['username'] ?? '') . ' ' . ($u['position'] ?? '') . ' ' . ($u['department'] ?? ''), 'UTF-8');
            $uAvatarUrlMob = userAvatarUrl($u['avatar_path'] ?? null);
        ?>
        <div class="fl-box p-4 user-card" data-search="<?php echo htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8'); ?>" data-status="<?php echo htmlspecialchars($u['status'], ENT_QUOTES, 'UTF-8'); ?>">
            <div class="flex items-start gap-3 mb-3">
                <?php if ($uAvatarUrlMob !== ''): ?>
                <img src="<?php echo htmlspecialchars($uAvatarUrlMob, ENT_QUOTES, 'UTF-8'); ?>" alt="" class="w-10 h-10 rounded-full object-cover flex-shrink-0 border fl-bd">
                <?php else: ?>
                <div class="w-10 h-10 rounded-full fl-grad flex items-center justify-center text-sm font-bold flex-shrink-0">
                    <?php echo htmlspecialchars(mb_substr($u['fullname'] ?? '?', 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <?php endif; ?>
                <div class="flex-1 min-w-0">
                    <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($u['fullname'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <p class="text-xs fl-t-sub truncate">@<?php echo htmlspecialchars($u['username'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <div class="flex flex-wrap gap-1 mt-2">
                        <?php foreach ($userRoles as $rc): $style = $roleStyle[$rc] ?? ['fl-tone-neutral', 'fa-user']; ?>
                        <span class="fl-status <?php echo $style[0]; ?>">
                            <i class="fa-solid <?php echo $style[1]; ?> text-[9px]"></i> <?php echo htmlspecialchars($roleNames[$rc] ?? $rc, ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                        <?php endforeach; ?>
                        <?php
                        $uOvMob = $overrideCountsByUser[(int)$u['id']] ?? ['allow' => 0, 'deny' => 0];
                        $uWhMob = $warehouseCountsByUser[(int)$u['id']] ?? 0;
                        if ($uOvMob['allow'] > 0 || $uOvMob['deny'] > 0):
                            $ovMobParts = [];
                            if ($uOvMob['allow'] > 0) { $ovMobParts[] = '+' . $uOvMob['allow']; }
                            if ($uOvMob['deny'] > 0)  { $ovMobParts[] = '-' . $uOvMob['deny']; }
                        ?>
                        <span class="fl-status <?php echo $uOvMob['deny'] > 0 ? 'fl-tone-warn' : 'fl-tone-info'; ?> pm-num">
                            <i class="fa-solid fa-sliders text-[9px]"></i> Override: <?php echo htmlspecialchars(implode(' / ', $ovMobParts), ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                        <?php endif; ?>
                        <?php if ($uWhMob > 0): ?>
                        <span class="fl-status fl-tone-ok pm-num">
                            <i class="fa-solid fa-warehouse text-[9px]"></i> คลัง: <?php echo (int)$uWhMob; ?>
                        </span>
                        <?php endif; ?>
                        <span class="fl-status <?php echo $sm[0]; ?>"><?php echo htmlspecialchars($sm[1], ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                </div>
            </div>

            <div class="space-y-1.5 text-xs mb-3 pl-12">
                <?php if (!empty($u['position'])): ?>
                <div class="flex gap-2">
                    <i class="fa-solid fa-briefcase fl-t-sub w-4 mt-0.5"></i>
                    <div class="flex-1 min-w-0">
                        <p class="fl-t-strong"><?php echo htmlspecialchars($u['position'], ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php if (!empty($u['department'])): ?>
                        <p class="fl-t-sub"><?php echo htmlspecialchars($u['department'], ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
                <?php if (!empty($u['phone'])): ?>
                <div class="flex gap-2">
                    <i class="fa-solid fa-phone fl-t-sub w-4 mt-0.5"></i>
                    <p class="fl-t font-mono flex-1"><?php echo htmlspecialchars($u['phone'], ENT_QUOTES, 'UTF-8'); ?></p>
                </div>
                <?php endif; ?>
            </div>

            <?php
            $editPayloadMob = json_encode([
                'id'            => (int)$u['id'],
                'username'      => (string)($u['username'] ?? ''),
                'fullname'      => (string)($u['fullname'] ?? ''),
                'position'      => (string)($u['position'] ?? ''),
                'department_id' => (int)($u['department_id'] ?? 0),
                'phone'         => (string)($u['phone'] ?? ''),
                'has_cid'       => !empty($u['hash_cid']),
                'avatar_url'    => $uAvatarUrlMob,
            ], JSON_UNESCAPED_UNICODE);
            ?>
            <div class="flex flex-wrap gap-1.5 pt-3 border-t fl-bd">
                <button type="button"
                        data-user="<?php echo htmlspecialchars($editPayloadMob, ENT_QUOTES, 'UTF-8'); ?>"
                        onclick="editUserFromBtn(this)"
                        class="cc-btn cc-btn-ghost cc-btn-sm flex-1">
                    <i class="fa-solid fa-pen text-[10px]"></i> แก้ไข
                </button>
                <?php if (!$isSelf): ?>
                <?php if ($u['status'] === 'pending'): ?>
                <button type="button" onclick="updateUserStatus(<?php echo (int)$u['id']; ?>, 'active')"
                        class="cc-btn cc-btn-primary cc-btn-sm flex-1">
                    <i class="fa-solid fa-check text-[10px]"></i> อนุมัติ
                </button>
                <?php endif; ?>

                <?php if ($u['status'] === 'active'): ?>
                <button type="button"
                        data-user-id="<?php echo (int)$u['id']; ?>"
                        data-dept-id="<?php echo (int)($u['department_id'] ?? 0); ?>"
                        data-fullname="<?php echo htmlspecialchars((string)$u['fullname'], ENT_QUOTES, 'UTF-8'); ?>"
                        onclick="updateUserDepartmentFromBtn(this)"
                        class="cc-btn cc-btn-ghost cc-btn-sm flex-1">
                    <i class="fa-solid fa-sitemap text-[10px]"></i> แผนก
                </button>
                <button type="button" onclick="openUserAccessModal(<?php echo (int)$u['id']; ?>, <?php echo htmlspecialchars(json_encode((string)$u['fullname'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>)"
                        class="cc-btn cc-btn-ghost cc-btn-sm flex-1">
                    <i class="fa-solid fa-user-gear text-[10px]"></i> สิทธิ์
                </button>
                <button type="button" onclick="updateUser2fa(<?php echo (int)$u['id']; ?>, '<?php echo htmlspecialchars($u['twofa_force'] ?? 'default', ENT_QUOTES, 'UTF-8'); ?>', <?php echo htmlspecialchars(json_encode((string)$u['fullname'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>)"
                        class="cc-btn cc-btn-ghost cc-btn-sm flex-1">
                    <i class="fa-solid fa-shield-halved text-[10px]"></i> 2FA
                </button>
                <button type="button" onclick="updateUserStatus(<?php echo (int)$u['id']; ?>, 'inactive')"
                        class="cc-btn cc-btn-danger cc-btn-sm flex-1">
                    <i class="fa-solid fa-ban text-[10px]"></i> ปิดใช้งาน
                </button>
                <?php endif; ?>

                <?php if ($u['status'] === 'inactive'): ?>
                <button type="button" onclick="updateUserStatus(<?php echo (int)$u['id']; ?>, 'active')"
                        class="cc-btn cc-btn-primary cc-btn-sm flex-1">
                    <i class="fa-solid fa-arrow-rotate-left text-[10px]"></i> เปิดใช้งาน
                </button>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>

        <?php if (empty($users)): ?>
        <div class="fl-box fl-empty px-6 py-12 text-center">
            <i class="fa-solid fa-users text-2xl fl-t-sub mb-2 block"></i>
            <p class="text-sm fl-t-sub">ยังไม่มีผู้ใช้ในระบบ</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ============= 4-TAB UNIFIED ACCESS MANAGEMENT MODAL ============= -->
<dialog id="userAccessModal" class="uam-dialog pm-th" aria-labelledby="uamModalTitle">
    <div class="uam-shell">
        <div class="uam-head">
            <div class="min-w-0">
                <div class="flex items-center gap-2">
                    <i class="fa-solid fa-user-shield fl-t-brand"></i>
                    <h3 id="uamModalTitle" class="text-base font-bold fl-t-strong truncate">จัดการสิทธิ์ผู้ใช้</h3>
                </div>
                <p id="uamUserSub" class="text-xs fl-t-sub mt-0.5 truncate"></p>
            </div>
            <button type="button" onclick="closeUserAccessModal()" class="fl-iconbtn" style="width:34px;height:34px;" aria-label="ปิด">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="uam-tabs-bar" role="tablist">
            <button type="button" class="uam-tab-btn is-active" data-uam-tab="roles" onclick="uamSwitchTab('roles')">
                <i class="fa-solid fa-id-badge"></i> บทบาท (Multi-Role)
            </button>
            <button type="button" class="uam-tab-btn" data-uam-tab="overrides" onclick="uamSwitchTab('overrides')">
                <i class="fa-solid fa-sliders"></i> สิทธิ์เฉพาะรายคน (Overrides)
            </button>
            <button type="button" class="uam-tab-btn" data-uam-tab="warehouses" onclick="uamSwitchTab('warehouses')">
                <i class="fa-solid fa-warehouse"></i> สิทธิ์ประจำคลังวัสดุ
            </button>
            <button type="button" class="uam-tab-btn" data-uam-tab="effective" onclick="uamSwitchTab('effective')">
                <i class="fa-solid fa-shield-check"></i> สิทธิ์สุทธิ (Effective)
            </button>
        </div>

        <div class="uam-body">
            <div id="uamLoading" class="uam-loading">
                <i class="fa-solid fa-circle-notch fa-spin mr-2"></i> กำลังโหลดข้อมูลสิทธิ์ผู้ใช้...
            </div>
            <div id="uamFeedback" style="display:none; margin-bottom:14px;"></div>

            <!-- TAB 1: Multi-Role -->
            <div id="uamPanel-roles" class="uam-panel">
                <p class="text-xs fl-t-sub" style="margin-bottom:12px;">
                    ผู้ใช้หนึ่งคนสามารถถือได้หลายบทบาทพร้อมกัน ระบบจะรวมสิทธิ์ทุกบทบาทและเลือกขอบเขต (Scope) ที่กว้างที่สุดให้อัตโนมัติ
                </p>
                <div id="uamRolesContainer" class="uam-role-grid"></div>
                <div style="margin-top:16px; display:flex; justify-content:flex-end;">
                    <button type="button" id="uamSaveRolesBtn" onclick="uamSaveRoles()" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk"></i> บันทึกบทบาท (Multi-Role)
                    </button>
                </div>
            </div>

            <!-- TAB 2: User Permission Overrides -->
            <div id="uamPanel-overrides" class="uam-panel">
                <div style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px; margin-bottom:14px;">
                    <input type="search" id="uamOvSearch" class="cc-input" style="flex:1 1 260px; max-width:420px;"
                           placeholder="ค้นหาสิทธิ์หรือโมดูล (เช่น คลัง, อนุมัติ, inventory)..." oninput="uamFilterOverrides()">
                    <div style="display:flex; align-items:center; gap:8px;">
                        <span class="text-xs fl-t-sub">ระงับสิทธิ์ (Deny) มีผลเหนือกว่าบทบาทเสมอ</span>
                        <button type="button" id="uamSaveOvBtn" onclick="uamSaveOverrides()" class="cc-btn cc-btn-primary cc-btn-sm">
                            <i class="fa-solid fa-floppy-disk"></i> บันทึกสิทธิ์เฉพาะรายคน
                        </button>
                    </div>
                </div>
                <div id="uamOverridesContainer"></div>
            </div>

            <!-- TAB 3: Warehouse Grants -->
            <div id="uamPanel-warehouses" class="uam-panel">
                <div style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px; margin-bottom:14px;">
                    <p class="text-xs fl-t-sub" style="margin:0;">
                        กำหนดสิทธิ์ปฏิบัติการประจำคลังวัสดุแต่ละแห่ง (ผู้ดูแลระบบและหัวหน้าพัสดุเข้าถึงทุกคลังอัตโนมัติ)
                    </p>
                    <button type="button" id="uamSaveWhBtn" onclick="uamSaveWarehouses()" class="cc-btn cc-btn-primary cc-btn-sm">
                        <i class="fa-solid fa-floppy-disk"></i> บันทึกสิทธิ์ประจำคลัง
                    </button>
                </div>
                <div id="uamWarehousesContainer"></div>
            </div>

            <!-- TAB 4: Effective Permissions -->
            <div id="uamPanel-effective" class="uam-panel">
                <div style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px; margin-bottom:14px;">
                    <div id="uamEffSummary" class="flex flex-wrap items-center gap-2"></div>
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t cursor-pointer">
                        <input type="checkbox" id="uamEffOnlyActive" checked onchange="uamRenderEffective()" class="w-4 h-4 rounded">
                        <span>แสดงเฉพาะสิทธิ์ที่ได้รับ / ถูกระงับ</span>
                    </label>
                </div>
                <div id="uamEffectiveContainer"></div>
            </div>
        </div>

        <div class="uam-foot">
            <span class="text-xs fl-t-sub"><i class="fa-solid fa-circle-info"></i> การเปลี่ยนแปลงแต่ละแท็บจะอัปเดตสิทธิ์สุทธิ (Effective) ทันทีที่บันทึก</span>
            <button type="button" onclick="closeUserAccessModal()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-xmark"></i> ปิดหน้าต่าง
            </button>
        </div>
    </div>
</dialog>

<script>
(function() {
    const searchEl = document.getElementById('userSearchInput');
    const statusEl = document.getElementById('userStatusFilter');
    function filterUsers() {
        const q = (searchEl?.value || '').trim().toLowerCase();
        const st = statusEl?.value || '';
        document.querySelectorAll('.user-row, .user-card').forEach((el) => {
            const matchQ = !q || (el.dataset.search || '').includes(q);
            const matchSt = !st || el.dataset.status === st;
            el.style.display = (matchQ && matchSt) ? '' : 'none';
        });
    }
    searchEl?.addEventListener('input', filterUsers);
    statusEl?.addEventListener('change', filterUsers);
})();
</script>

<script>
const CSRF_TOKEN = <?php echo json_encode($csrf_token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const ROLE_OPTIONS = <?php echo json_encode(array_map(fn($r) => ['code' => $r['code'], 'name_th' => $r['name_th']], $allRoles), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function postUserAction(body) {
    const isFormData = (typeof FormData !== 'undefined') && (body instanceof FormData);
    body.append('csrf_token', CSRF_TOKEN);
    const opts = isFormData
        ? { method: 'POST', body: body }
        : { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() };
    return fetch('user_action', opts)
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            Swal.fire({ icon: 'success', title: 'สำเร็จ', text: data.message }).then(() => location.reload());
        } else {
            Swal.fire({ icon: 'error', title: 'ผิดพลาด', text: data.message });
        }
    })
    .catch(() => Swal.fire({ icon: 'error', title: 'ผิดพลาด', text: 'เกิดข้อผิดพลาดในการเชื่อมต่อ' }));
}

function updateUserStatus(userId, status) {
    Swal.fire({
        title: 'ยืนยันการเปลี่ยนสถานะ',
        text: 'คุณแน่ใจว่าต้องการเปลี่ยนสถานะผู้ใช้?',
        icon: 'warning', showCancelButton: true,
        confirmButtonText: 'ยืนยัน', cancelButtonText: 'ยกเลิก'
    }).then((result) => {
        if (result.isConfirmed) {
            const body = new URLSearchParams();
            body.append('action', 'update_status');
            body.append('user_id', userId);
            body.append('status', status);
            postUserAction(body);
        }
    });
}

const DEPT_OPTIONS = <?php echo json_encode(array_map(fn($d) => ['id' => (int)$d['id'], 'name' => $d['name']], $departments), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function renderDeptComboHtml(inputId, selectedId) {
    const sel = DEPT_OPTIONS.find(d => Number(d.id) === Number(selectedId));
    const label = sel ? escapeHtml(sel.name) : 'เลือกแผนก...';
    const items = DEPT_OPTIONS.map(d => {
        const isSel = Number(d.id) === Number(selectedId);
        return `<button type="button" class="fl-picker-opt ${isSel ? 'selected' : ''}" data-val="${d.id}" data-label="${escapeHtml(d.name)}"><span>${escapeHtml(d.name)}</span><i class="fa-solid fa-check fl-picker-chk"></i></button>`;
    }).join('');
    return `
        <div class="fl-combo" data-combo-for="${inputId}">
            <input type="hidden" id="${inputId}" value="${sel ? sel.id : ''}">
            <button type="button" class="cc-input fl-combo-btn" data-combo-toggle>
                <span data-combo-label>${label}</span>
                <i class="fa-solid fa-chevron-down text-xs" style="color:var(--ink-subtle);"></i>
            </button>
            <div class="fl-combo-pop" data-combo-pop>
                <div class="fl-picker-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="search" class="cc-input" data-combo-search placeholder="พิมพ์ค้นหาแผนก...">
                </div>
                <div class="fl-picker-list" data-combo-list>
                    ${items}
                    <div class="fl-picker-empty" data-combo-empty style="display:none;">ไม่พบแผนกที่ค้นหา</div>
                </div>
            </div>
        </div>
    `;
}

function bindDeptCombo(rootEl) {
    if (!rootEl) return;
    rootEl.querySelectorAll('.fl-combo').forEach(combo => {
        const hidden = combo.querySelector('input[type="hidden"]');
        const toggle = combo.querySelector('[data-combo-toggle]');
        const labelEl = combo.querySelector('[data-combo-label]');
        const pop = combo.querySelector('[data-combo-pop]');
        const search = combo.querySelector('[data-combo-search]');
        const empty = combo.querySelector('[data-combo-empty]');
        const opts = Array.from(combo.querySelectorAll('.fl-picker-opt'));

        function setOpen(open) {
            pop.classList.toggle('open', open);
            if (open) {
                search.value = '';
                filter('');
                setTimeout(() => {
                    search.focus();
                    const sel = combo.querySelector('.fl-picker-opt.selected');
                    if (sel) sel.scrollIntoView({ block: 'nearest' });
                }, 10);
            }
        }
        function filter(q) {
            const needle = q.trim().toLowerCase();
            let shown = 0;
            opts.forEach(o => {
                const match = !needle || (o.dataset.label || '').toLowerCase().includes(needle);
                o.style.display = match ? 'flex' : 'none';
                if (match) shown++;
            });
            if (empty) empty.style.display = shown === 0 ? 'block' : 'none';
        }

        toggle.addEventListener('click', (e) => {
            e.stopPropagation();
            setOpen(!pop.classList.contains('open'));
        });
        search.addEventListener('input', () => filter(search.value));
        opts.forEach(o => {
            o.addEventListener('click', () => {
                hidden.value = o.dataset.val || '';
                labelEl.textContent = o.dataset.label || 'เลือกแผนก...';
                opts.forEach(x => x.classList.toggle('selected', x === o));
                setOpen(false);
            });
        });
        rootEl.addEventListener('click', (e) => {
            if (!combo.contains(e.target)) setOpen(false);
        });
    });
}

function createUser() {
    const roleOptionsHtml = ROLE_OPTIONS
        .map(r => `<option value="${escapeHtml(r.code)}">${escapeHtml(r.name_th)}</option>`)
        .join('');

    Swal.fire({
        title: 'เพิ่มผู้ใช้ใหม่',
        width: 560,
        html: `
            <div class="fl-swal-form">
              <div class="fl-swal-grid2">
                <div class="fl-swal-field">
                  <label class="fl-swal-label" for="nu_username">ชื่อผู้ใช้ (Username) *</label>
                  <input id="nu_username" class="cc-input" placeholder="เช่น somchai.j" maxlength="50">
                </div>
                <div class="fl-swal-field">
                  <label class="fl-swal-label" for="nu_password">รหัสผ่าน *</label>
                  <input id="nu_password" type="password" class="cc-input" placeholder="อย่างน้อย 6 ตัว">
                </div>
              </div>
              <div class="fl-swal-field">
                <label class="fl-swal-label" for="nu_fullname">ชื่อ-นามสกุล *</label>
                <input id="nu_fullname" class="cc-input" placeholder="เช่น นายสมชาย ใจดี" maxlength="100">
              </div>
              <div class="fl-swal-grid2">
                <div class="fl-swal-field">
                  <label class="fl-swal-label" for="nu_position">ตำแหน่ง *</label>
                  <input id="nu_position" class="cc-input" placeholder="เช่น นักวิชาการ" maxlength="100">
                </div>
                <div class="fl-swal-field">
                  <label class="fl-swal-label">แผนก *</label>
                  ${renderDeptComboHtml('nu_department_id', 0)}
                </div>
              </div>
              <div class="fl-swal-field">
                <label class="fl-swal-label" for="nu_cid">เลขบัตรประชาชน 13 หลัก <span style="font-weight:400;">(ไม่บังคับ — สำหรับเชื่อม Provider ID / ThaiD)</span></label>
                <input id="nu_cid" class="cc-input font-mono" inputmode="numeric" placeholder="x-xxxx-xxxxx-xx-x (เก็บเฉพาะค่าเข้ารหัส SHA-256)" maxlength="17">
              </div>
              <div class="fl-swal-grid3">
                <div class="fl-swal-field">
                  <label class="fl-swal-label" for="nu_phone">เบอร์โทร</label>
                  <input id="nu_phone" class="cc-input" placeholder="0xx-xxx-xxxx" maxlength="20">
                </div>
                <div class="fl-swal-field">
                  <label class="fl-swal-label" for="nu_role">สิทธิ์ *</label>
                  <select id="nu_role" class="cc-select">${roleOptionsHtml}</select>
                </div>
                <div class="fl-swal-field">
                  <label class="fl-swal-label" for="nu_status">สถานะ *</label>
                  <select id="nu_status" class="cc-select">
                    <option value="active">ใช้งาน</option>
                    <option value="pending">รออนุมัติ</option>
                    <option value="inactive">ปิดใช้งาน</option>
                  </select>
                </div>
              </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: 'บันทึก',
        cancelButtonText: 'ยกเลิก',
        focusConfirm: false,
        didOpen: (popup) => bindDeptCombo(popup),
        preConfirm: () => {
            const get = (id) => document.getElementById(id).value.trim();
            const username       = get('nu_username');
            const password       = document.getElementById('nu_password').value;
            const fullname       = get('nu_fullname');
            const position       = get('nu_position');
            const department_id  = get('nu_department_id');
            const cid            = get('nu_cid');
            const phone          = get('nu_phone');
            const role           = get('nu_role');
            const status         = get('nu_status');

            if (!username || !password || !fullname || !position || !department_id) {
                Swal.showValidationMessage('กรุณากรอกข้อมูลที่จำเป็น (* รวมถึงเลือกแผนก)');
                return false;
            }
            if (password.length < 6) {
                Swal.showValidationMessage('รหัสผ่านต้องยาวอย่างน้อย 6 ตัวอักษร');
                return false;
            }
            const cidDigits = cid.replace(/\D/g, '');
            if (cidDigits !== '' && cidDigits.length !== 13) {
                Swal.showValidationMessage('เลขบัตรประชาชนต้องมี 13 หลัก');
                return false;
            }
            return { username, password, fullname, position, department_id, cid: cidDigits, phone, role, status };
        }
    }).then((result) => {
        if (result.isConfirmed && result.value) {
            const body = new URLSearchParams();
            body.append('action', 'create');
            Object.entries(result.value).forEach(([k, v]) => body.append(k, v));
            postUserAction(body);
        }
    });
}

function editUserFromBtn(btn) {
    const u = JSON.parse(btn.dataset.user || '{}');
    editUser(u);
}

function editUser(u) {
    const initialChar = escapeHtml((u.fullname || '?').trim().charAt(0) || '?');
    const hasAvatar   = Boolean(u.avatar_url);
    let removeAvatarFlag = false;

    Swal.fire({
        title: 'แก้ไขข้อมูลผู้ใช้',
        width: 560,
        html: `
            <div class="fl-swal-form">
              <div class="flex flex-wrap items-center gap-3 pb-2 border-b fl-bd">
                <div id="eu_avatar_preview_wrap" class="w-14 h-14 rounded-2xl overflow-hidden fl-grad flex items-center justify-center text-lg font-bold flex-shrink-0 border fl-bd">
                  ${hasAvatar
                    ? `<img id="eu_avatar_preview_img" src="${escapeHtml(u.avatar_url)}" alt="" class="w-full h-full object-cover">`
                    : `<span id="eu_avatar_preview_fallback">${initialChar}</span>`
                  }
                </div>
                <div class="flex-1 min-w-0">
                  <div class="flex flex-wrap items-center gap-2">
                    <span class="fl-swal-userpill"><i class="fa-regular fa-user"></i> @${escapeHtml(u.username || '')}</span>
                    ${u.has_cid ? '<span class="fl-status fl-tone-ok"><i class="fa-solid fa-id-card text-[10px]"></i> ผูก CID แล้ว</span>' : '<span class="fl-status fl-tone-neutral"><i class="fa-solid fa-id-card text-[10px]"></i> ยังไม่ผูก CID</span>'}
                  </div>
                  <div class="flex flex-wrap items-center gap-2 mt-2">
                    <label for="eu_avatar_file" class="cc-btn cc-btn-ghost cc-btn-sm cursor-pointer">
                      <i class="fa-solid fa-camera text-[10px]"></i> เปลี่ยนรูปโปรไฟล์
                    </label>
                    <input id="eu_avatar_file" type="file" accept="image/jpeg,image/png,image/webp" data-fl-file-skip="1" class="hidden">
                    <button type="button" id="eu_avatar_remove_btn" class="cc-btn cc-btn-ghost cc-btn-sm" style="color:var(--bad-ink);${hasAvatar ? '' : 'display:none;'}">
                      <i class="fa-solid fa-trash-can text-[10px]"></i> ลบรูป
                    </button>
                    <span id="eu_avatar_hint" class="text-[11px] fl-t-sub">JPG, PNG, WEBP ไม่เกิน 3 MB</span>
                  </div>
                </div>
              </div>
              <div class="fl-swal-field">
                <label class="fl-swal-label" for="eu_fullname">ชื่อ-นามสกุล *</label>
                <input id="eu_fullname" class="cc-input" value="${escapeHtml(u.fullname || '')}" maxlength="100">
              </div>
              <div class="fl-swal-grid2">
                <div class="fl-swal-field">
                  <label class="fl-swal-label" for="eu_position">ตำแหน่ง *</label>
                  <input id="eu_position" class="cc-input" value="${escapeHtml(u.position || '')}" maxlength="100">
                </div>
                <div class="fl-swal-field">
                  <label class="fl-swal-label">แผนก *</label>
                  ${renderDeptComboHtml('eu_department_id', u.department_id || 0)}
                </div>
              </div>
              <div class="fl-swal-field">
                <label class="fl-swal-label" for="eu_cid">เลขบัตรประชาชน 13 หลัก <span style="font-weight:400;">(เชื่อม Provider ID / ThaiD)</span></label>
                <input id="eu_cid" class="cc-input font-mono" inputmode="numeric" placeholder="${u.has_cid ? 'ผูก CID ไว้แล้ว — กรอก 13 หลักหากต้องการเปลี่ยน' : 'กรอกเลขบัตร 13 หลัก (เก็บเฉพาะ SHA-256)'}" maxlength="17">
              </div>
              <div class="fl-swal-grid2">
                <div class="fl-swal-field">
                  <label class="fl-swal-label" for="eu_phone">เบอร์โทร</label>
                  <input id="eu_phone" class="cc-input" value="${escapeHtml(u.phone || '')}" placeholder="0xx-xxx-xxxx" maxlength="20">
                </div>
                <div class="fl-swal-field">
                  <label class="fl-swal-label" for="eu_new_password">รีเซ็ตรหัสผ่านใหม่</label>
                  <input id="eu_new_password" type="password" class="cc-input" placeholder="เว้นว่างหากไม่เปลี่ยน" autocomplete="new-password">
                </div>
              </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: 'บันทึก',
        cancelButtonText: 'ยกเลิก',
        focusConfirm: false,
        didOpen: (popup) => {
            bindDeptCombo(popup);
            const fileInput = popup.querySelector('#eu_avatar_file');
            const previewWrap = popup.querySelector('#eu_avatar_preview_wrap');
            const removeBtn = popup.querySelector('#eu_avatar_remove_btn');
            const hintEl = popup.querySelector('#eu_avatar_hint');

            fileInput && fileInput.addEventListener('change', () => {
                const f = fileInput.files && fileInput.files[0];
                if (!f) return;
                if (f.size > 3 * 1024 * 1024) {
                    Swal.showValidationMessage('รูปโปรไฟล์ต้องมีขนาดไม่เกิน 3 MB');
                    fileInput.value = '';
                    return;
                }
                Swal.resetValidationMessage();
                removeAvatarFlag = false;
                const url = URL.createObjectURL(f);
                previewWrap.innerHTML = `<img src="${url}" alt="" class="w-full h-full object-cover">`;
                if (removeBtn) removeBtn.style.display = '';
                if (hintEl) hintEl.textContent = f.name;
            });

            removeBtn && removeBtn.addEventListener('click', () => {
                removeAvatarFlag = true;
                if (fileInput) fileInput.value = '';
                previewWrap.innerHTML = `<span>${initialChar}</span>`;
                removeBtn.style.display = 'none';
                if (hintEl) hintEl.textContent = 'จะลบรูปโปรไฟล์เมื่อกดบันทึก';
            });
        },
        preConfirm: () => {
            const fullname      = document.getElementById('eu_fullname').value.trim();
            const position      = document.getElementById('eu_position').value.trim();
            const department_id = document.getElementById('eu_department_id').value.trim();
            const cid           = document.getElementById('eu_cid').value.trim();
            const phone         = document.getElementById('eu_phone').value.trim();
            const new_password  = document.getElementById('eu_new_password').value;
            const fileInput     = document.getElementById('eu_avatar_file');
            const avatarFile    = (fileInput && fileInput.files && fileInput.files[0]) ? fileInput.files[0] : null;

            if (!fullname || !position || !department_id) {
                Swal.showValidationMessage('กรุณากรอกชื่อ-นามสกุล ตำแหน่ง และเลือกแผนกให้ครบ');
                return false;
            }
            if (new_password !== '' && new_password.length < 6) {
                Swal.showValidationMessage('รหัสผ่านใหม่ต้องยาวอย่างน้อย 6 ตัวอักษร');
                return false;
            }
            const cidDigits = cid.replace(/\D/g, '');
            if (cidDigits !== '' && cidDigits.length !== 13) {
                Swal.showValidationMessage('เลขบัตรประชาชนต้องมี 13 หลัก');
                return false;
            }
            return { fullname, position, department_id, cid: cidDigits, phone, new_password, avatarFile, remove_avatar: removeAvatarFlag ? '1' : '0' };
        }
    }).then((result) => {
        if (result.isConfirmed && result.value) {
            const fd = new FormData();
            fd.append('action', 'update_profile');
            fd.append('user_id', u.id);
            fd.append('fullname', result.value.fullname);
            fd.append('position', result.value.position);
            fd.append('department_id', result.value.department_id);
            fd.append('cid', result.value.cid);
            fd.append('phone', result.value.phone);
            fd.append('new_password', result.value.new_password);
            fd.append('remove_avatar', result.value.remove_avatar);
            if (result.value.avatarFile) {
                fd.append('avatar', result.value.avatarFile);
            }
            postUserAction(fd);
        }
    });
}

function updateUserDepartmentFromBtn(btn) {
    const userId = parseInt(btn.dataset.userId || '0', 10);
    const currentDeptId = parseInt(btn.dataset.deptId || '0', 10);
    const fullname = btn.dataset.fullname || '';
    updateUserDepartment(userId, currentDeptId, fullname);
}

function updateUserDepartment(userId, currentDeptId, fullname) {
    const itemsHtml = DEPT_OPTIONS
        .map(d => {
            const sel = Number(d.id) === currentDeptId;
            return `<button type="button" class="fl-picker-opt ${sel ? 'selected' : ''}" data-dept-val="${d.id}" data-dept-name="${escapeHtml(d.name)}"><span>${escapeHtml(d.name)}</span><i class="fa-solid fa-check fl-picker-chk"></i></button>`;
        })
        .join('');

    let selectedId = currentDeptId ? String(currentDeptId) : '';

    Swal.fire({
        title: 'เปลี่ยนแผนก',
        width: 460,
        html: `
            <div class="fl-swal-form">
              <div><span class="fl-swal-userpill"><i class="fa-regular fa-user"></i> ${escapeHtml(fullname)}</span></div>
              <div class="fl-swal-field">
                <label class="fl-swal-label" for="ud_search">ค้นหาและเลือกแผนกใหม่</label>
                <div class="fl-picker">
                  <div class="fl-picker-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="search" id="ud_search" class="cc-input" placeholder="พิมพ์ชื่อแผนกเพื่อค้นหา..." autocomplete="off">
                  </div>
                  <div class="fl-picker-list" id="ud_list">
                    ${itemsHtml}
                    <div class="fl-picker-empty" id="ud_empty" style="display:none;">ไม่พบแผนกที่ค้นหา</div>
                  </div>
                </div>
              </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: 'บันทึก',
        cancelButtonText: 'ยกเลิก',
        focusConfirm: false,
        didOpen: (popup) => {
            const search = popup.querySelector('#ud_search');
            const empty  = popup.querySelector('#ud_empty');
            const opts   = Array.from(popup.querySelectorAll('[data-dept-val]'));

            const curOpt = popup.querySelector('.fl-picker-opt.selected');
            if (curOpt) curOpt.scrollIntoView({ block: 'center' });
            if (search) search.focus();

            opts.forEach(o => {
                o.addEventListener('click', () => {
                    selectedId = o.dataset.deptVal || '';
                    opts.forEach(x => x.classList.toggle('selected', x === o));
                });
            });

            search && search.addEventListener('input', () => {
                const q = search.value.trim().toLowerCase();
                let shown = 0;
                opts.forEach(o => {
                    const ok = !q || (o.dataset.deptName || '').toLowerCase().includes(q);
                    o.style.display = ok ? 'flex' : 'none';
                    if (ok) shown++;
                });
                if (empty) empty.style.display = shown === 0 ? 'block' : 'none';
            });
        },
        preConfirm: () => {
            if (!selectedId) { Swal.showValidationMessage('กรุณาเลือกแผนก'); return false; }
            if (Number(selectedId) === currentDeptId) { Swal.showValidationMessage('แผนกเดิมเหมือนปัจจุบัน'); return false; }
            return selectedId;
        }
    }).then((result) => {
        if (result.isConfirmed && result.value) {
            const body = new URLSearchParams();
            body.append('action', 'update_department');
            body.append('user_id', userId);
            body.append('department_id', result.value);
            postUserAction(body);
        }
    });
}

const UAM_STATE = {
    userId: 0,
    data: null,
    dirty: false,
    activeTab: 'roles',
};

const UAM_SCOPE_LABELS = {
    all: 'ทุกหน่วยงาน (All)',
    department: 'เฉพาะแผนก (Department)',
    own: 'เฉพาะของตนเอง (Own)',
};

function uamShowFeedback(tone, msg) {
    const box = document.getElementById('uamFeedback');
    if (!box) return;
    const cls = tone === 'ok' ? 'fl-flash fl-flash-ok' : 'fl-flash fl-flash-bad';
    const ico = tone === 'ok' ? 'fa-circle-check' : 'fa-circle-exclamation';
    box.innerHTML = `<div class="${cls}" style="margin-bottom:0;"><i class="fa-solid ${ico}"></i><span>${escapeHtml(msg)}</span></div>`;
    box.style.display = 'block';
}

function uamClearFeedback() {
    const box = document.getElementById('uamFeedback');
    if (box) { box.style.display = 'none'; box.innerHTML = ''; }
}

function uamSwitchTab(tabKey) {
    UAM_STATE.activeTab = tabKey;
    document.querySelectorAll('.uam-tab-btn').forEach(btn => {
        btn.classList.toggle('is-active', btn.dataset.uamTab === tabKey);
    });
    document.querySelectorAll('.uam-panel').forEach(p => {
        p.classList.toggle('is-active', p.id === 'uamPanel-' + tabKey);
    });
}

function closeUserAccessModal() {
    const dlg = document.getElementById('userAccessModal');
    if (dlg && dlg.open) { dlg.close(); }
    if (UAM_STATE.dirty) {
        location.reload();
    }
}

function openUserAccessModal(userId, fullname) {
    const dlg = document.getElementById('userAccessModal');
    if (!dlg) return;
    UAM_STATE.userId = Number(userId);
    UAM_STATE.dirty = false;
    uamClearFeedback();
    document.getElementById('uamModalTitle').textContent = 'จัดการสิทธิ์: ' + (fullname || ('#' + userId));
    document.getElementById('uamUserSub').textContent = 'กำลังโหลดข้อมูล...';
    document.getElementById('uamLoading').style.display = 'block';
    document.querySelectorAll('.uam-panel').forEach(p => p.classList.remove('is-active'));
    if (!dlg.open) { dlg.showModal(); }
    uamLoadUserAccess(userId, 'roles');
}

function updateUserRole(userId, currentRole, fullname) {
    openUserAccessModal(userId, fullname);
}

function uamLoadUserAccess(userId, targetTab) {
    const body = new URLSearchParams();
    body.append('action', 'get_user_access');
    body.append('user_id', String(userId));
    body.append('csrf_token', CSRF_TOKEN);

    return fetch('user_action', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
    })
    .then(r => r.json())
    .then(res => {
        document.getElementById('uamLoading').style.display = 'none';
        if (!res.success) {
            uamShowFeedback('bad', res.message || 'ไม่สามารถโหลดข้อมูลสิทธิ์ผู้ใช้ได้');
            return;
        }
        UAM_STATE.data = res;
        const u = res.user || {};
        document.getElementById('uamModalTitle').textContent = 'จัดการสิทธิ์: ' + (u.fullname || ('#' + userId));
        document.getElementById('uamUserSub').textContent = '@' + (u.username || '') + (u.department ? (' · ' + u.department) : '') + (u.position ? (' · ' + u.position) : '');
        uamRenderRoles();
        uamRenderOverrides();
        uamRenderWarehouses();
        uamRenderEffective();
        uamSwitchTab(targetTab || UAM_STATE.activeTab || 'roles');
    })
    .catch(() => {
        document.getElementById('uamLoading').style.display = 'none';
        uamShowFeedback('bad', 'เกิดข้อผิดพลาดในการเชื่อมต่อเซิร์ฟเวอร์');
    });
}

function uamRenderRoles() {
    const wrap = document.getElementById('uamRolesContainer');
    const data = UAM_STATE.data;
    if (!wrap || !data) return;
    const assigned = new Set(data.user_roles || []);
    wrap.innerHTML = (data.all_roles || []).map(r => {
        const checked = assigned.has(r.code);
        return `
            <label class="uam-role-card ${checked ? 'is-checked' : ''}" data-role-card>
                <input type="checkbox" class="uam-role-cb w-4 h-4 mt-0.5 rounded" value="${escapeHtml(r.code)}" ${checked ? 'checked' : ''}
                       onchange="this.closest('[data-role-card]').classList.toggle('is-checked', this.checked)">
                <div style="min-width:0; flex:1;">
                    <div style="display:flex; flex-wrap:wrap; align-items:center; gap:6px;">
                        <strong class="text-sm fl-t-strong">${escapeHtml(r.name_th)}</strong>
                        <span class="fl-status fl-tone-neutral font-mono text-[11px]">${escapeHtml(r.code)}</span>
                        <span class="text-[11px] fl-t-sub pm-num">${Number(r.perm_count || 0)} สิทธิ์</span>
                    </div>
                    ${r.description ? `<p class="text-xs fl-t-sub" style="margin:4px 0 0;">${escapeHtml(r.description)}</p>` : ''}
                </div>
            </label>
        `;
    }).join('');
}

function uamSaveRoles() {
    const checked = Array.from(document.querySelectorAll('.uam-role-cb:checked')).map(cb => cb.value);
    if (checked.length === 0) {
        uamShowFeedback('bad', 'กรุณาเลือกอย่างน้อย 1 บทบาทให้ผู้ใช้');
        return;
    }
    const btn = document.getElementById('uamSaveRolesBtn');
    if (btn) btn.disabled = true;
    uamClearFeedback();

    const body = new URLSearchParams();
    body.append('action', 'update_roles');
    body.append('user_id', String(UAM_STATE.userId));
    body.append('roles', JSON.stringify(checked));
    body.append('csrf_token', CSRF_TOKEN);

    fetch('user_action', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
    })
    .then(r => r.json())
    .then(res => {
        if (btn) btn.disabled = false;
        if (!res.success) {
            uamShowFeedback('bad', res.message || 'บันทึกบทบาทไม่สำเร็จ');
            return;
        }
        UAM_STATE.dirty = true;
        uamShowFeedback('ok', res.message || 'บันทึกบทบาทเรียบร้อยแล้ว');
        uamLoadUserAccess(UAM_STATE.userId, 'roles');
    })
    .catch(() => {
        if (btn) btn.disabled = false;
        uamShowFeedback('bad', 'เกิดข้อผิดพลาดในการเชื่อมต่อ');
    });
}

function uamRenderOverrides() {
    const wrap = document.getElementById('uamOverridesContainer');
    const data = UAM_STATE.data;
    if (!wrap || !data) return;

    const html = (data.modules || []).map(mod => {
        const rows = (mod.permissions || []).map(p => {
            const ov = p.override || null;
            const effect = ov ? ov.effect : 'inherit';
            const scope = ov ? ov.scope : (p.role_scope || 'all');
            const rowCls = effect === 'allow' ? 'is-allow' : (effect === 'deny' ? 'is-deny' : '');
            const roleHint = (p.role_sources && p.role_sources.length > 0)
                ? `จากบทบาท (${escapeHtml(UAM_SCOPE_LABELS[p.role_scope] || p.role_scope || 'all')})`
                : 'ไม่ได้รับจากบทบาท';
            const searchKey = (mod.label_th + ' ' + mod.code + ' ' + p.label_th + ' ' + p.code).toLowerCase();
            return `
                <div class="uam-perm-row ${rowCls}" data-ov-row data-pid="${Number(p.id)}" data-search="${escapeHtml(searchKey)}">
                    <div style="min-width:220px; flex:1 1 260px;">
                        <div class="font-semibold fl-t-strong">${escapeHtml(p.label_th)}</div>
                        <div class="text-xs fl-t-sub font-mono">${escapeHtml(p.code)} · <span class="pm-th">${roleHint}</span></div>
                    </div>
                    <div style="display:flex; flex-wrap:wrap; align-items:center; gap:8px;">
                        <select class="cc-select uam-ov-effect" style="width:auto; min-width:140px; height:34px; font-size:12.5px;" onchange="uamSyncOvRow(this)">
                            <option value="inherit" ${effect === 'inherit' ? 'selected' : ''}>ตามบทบาท</option>
                            <option value="allow" ${effect === 'allow' ? 'selected' : ''}>อนุญาตเพิ่ม (Allow)</option>
                            <option value="deny" ${effect === 'deny' ? 'selected' : ''}>ระงับสิทธิ์ (Deny)</option>
                        </select>
                        <select class="cc-select uam-ov-scope" style="width:auto; min-width:130px; height:34px; font-size:12.5px;" ${effect === 'allow' ? '' : 'disabled'}>
                            <option value="all" ${scope === 'all' ? 'selected' : ''}>ทุกหน่วยงาน (all)</option>
                            <option value="department" ${scope === 'department' ? 'selected' : ''}>เฉพาะแผนก (dept)</option>
                            <option value="own" ${scope === 'own' ? 'selected' : ''}>เฉพาะของตน (own)</option>
                        </select>
                    </div>
                </div>
            `;
        }).join('');

        return `
            <div class="uam-mod-box" data-ov-mod>
                <div class="uam-mod-head">
                    <span><i class="${escapeHtml(mod.icon || 'fa-solid fa-cube')} fl-t-brand mr-1.5"></i> ${escapeHtml(mod.label_th)}</span>
                    <span class="text-xs fl-t-sub pm-num">${(mod.permissions || []).length} รายการ</span>
                </div>
                <div>${rows}</div>
            </div>
        `;
    }).join('');

    wrap.innerHTML = html || '<div class="fl-empty"><p>ไม่พบรายการสิทธิ์ในระบบ</p></div>';
    uamFilterOverrides();
}

function uamSyncOvRow(sel) {
    const row = sel.closest('[data-ov-row]');
    if (!row) return;
    const val = sel.value;
    row.classList.toggle('is-allow', val === 'allow');
    row.classList.toggle('is-deny', val === 'deny');
    const sc = row.querySelector('.uam-ov-scope');
    if (sc) sc.disabled = (val !== 'allow');
}

function uamFilterOverrides() {
    const q = (document.getElementById('uamOvSearch')?.value || '').trim().toLowerCase();
    document.querySelectorAll('[data-ov-mod]').forEach(modBox => {
        let visible = 0;
        modBox.querySelectorAll('[data-ov-row]').forEach(row => {
            const match = !q || (row.dataset.search || '').includes(q);
            row.style.display = match ? 'flex' : 'none';
            if (match) visible++;
        });
        modBox.style.display = visible > 0 ? 'block' : 'none';
    });
}

function uamSaveOverrides() {
    const overrides = [];
    document.querySelectorAll('[data-ov-row]').forEach(row => {
        const eff = row.querySelector('.uam-ov-effect')?.value || 'inherit';
        if (eff === 'allow' || eff === 'deny') {
            overrides.push({
                permission_id: Number(row.dataset.pid),
                effect: eff,
                scope: row.querySelector('.uam-ov-scope')?.value || 'all',
            });
        }
    });

    const btn = document.getElementById('uamSaveOvBtn');
    if (btn) btn.disabled = true;
    uamClearFeedback();

    const body = new URLSearchParams();
    body.append('action', 'save_user_overrides');
    body.append('user_id', String(UAM_STATE.userId));
    body.append('overrides', JSON.stringify(overrides));
    body.append('csrf_token', CSRF_TOKEN);

    fetch('user_action', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
    })
    .then(r => r.json())
    .then(res => {
        if (btn) btn.disabled = false;
        if (!res.success) {
            uamShowFeedback('bad', res.message || 'บันทึกสิทธิ์เฉพาะรายบุคคลไม่สำเร็จ');
            return;
        }
        UAM_STATE.dirty = true;
        uamShowFeedback('ok', res.message || 'บันทึกสิทธิ์เฉพาะรายบุคคลเรียบร้อยแล้ว');
        uamLoadUserAccess(UAM_STATE.userId, 'overrides');
    })
    .catch(() => {
        if (btn) btn.disabled = false;
        uamShowFeedback('bad', 'เกิดข้อผิดพลาดในการเชื่อมต่อ');
    });
}

function uamRenderWarehouses() {
    const wrap = document.getElementById('uamWarehousesContainer');
    const data = UAM_STATE.data;
    if (!wrap || !data) return;

    const grants = data.user_warehouses || {};
    const html = (data.all_warehouses || []).map(w => {
        const wid = Number(w.id);
        const g = grants[wid] || grants[String(wid)] || null;
        const enabled = Boolean(g);
        const level = g ? (g.access_level || 'operator') : 'operator';
        const cRcv = g ? Number(g.can_receive) === 1 : true;
        const cIss = g ? Number(g.can_issue) === 1 : true;
        const cApv = g ? Number(g.can_approve) === 1 : false;
        const cCnt = g ? Number(g.can_count) === 1 : true;
        const cCls = g ? Number(g.can_close_period) === 1 : false;
        const cDef = g ? Number(g.is_default) === 1 : false;

        return `
            <div class="uam-wh-card ${enabled ? 'is-enabled' : ''}" data-wh-card data-wh-id="${wid}">
                <div style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px;">
                    <label style="display:flex; align-items:center; gap:10px; cursor:pointer;">
                        <input type="checkbox" class="uam-wh-enable w-4 h-4 rounded" ${enabled ? 'checked' : ''} onchange="uamToggleWhCard(this)">
                        <i class="${escapeHtml(w.icon || 'fa-solid fa-warehouse')} fl-t-brand"></i>
                        <span>
                            <strong class="text-sm fl-t-strong">${escapeHtml(w.name_th)}</strong>
                            <span class="fl-status fl-tone-neutral font-mono text-[11px] ml-1">${escapeHtml(w.code)}</span>
                        </span>
                    </label>
                    <select class="cc-select uam-wh-level" style="width:auto; min-width:190px; height:34px; font-size:12.5px;" ${enabled ? '' : 'disabled'} onchange="uamSyncWhLevelPreset(this)">
                        <option value="viewer" ${level === 'viewer' ? 'selected' : ''}>Viewer (ดูข้อมูลอย่างเดียว)</option>
                        <option value="operator" ${level === 'operator' ? 'selected' : ''}>Operator (ปฏิบัติการคลัง)</option>
                        <option value="approver" ${level === 'approver' ? 'selected' : ''}>Approver (ผู้อนุมัติประจำคลัง)</option>
                        <option value="manager" ${level === 'manager' ? 'selected' : ''}>Manager (หัวหน้าคลัง)</option>
                    </select>
                </div>
                <div class="uam-wh-flags" style="${enabled ? '' : 'opacity:0.45;'}">
                    <label class="inline-flex items-center gap-1.5 cursor-pointer"><input type="checkbox" class="uam-wh-f-rcv" ${cRcv ? 'checked' : ''} ${enabled ? '' : 'disabled'}> รับเข้า</label>
                    <label class="inline-flex items-center gap-1.5 cursor-pointer"><input type="checkbox" class="uam-wh-f-iss" ${cIss ? 'checked' : ''} ${enabled ? '' : 'disabled'}> จ่ายออก</label>
                    <label class="inline-flex items-center gap-1.5 cursor-pointer"><input type="checkbox" class="uam-wh-f-apv" ${cApv ? 'checked' : ''} ${enabled ? '' : 'disabled'}> อนุมัติ</label>
                    <label class="inline-flex items-center gap-1.5 cursor-pointer"><input type="checkbox" class="uam-wh-f-cnt" ${cCnt ? 'checked' : ''} ${enabled ? '' : 'disabled'}> ตรวจนับ</label>
                    <label class="inline-flex items-center gap-1.5 cursor-pointer"><input type="checkbox" class="uam-wh-f-cls" ${cCls ? 'checked' : ''} ${enabled ? '' : 'disabled'}> ปิดงวด</label>
                    <label class="inline-flex items-center gap-1.5 cursor-pointer fl-t-brand font-semibold"><input type="radio" name="uam_wh_default" class="uam-wh-f-def" value="${wid}" ${cDef ? 'checked' : ''} ${enabled ? '' : 'disabled'}> คลังเริ่มต้น</label>
                </div>
            </div>
        `;
    }).join('');

    wrap.innerHTML = html || '<div class="fl-empty"><p>ไม่พบคลังวัสดุที่เปิดใช้งาน</p></div>';
}

function uamToggleWhCard(cb) {
    const card = cb.closest('[data-wh-card]');
    if (!card) return;
    const on = cb.checked;
    card.classList.toggle('is-enabled', on);
    const flags = card.querySelector('.uam-wh-flags');
    if (flags) flags.style.opacity = on ? '1' : '0.45';
    card.querySelectorAll('.uam-wh-level, .uam-wh-flags input').forEach(el => {
        el.disabled = !on;
        if (!on && el.type === 'radio') el.checked = false;
    });
}

function uamSyncWhLevelPreset(sel) {
    const card = sel.closest('[data-wh-card]');
    if (!card) return;
    const lv = sel.value;
    card.querySelector('.uam-wh-f-rcv').checked = (lv !== 'viewer');
    card.querySelector('.uam-wh-f-iss').checked = (lv !== 'viewer');
    card.querySelector('.uam-wh-f-apv').checked = (lv === 'approver' || lv === 'manager');
    card.querySelector('.uam-wh-f-cnt').checked = (lv !== 'viewer');
    card.querySelector('.uam-wh-f-cls').checked = (lv === 'manager');
}

function uamSaveWarehouses() {
    const list = [];
    document.querySelectorAll('[data-wh-card]').forEach(card => {
        if (!card.querySelector('.uam-wh-enable')?.checked) return;
        list.push({
            warehouse_id: Number(card.dataset.whId),
            access_level: card.querySelector('.uam-wh-level')?.value || 'operator',
            can_receive: card.querySelector('.uam-wh-f-rcv')?.checked ? 1 : 0,
            can_issue: card.querySelector('.uam-wh-f-iss')?.checked ? 1 : 0,
            can_approve: card.querySelector('.uam-wh-f-apv')?.checked ? 1 : 0,
            can_count: card.querySelector('.uam-wh-f-cnt')?.checked ? 1 : 0,
            can_close_period: card.querySelector('.uam-wh-f-cls')?.checked ? 1 : 0,
            is_default: card.querySelector('.uam-wh-f-def')?.checked ? 1 : 0,
        });
    });

    const btn = document.getElementById('uamSaveWhBtn');
    if (btn) btn.disabled = true;
    uamClearFeedback();

    const body = new URLSearchParams();
    body.append('action', 'save_user_warehouses');
    body.append('user_id', String(UAM_STATE.userId));
    body.append('warehouses', JSON.stringify(list));
    body.append('csrf_token', CSRF_TOKEN);

    fetch('user_action', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
    })
    .then(r => r.json())
    .then(res => {
        if (btn) btn.disabled = false;
        if (!res.success) {
            uamShowFeedback('bad', res.message || 'บันทึกสิทธิ์ประจำคลังไม่สำเร็จ');
            return;
        }
        UAM_STATE.dirty = true;
        uamShowFeedback('ok', res.message || 'บันทึกสิทธิ์ประจำคลังเรียบร้อยแล้ว');
        uamLoadUserAccess(UAM_STATE.userId, 'warehouses');
    })
    .catch(() => {
        if (btn) btn.disabled = false;
        uamShowFeedback('bad', 'เกิดข้อผิดพลาดในการเชื่อมต่อ');
    });
}

function uamRenderEffective() {
    const wrap = document.getElementById('uamEffectiveContainer');
    const sumEl = document.getElementById('uamEffSummary');
    const data = UAM_STATE.data;
    if (!wrap || !data) return;

    const onlyActive = Boolean(document.getElementById('uamEffOnlyActive')?.checked);
    let cntRole = 0, cntAllow = 0, cntDeny = 0;

    const modsHtml = (data.modules || []).map(mod => {
        const rows = [];
        (mod.permissions || []).forEach(p => {
            if (p.source === 'role') cntRole++;
            else if (p.source === 'override_allow') cntAllow++;
            else if (p.source === 'override_deny') cntDeny++;

            if (onlyActive && p.source === 'none') return;

            let srcBadge = '<span class="fl-status fl-tone-neutral">ไม่มีสิทธิ์</span>';
            if (p.source === 'role') srcBadge = '<span class="fl-status fl-tone-ok"><i class="fa-solid fa-id-badge text-[10px]"></i> จากบทบาท</span>';
            else if (p.source === 'override_allow') srcBadge = '<span class="fl-status fl-tone-info"><i class="fa-solid fa-plus text-[10px]"></i> อนุญาตเพิ่ม</span>';
            else if (p.source === 'override_deny') srcBadge = '<span class="fl-status fl-tone-bad"><i class="fa-solid fa-ban text-[10px]"></i> ถูกระงับ</span>';

            const scopeBadge = p.effective_allowed && p.effective_scope
                ? `<span class="fl-status fl-tone-brand">${escapeHtml(UAM_SCOPE_LABELS[p.effective_scope] || p.effective_scope)}</span>`
                : '';

            rows.push(`
                <div class="uam-perm-row ${p.source === 'override_allow' ? 'is-allow' : (p.source === 'override_deny' ? 'is-deny' : '')}">
                    <div style="min-width:200px; flex:1;">
                        <div class="font-semibold fl-t-strong">${escapeHtml(p.label_th)}</div>
                        <div class="text-xs fl-t-sub font-mono">${escapeHtml(p.code)}</div>
                    </div>
                    <div style="display:flex; flex-wrap:wrap; align-items:center; gap:6px;">
                        ${scopeBadge}
                        ${srcBadge}
                    </div>
                </div>
            `);
        });
        if (rows.length === 0) return '';
        return `
            <div class="uam-mod-box">
                <div class="uam-mod-head">
                    <span><i class="${escapeHtml(mod.icon || 'fa-solid fa-cube')} fl-t-brand mr-1.5"></i> ${escapeHtml(mod.label_th)}</span>
                    <span class="text-xs fl-t-sub pm-num">${rows.length} รายการ</span>
                </div>
                <div>${rows.join('')}</div>
            </div>
        `;
    }).filter(Boolean).join('');

    if (sumEl) {
        sumEl.innerHTML = `
            <span class="fl-status fl-tone-ok pm-num"><i class="fa-solid fa-id-badge"></i> จากบทบาท: ${cntRole}</span>
            <span class="fl-status fl-tone-info pm-num"><i class="fa-solid fa-plus"></i> อนุญาตเพิ่ม: ${cntAllow}</span>
            <span class="fl-status fl-tone-bad pm-num"><i class="fa-solid fa-ban"></i> ถูกระงับ: ${cntDeny}</span>
        `;
    }

    wrap.innerHTML = modsHtml || '<div class="fl-empty"><i class="fa-solid fa-shield-halved"></i><b>ไม่มีรายการสิทธิ์ที่ตรงเงื่อนไข</b></div>';
}

function updateUser2fa(userId, currentForce, fullname) {
    const opts = [
        ['default', 'Default — ตามการตั้งค่า role ที่บังคับ 2FA'],
        ['require', 'Require — บังคับเปิด 2FA เสมอ (ผู้ใช้ปิดเองไม่ได้)'],
        ['exempt',  'Exempt — ยกเว้นไม่ต้องใช้ 2FA'],
    ];
    const optionsHtml = opts
        .map(([val, label]) => `<option value="${val}" ${val === currentForce ? 'selected' : ''}>${escapeHtml(label)}</option>`)
        .join('');

    Swal.fire({
        title: 'ตั้งค่า 2FA สำหรับผู้ใช้นี้',
        width: 460,
        html: `
            <div class="fl-swal-form">
              ${fullname ? `<div><span class="fl-swal-userpill"><i class="fa-regular fa-user"></i> ${escapeHtml(fullname)}</span></div>` : ''}
              <div class="fl-swal-field">
                <label class="fl-swal-label" for="u2fa_force">นโยบาย 2FA</label>
                <select id="u2fa_force" class="cc-select">${optionsHtml}</select>
              </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: 'บันทึก',
        cancelButtonText: 'ยกเลิก',
        focusConfirm: false,
        preConfirm: () => {
            const value = document.getElementById('u2fa_force').value;
            if (!value) { Swal.showValidationMessage('กรุณาเลือกค่า'); return false; }
            if (value === currentForce) { Swal.showValidationMessage('ค่าเดิมเหมือนปัจจุบัน'); return false; }
            return value;
        }
    }).then((result) => {
        if (result.isConfirmed && result.value) {
            const body = new URLSearchParams();
            body.append('action', 'update_2fa_force');
            body.append('user_id', userId);
            body.append('twofa_force', result.value);
            postUserAction(body);
        }
    });
}
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
