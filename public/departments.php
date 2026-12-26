<?php
$pageTitle = "จัดการแผนก";
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn() || !isAdmin()) {
    $_SESSION['error'] = "คุณไม่มีสิทธิ์เข้าถึงหน้านี้";
    header("Location: index");
    exit;
}

if (!isset($pdo) || $pdo === null) {
    $_SESSION['error'] = "ไม่สามารถเชื่อมต่อฐานข้อมูลได้";
    header("Location: index"); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf_token']) || empty($_SESSION['csrf_token']) ||
        !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        $_SESSION['error'] = "Token ความปลอดภัยไม่ถูกต้อง";
        header("Location: departments"); exit;
    }

    if (isset($_POST['dept_add'])) {
        $name = trim($_POST['dept_name'] ?? '');
        $sort = (int)($_POST['dept_sort'] ?? 0);
        if ($name === '') {
            $_SESSION['error'] = "กรุณากรอกชื่อแผนก";
        } else {
            try {
                $st = $pdo->prepare("INSERT INTO departments (name, sort_order, active) VALUES (?, ?, 1)");
                $st->execute([$name, $sort]);
                logAudit('create_department', 'department', (int)$pdo->lastInsertId(), "เพิ่มแผนก {$name}");
                $_SESSION['success'] = "เพิ่มแผนก \"" . $name . "\" เรียบร้อย";
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $_SESSION['error'] = "มีแผนกชื่อนี้อยู่แล้ว";
                } else {
                    error_log("Department add error: " . $e->getMessage());
                    $_SESSION['error'] = "ไม่สามารถเพิ่มแผนกได้";
                }
            }
        }
        header("Location: departments"); exit;
    }

    if (isset($_POST['dept_update'])) {
        $id   = (int)($_POST['dept_id'] ?? 0);
        $name = trim($_POST['dept_name'] ?? '');
        $sort = (int)($_POST['dept_sort'] ?? 0);
        $active = isset($_POST['dept_active']) ? 1 : 0;
        if ($id <= 0 || $name === '') {
            $_SESSION['error'] = "ข้อมูลไม่ครบถ้วน";
        } else {
            try {
                $pdo->beginTransaction();
                $st = $pdo->prepare("UPDATE departments SET name=?, sort_order=?, active=? WHERE id=?");
                $st->execute([$name, $sort, $active, $id]);
                // sync ชื่อแผนกที่ denormalize ไว้ในตาราง users ให้ตรงกับชื่อใหม่เสมอ
                $syncUsers = $pdo->prepare("UPDATE users SET department = ? WHERE department_id = ?");
                $syncUsers->execute([$name, $id]);
                $pdo->commit();
                if ((int)($_SESSION['department_id'] ?? 0) === $id) {
                    $_SESSION['department'] = $name;
                }
                logAudit('update_department', 'department', $id, "แก้ไขแผนก {$name} (active={$active})");
                $_SESSION['success'] = "แก้ไขแผนก \"" . $name . "\" เรียบร้อย";
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e->getCode() === '23000') {
                    $_SESSION['error'] = "มีแผนกชื่อนี้อยู่แล้ว";
                } else {
                    error_log("Department update error: " . $e->getMessage());
                    $_SESSION['error'] = "ไม่สามารถแก้ไขแผนกได้";
                }
            }
        }
        header("Location: departments"); exit;
    }

    if (isset($_POST['dept_delete'])) {
        $id = (int)($_POST['dept_id'] ?? 0);
        if ($id <= 0) {
            $_SESSION['error'] = "ID ไม่ถูกต้อง";
        } else {
            try {
                $countStmt = $pdo->prepare("SELECT
                    (SELECT COUNT(*) FROM users WHERE department_id = ?) AS u,
                    (SELECT COUNT(*) FROM assets WHERE department_id = ?) AS a");
                $countStmt->execute([$id, $id]);
                $cnt = $countStmt->fetch(PDO::FETCH_ASSOC);

                $extraRefs = [];
                foreach ([
                    'requisitions'         => 'ใบเบิกวัสดุ',
                    'procurement_requests' => 'คำขอจัดซื้อจัดจ้าง',
                    'stock_ledger'         => 'บัญชีคุมสต็อก',
                ] as $refTable => $refLabel) {
                    try {
                        $refStmt = $pdo->prepare("SELECT COUNT(*) FROM `{$refTable}` WHERE department_id = ?");
                        $refStmt->execute([$id]);
                        $refCnt = (int)$refStmt->fetchColumn();
                        if ($refCnt > 0) {
                            $extraRefs[] = "{$refLabel} {$refCnt} รายการ";
                        }
                    } catch (PDOException $ignore) {
                        // ตารางหรือคอลัมน์อาจยังไม่มีในฐานรุ่นเก่า
                    }
                }

                if ((int)$cnt['u'] > 0 || (int)$cnt['a'] > 0 || !empty($extraRefs)) {
                    $parts = [];
                    if ((int)$cnt['u'] > 0) $parts[] = "ผู้ใช้ {$cnt['u']} คน";
                    if ((int)$cnt['a'] > 0) $parts[] = "ครุภัณฑ์ {$cnt['a']} ชิ้น";
                    $parts = array_merge($parts, $extraRefs);
                    $_SESSION['error'] = "ลบไม่ได้ — แผนกนี้มี " . implode(' ', $parts) . " ผูกอยู่ (ใช้ปิดใช้งานแทน)";
                } else {
                    $st = $pdo->prepare("DELETE FROM departments WHERE id=?");
                    $st->execute([$id]);
                    logAudit('delete_department', 'department', $id, 'ลบแผนก');
                    $_SESSION['success'] = "ลบแผนกเรียบร้อย";
                }
            } catch (PDOException $e) {
                error_log("Department delete error: " . $e->getMessage());
                if ($e->getCode() === '23000') {
                    $_SESSION['error'] = "ลบไม่ได้ — แผนกนี้ถูกอ้างอิงอยู่ในเอกสารอื่นในระบบ (ใช้ปิดใช้งานแทน)";
                } else {
                    $_SESSION['error'] = "ไม่สามารถลบแผนกได้";
                }
            }
        }
        header("Location: departments"); exit;
    }
}

