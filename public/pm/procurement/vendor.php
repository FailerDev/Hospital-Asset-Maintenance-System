<?php
// public/pm/procurement/vendor.php — ทะเบียนผู้ขาย
$pageTitle = 'ทะเบียนผู้ขาย';
require __DIR__ . '/../../../src/init.php';

requirePermission('procurement.vendor.manage');

require_once __DIR__ . '/../../../src/modules/procurement/vendors.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function vndCollectPostData(array $post): array
{
    return [
        'vendor_code'    => trim((string)($post['vendor_code'] ?? '')),
        'name'           => trim((string)($post['name'] ?? '')),
        'tax_id'         => trim((string)($post['tax_id'] ?? '')),
        'vendor_type'    => trim((string)($post['vendor_type'] ?? '')),
        'address'        => trim((string)($post['address'] ?? '')),
        'phone'          => trim((string)($post['phone'] ?? '')),
        'email'          => trim((string)($post['email'] ?? '')),
        'contact_person' => trim((string)($post['contact_person'] ?? '')),
        'note'           => trim((string)($post['note'] ?? '')),
        'is_active'      => ((int)($post['is_active'] ?? 0)) === 1 ? 1 : 0,
    ];
}

function vndFilterQuery(array $f): string
{
    $qs = array_filter([
        'status' => $f['status'] ?? '',
        'search' => $f['search'] ?? '',
    ], fn($v) => $v !== '');
    return $qs ? ('?' . http_build_query($qs)) : '';
}

$userId    = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$canManage = can('procurement.vendor.manage');

