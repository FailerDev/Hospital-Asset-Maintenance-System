<?php
// public/pm/procurement/plan.php — แผนจัดซื้อจัดจ้างประจำปี
$pageTitle = 'แผนจัดซื้อจัดจ้างประจำปี';
require __DIR__ . '/../../../src/init.php';

// สิทธิ์ระดับหน้า — อนุญาตทั้งผู้สร้าง/ดูแผน (procurement.plan.view) และผู้อนุมัติแผน
// (procurement.plan.approve) เช่นบทบาท approver เพื่อให้เข้ามาดูและพิจารณาแผนได้
if (!can('procurement.plan.view') && !can('procurement.plan.approve')) {
    $_SESSION['error'] = 'คุณไม่มีสิทธิ์ดำเนินการนี้';
    header('Location: ' . homeUrl());
    exit;
}

$canCreatePlan = can('procurement.plan.view');

require_once __DIR__ . '/../../../src/modules/procurement/plans.php';
require_once __DIR__ . '/../../../src/modules/shared/doc_number.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$monthLabels = [
    1 => 'มกราคม', 2 => 'กุมภาพันธ์', 3 => 'มีนาคม', 4 => 'เมษายน',
    5 => 'พฤษภาคม', 6 => 'มิถุนายน', 7 => 'กรกฎาคม', 8 => 'สิงหาคม',
    9 => 'กันยายน', 10 => 'ตุลาคม', 11 => 'พฤศจิกายน', 12 => 'ธันวาคม',
];

