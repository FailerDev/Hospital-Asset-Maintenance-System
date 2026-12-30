<?php
$pageTitle = "จัดการผู้ใช้";
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn() || !isAdmin()) {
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

$stats = [
    'total'    => count($users),
    'active'   => count(array_filter($users, fn($u) => $u['status'] === 'active')),
    'pending'  => count(array_filter($users, fn($u) => $u['status'] === 'pending')),
    'inactive' => count(array_filter($users, fn($u) => $u['status'] === 'inactive')),
];
?>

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
                                    <button type="button" onclick="updateUserRole(<?php echo (int)$u['id']; ?>, '<?php echo htmlspecialchars($userRoles[0], ENT_QUOTES, 'UTF-8'); ?>', <?php echo htmlspecialchars(json_encode((string)$u['fullname'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>)"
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
                <button type="button" onclick="updateUserRole(<?php echo (int)$u['id']; ?>, '<?php echo htmlspecialchars($userRoles[0], ENT_QUOTES, 'UTF-8'); ?>', <?php echo htmlspecialchars(json_encode((string)$u['fullname'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>)"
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

function updateUserRole(userId, currentRole, fullname) {
    const roleOptionsHtml = ROLE_OPTIONS
        .map(r => `<option value="${escapeHtml(r.code)}" ${r.code === currentRole ? 'selected' : ''}>${escapeHtml(r.name_th)}</option>`)
        .join('');

    Swal.fire({
        title: 'เปลี่ยนสิทธิ์ผู้ใช้',
        width: 440,
        html: `
            <div class="fl-swal-form">
              ${fullname ? `<div><span class="fl-swal-userpill"><i class="fa-regular fa-user"></i> ${escapeHtml(fullname)}</span></div>` : ''}
              <div class="fl-swal-field">
                <label class="fl-swal-label" for="ur_role">บทบาท / สิทธิ์การใช้งาน</label>
                <select id="ur_role" class="cc-select">${roleOptionsHtml}</select>
              </div>
            </div>
        `,
        showCancelButton: true,
        confirmButtonText: 'บันทึก',
        cancelButtonText: 'ยกเลิก',
        focusConfirm: false,
        preConfirm: () => {
            const value = document.getElementById('ur_role').value;
            if (!value) { Swal.showValidationMessage('กรุณาเลือกสิทธิ์'); return false; }
            if (value === currentRole) { Swal.showValidationMessage('สิทธิ์เดิมเหมือนปัจจุบัน'); return false; }
            return value;
        }
    }).then((result) => {
        if (result.isConfirmed && result.value) {
            const body = new URLSearchParams();
            body.append('action', 'update_role');
            body.append('user_id', userId);
            body.append('role', result.value);
            postUserAction(body);
        }
    });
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