// ---------------------------------------------------------------------------
// รับ POST — เพิ่ม / แก้ไข / ปิดใช้งาน
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $backFilter = [
        'status' => (string)($_POST['back_status'] ?? ''),
        'search' => (string)($_POST['back_search'] ?? ''),
    ];
    $redirectUrl = publicUrl('pm/procurement/vendor') . vndFilterQuery($backFilter);

    if (!verifyCsrfToken()) {
        $_SESSION['vnd_error'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        header('Location: ' . $redirectUrl);
        exit;
    }

    requirePermission('procurement.vendor.manage');

    $action = (string)($_POST['action'] ?? '');
    $postedData = ($action === 'create' || $action === 'update') ? vndCollectPostData($_POST) : null;

    try {
        if ($action === 'create') {
            vendorCreate($postedData, $userId);
            $_SESSION['vnd_success'] = 'เพิ่มผู้ขายเรียบร้อยแล้ว';
        } elseif ($action === 'update') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                $_SESSION['vnd_error'] = 'รหัสอ้างอิงไม่ถูกต้อง';
                $_SESSION['vnd_old'] = ['action' => 'update', 'id' => $id, 'data' => $postedData];
            } else {
                if (vendorUpdate($id, $postedData, $userId)) {
                    $_SESSION['vnd_success'] = 'แก้ไขผู้ขายเรียบร้อยแล้ว';
                } else {
                    $_SESSION['vnd_error'] = 'ไม่พบผู้ขายที่ต้องการแก้ไข';
                    $_SESSION['vnd_old'] = ['action' => 'update', 'id' => $id, 'data' => $postedData];
                }
            }
        } elseif ($action === 'deactivate') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                $_SESSION['vnd_error'] = 'รหัสอ้างอิงไม่ถูกต้อง';
            } elseif (vendorSoftDelete($id, $userId)) {
                $_SESSION['vnd_success'] = 'ปิดใช้งานผู้ขายเรียบร้อยแล้ว';
            } else {
                $_SESSION['vnd_error'] = 'ไม่พบผู้ขายที่ต้องการปิดใช้งาน หรือถูกปิดใช้งานไปแล้ว';
            }
        } else {
            $_SESSION['vnd_error'] = 'คำสั่งไม่ถูกต้อง';
        }
    } catch (PDOException $e) {
        error_log('vendor.php: ' . $e->getMessage());
        $_SESSION['vnd_error'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        if ($postedData !== null) {
            $_SESSION['vnd_old'] = ['action' => $action, 'id' => (int)($_POST['id'] ?? 0), 'data' => $postedData];
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['vnd_error'] = $e->getMessage();
        if ($postedData !== null) {
            $_SESSION['vnd_old'] = ['action' => $action, 'id' => (int)($_POST['id'] ?? 0), 'data' => $postedData];
        }
    } catch (Throwable $e) {
        error_log('vendor.php: ' . $e->getMessage());
        $_SESSION['vnd_error'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        if ($postedData !== null) {
            $_SESSION['vnd_old'] = ['action' => $action, 'id' => (int)($_POST['id'] ?? 0), 'data' => $postedData];
        }
    }

    header('Location: ' . $redirectUrl);
    exit;
}

// ---------------------------------------------------------------------------
// เตรียมข้อมูลแสดงผล (GET) — ตัวกรอง
// ---------------------------------------------------------------------------
$filter = [
    'status' => (string)($_GET['status'] ?? ''),
    'search' => trim((string)($_GET['search'] ?? '')),
];

$listFilter = [];
if ($filter['status'] === '1') {
    $listFilter['active_only'] = true;
}
if ($filter['search'] !== '') {
    $listFilter['search'] = $filter['search'];
}

$rows = [];
try {
    $rows = vendorList($listFilter);
    if ($filter['status'] === '0') {
        $rows = array_values(array_filter($rows, fn($r) => (int)$r['is_active'] === 0));
    }
} catch (Throwable $e) {
    error_log('vendor.php (list): ' . $e->getMessage());
    $_SESSION['vnd_error'] = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้';
}

$successMsg = $_SESSION['vnd_success'] ?? null;
$errorMsg   = $_SESSION['vnd_error'] ?? null;
$oldState   = $_SESSION['vnd_old'] ?? null;
unset($_SESSION['vnd_success'], $_SESSION['vnd_error'], $_SESSION['vnd_old']);

$oldAction = ($oldState && ($oldState['action'] ?? '') === 'update') ? 'update' : 'create';
$oldId     = $oldState ? (int)($oldState['id'] ?? 0) : 0;
$oldData   = is_array($oldState['data'] ?? null) ? $oldState['data'] : [];
$formOpen  = $oldState !== null;

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .pm-details-summary { cursor: pointer; list-style: none; }
    .pm-details-summary::-webkit-details-marker { display: none; }
    .pm-details-summary::marker { content: ""; }
    .pm-details-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .pm-details-summary .pm-details-chevron { transform: rotate(180deg); }
    .vnd-row-ok td:first-child  { border-left: 3px solid var(--status-ok); }
    .vnd-row-off td:first-child { border-left: 3px solid var(--border); }
</style>

<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ทะเบียนผู้ขาย'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ทะเบียนผู้ขาย</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">รายชื่อผู้ขาย/ผู้รับจ้างทั้งหมด พร้อมคะแนนประเมินผลงานย้อนหลัง</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
        </a>
    </div>

    <?php if ($successMsg !== null): ?>
        <?php echo renderFlash('ok', $successMsg); ?>
    <?php endif; ?>
    <?php if ($errorMsg !== null): ?>
        <?php echo renderFlash('bad', $errorMsg); ?>
    <?php endif; ?>

    <!-- ============= ตัวกรอง ============= -->
    <section class="fl-box">
        <div class="fl-box-body">
            <form method="GET" action="<?php echo h(publicUrl('pm/procurement/vendor')); ?>"
                  class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                <div class="fl-field">
                    <label for="fltStatus" class="cc-label">สถานะ</label>
                    <select id="fltStatus" name="status" class="cc-select">
                        <option value="" <?php echo $filter['status'] === '' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <option value="1" <?php echo $filter['status'] === '1' ? 'selected' : ''; ?>>เปิดใช้งาน</option>
                        <option value="0" <?php echo $filter['status'] === '0' ? 'selected' : ''; ?>>ปิดใช้งาน</option>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="fltSearch" class="cc-label">ค้นหา (รหัส/ชื่อ/เลขผู้เสียภาษี)</label>
                    <input type="text" id="fltSearch" name="search" maxlength="150" value="<?php echo h($filter['search']); ?>" placeholder="พิมพ์รหัส ชื่อ หรือเลขผู้เสียภาษี" class="cc-input pm-th">
                </div>
                <div class="flex items-center gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-magnifying-glass"></i> ค้นหา</button>
                    <a href="<?php echo h(publicUrl('pm/procurement/vendor')); ?>" class="cc-btn cc-btn-ghost"><i class="fa-solid fa-rotate-left"></i> ล้างตัวกรอง</a>
                </div>
            </form>
        </div>
    </section>

    <?php if ($canManage): ?>
    <!-- ============= ฟอร์มเพิ่ม/แก้ไข ============= -->
    <details id="vndFormDetails" class="fl-box" <?php echo $formOpen ? 'open' : ''; ?>>
        <summary class="fl-box-head pm-details-summary">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-plus fl-t-brand"></i>
                <div>
                    <h3 id="vndFormTitle" class="text-base font-bold fl-t-strong"><?php echo $oldAction === 'update' ? 'แก้ไขผู้ขาย' : 'เพิ่มผู้ขายใหม่'; ?></h3>
                    <p class="text-xs fl-t-sub pm-th">กรอกข้อมูลแล้วกดบันทึก — แก้ไขได้ทุกเมื่อจากปุ่ม "แก้ไข" ในตารางด้านล่าง</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down pm-details-chevron" aria-hidden="true"></i>
        </summary>
        <form method="POST" id="vndForm" class="fl-box-body grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" id="vndAction" value="<?php echo h($oldAction); ?>">
            <input type="hidden" name="id" id="vndId" value="<?php echo $oldId; ?>">
            <input type="hidden" name="back_status" value="<?php echo h($filter['status']); ?>">
            <input type="hidden" name="back_search" value="<?php echo h($filter['search']); ?>">

            <div class="fl-field">
                <label for="f_vendor_code" class="cc-label">รหัสผู้ขาย</label>
                <input type="text" id="f_vendor_code" name="vendor_code" maxlength="40" required value="<?php echo h((string)($oldData['vendor_code'] ?? '')); ?>" class="cc-input pm-num">
            </div>
            <div class="fl-field">
                <label for="f_name" class="cc-label">ชื่อผู้ขาย</label>
                <input type="text" id="f_name" name="name" maxlength="255" required value="<?php echo h((string)($oldData['name'] ?? '')); ?>" class="cc-input pm-th">
            </div>
            <div class="fl-field">
                <label for="f_tax_id" class="cc-label">เลขประจำตัวผู้เสียภาษี</label>
                <input type="text" id="f_tax_id" name="tax_id" maxlength="20" value="<?php echo h((string)($oldData['tax_id'] ?? '')); ?>" class="cc-input pm-num">
            </div>
            <div class="fl-field">
                <label for="f_vendor_type" class="cc-label">ประเภทผู้ขาย</label>
                <input type="text" id="f_vendor_type" name="vendor_type" maxlength="50" value="<?php echo h((string)($oldData['vendor_type'] ?? '')); ?>" placeholder="เช่น บุคคลธรรมดา/นิติบุคคล" class="cc-input pm-th">
            </div>
            <div class="fl-field">
                <label for="f_phone" class="cc-label">โทรศัพท์</label>
                <input type="tel" id="f_phone" name="phone" maxlength="20" value="<?php echo h((string)($oldData['phone'] ?? '')); ?>" class="cc-input pm-num">
            </div>
            <div class="fl-field">
                <label for="f_email" class="cc-label">อีเมล</label>
                <input type="email" id="f_email" name="email" maxlength="255" value="<?php echo h((string)($oldData['email'] ?? '')); ?>" class="cc-input">
            </div>
            <div class="fl-field">
                <label for="f_contact_person" class="cc-label">ผู้ติดต่อ</label>
                <input type="text" id="f_contact_person" name="contact_person" maxlength="255" value="<?php echo h((string)($oldData['contact_person'] ?? '')); ?>" class="cc-input pm-th">
            </div>
            <div class="flex items-center gap-2 pt-6">
                <input type="hidden" name="is_active" value="0">
                <input type="checkbox" id="f_is_active" name="is_active" value="1"
                       <?php echo (!array_key_exists('is_active', $oldData) || (int)$oldData['is_active'] === 1) ? 'checked' : ''; ?>
                       class="w-4 h-4">
                <label for="f_is_active" class="text-sm fl-t cursor-pointer">เปิดใช้งาน</label>
            </div>
            <div class="fl-field sm:col-span-2 lg:col-span-3">
                <label for="f_address" class="cc-label">ที่อยู่</label>
                <textarea id="f_address" name="address" rows="2" class="cc-textarea pm-th"><?php echo h((string)($oldData['address'] ?? '')); ?></textarea>
            </div>
            <div class="fl-field sm:col-span-2 lg:col-span-3">
                <label for="f_note" class="cc-label">หมายเหตุ</label>
                <textarea id="f_note" name="note" rows="2" class="cc-textarea pm-th"><?php echo h((string)($oldData['note'] ?? '')); ?></textarea>
            </div>

            <div class="flex items-center gap-2 sm:col-span-2 lg:col-span-3 pt-3 border-t fl-bd">
                <button type="submit" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i>
                    <span id="vndSubmitLabel"><?php echo $oldAction === 'update' ? 'บันทึกการแก้ไข' : 'เพิ่มผู้ขาย'; ?></span>
                </button>
                <button type="button" id="vndCancelEdit" onclick="vndResetForm()" class="cc-btn cc-btn-ghost <?php echo $oldAction === 'update' ? '' : 'hidden'; ?>">
                    <i class="fa-solid fa-xmark"></i> ยกเลิกการแก้ไข
                </button>
            </div>
        </form>
    </details>
    <?php endif; ?>

    <!-- ============= ตารางรายการผู้ขาย ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-store fl-t-brand"></i> รายการผู้ขาย (<?php echo count($rows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[860px]">
                <thead>
                    <tr>
                        <th>รหัส</th>
                        <th>ชื่อผู้ขาย</th>
                        <th>ประเภท</th>
                        <th>โทรศัพท์</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="6">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ไม่พบผู้ขาย</b>
                            <p class="pm-th">ไม่พบผู้ขายตามเงื่อนไขที่กำหนด</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($rows as $row):
                        $id     = (int)$row['id'];
                        $active = (int)$row['is_active'] === 1;
                        $rowCls = $active ? 'vnd-row-ok' : 'vnd-row-off';
                    ?>
                    <tr class="<?php echo $rowCls; ?>">
                        <td class="font-semibold fl-t-strong pm-num"><?php echo h($row['vendor_code']); ?></td>
                        <td class="pm-th"><?php echo h($row['name']); ?></td>
                        <td class="pm-th"><?php echo h($row['vendor_type'] ?? '-'); ?></td>
                        <td class="pm-num"><?php echo h($row['phone'] ?? '-'); ?></td>
                        <td class="text-center">
                            <?php if ($active): ?>
                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> เปิดใช้งาน</span>
                            <?php else: ?>
                                <span class="fl-status fl-tone-neutral"><i class="fa-solid fa-ban"></i> ปิดใช้งาน</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <a href="<?php echo h(publicUrl('pm/procurement/vendor_view?id=' . $id)); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                    <i class="fa-solid fa-circle-info"></i> ดูรายละเอียด
                                </a>
                                <?php if ($canManage): ?>
                                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm vnd-edit-btn"
                                        data-vendor="<?php echo h(json_encode($row, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)); ?>">
                                    <i class="fa-solid fa-pen"></i> แก้ไข
                                </button>
                                <?php if ($active): ?>
                                <form method="POST" class="inline vnd-deactivate-form" data-vendor-name="<?php echo h($row['name']); ?>">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="action" value="deactivate">
                                    <input type="hidden" name="id" value="<?php echo $id; ?>">
                                    <input type="hidden" name="back_status" value="<?php echo h($filter['status']); ?>">
                                    <input type="hidden" name="back_search" value="<?php echo h($filter['search']); ?>">
                                    <button type="submit" class="cc-btn cc-btn-danger cc-btn-sm" title="ปิดใช้งานผู้ขายนี้ถาวร">
                                        <i class="fa-solid fa-ban"></i> ปิดใช้งาน
                                    </button>
                                </form>
                                <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php if ($canManage): ?>
<script>
function vndEdit(row) {
    document.getElementById('vndFormDetails').open = true;
    document.getElementById('vndAction').value = 'update';
    document.getElementById('vndId').value = row.id;
    document.getElementById('vndFormTitle').textContent = 'แก้ไขผู้ขาย';
    document.getElementById('vndSubmitLabel').textContent = 'บันทึกการแก้ไข';
    document.getElementById('vndCancelEdit').classList.remove('hidden');

    document.getElementById('f_vendor_code').value = row.vendor_code || '';
    document.getElementById('f_name').value = row.name || '';
    document.getElementById('f_tax_id').value = row.tax_id || '';
    document.getElementById('f_vendor_type').value = row.vendor_type || '';
    document.getElementById('f_phone').value = row.phone || '';
    document.getElementById('f_email').value = row.email || '';
    document.getElementById('f_contact_person').value = row.contact_person || '';
    document.getElementById('f_address').value = row.address || '';
    document.getElementById('f_note').value = row.note || '';
    document.getElementById('f_is_active').checked = !!(parseInt(row.is_active, 10) === 1);

    document.getElementById('vndForm').scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
}

function vndResetForm() {
    var form = document.getElementById('vndForm');
    form.reset();
    document.getElementById('f_vendor_code').value = '';
    document.getElementById('f_name').value = '';
    document.getElementById('f_tax_id').value = '';
    document.getElementById('f_vendor_type').value = '';
    document.getElementById('f_phone').value = '';
    document.getElementById('f_email').value = '';
    document.getElementById('f_contact_person').value = '';
    document.getElementById('f_address').value = '';
    document.getElementById('f_note').value = '';
    document.getElementById('f_is_active').checked = true;
    document.getElementById('vndAction').value = 'create';
    document.getElementById('vndId').value = '0';
    document.getElementById('vndFormTitle').textContent = 'เพิ่มผู้ขายใหม่';
    document.getElementById('vndSubmitLabel').textContent = 'เพิ่มผู้ขาย';
    document.getElementById('vndCancelEdit').classList.add('hidden');
}

document.querySelectorAll('.vnd-edit-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var raw = btn.getAttribute('data-vendor');
        if (!raw) { return; }
        try {
            vndEdit(JSON.parse(raw));
        } catch (e) {}
    });
});

document.querySelectorAll('.vnd-deactivate-form').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var name = form.getAttribute('data-vendor-name') || 'ผู้ขายรายนี้';
        pmConfirm('ยืนยันปิดใช้งานผู้ขาย "' + name + '" ถาวร? ทำกลับคืนไม่ได้', {
            title: 'ยืนยันการปิดใช้งานผู้ขาย',
            confirmText: 'ปิดใช้งาน',
            danger: true
        }).then(function (ok) {
            if (!ok) { return; }
            form.submit();
        });
    });
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
