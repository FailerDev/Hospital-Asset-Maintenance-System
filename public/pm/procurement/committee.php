<?php
// public/pm/procurement/committee.php — คำสั่งแต่งตั้งคณะกรรมการจัดซื้อจัดจ้าง
$pageTitle = 'คณะกรรมการจัดซื้อจัดจ้าง';
require __DIR__ . '/../../../src/init.php';

requirePermission('procurement.committee.manage');

require_once __DIR__ . '/../../../src/modules/procurement/committees.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId    = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$canManage = can('procurement.committee.manage');

$committeeId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$error = null;

// ---------------------------------------------------------------------------
// รับ POST ทั้งสองชนิด (ออกคำสั่งแต่งตั้งใหม่ / ยุบคณะกรรมการ)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if ($action !== 'create') {
            $committeeId = (int)($_POST['committee_id'] ?? 0);
        }
    } elseif ($action === 'create') {
        try {
            $memberIds  = array_values(array_unique(array_map('intval', $_POST['member_ids'] ?? [])));
            $roleInputs = $_POST['member_role'] ?? [];
            $members    = [];
            foreach ($memberIds as $uid) {
                $members[] = [
                    'user_id'           => $uid,
                    'role_in_committee' => trim((string)($roleInputs[$uid] ?? '')),
                ];
            }

            $header = [
                'committee_type' => $_POST['committee_type'] ?? '',
                'purpose'        => $_POST['purpose'] ?? '',
                'appointed_date' => $_POST['appointed_date'] ?? '',
                'fiscal_year_id' => (isset($_POST['fiscal_year_id']) && $_POST['fiscal_year_id'] !== '')
                    ? (int)$_POST['fiscal_year_id'] : null,
            ];

            $newId = committeeCreate($header, $members, $userId);

            $_SESSION['cmt_flash'] = 'ออกคำสั่งแต่งตั้งคณะกรรมการเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/procurement/committee?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            error_log('committee.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('committee.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'dissolve') {
        requirePermission('procurement.committee.manage');
        $committeeId = (int)($_POST['committee_id'] ?? 0);
        try {
            $ok = committeeDissolve($committeeId, $userId);
            if ($ok) {
                $_SESSION['cmt_flash'] = 'ยุบคณะกรรมการชุดนี้เรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/procurement/committee?id=' . $committeeId));
                exit;
            }
            $error = 'ไม่พบคณะกรรมการนี้ หรือถูกยุบไปแล้ว';
        } catch (PDOException $e) {
            error_log('committee.php (dissolve): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('committee.php (dissolve): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$committee   = null;
$loadError   = null;
$rows        = [];
$activeUsers = [];
$fiscalYears = [];
$statusFilter = (string)($_GET['status'] ?? '');

if ($committeeId <= 0) {
    try {
        $listFilter = [];
        if ($statusFilter === 'active' || $statusFilter === 'dissolved') {
            $listFilter['status'] = $statusFilter;
        }
        $rows = committeeList($listFilter);

        $stmt = $pdo->prepare(
            "SELECT id, fullname, position FROM `users` WHERE status = 'active' ORDER BY fullname"
        );
        $stmt->execute();
        $activeUsers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $fiscalYears = listFiscalYears();
    } catch (PDOException $e) {
        error_log('committee.php (load list): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} else {
    try {
        $committee = committeeGet($committeeId);
    } catch (PDOException $e) {
        error_log('committee.php (load detail): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดคำสั่งแต่งตั้งนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $committee === null) {
        http_response_code(404);
    }
}

$flashSuccess = $_SESSION['cmt_flash'] ?? null;
unset($_SESSION['cmt_flash']);

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .pm-details-summary { cursor: pointer; list-style: none; }
    .pm-details-summary::-webkit-details-marker { display: none; }
    .pm-details-summary::marker { content: ""; }
    .pm-details-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .pm-details-summary .pm-details-chevron { transform: rotate(180deg); }
    .cmt-row-active td:first-child    { border-left: 3px solid var(--status-ok); }
    .cmt-row-dissolved td:first-child { border-left: 3px solid var(--border); }
</style>

<?php if ($committeeId <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: รายการคณะกรรมการทั้งหมด + ฟอร์มออกคำสั่งแต่งตั้งใหม่
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คณะกรรมการจัดซื้อจัดจ้าง'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">คณะกรรมการจัดซื้อจัดจ้าง</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">คำสั่งแต่งตั้งคณะกรรมการทุกฉบับ — สมาชิกกำหนดตอนสร้างคำสั่งเท่านั้น องค์ประกอบเปลี่ยนต้องยุบชุดเดิมแล้วออกคำสั่งใหม่</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
        </a>
    </div>

    <?php if ($flashSuccess !== null): ?>
        <?php echo renderFlash('ok', $flashSuccess); ?>
    <?php endif; ?>
    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>
    <?php if ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>
    <?php endif; ?>

    <!-- ============= ตัวกรองสถานะ ============= -->
    <section class="fl-box">
        <div class="fl-box-body">
            <form method="GET" action="<?php echo h(publicUrl('pm/procurement/committee')); ?>"
                  class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                <div class="fl-field">
                    <label for="fltStatus" class="cc-label">สถานะ</label>
                    <select id="fltStatus" name="status" class="cc-select">
                        <option value="" <?php echo $statusFilter === '' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>ใช้งาน</option>
                        <option value="dissolved" <?php echo $statusFilter === 'dissolved' ? 'selected' : ''; ?>>ยุบแล้ว</option>
                    </select>
                </div>
                <div class="flex items-center gap-2 sm:col-span-2">
                    <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-magnifying-glass"></i> ค้นหา</button>
                    <a href="<?php echo h(publicUrl('pm/procurement/committee')); ?>" class="cc-btn cc-btn-ghost"><i class="fa-solid fa-rotate-left"></i> ล้างตัวกรอง</a>
                </div>
            </form>
        </div>
    </section>

    <?php if ($canManage): ?>
    <!-- ============= ฟอร์มออกคำสั่งแต่งตั้งใหม่ ============= -->
    <details id="cmtFormDetails" class="fl-box" <?php echo $error !== null ? 'open' : ''; ?>>
        <summary class="fl-box-head pm-details-summary">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-plus fl-t-brand"></i>
                <div>
                    <h3 class="text-base font-bold fl-t-strong">ออกคำสั่งแต่งตั้งใหม่</h3>
                    <p class="text-xs fl-t-sub pm-th">กรอกข้อมูลคำสั่ง เลือกสมาชิก และระบุตำแหน่งของแต่ละคน — บันทึกแล้วออกเลขที่เอกสารทันที แก้ไขสมาชิกภายหลังไม่ได้</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down pm-details-chevron" aria-hidden="true"></i>
        </summary>
        <form method="POST" id="cmtForm" action="<?php echo h(publicUrl('pm/procurement/committee')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">
            <?php
                $oldCmtType     = (string)($_POST['committee_type'] ?? '');
                $oldAppointedDt = (string)($_POST['appointed_date'] ?? date('Y-m-d'));
                $oldFyId        = (string)($_POST['fiscal_year_id'] ?? '');
                $oldPurpose     = (string)($_POST['purpose'] ?? '');
                $oldMemberIds   = array_map('intval', is_array($_POST['member_ids'] ?? null) ? $_POST['member_ids'] : []);
                $oldMemberRoles = is_array($_POST['member_role'] ?? null) ? $_POST['member_role'] : [];
            ?>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="fl-field lg:col-span-2">
                    <label for="f_committee_type" class="cc-label">ประเภทคณะกรรมการ</label>
                    <input type="text" id="f_committee_type" name="committee_type" maxlength="255" required
                           value="<?php echo h($oldCmtType); ?>"
                           list="cmtTypeSuggestions" placeholder="เช่น คณะกรรมการซื้อหรือจ้างโดยวิธีเฉพาะเจาะจง" class="cc-input pm-th">
                    <datalist id="cmtTypeSuggestions">
                        <option value="คณะกรรมการซื้อหรือจ้างโดยวิธีเฉพาะเจาะจง">
                        <option value="คณะกรรมการตรวจรับพัสดุ">
                        <option value="คณะกรรมการกำหนดราคากลาง">
                        <option value="คณะกรรมการจัดทำร่างขอบเขตของงาน (TOR)">
                    </datalist>
                </div>
                <div class="fl-field">
                    <label for="f_appointed_date" class="cc-label">วันที่แต่งตั้ง</label>
                    <input type="date" id="f_appointed_date" name="appointed_date" class="cc-input pm-num" required
                           value="<?php echo h($oldAppointedDt); ?>">
                </div>
                <div class="fl-field">
                    <label for="f_fiscal_year_id" class="cc-label">ปีงบประมาณ</label>
                    <select id="f_fiscal_year_id" name="fiscal_year_id" class="cc-select">
                        <option value="">— ปีงบประมาณปัจจุบัน —</option>
                        <?php foreach ($fiscalYears as $fy): ?>
                        <option value="<?php echo (int)$fy['id']; ?>" <?php echo $oldFyId === (string)(int)$fy['id'] ? 'selected' : ''; ?>><?php echo h('พ.ศ. ' . $fy['year_be']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field sm:col-span-2 lg:col-span-4">
                    <label for="f_purpose" class="cc-label">วัตถุประสงค์การแต่งตั้ง</label>
                    <textarea id="f_purpose" name="purpose" rows="2" maxlength="500" required class="cc-textarea pm-th"
                              placeholder="เช่น เพื่อดำเนินการจัดซื้อวัสดุคอมพิวเตอร์ประจำปีงบประมาณ..."><?php echo h($oldPurpose); ?></textarea>
                </div>
            </div>

            <div class="pt-3 border-t fl-bd space-y-3">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <h4 class="text-sm font-bold fl-t-strong flex items-center gap-2">
                        <i class="fa-solid fa-users fl-t-brand"></i> เลือกสมาชิกคณะกรรมการ
                    </h4>
                    <input type="text" id="cmtQuickFilter" class="cc-input pm-th sm:w-72" placeholder="ค้นหาชื่อ/ตำแหน่ง (กรองในหน้านี้)">
                </div>

                <?php if (empty($activeUsers)): ?>
                <div class="fl-empty">
                    <i class="fa-solid fa-users-slash"></i>
                    <p class="pm-th">ไม่พบผู้ใช้ที่เปิดใช้งานอยู่ในระบบ</p>
                </div>
                <?php else: ?>
                <div class="fl-table-wrap rounded-xl border fl-bd" style="max-height: 26rem; overflow-y: auto;">
                    <table class="fl-table min-w-[680px]">
                        <thead>
                            <tr>
                                <th style="width:3rem;">&nbsp;</th>
                                <th>ชื่อ-สกุล</th>
                                <th>ตำแหน่ง (ในระบบ)</th>
                                <th>ตำแหน่งในคณะกรรมการ</th>
                            </tr>
                        </thead>
                        <tbody id="cmtMemberRows">
                            <?php foreach ($activeUsers as $u): $uid = (int)$u['id']; $isChecked = in_array($uid, $oldMemberIds, true); ?>
                            <tr data-search="<?php echo h(mb_strtolower($u['fullname'] . ' ' . ($u['position'] ?? ''))); ?>">
                                <td>
                                    <input type="checkbox" class="cmt-member-checkbox w-4 h-4" name="member_ids[]" value="<?php echo $uid; ?>"
                                           <?php echo $isChecked ? 'checked' : ''; ?>
                                           onchange="cmtToggleRole(this, <?php echo $uid; ?>)">
                                </td>
                                <td class="font-semibold fl-t-strong pm-th"><?php echo h($u['fullname']); ?></td>
                                <td class="pm-th"><?php echo h($u['position'] ?? '-'); ?></td>
                                <td>
                                    <input type="text" class="cc-input pm-th" id="cmt_role_<?php echo $uid; ?>"
                                           name="member_role[<?php echo $uid; ?>]" list="cmtRoleSuggestions"
                                           value="<?php echo h((string)($oldMemberRoles[$uid] ?? '')); ?>"
                                           placeholder="เช่น ประธานกรรมการ" maxlength="100" <?php echo $isChecked ? '' : 'disabled'; ?>>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <datalist id="cmtRoleSuggestions">
                    <option value="ประธานกรรมการ">
                    <option value="กรรมการ">
                    <option value="กรรมการและเลขานุการ">
                    <option value="เลขานุการ">
                </datalist>
                <?php endif; ?>
            </div>

            <div class="fl-flash fl-flash-info" style="margin-bottom: 0;">
                <i class="fa-solid fa-circle-info"></i>
                <span class="pm-th">เลือกสมาชิกอย่างน้อยหนึ่งคน และระบุตำแหน่งในคณะกรรมการของทุกคนที่เลือก — บันทึกแล้วแก้ไของค์ประกอบสมาชิกไม่ได้อีก ต้องยุบคณะกรรมการแล้วออกคำสั่งใหม่เท่านั้น</span>
            </div>

            <div>
                <button type="submit" id="cmtSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-file-signature"></i>
                    <span id="cmtSubmitLabel">ออกคำสั่งแต่งตั้ง</span>
                </button>
            </div>
        </form>
    </details>
    <?php endif; ?>

    <!-- ============= ตารางรายการคำสั่งแต่งตั้ง ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-people-group fl-t-brand"></i> รายการคำสั่งแต่งตั้ง (<?php echo count($rows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table" style="min-width: 840px;">
                <thead>
                    <tr>
                        <th>เลขที่คำสั่ง</th>
                        <th>ประเภทคณะกรรมการ</th>
                        <th>วัตถุประสงค์</th>
                        <th>วันที่แต่งตั้ง</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="6">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ไม่พบคำสั่งแต่งตั้งคณะกรรมการ</b>
                            <p class="pm-th">ไม่พบคำสั่งแต่งตั้งคณะกรรมการตามเงื่อนไขที่กำหนด</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($rows as $row):
                        $isActive = $row['status'] === 'active';
                        $rowCls   = $isActive ? 'cmt-row-active' : 'cmt-row-dissolved';
                    ?>
                    <tr class="<?php echo $rowCls; ?>">
                        <td class="font-semibold fl-t-strong pm-num"><?php echo h($row['doc_no']); ?></td>
                        <td class="pm-th"><?php echo h($row['committee_type']); ?></td>
                        <td class="pm-th"><?php echo h(mb_strimwidth($row['purpose'], 0, 60, '…')); ?></td>
                        <td class="pm-num"><?php echo h(thaiDate($row['appointed_date'], false)); ?></td>
                        <td class="text-center">
                            <?php if ($isActive): ?>
                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> ใช้งาน</span>
                            <?php else: ?>
                                <span class="fl-status fl-tone-neutral"><i class="fa-solid fa-ban"></i> ยุบแล้ว</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo h(publicUrl('pm/procurement/committee?id=' . (int)$row['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-circle-info"></i> ดูรายละเอียด
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
<script>
var cmtQuickFilter = document.getElementById('cmtQuickFilter');
if (cmtQuickFilter) {
    cmtQuickFilter.addEventListener('input', function () {
        var q = cmtQuickFilter.value.trim().toLowerCase();
        document.querySelectorAll('#cmtMemberRows tr').forEach(function (row) {
            var hay = row.getAttribute('data-search') || '';
            row.style.display = (q === '' || hay.indexOf(q) !== -1) ? '' : 'none';
        });
    });
}

function cmtToggleRole(checkbox, uid) {
    var roleInput = document.getElementById('cmt_role_' + uid);
    if (!roleInput) { return; }
    roleInput.disabled = !checkbox.checked;
    if (checkbox.checked) {
        roleInput.focus();
    } else {
        roleInput.value = '';
    }
}

var cmtForm = document.getElementById('cmtForm');
if (cmtForm) {
    cmtForm.addEventListener('submit', function (e) {
        var checked = document.querySelectorAll('.cmt-member-checkbox:checked');
        if (checked.length === 0) {
            e.preventDefault();
            pmAlert('กรุณาเลือกสมาชิกคณะกรรมการอย่างน้อยหนึ่งคน', 'warn');
            return;
        }
        for (var i = 0; i < checked.length; i++) {
            var uid = checked[i].value;
            var roleInput = document.getElementById('cmt_role_' + uid);
            if (!roleInput || roleInput.value.trim() === '') {
                e.preventDefault();
                pmAlert('กรุณาระบุตำแหน่งในคณะกรรมการของสมาชิกที่เลือกทุกคน', 'warn').then(function () {
                    if (roleInput) { roleInput.focus(); }
                });
                return;
            }
        }
        var btn = document.getElementById('cmtSubmitBtn');
        var label = document.getElementById('cmtSubmitLabel');
        btn.disabled = true;
        label.textContent = 'กำลังออกคำสั่ง...';
    });
}
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: รายละเอียดคำสั่งแต่งตั้งฉบับเดียว
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คณะกรรมการจัดซื้อจัดจ้าง', 'href' => publicUrl('pm/procurement/committee')],
        ['label' => $committee !== null ? (string)$committee['doc_no'] : 'รายละเอียดคำสั่ง'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดคำสั่งแต่งตั้ง</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">ข้อมูลหัวคำสั่งและรายชื่อสมาชิกทั้งหมด — สมาชิกกำหนดตอนสร้างคำสั่งเท่านั้น</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($committee !== null && can('document.generate')): ?>
            <form method="POST" action="<?php echo h(publicUrl('pm/document/generate')); ?>" class="inline-block">
                <?php echo csrfField(); ?>
                <input type="hidden" name="template_code" value="committee_order">
                <input type="hidden" name="source_type" value="committee">
                <input type="hidden" name="source_id" value="<?php echo (int)$committee['id']; ?>">
                <input type="hidden" name="return_url" value="<?php echo h(publicUrl('pm/procurement/committee?id=' . (int)$committee['id'])); ?>">
                <button type="submit" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-print"></i> พิมพ์เอกสาร
                </button>
            </form>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/procurement/committee')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับไปรายการคณะกรรมการ
            </a>
        </div>
    </div>

    <?php if ($flashSuccess !== null): ?>
        <?php echo renderFlash('ok', $flashSuccess); ?>
    <?php endif; ?>
    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <?php if ($loadError !== null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-circle-exclamation"></i>
                <p><?php echo h($loadError); ?></p>
            </div>
        </section>
    <?php elseif ($committee === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบคำสั่งแต่งตั้งนี้</b>
                <p class="pm-th">ไม่พบคำสั่งแต่งตั้งนี้ หรือถูกลบไปแล้ว</p>
                <a href="<?php echo h(publicUrl('pm/procurement/committee')); ?>" class="cc-btn cc-btn-ghost mt-2">
                    <i class="fa-solid fa-arrow-left"></i> กลับไปรายการคณะกรรมการ
                </a>
            </div>
        </section>
    <?php else:
        $isActive = $committee['status'] === 'active';
    ?>

    <!-- ============= ข้อมูลหัวคำสั่ง ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <span class="text-lg font-bold fl-t-strong pm-num"><?php echo h($committee['doc_no']); ?></span>
            <?php if ($isActive): ?>
                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> ใช้งาน</span>
            <?php else: ?>
                <span class="fl-status fl-tone-neutral"><i class="fa-solid fa-ban"></i> ยุบแล้ว</span>
            <?php endif; ?>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <div>
                    <dt>ประเภทคณะกรรมการ</dt>
                    <dd class="pm-th"><?php echo h($committee['committee_type']); ?></dd>
                </div>
                <div>
                    <dt>วันที่แต่งตั้ง</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($committee['appointed_date'], false)); ?></dd>
                </div>
                <div class="sm:col-span-2">
                    <dt>วัตถุประสงค์การแต่งตั้ง</dt>
                    <dd class="pm-th"><?php echo h($committee['purpose']); ?></dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= ตารางสมาชิก ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-users fl-t-brand"></i> สมาชิกคณะกรรมการ (<?php echo count($committee['members']); ?> คน)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table" style="min-width: 580px;">
                <thead>
                    <tr>
                        <th>ชื่อ-สกุล</th>
                        <th>ตำแหน่ง (ในระบบ)</th>
                        <th>ตำแหน่งในคณะกรรมการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($committee['members'] as $m): ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-th"><?php echo h($m['fullname']); ?></td>
                        <td class="pm-th"><?php echo h($m['position'] ?? '-'); ?></td>
                        <td class="pm-th"><?php echo h($m['role_in_committee']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php if ($isActive && $canManage): ?>
    <!-- ============= ยุบคณะกรรมการ ============= -->
    <section class="fl-box">
        <div class="fl-box-body flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <p class="text-sm font-bold fl-t-strong">ยุบคณะกรรมการ</p>
                <p class="text-xs fl-t-sub mt-1 pm-th">
                    ยุบแล้วทำกลับคืนไม่ได้ — หากต้องแต่งตั้งองค์ประกอบใหม่ ให้ออกคำสั่งแต่งตั้งฉบับใหม่แยกต่างหากหลังยุบชุดนี้แล้ว
                </p>
            </div>
            <form method="POST" id="cmtDissolveForm" action="<?php echo h(publicUrl('pm/procurement/committee')); ?>">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="dissolve">
                <input type="hidden" name="committee_id" value="<?php echo (int)$committee['id']; ?>">
                <button type="submit" id="cmtDissolveBtn" class="cc-btn cc-btn-danger">
                    <i class="fa-solid fa-ban"></i>
                    <span id="cmtDissolveLabel">ยุบคณะกรรมการ</span>
                </button>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <?php endif; ?>
</div>
<script>
var cmtDissolveForm = document.getElementById('cmtDissolveForm');
if (cmtDissolveForm) {
    cmtDissolveForm.addEventListener('submit', function (e) {
        e.preventDefault();
        pmConfirm('ยืนยันยุบคณะกรรมการชุดนี้? ทำกลับคืนไม่ได้', {
            title: 'ยืนยันยุบคณะกรรมการ',
            confirmText: 'ยุบคณะกรรมการ',
            danger: true
        }).then(function (ok) {
            if (!ok) { return; }
            var btn = document.getElementById('cmtDissolveBtn');
            var label = document.getElementById('cmtDissolveLabel');
            btn.disabled = true;
            label.textContent = 'กำลังยุบ...';
            cmtDissolveForm.submit();
        });
    });
}
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