include __DIR__ . '/../src/header.php';

$departments = $pdo->query("
    SELECT d.id, d.name, d.sort_order, d.active,
           (SELECT COUNT(*) FROM users  WHERE department_id = d.id) AS user_count,
           (SELECT COUNT(*) FROM assets WHERE department_id = d.id) AS asset_count
    FROM departments d
    ORDER BY d.sort_order, d.name
")->fetchAll(PDO::FETCH_ASSOC);

$stats = [
    'total'    => count($departments),
    'active'   => count(array_filter($departments, fn($d) => $d['active'])),
    'inactive' => count(array_filter($departments, fn($d) => !$d['active'])),
];
?>

<div class="space-y-6 max-w-7xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'จัดการผู้ใช้', 'href' => 'users'],
        ['label' => 'จัดการแผนก'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">จัดการแผนก</h2>
            <p class="text-sm fl-t-sub mt-0.5">รายชื่อแผนกที่ใช้ในการสมัครสมาชิก เพิ่มผู้ใช้ และจัดการครุภัณฑ์</p>
        </div>
        <a href="users" class="cc-btn cc-btn-ghost self-start sm:self-auto">
            <i class="fa-solid fa-arrow-left text-xs"></i> กลับไปหน้าผู้ใช้
        </a>
    </div>

    <?php if (isset($_SESSION['success'])): ?>
        <?php echo renderFlash('ok', (string)$_SESSION['success']); unset($_SESSION['success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['error'])): ?>
        <?php echo renderFlash('bad', (string)$_SESSION['error']); unset($_SESSION['error']); ?>
    <?php endif; ?>

    <div class="fl-kpis" style="margin-bottom:0;">
        <div class="fl-kpi fl-tone-brand">
            <div class="fl-tile"><i class="fa-solid fa-sitemap"></i></div>
            <div class="fl-kpi-body">
                <small>แผนกทั้งหมด</small>
                <b class="pm-num"><?php echo number_format($stats['total']); ?></b>
            </div>
        </div>
        <div class="fl-kpi fl-tone-ok">
            <div class="fl-tile"><i class="fa-solid fa-circle-check"></i></div>
            <div class="fl-kpi-body">
                <small>เปิดใช้งาน</small>
                <b class="pm-num"><?php echo number_format($stats['active']); ?></b>
            </div>
        </div>
        <div class="fl-kpi fl-tone-neutral">
            <div class="fl-tile"><i class="fa-solid fa-circle-minus"></i></div>
            <div class="fl-kpi-body">
                <small>ปิดใช้งาน</small>
                <b class="pm-num"><?php echo number_format($stats['inactive']); ?></b>
            </div>
        </div>
    </div>

    <!-- ฟอร์มเพิ่มแผนกใหม่ -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div class="flex items-center gap-3">
                <div class="fl-tile fl-tone-brand" style="width:36px;height:36px;font-size:14px;">
                    <i class="fa-solid fa-plus"></i>
                </div>
                <div>
                    <h3>เพิ่มแผนกใหม่</h3>
                    <p class="text-xs fl-t-sub">ใส่ชื่อแผนกและลำดับการแสดงผล (น้อย = แสดงก่อน)</p>
                </div>
            </div>
        </div>
        <div class="fl-box-body">
            <style>
                .dept-add-grid {
                    display: grid;
                    grid-template-columns: 1fr;
                    gap: 12px;
                    align-items: end;
                }
                @media (min-width: 640px) {
                    .dept-add-grid {
                        grid-template-columns: minmax(0, 1fr) 120px auto;
                    }
                }
            </style>
            <form method="POST" class="dept-add-grid">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <div class="fl-field">
                    <label for="new_dept_name" class="cc-label">ชื่อแผนก <span class="text-rose-500">*</span></label>
                    <input type="text" id="new_dept_name" name="dept_name" required maxlength="100" placeholder="เช่น OPD, ห้องยา" class="cc-input">
                </div>
                <div class="fl-field">
                    <label for="new_dept_sort" class="cc-label">ลำดับ</label>
                    <input type="number" id="new_dept_sort" name="dept_sort" value="500" min="0" placeholder="500" class="cc-input pm-num">
                </div>
                <button type="submit" name="dept_add" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-plus text-xs"></i> เพิ่มแผนก
                </button>
            </form>
        </div>
    </section>

    <!-- ============= Desktop table (md+) ============= -->
    <div class="hidden md:block fl-box">
        <div class="fl-box-head">
            <h3>รายการแผนก</h3>
            <span class="fl-status fl-tone-neutral pm-num"><?php echo number_format($stats['total']); ?> รายการ</span>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table">
                <thead>
                    <tr>
                        <th>ชื่อแผนก</th>
                        <th class="fl-num">ลำดับ</th>
                        <th class="fl-num">ผู้ใช้</th>
                        <th class="fl-num">ครุภัณฑ์</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-right">การจัดการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($departments)): ?>
                    <tr><td colspan="6" class="py-12 text-center fl-t-sub">ยังไม่มีแผนกในระบบ</td></tr>
                    <?php else: foreach ($departments as $d): ?>
                    <tr>
                        <td class="font-semibold fl-t-strong"><?php echo htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td class="fl-num fl-t-sub"><?php echo (int)$d['sort_order']; ?></td>
                        <td class="fl-num"><?php echo number_format((int)$d['user_count']); ?></td>
                        <td class="fl-num"><?php echo number_format((int)$d['asset_count']); ?></td>
                        <td class="text-center">
                            <?php if ($d['active']): ?>
                                <span class="fl-status fl-tone-ok">เปิดใช้งาน</span>
                            <?php else: ?>
                                <span class="fl-status fl-tone-neutral">ปิดใช้งาน</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <button type="button"
                                    data-dept="<?php echo htmlspecialchars(json_encode($d, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>"
                                    onclick="editDepartmentFromBtn(this)"
                                    class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-pen text-[10px]"></i> แก้ไข
                            </button>
                            <button type="button"
                                    data-id="<?php echo (int)$d['id']; ?>"
                                    data-name="<?php echo htmlspecialchars((string)$d['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-users="<?php echo (int)$d['user_count']; ?>"
                                    data-assets="<?php echo (int)$d['asset_count']; ?>"
                                    onclick="deleteDepartmentFromBtn(this)"
                                    class="cc-btn cc-btn-danger cc-btn-sm">
                                <i class="fa-solid fa-trash text-[10px]"></i> ลบ
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ============= Mobile card view (<md) ============= -->
    <div class="md:hidden space-y-3">
        <?php if (empty($departments)): ?>
        <div class="fl-box fl-empty p-10 text-center">
            <i class="fa-solid fa-sitemap text-2xl fl-t-sub mb-2 block"></i>
            <p class="text-sm fl-t-sub">ยังไม่มีแผนกในระบบ</p>
        </div>
        <?php else: foreach ($departments as $d): ?>
        <div class="fl-box p-4">
            <div class="flex items-start justify-between gap-3 mb-3">
                <div class="min-w-0 flex-1">
                    <p class="font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <p class="text-xs fl-t-sub mt-0.5 pm-num">ลำดับ <?php echo (int)$d['sort_order']; ?></p>
                </div>
                <?php if ($d['active']): ?>
                    <span class="fl-status fl-tone-ok">เปิดใช้งาน</span>
                <?php else: ?>
                    <span class="fl-status fl-tone-neutral">ปิดใช้งาน</span>
                <?php endif; ?>
            </div>
            <div class="grid grid-cols-2 gap-2 text-xs fl-t-sub mb-3">
                <div class="flex items-center gap-1.5"><i class="fa-solid fa-users"></i>ผู้ใช้ <span class="pm-num font-semibold fl-t-strong"><?php echo (int)$d['user_count']; ?></span> คน</div>
                <div class="flex items-center gap-1.5"><i class="fa-solid fa-cube"></i>ครุภัณฑ์ <span class="pm-num font-semibold fl-t-strong"><?php echo (int)$d['asset_count']; ?></span></div>
            </div>
            <div class="flex gap-2 pt-3 border-t fl-bd">
                <button type="button"
                        data-dept="<?php echo htmlspecialchars(json_encode($d, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>"
                        onclick="editDepartmentFromBtn(this)"
                        class="cc-btn cc-btn-ghost cc-btn-sm flex-1">
                    <i class="fa-solid fa-pen text-[10px]"></i> แก้ไข
                </button>
                <button type="button"
                        data-id="<?php echo (int)$d['id']; ?>"
                        data-name="<?php echo htmlspecialchars((string)$d['name'], ENT_QUOTES, 'UTF-8'); ?>"
                        data-users="<?php echo (int)$d['user_count']; ?>"
                        data-assets="<?php echo (int)$d['asset_count']; ?>"
                        onclick="deleteDepartmentFromBtn(this)"
                        class="cc-btn cc-btn-danger cc-btn-sm flex-1">
                    <i class="fa-solid fa-trash text-[10px]"></i> ลบ
                </button>
            </div>
        </div>
        <?php endforeach; endif; ?>
    </div>
</div>

<script>
const DEPT_CSRF_TOKEN = <?php echo json_encode(generateCsrfToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function submitDeptForm(fields) {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = 'departments';
    Object.entries(fields).forEach(([k, v]) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = k;
        input.value = String(v);
        form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
}

function editDepartmentFromBtn(btn) {
    const d = JSON.parse(btn.dataset.dept || '{}');
    editDepartment(d);
}

function deleteDepartmentFromBtn(btn) {
    deleteDepartment(
        parseInt(btn.dataset.id || '0', 10),
        btn.dataset.name || '',
        parseInt(btn.dataset.users || '0', 10),
        parseInt(btn.dataset.assets || '0', 10)
    );
}

function editDepartment(d) {
    Swal.fire({
        title: 'แก้ไขแผนก',
        width: 460,
        html: `
            <div class="fl-swal-form">
                <div class="fl-swal-field">
                    <label class="fl-swal-label" for="ed_name">ชื่อแผนก *</label>
                    <input id="ed_name" class="cc-input" value="${escapeHtml(d.name)}" maxlength="100">
                </div>
                <div class="fl-swal-grid2">
                    <div class="fl-swal-field">
                        <label class="fl-swal-label" for="ed_sort">ลำดับการแสดงผล</label>
                        <input id="ed_sort" type="number" min="0" class="cc-input pm-num" value="${parseInt(d.sort_order, 10) || 0}">
                    </div>
                    <div class="fl-swal-field">
                        <label class="fl-swal-label" for="ed_active">สถานะ</label>
                        <select id="ed_active" class="cc-select">
                            <option value="1" ${d.active == 1 ? 'selected' : ''}>เปิดใช้งาน</option>
                            <option value="0" ${d.active == 0 ? 'selected' : ''}>ปิดใช้งาน</option>
                        </select>
                    </div>
                </div>
                <p class="fl-swal-hint">ผู้ใช้ผูกอยู่ ${parseInt(d.user_count, 10) || 0} คน · ครุภัณฑ์ ${parseInt(d.asset_count, 10) || 0} ชิ้น</p>
            </div>
        `,
        showCancelButton: true, confirmButtonText: 'บันทึก', cancelButtonText: 'ยกเลิก',
        focusConfirm: false,
        preConfirm: () => {
            const name = document.getElementById('ed_name').value.trim();
            const sort = document.getElementById('ed_sort').value;
            const active = document.getElementById('ed_active').value;
            if (!name) { Swal.showValidationMessage('กรุณากรอกชื่อแผนก'); return false; }
            return { name, sort, active };
        }
    }).then(result => {
        if (!result.isConfirmed || !result.value) return;
        const fields = {
            csrf_token: DEPT_CSRF_TOKEN,
            dept_update: '1',
            dept_id: String(d.id),
            dept_name: result.value.name,
            dept_sort: String(result.value.sort),
        };
        if (result.value.active == '1') fields.dept_active = '1';
        submitDeptForm(fields);
    });
}

function deleteDepartment(id, name, userCount, assetCount) {
    const safeName = escapeHtml(name);
    if (userCount > 0 || assetCount > 0) {
        const parts = [];
        if (userCount > 0)  parts.push(`ผู้ใช้ ${userCount} คน`);
        if (assetCount > 0) parts.push(`ครุภัณฑ์ ${assetCount} ชิ้น`);
        Swal.fire({
            icon: 'warning',
            title: 'ลบไม่ได้',
            html: `แผนก "<b>${safeName}</b>" มี${parts.join(' และ ')} ผูกอยู่<br><span class="text-sm fl-t-sub">ใช้ "ปิดใช้งาน" แทน (กดแก้ไข → เปลี่ยนสถานะ)</span>`,
            confirmButtonText: 'เข้าใจแล้ว'
        });
        return;
    }
    Swal.fire({
        title: 'ยืนยันการลบ?',
        html: `จะลบแผนก "<b>${safeName}</b>" ออกจากระบบ`,
        icon: 'warning', showCancelButton: true,
        confirmButtonText: 'ลบ', confirmButtonColor: '#e11d48',
        cancelButtonText: 'ยกเลิก'
    }).then(result => {
        if (!result.isConfirmed) return;
        submitDeptForm({
            csrf_token: DEPT_CSRF_TOKEN,
            dept_delete: '1',
            dept_id: String(id),
        });
    });
}
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