function ppStatusMeta(string $status): array
{
    static $map = [
        'pending'  => ['label' => 'รอพิจารณา',  'class' => 'fl-tone-info', 'icon' => 'fa-hourglass-half'],
        'approved' => ['label' => 'อนุมัติแล้ว', 'class' => 'fl-tone-ok',   'icon' => 'fa-circle-check'],
        'rejected' => ['label' => 'ไม่อนุมัติ',  'class' => 'fl-tone-bad',  'icon' => 'fa-circle-xmark'],
    ];
    return $map[$status] ?? ['label' => $status, 'class' => 'fl-tone-neutral', 'icon' => 'fa-circle-question'];
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id     = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$error = null;

// ---------------------------------------------------------------------------
// รับ POST ทั้งสองชนิด (สร้างแผนใหม่ / ตัดสินใจอนุมัติ)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if ($action === 'decide') {
            $id = (int)($_POST['id'] ?? 0);
        }
    } elseif ($action === 'create') {
        requirePermission('procurement.plan.view');
        try {
            $data = [
                'item_name'                  => $_POST['item_name'] ?? '',
                'budget_amount'               => $_POST['budget_amount'] ?? '',
                'funding_source_id'           => $_POST['funding_source_id'] ?? '',
                'procurement_method'          => $_POST['procurement_method'] ?? '',
                'planned_month'               => $_POST['planned_month'] ?? '',
                'responsible_department_id'   => $_POST['responsible_department_id'] ?? '',
            ];
            $newId = procurementPlanCreate($data, $userId);

            $_SESSION['pp_flash'] = 'บันทึกแผนจัดซื้อจัดจ้างเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/procurement/plan?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            error_log('plan.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('plan.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'decide') {
        $id = (int)($_POST['id'] ?? 0);
        requirePermission('procurement.plan.approve');

        $decision   = (string)($_POST['decision'] ?? '');
        $commentRaw = trim((string)($_POST['comment'] ?? ''));
        $comment    = ($commentRaw !== '') ? $commentRaw : null;

        try {
            decideProcurementPlan($id, $decision, $comment, $userId);

            $_SESSION['pp_flash'] = $decision === 'approve'
                ? 'อนุมัติแผนจัดซื้อจัดจ้างเรียบร้อยแล้ว'
                : 'บันทึกผลการไม่อนุมัติแผนจัดซื้อจัดจ้างเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/procurement/plan?id=' . $id));
            exit;
        } catch (PDOException $e) {
            error_log('plan.php (decide): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('plan.php (decide): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$plan            = null;
$loadError       = null;
$rows            = [];
$fundingSources  = [];
$departments     = [];
$fiscalYears     = [];
$fyLabelById     = [];
$canDecide       = false;
$docNoPreview    = null;

$fyFilter     = isset($_GET['fiscal_year_id']) ? (int)$_GET['fiscal_year_id'] : 0;
$statusFilter = (string)($_GET['status'] ?? '');

if ($id <= 0) {
    try {
        $listFilter = [];
        if ($fyFilter > 0) {
            $listFilter['fiscal_year_id'] = $fyFilter;
        }
        if (in_array($statusFilter, ['pending', 'approved', 'rejected'], true)) {
            $listFilter['status'] = $statusFilter;
        }
        $rows = procurementPlanList($listFilter);

        $fundingSources = masterList('funding_sources', true);

        $deptStmt = $pdo->prepare("SELECT id, name FROM `departments` ORDER BY name");
        $deptStmt->execute();
        $departments = $deptStmt->fetchAll(PDO::FETCH_ASSOC);

        $fiscalYears = listFiscalYears();
    } catch (PDOException $e) {
        error_log('plan.php (load list): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    foreach ($fiscalYears as $fy) {
        $fyLabelById[(int)$fy['id']] = 'พ.ศ. ' . $fy['year_be'];
    }

    try {
        $docNoPreview = peekDocNo('plan');
    } catch (Throwable $e) {
        error_log('plan.php (peekDocNo): ' . $e->getMessage());
    }
} else {
    try {
        $plan = procurementPlanGet($id);
    } catch (PDOException $e) {
        error_log('plan.php (load detail): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดแผนจัดซื้อจัดจ้างนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $plan === null) {
        http_response_code(404);
    }

    if ($plan !== null) {
        $canDecide = ($plan['status'] === 'pending')
            && canApprove('procurement.plan.approve', $plan['created_by'], $userId);
    }
}

$flashSuccess = $_SESSION['pp_flash'] ?? null;
unset($_SESSION['pp_flash']);

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .pm-details-summary { cursor: pointer; list-style: none; }
    .pm-details-summary::-webkit-details-marker { display: none; }
    .pm-details-summary::marker { content: ""; }
    .pm-details-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .pm-details-summary .pm-details-chevron { transform: rotate(180deg); }
</style>

<?php if ($id <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: รายการแผนจัดซื้อจัดจ้างทั้งหมด + ฟอร์มสร้างแผนใหม่
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'แผนจัดซื้อจัดจ้างประจำปี'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">แผนจัดซื้อจัดจ้างประจำปี</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">แต่ละแถวคือรายการที่วางแผนจะจัดซื้อ/จ้างหนึ่งรายการในปีงบประมาณนั้น — ยังไม่ใช่ใบขอซื้อขอจ้างจริง</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($docNoPreview !== null): ?>
            <span class="fl-status fl-tone-brand">
                <i class="fa-solid fa-hashtag"></i>
                <span>เลขที่ตัวอย่าง: <span class="pm-num"><?php echo h($docNoPreview); ?></span></span>
            </span>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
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
        <?php echo renderFlash('bad', $loadError); ?>
    <?php endif; ?>

    <!-- ============= ตัวกรองปีงบ/สถานะ ============= -->
    <section class="fl-box">
        <div class="fl-box-body">
            <form method="GET" action="<?php echo h(publicUrl('pm/procurement/plan')); ?>"
                  class="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
                <div class="fl-field">
                    <label for="fltFy" class="cc-label">ปีงบประมาณ</label>
                    <select id="fltFy" name="fiscal_year_id" class="cc-select">
                        <option value="0">ทั้งหมด</option>
                        <?php foreach ($fiscalYears as $fy): ?>
                        <option value="<?php echo (int)$fy['id']; ?>" <?php echo $fyFilter === (int)$fy['id'] ? 'selected' : ''; ?>>
                            <?php echo h('พ.ศ. ' . $fy['year_be']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="fltStatus" class="cc-label">สถานะ</label>
                    <select id="fltStatus" name="status" class="cc-select">
                        <option value="" <?php echo $statusFilter === '' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>รอพิจารณา</option>
                        <option value="approved" <?php echo $statusFilter === 'approved' ? 'selected' : ''; ?>>อนุมัติแล้ว</option>
                        <option value="rejected" <?php echo $statusFilter === 'rejected' ? 'selected' : ''; ?>>ไม่อนุมัติ</option>
                    </select>
                </div>
                <div class="flex items-center gap-2 sm:col-span-2">
                    <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-magnifying-glass"></i> ค้นหา</button>
                    <a href="<?php echo h(publicUrl('pm/procurement/plan')); ?>" class="cc-btn cc-btn-ghost"><i class="fa-solid fa-rotate-left"></i> ล้างตัวกรอง</a>
                </div>
            </form>
        </div>
    </section>

    <?php if ($canCreatePlan): ?>
    <!-- ============= ฟอร์มสร้างแผนใหม่ ============= -->
    <details id="ppFormDetails" class="fl-box" <?php echo $error !== null ? 'open' : ''; ?>>
        <summary class="fl-box-head pm-details-summary">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-plus fl-t-brand"></i>
                <div>
                    <h3 class="text-base font-bold fl-t-strong">สร้างแผนจัดซื้อจัดจ้างรายการใหม่</h3>
                    <p class="text-xs fl-t-sub pm-th">แหล่งเงินและหน่วยงานรับผิดชอบไม่บังคับกรอก — ระบุภายหลังได้เมื่อทราบข้อมูลที่แน่นอน</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down pm-details-chevron" aria-hidden="true"></i>
        </summary>
        <form method="POST" id="ppForm" action="<?php echo h(publicUrl('pm/procurement/plan')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">
            <?php
                $oldItemName = (string)($_POST['item_name'] ?? '');
                $oldBudget   = (string)($_POST['budget_amount'] ?? '');
                $oldFsId     = (string)($_POST['funding_source_id'] ?? '');
                $oldMethod   = (string)($_POST['procurement_method'] ?? '');
                $oldMonth    = (string)($_POST['planned_month'] ?? '');
                $oldDeptId   = (string)($_POST['responsible_department_id'] ?? '');
            ?>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                <div class="fl-field lg:col-span-2">
                    <label for="f_item_name" class="cc-label">ชื่อรายการที่วางแผนจะจัดซื้อ/จ้าง</label>
                    <input type="text" id="f_item_name" name="item_name" maxlength="255" required
                           value="<?php echo h($oldItemName); ?>"
                           placeholder="เช่น จัดซื้อเครื่องคอมพิวเตอร์สำนักงาน 5 เครื่อง" class="cc-input pm-th">
                </div>
                <div class="fl-field">
                    <label for="f_budget_amount" class="cc-label">วงเงินงบประมาณ (บาท)</label>
                    <input type="number" id="f_budget_amount" name="budget_amount" step="0.01" min="0.01" required
                           value="<?php echo h($oldBudget); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label for="f_funding_source_id" class="cc-label">แหล่งเงิน</label>
                    <select id="f_funding_source_id" name="funding_source_id" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <?php foreach ($fundingSources as $fs): ?>
                        <option value="<?php echo (int)$fs['id']; ?>" <?php echo $oldFsId === (string)(int)$fs['id'] ? 'selected' : ''; ?>><?php echo h($fs['name_th']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_procurement_method" class="cc-label">วิธีจัดซื้อ/จ้าง</label>
                    <input type="text" id="f_procurement_method" name="procurement_method" maxlength="100"
                           value="<?php echo h($oldMethod); ?>"
                           list="ppMethodSuggestions" placeholder="เช่น วิธีเฉพาะเจาะจง" class="cc-input pm-th">
                    <datalist id="ppMethodSuggestions">
                        <option value="วิธีเฉพาะเจาะจง">
                        <option value="วิธีประกาศเชิญชวนทั่วไป (e-bidding)">
                        <option value="วิธีคัดเลือก">
                    </datalist>
                </div>
                <div class="fl-field">
                    <label for="f_planned_month" class="cc-label">เดือนที่คาดว่าจะดำเนินการ</label>
                    <select id="f_planned_month" name="planned_month" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <?php foreach ($monthLabels as $num => $label): ?>
                        <option value="<?php echo $num; ?>" <?php echo $oldMonth === (string)$num ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_responsible_department_id" class="cc-label">หน่วยงานรับผิดชอบ</label>
                    <select id="f_responsible_department_id" name="responsible_department_id" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <?php foreach ($departments as $d): ?>
                        <option value="<?php echo (int)$d['id']; ?>" <?php echo $oldDeptId === (string)(int)$d['id'] ? 'selected' : ''; ?>><?php echo h($d['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="fl-flash fl-flash-info" style="margin-bottom: 0;">
                <i class="fa-solid fa-circle-info"></i>
                <span class="pm-th">บันทึกแล้วออกเลขที่เอกสารทันที และส่งไปยังผู้มีสิทธิ์อนุมัติแผนจัดซื้อจัดจ้างเพื่อพิจารณาต่อไป</span>
            </div>

            <div>
                <button type="submit" id="ppSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i>
                    <span id="ppSubmitLabel">บันทึกแผน</span>
                </button>
            </div>
        </form>
    </details>
    <?php endif; ?>

    <!-- ============= ตารางรายการแผน ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-list-check fl-t-brand"></i> รายการแผนจัดซื้อจัดจ้าง (<?php echo count($rows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[820px]">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร</th>
                        <th>รายการ</th>
                        <th>ปีงบประมาณ</th>
                        <th class="pm-num-r">วงเงินงบประมาณ</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="6">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ไม่พบแผนจัดซื้อจัดจ้าง</b>
                            <p class="pm-th">ไม่พบแผนจัดซื้อจัดจ้างตามเงื่อนไขที่กำหนด</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($rows as $row): $meta = ppStatusMeta($row['status']); ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num"><?php echo h($row['doc_no']); ?></td>
                        <td class="pm-th"><?php echo h(mb_strimwidth($row['item_name'], 0, 60, '…')); ?></td>
                        <td><?php echo h($fyLabelById[(int)$row['fiscal_year_id']] ?? (string)$row['fiscal_year_id']); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['budget_amount'], 2); ?></td>
                        <td class="text-center">
                            <span class="fl-status <?php echo h($meta['class']); ?>">
                                <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
                            </span>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo h(publicUrl('pm/procurement/plan?id=' . (int)$row['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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
var ppForm = document.getElementById('ppForm');
if (ppForm) {
    ppForm.addEventListener('submit', function () {
        var btn = document.getElementById('ppSubmitBtn');
        var label = document.getElementById('ppSubmitLabel');
        btn.disabled = true;
        label.textContent = 'กำลังบันทึก...';
    });
}
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: รายละเอียดแผนฉบับเดียว + ประวัติการพิจารณา
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'แผนจัดซื้อจัดจ้างประจำปี', 'href' => publicUrl('pm/procurement/plan')],
        ['label' => $plan !== null ? (string)$plan['doc_no'] : 'รายละเอียดแผน'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดแผนจัดซื้อจัดจ้าง</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">ข้อมูลรายการและประวัติการพิจารณา</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/procurement/plan')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับไปรายการแผน
        </a>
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
    <?php elseif ($plan === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบแผนจัดซื้อจัดจ้างนี้</b>
                <p class="pm-th">ไม่พบแผนจัดซื้อจัดจ้างนี้ หรือถูกลบไปแล้ว</p>
                <a href="<?php echo h(publicUrl('pm/procurement/plan')); ?>" class="cc-btn cc-btn-ghost mt-2">
                    <i class="fa-solid fa-arrow-left"></i> กลับไปรายการแผน
                </a>
            </div>
        </section>
    <?php else:
        $meta = ppStatusMeta($plan['status']);
    ?>

    <!-- ============= หัวแผน ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <div class="text-xs fl-t-sub">แผนจัดซื้อจัดจ้างเลขที่</div>
                <div class="text-lg font-bold fl-t-strong pm-num"><?php echo h($plan['doc_no']); ?></div>
            </div>
            <span class="fl-status <?php echo h($meta['class']); ?>">
                <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
            </span>
        </div>
        <div class="fl-box-body space-y-4">
            <div>
                <div class="cc-label">รายการที่วางแผนจะจัดซื้อ/จ้าง</div>
                <div class="text-base font-semibold fl-t-strong pm-th"><?php echo h($plan['item_name']); ?></div>
            </div>
            <dl class="fl-details">
                <div>
                    <dt>วงเงินงบประมาณ</dt>
                    <dd class="pm-num"><?php echo number_format((float)$plan['budget_amount'], 2); ?> บาท</dd>
                </div>
                <div>
                    <dt>แหล่งเงิน</dt>
                    <dd class="pm-th"><?php echo h($plan['funding_source_name'] ?? '— ไม่ระบุ —'); ?></dd>
                </div>
                <div>
                    <dt>วิธีจัดซื้อ/จ้าง</dt>
                    <dd class="pm-th"><?php echo h($plan['procurement_method'] ?? '— ไม่ระบุ —'); ?></dd>
                </div>
                <div>
                    <dt>เดือนที่คาดว่าจะดำเนินการ</dt>
                    <dd class="pm-th"><?php echo h($plan['planned_month'] !== null ? ($monthLabels[(int)$plan['planned_month']] ?? (string)$plan['planned_month']) : '— ไม่ระบุ —'); ?></dd>
                </div>
                <div>
                    <dt>หน่วยงานรับผิดชอบ</dt>
                    <dd class="pm-th"><?php echo h($plan['department_name'] ?? '— ไม่ระบุ —'); ?></dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= ประวัติการพิจารณา ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-clock-rotate-left fl-t-brand"></i> ประวัติการพิจารณา</h3>
        </div>
        <?php if (empty($plan['approvals'])): ?>
        <div class="fl-box-body text-sm fl-t-sub pm-th">ยังไม่มีการพิจารณาแผนนี้</div>
        <?php else: ?>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[560px]">
                <thead>
                    <tr>
                        <th>วันที่ตัดสินใจ</th>
                        <th>ผู้พิจารณา</th>
                        <th>ผลการพิจารณา</th>
                        <th>ความเห็น</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($plan['approvals'] as $ap): ?>
                    <tr>
                        <td class="pm-num"><?php echo h(thaiDate($ap['decided_at'], true)); ?></td>
                        <td class="pm-th"><?php echo h($ap['approver_name']); ?></td>
                        <td>
                            <?php if ($ap['decision'] === 'approve'): ?>
                            <span class="fl-status fl-tone-ok"><i class="fa-solid fa-check"></i> อนุมัติ</span>
                            <?php else: ?>
                            <span class="fl-status fl-tone-bad"><i class="fa-solid fa-xmark"></i> ไม่อนุมัติ</span>
                            <?php endif; ?>
                        </td>
                        <td class="pm-th"><?php echo h($ap['comment'] ?? '-'); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- ============= ฟอร์มตัดสินใจ ============= -->
    <?php if ($canDecide): ?>
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-gavel fl-t-brand"></i> พิจารณาแผนนี้</h3>
        </div>
        <form method="POST" id="ppDecideForm" action="<?php echo h(publicUrl('pm/procurement/plan')); ?>" class="fl-box-body space-y-4">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="decide">
            <input type="hidden" name="id" value="<?php echo (int)$plan['id']; ?>">
            <input type="hidden" name="decision" id="ppDecisionInput" value="">
            <div class="fl-field">
                <label for="f_comment" class="cc-label">ความเห็นประกอบการพิจารณา (ไม่บังคับ — แนะนำให้กรอกกรณีไม่อนุมัติ)</label>
                <textarea id="f_comment" name="comment" rows="2" maxlength="1000"
                          placeholder="เช่น เหตุผลที่ไม่อนุมัติ หรือหมายเหตุเพิ่มเติม" class="cc-textarea pm-th"></textarea>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" name="decision_btn" value="approve" class="cc-btn cc-btn-primary pp-decide-btn">
                    <i class="fa-solid fa-check"></i> อนุมัติ
                </button>
                <button type="submit" name="decision_btn" value="reject" class="cc-btn cc-btn-danger pp-decide-btn">
                    <i class="fa-solid fa-xmark"></i> ไม่อนุมัติ
                </button>
            </div>
        </form>
        <script>
        (function () {
            var form = document.getElementById('ppDecideForm');
            if (!form) { return; }
            var decisionInput = document.getElementById('ppDecisionInput');
            var btns = form.querySelectorAll('.pp-decide-btn');
            var chosen = '';
            btns.forEach(function (b) {
                b.addEventListener('click', function () { chosen = b.value; });
            });
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var val = chosen || (e.submitter ? e.submitter.value : '');
                if (val !== 'approve' && val !== 'reject') { return; }
                var isApprove = val === 'approve';
                var msg = isApprove
                    ? 'ยืนยันอนุมัติแผนจัดซื้อจัดจ้างฉบับนี้?'
                    : 'ยืนยันไม่อนุมัติแผนจัดซื้อจัดจ้างฉบับนี้?';
                pmConfirm(msg, {
                    title: isApprove ? 'ยืนยันการอนุมัติ' : 'ยืนยันการไม่อนุมัติ',
                    confirmText: isApprove ? 'อนุมัติ' : 'ไม่อนุมัติ',
                    danger: !isApprove
                }).then(function (ok) {
                    if (!ok) { return; }
                    decisionInput.value = val;
                    btns.forEach(function (b) { b.disabled = true; });
                    form.submit();
                });
            });
        })();
        </script>
    </section>
    <?php elseif ($plan['status'] === 'pending'): ?>
    <div class="fl-flash fl-flash-info">
        <i class="fa-solid fa-circle-info"></i>
        <span class="pm-th">แผนนี้ยังรอพิจารณาอยู่ — คุณอาจไม่มีสิทธิ์อนุมัติแผนจัดซื้อจัดจ้าง หรือเป็นผู้สร้างแผนฉบับนี้เอง (ห้ามอนุมัติหรือไม่อนุมัติแผนที่ตนเองสร้าง)</span>
    </div>
    <?php endif; ?>

    <?php endif; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
