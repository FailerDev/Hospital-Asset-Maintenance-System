<?php
// public/pm/contract/contract.php — สัญญาและงวดงาน
$pageTitle = 'สัญญาและงวดงาน';
require __DIR__ . '/../../../src/init.php';

requirePermission('contract.contract.view|contract.contract.manage');
$canManageContracts = can('contract.contract.manage');

require_once __DIR__ . '/../../../src/modules/contract/contracts.php';
require_once __DIR__ . '/../../../src/modules/procurement/vendors.php';
require_once __DIR__ . '/../../../src/modules/procurement/requests.php';
require_once __DIR__ . '/../../../src/modules/shared/doc_number.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function ctStatusMeta(string $status): array
{
    static $map = [
        'active'     => ['label' => 'ดำเนินการอยู่', 'class' => 'fl-tone-info', 'icon' => 'fa-file-signature'],
        'completed'  => ['label' => 'เสร็จสิ้น',     'class' => 'fl-tone-ok',   'icon' => 'fa-circle-check'],
        'terminated' => ['label' => 'ยกเลิกสัญญา',   'class' => 'fl-tone-bad',  'icon' => 'fa-circle-xmark'],
    ];
    return $map[$status] ?? ['label' => $status, 'class' => 'fl-tone-neutral', 'icon' => 'fa-circle-question'];
}

function ctMilestoneStatusMeta(string $status): array
{
    static $map = [
        'pending'   => ['label' => 'รอส่งมอบ',   'class' => 'fl-tone-info', 'icon' => 'fa-hourglass-half'],
        'delivered' => ['label' => 'ส่งมอบแล้ว', 'class' => 'fl-tone-ok',   'icon' => 'fa-circle-check'],
    ];
    return $map[$status] ?? ['label' => $status, 'class' => 'fl-tone-neutral', 'icon' => 'fa-circle-question'];
}

function ctRenderMilestoneRow($percent = '', string $dueDate = ''): void
{
    ?>
    <div class="ct-ms-row grid grid-cols-1 md:grid-cols-12 gap-3 items-end pb-4 mb-4 border-b fl-bd">
        <div class="md:col-span-5 fl-field">
            <label class="cc-label">ร้อยละของมูลค่าสัญญา (%)</label>
            <input type="number" name="percent[]" step="0.01" min="0.01" max="100" required
                   value="<?php echo h((string)$percent); ?>" class="cc-input pm-num ct-ms-percent"
                   oninput="ctUpdatePercentSum()">
        </div>
        <div class="md:col-span-5 fl-field">
            <label class="cc-label">วันครบกำหนดส่งมอบ</label>
            <input type="date" name="due_date[]" required
                   value="<?php echo h($dueDate); ?>" class="cc-input pm-num">
        </div>
        <div class="md:col-span-2 flex justify-end">
            <button type="button" class="cc-btn cc-btn-danger cc-btn-sm ct-remove-btn" onclick="ctRemoveRow(this)" title="ลบแถวนี้">
                <i class="fa-solid fa-trash"></i>
            </button>
        </div>
    </div>
    <?php
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id     = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$error = null;
$postedMilestones = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requirePermission('contract.contract.manage');
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if (in_array($action, ['deliver', 'complete', 'terminate'], true)) {
            $id = (int)($_POST['id'] ?? 0);
        }
    } elseif ($action === 'create') {
        $rawPercent = $_POST['percent'] ?? [];
        $rawDueDate = $_POST['due_date'] ?? [];
        $rowCount = max(count($rawPercent), count($rawDueDate));

        for ($i = 0; $i < $rowCount; $i++) {
            $percentRaw = trim((string)($rawPercent[$i] ?? ''));
            $dueDateRaw = trim((string)($rawDueDate[$i] ?? ''));

            if ($percentRaw === '' && $dueDateRaw === '') {
                continue;
            }

            $postedMilestones[] = [
                'percent'  => $percentRaw,
                'due_date' => $dueDateRaw,
            ];
        }

        try {
            $header = [
                'vendor_id'              => $_POST['vendor_id'] ?? '',
                'procurement_request_id' => $_POST['procurement_request_id'] ?? '',
                'contract_type'          => $_POST['contract_type'] ?? '',
                'title'                  => $_POST['title'] ?? '',
                'amount'                 => $_POST['amount'] ?? '',
                'wht_rate'               => $_POST['wht_rate'] ?? '0',
                'fine_rate'              => $_POST['fine_rate'] ?? '0',
                'deadline_date'          => $_POST['deadline_date'] ?? '',
                'warranty_months'        => $_POST['warranty_months'] ?? '0',
            ];
            $newId = createContract($header, $postedMilestones, $userId);

            $_SESSION['ct_flash'] = 'บันทึกสัญญาและงวดงานเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/contract/contract?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            error_log('contract.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('contract.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'deliver') {
        $id            = (int)($_POST['id'] ?? 0);
        $milestoneId   = (int)($_POST['milestone_id'] ?? 0);
        $deliveredDate = trim((string)($_POST['delivered_date'] ?? ''));

        try {
            recordMilestoneDelivery($id, $milestoneId, $deliveredDate);

            $_SESSION['ct_flash'] = 'บันทึกวันที่ส่งมอบงวดงานเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/contract/contract?id=' . $id));
            exit;
        } catch (PDOException $e) {
            error_log('contract.php (deliver): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('contract.php (deliver): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'complete') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            completeContract($id, $userId);
            $_SESSION['ct_flash'] = 'ปิดสัญญาเป็น "เสร็จสิ้น" เรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/contract/contract?id=' . $id));
            exit;
        } catch (PDOException $e) {
            error_log('contract.php (complete): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('contract.php (complete): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'terminate') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            terminateContract($id, $userId);
            $_SESSION['ct_flash'] = 'ยกเลิกสัญญาเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/contract/contract?id=' . $id));
            exit;
        } catch (PDOException $e) {
            error_log('contract.php (terminate): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('contract.php (terminate): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$contract            = null;
$loadError           = null;
$rows                = [];
$vendors             = [];
$allVendors          = [];
$vendorNameById      = [];
$procurementRequests = [];
$fiscalYears         = [];
$fyLabelById         = [];
$docNoPreview        = null;
$linkedRequestDocNo  = null;

$vendorFilter = isset($_GET['vendor_id']) ? (int)$_GET['vendor_id'] : 0;
$statusFilter = (string)($_GET['status'] ?? '');

if ($id <= 0) {
    try {
        $listFilter = [];
        if ($vendorFilter > 0) {
            $listFilter['vendor_id'] = $vendorFilter;
        }
        if (in_array($statusFilter, ['active', 'completed', 'terminated'], true)) {
            $listFilter['status'] = $statusFilter;
        }
        $rows = contractList($listFilter);

        $vendors = vendorList(['active_only' => true]);
        $allVendors = vendorList();
        foreach ($allVendors as $v) {
            $vendorNameById[(int)$v['id']] = $v['vendor_code'] . ' — ' . $v['name'];
        }

        $procurementRequests = procurementRequestList(['status' => 'approved']);
        $fiscalYears = listFiscalYears();
    } catch (PDOException $e) {
        error_log('contract.php (load list): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    foreach ($fiscalYears as $fy) {
        $fyLabelById[(int)$fy['id']] = 'พ.ศ. ' . $fy['year_be'];
    }

    try {
        $docNoPreview = peekDocNo('cont');
    } catch (Throwable $e) {
        error_log('contract.php (peekDocNo): ' . $e->getMessage());
    }
} else {
    try {
        $contract = contractGet($id);
    } catch (PDOException $e) {
        error_log('contract.php (load detail): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดสัญญานี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $contract === null) {
        http_response_code(404);
    }

    if ($contract !== null && !empty($contract['procurement_request_id'])) {
        try {
            $linkedRequest = procurementRequestGet((int)$contract['procurement_request_id']);
            $linkedRequestDocNo = $linkedRequest['doc_no'] ?? null;
        } catch (Throwable $e) {
            error_log('contract.php (load linked request): ' . $e->getMessage());
        }
    }
}

$displayMilestones = $postedMilestones;
if (!$displayMilestones) {
    $displayMilestones = [['percent' => '', 'due_date' => '']];
}

ob_start();
ctRenderMilestoneRow();
$ctRowTemplateHtml = ob_get_clean();

$flashSuccess = $_SESSION['ct_flash'] ?? null;
unset($_SESSION['ct_flash']);

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .pm-details-summary { cursor: pointer; list-style: none; }
    .pm-details-summary::-webkit-details-marker { display: none; }
    .pm-details-summary::marker { content: ""; }
    .pm-details-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .pm-details-summary .pm-details-chevron { transform: rotate(180deg); }
    #ctPercentSum.ct-sum-ok  { color: var(--ok-soft-ink); }
    #ctPercentSum.ct-sum-bad { color: var(--danger-soft-ink); }
</style>

<?php if ($id <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: รายการสัญญาทั้งหมด + ฟอร์มสร้างสัญญาใหม่
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'สัญญาและงวดงาน'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">สัญญาและงวดงาน</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">บันทึกข้อตกลงสัญญาพร้อมงวดงานทั้งหมดในครั้งเดียว — จำนวนงวดคงที่ตามข้อตกลง แก้ไขเพิ่มงวดภายหลังไม่ได้</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($canManageContracts && $docNoPreview !== null): ?>
            <span class="fl-status fl-tone-brand">
                <i class="fa-solid fa-hashtag"></i>
                <span>เลขที่ตัวอย่าง: <span class="pm-num"><?php echo h($docNoPreview); ?></span></span>
            </span>
            <?php elseif (!$canManageContracts): ?>
            <span class="fl-status fl-tone-neutral">
                <i class="fa-solid fa-eye"></i> โหมดดูอย่างเดียว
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

    <!-- ============= ตัวกรองสถานะ/ผู้ขาย ============= -->
    <section class="fl-box">
        <div class="fl-box-body">
            <form method="GET" action="<?php echo h(publicUrl('pm/contract/contract')); ?>"
                  class="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
                <div class="fl-field">
                    <label for="fltVendor" class="cc-label">ผู้ขาย/คู่สัญญา</label>
                    <select id="fltVendor" name="vendor_id" class="cc-select">
                        <option value="0">ทั้งหมด</option>
                        <?php foreach ($allVendors as $v): ?>
                        <option value="<?php echo (int)$v['id']; ?>" <?php echo $vendorFilter === (int)$v['id'] ? 'selected' : ''; ?>>
                            <?php echo h($v['vendor_code'] . ' — ' . $v['name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="fltStatus" class="cc-label">สถานะ</label>
                    <select id="fltStatus" name="status" class="cc-select">
                        <option value="" <?php echo $statusFilter === '' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>ดำเนินการอยู่</option>
                        <option value="completed" <?php echo $statusFilter === 'completed' ? 'selected' : ''; ?>>เสร็จสิ้น</option>
                        <option value="terminated" <?php echo $statusFilter === 'terminated' ? 'selected' : ''; ?>>ยกเลิกสัญญา</option>
                    </select>
                </div>
                <div class="flex items-center gap-2 sm:col-span-2">
                    <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-magnifying-glass"></i> ค้นหา</button>
                    <a href="<?php echo h(publicUrl('pm/contract/contract')); ?>" class="cc-btn cc-btn-ghost"><i class="fa-solid fa-rotate-left"></i> ล้างตัวกรอง</a>
                </div>
            </form>
        </div>
    </section>

    <?php if ($canManageContracts): ?>
    <!-- ============= ฟอร์มสร้างสัญญาใหม่ ============= -->
    <details id="ctFormDetails" class="fl-box" <?php echo $error !== null ? 'open' : ''; ?>>
        <summary class="fl-box-head pm-details-summary">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-plus fl-t-brand"></i>
                <div>
                    <h3 class="text-base font-bold fl-t-strong">สร้างสัญญาใหม่</h3>
                    <p class="text-xs fl-t-sub pm-th">งวดงานทั้งหมดต้องกำหนดพร้อมกันตอนสร้างสัญญา — ร้อยละของทุกงวดรวมกันต้องเท่ากับ 100.00 พอดี</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down pm-details-chevron" aria-hidden="true"></i>
        </summary>
        <form method="POST" id="ctForm" action="<?php echo h(publicUrl('pm/contract/contract')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">
            <?php
                $oldVendorId   = (string)($_POST['vendor_id'] ?? '');
                $oldPrId       = (string)($_POST['procurement_request_id'] ?? '');
                $oldContractTp = (string)($_POST['contract_type'] ?? '');
            ?>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                <div class="fl-field lg:col-span-3">
                    <label for="f_title" class="cc-label">ชื่อเรื่อง</label>
                    <input type="text" id="f_title" name="title" maxlength="255" required
                           value="<?php echo h((string)($_POST['title'] ?? '')); ?>"
                           placeholder="เช่น สัญญาจ้างเหมาปรับปรุงระบบไฟฟ้าอาคารผู้ป่วยนอก" class="cc-input pm-th">
                </div>
                <div class="fl-field">
                    <label for="f_vendor_id" class="cc-label">ผู้ขาย/คู่สัญญา</label>
                    <select id="f_vendor_id" name="vendor_id" required class="cc-select">
                        <option value="">— เลือกผู้ขาย —</option>
                        <?php foreach ($vendors as $v): ?>
                        <option value="<?php echo (int)$v['id']; ?>" <?php echo $oldVendorId === (string)(int)$v['id'] ? 'selected' : ''; ?>>
                            <?php echo h($v['vendor_code'] . ' — ' . $v['name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_procurement_request_id" class="cc-label">อ้างอิงรายงานขอซื้อขอจ้าง</label>
                    <select id="f_procurement_request_id" name="procurement_request_id" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <?php foreach ($procurementRequests as $r): ?>
                        <option value="<?php echo (int)$r['id']; ?>" <?php echo $oldPrId === (string)(int)$r['id'] ? 'selected' : ''; ?>>
                            <?php echo h($r['doc_no'] . ' — ' . mb_strimwidth($r['title'], 0, 40, '…')); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_contract_type" class="cc-label">ประเภทสัญญา</label>
                    <input type="text" id="f_contract_type" name="contract_type" maxlength="100" required
                           value="<?php echo h($oldContractTp); ?>"
                           list="ctTypeSuggestions" placeholder="เช่น จ้างเหมาบริการ" class="cc-input pm-th">
                    <datalist id="ctTypeSuggestions">
                        <option value="ซื้อขาย">
                        <option value="จ้างเหมาบริการ">
                        <option value="จ้างก่อสร้าง">
                        <option value="เช่า">
                    </datalist>
                </div>
                <div class="fl-field">
                    <label for="f_amount" class="cc-label">มูลค่าสัญญา (บาท)</label>
                    <input type="number" id="f_amount" name="amount" step="0.01" min="0.01" required
                           value="<?php echo h((string)($_POST['amount'] ?? '')); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label for="f_wht_rate" class="cc-label">อัตราภาษีหัก ณ ที่จ่าย (%)</label>
                    <input type="number" id="f_wht_rate" name="wht_rate" step="0.01" min="0" max="100"
                           value="<?php echo h((string)($_POST['wht_rate'] ?? '0')); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label for="f_fine_rate" class="cc-label">อัตราค่าปรับต่อวัน (เศษส่วนของมูลค่าสัญญา)</label>
                    <input type="number" id="f_fine_rate" name="fine_rate" step="0.0001" min="0"
                           value="<?php echo h((string)($_POST['fine_rate'] ?? '0')); ?>" class="cc-input pm-num"
                           placeholder="เช่น 0.0001 = 0.01% ต่อวัน">
                </div>
                <div class="fl-field">
                    <label for="f_deadline_date" class="cc-label">วันครบกำหนดสัญญา</label>
                    <input type="date" id="f_deadline_date" name="deadline_date" required
                           value="<?php echo h((string)($_POST['deadline_date'] ?? '')); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label for="f_warranty_months" class="cc-label">ระยะเวลาประกัน (เดือน)</label>
                    <input type="number" id="f_warranty_months" name="warranty_months" step="1" min="0"
                           value="<?php echo h((string)($_POST['warranty_months'] ?? '0')); ?>" class="cc-input pm-num">
                </div>
            </div>

            <div class="flex items-center justify-between flex-wrap gap-2 pt-2 border-t fl-bd">
                <h4 class="text-sm font-bold fl-t-strong flex items-center gap-2">
                    <i class="fa-solid fa-list-ol fl-t-brand"></i> งวดงาน
                </h4>
                <div class="flex items-center gap-3">
                    <span class="text-sm fl-t-sub">รวมร้อยละปัจจุบัน: <strong id="ctPercentSum" class="pm-num">0.00</strong>%</span>
                    <button type="button" id="ctAddRowBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-plus"></i> เพิ่มงวดงาน
                    </button>
                </div>
            </div>

            <div id="ctMilestonesContainer">
                <?php foreach ($displayMilestones as $m): ?>
                    <?php ctRenderMilestoneRow($m['percent'], $m['due_date']); ?>
                <?php endforeach; ?>
            </div>

            <div class="fl-flash fl-flash-info" style="margin-bottom: 0;">
                <i class="fa-solid fa-circle-info"></i>
                <span class="pm-th">บันทึกแล้วออกเลขที่เอกสารทันที ไม่มีขั้นตอนอนุมัติแยก — ร้อยละของทุกงวดงานต้องรวมกันเป็น 100.00 พอดี มิฉะนั้นระบบจะปฏิเสธการบันทึก</span>
            </div>

            <div>
                <button type="submit" id="ctSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i>
                    <span id="ctSubmitLabel">บันทึกสัญญา</span>
                </button>
            </div>
        </form>
    </details>
    <?php endif; ?>

    <!-- ============= ตารางรายการสัญญา ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-file-contract fl-t-brand"></i> รายการสัญญา (<?php echo count($rows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[900px]">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร</th>
                        <th>ชื่อเรื่อง</th>
                        <th>ผู้ขาย/คู่สัญญา</th>
                        <th>ปีงบประมาณ</th>
                        <th class="pm-num-r">มูลค่าสัญญา</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="7">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ไม่พบสัญญา</b>
                            <p class="pm-th">ไม่พบสัญญาตามเงื่อนไขที่กำหนด</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($rows as $row): $meta = ctStatusMeta($row['status']); ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num"><?php echo h($row['doc_no']); ?></td>
                        <td class="pm-th"><?php echo h(mb_strimwidth($row['title'], 0, 50, '…')); ?></td>
                        <td class="pm-th"><?php echo h($vendorNameById[(int)$row['vendor_id']] ?? '#' . (int)$row['vendor_id']); ?></td>
                        <td><?php echo h($fyLabelById[(int)$row['fiscal_year_id']] ?? (string)$row['fiscal_year_id']); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['amount'], 2); ?></td>
                        <td class="text-center">
                            <span class="fl-status <?php echo h($meta['class']); ?>">
                                <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
                            </span>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo h(publicUrl('pm/contract/contract?id=' . (int)$row['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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
var CT_ROW_TEMPLATE = JSON.parse(<?php echo json_encode(json_encode($ctRowTemplateHtml, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>);

function ctUpdateRemoveButtons() {
    var container = document.getElementById('ctMilestonesContainer');
    if (!container) { return; }
    var rows = container.querySelectorAll('.ct-ms-row');
    var disable = rows.length <= 1;
    rows.forEach(function (row) {
        var btn = row.querySelector('.ct-remove-btn');
        if (btn) { btn.disabled = disable; }
    });
}

function ctRemoveRow(btn) {
    var container = document.getElementById('ctMilestonesContainer');
    var rows = container.querySelectorAll('.ct-ms-row');
    if (rows.length <= 1) { return; }
    btn.closest('.ct-ms-row').remove();
    ctUpdateRemoveButtons();
    ctUpdatePercentSum();
}

var ctAddRowBtn = document.getElementById('ctAddRowBtn');
if (ctAddRowBtn) {
    ctAddRowBtn.addEventListener('click', function () {
        document.getElementById('ctMilestonesContainer').insertAdjacentHTML('beforeend', CT_ROW_TEMPLATE);
        ctUpdateRemoveButtons();
    });
}

function ctUpdatePercentSum() {
    var inputs = document.querySelectorAll('.ct-ms-percent');
    var sum = 0;
    inputs.forEach(function (inp) {
        var v = parseFloat(inp.value);
        if (!isNaN(v)) { sum += v; }
    });
    var el = document.getElementById('ctPercentSum');
    if (!el) { return; }
    el.textContent = sum.toFixed(2);
    if (Math.abs(sum - 100) < 0.005) {
        el.classList.add('ct-sum-ok');
        el.classList.remove('ct-sum-bad');
    } else {
        el.classList.add('ct-sum-bad');
        el.classList.remove('ct-sum-ok');
    }
}
ctUpdateRemoveButtons();
ctUpdatePercentSum();

var ctForm = document.getElementById('ctForm');
if (ctForm) {
    ctForm.addEventListener('submit', function () {
        var btn = document.getElementById('ctSubmitBtn');
        var label = document.getElementById('ctSubmitLabel');
        btn.disabled = true;
        label.textContent = 'กำลังบันทึก...';
    });
}
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: รายละเอียดสัญญาฉบับเดียว + ตารางงวดงาน
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'สัญญาและงวดงาน', 'href' => publicUrl('pm/contract/contract')],
        ['label' => $contract !== null ? (string)$contract['doc_no'] : 'รายละเอียดสัญญา'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดสัญญา</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">ข้อมูลสัญญา งวดงาน และค่าปรับ (ถ้ามี)</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($contract !== null && can('document.generate')): ?>
            <form method="POST" action="<?php echo h(publicUrl('pm/document/generate')); ?>" class="inline-block">
                <?php echo csrfField(); ?>
                <input type="hidden" name="template_code" value="contract_form">
                <input type="hidden" name="source_type" value="contract">
                <input type="hidden" name="source_id" value="<?php echo (int)$contract['id']; ?>">
                <input type="hidden" name="return_url" value="<?php echo h(publicUrl('pm/contract/contract?id=' . (int)$contract['id'])); ?>">
                <button type="submit" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-print"></i> พิมพ์เอกสาร
                </button>
            </form>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/contract/contract')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับไปรายการสัญญา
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
    <?php elseif ($contract === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบสัญญานี้</b>
                <p class="pm-th">ไม่พบสัญญานี้ หรือถูกลบไปแล้ว</p>
                <a href="<?php echo h(publicUrl('pm/contract/contract')); ?>" class="cc-btn cc-btn-ghost mt-2">
                    <i class="fa-solid fa-arrow-left"></i> กลับไปรายการสัญญา
                </a>
            </div>
        </section>
    <?php else:
        $meta = ctStatusMeta($contract['status']);
    ?>

    <!-- ============= หัวสัญญา ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <div class="text-xs fl-t-sub">สัญญาเลขที่</div>
                <div class="text-lg font-bold fl-t-strong pm-num"><?php echo h($contract['doc_no']); ?></div>
            </div>
            <span class="fl-status <?php echo h($meta['class']); ?>">
                <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
            </span>
        </div>
        <div class="fl-box-body space-y-4">
            <div>
                <div class="cc-label">ชื่อเรื่อง</div>
                <div class="text-base font-semibold fl-t-strong pm-th"><?php echo h($contract['title']); ?></div>
            </div>
            <dl class="fl-details">
                <div>
                    <dt>ผู้ขาย/คู่สัญญา</dt>
                    <dd class="pm-th">
                        <?php if (!empty($contract['vendor_id'])): ?>
                            <a href="<?php echo h(publicUrl('pm/procurement/vendor_view?id=' . (int)$contract['vendor_id'])); ?>" class="fl-t-brand hover:underline">
                                <?php echo h($contract['vendor_name'] ?? ('#' . (int)$contract['vendor_id'])); ?> <i class="fa-solid fa-arrow-up-right-from-square text-xs"></i>
                            </a>
                        <?php else: ?>
                            <?php echo h($contract['vendor_name'] ?? '— ไม่ทราบ —'); ?>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>ประเภทสัญญา</dt>
                    <dd class="pm-th"><?php echo h($contract['contract_type']); ?></dd>
                </div>
                <div>
                    <dt>อ้างอิงรายงานขอซื้อขอจ้าง</dt>
                    <dd class="pm-th">
                        <?php if (!empty($contract['procurement_request_id']) && $linkedRequestDocNo !== null): ?>
                            <a href="<?php echo h(publicUrl('pm/procurement/request?id=' . (int)$contract['procurement_request_id'])); ?>" class="fl-t-brand hover:underline pm-num">
                                <?php echo h($linkedRequestDocNo); ?> <i class="fa-solid fa-arrow-up-right-from-square text-xs"></i>
                            </a>
                        <?php else: ?>
                            <?php echo h($linkedRequestDocNo ?? '— ไม่ระบุ —'); ?>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>มูลค่าสัญญา</dt>
                    <dd class="pm-num"><?php echo number_format((float)$contract['amount'], 2); ?> บาท</dd>
                </div>
                <div>
                    <dt>ภาษีหัก ณ ที่จ่าย</dt>
                    <dd class="pm-num">
                        <?php echo number_format((float)$contract['wht_rate'], 2); ?>% (<?php echo number_format((float)$contract['wht_amount'], 2); ?> บาท)
                    </dd>
                </div>
                <div>
                    <dt>อัตราค่าปรับต่อวัน</dt>
                    <dd class="pm-num"><?php echo number_format((float)$contract['fine_rate'], 4); ?></dd>
                </div>
                <div>
                    <dt>วันครบกำหนดสัญญา</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($contract['deadline_date'], false)); ?></dd>
                </div>
                <div>
                    <dt>ระยะเวลาประกัน</dt>
                    <dd class="pm-num"><?php echo (int)$contract['warranty_months']; ?> เดือน</dd>
                </div>
            </dl>

            <!-- ลิงก์เอกสารที่เกี่ยวข้องกับสัญญา -->
            <div class="flex flex-wrap items-center gap-2 pt-2 border-t fl-bd">
                <span class="text-xs font-semibold fl-t-sub mr-1">เอกสารที่เกี่ยวข้อง:</span>
                <a href="<?php echo h(publicUrl('pm/contract/guarantee')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-shield-halved"></i> หลักประกันสัญญา
                </a>
                <a href="<?php echo h(publicUrl('pm/contract/inspection')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-clipboard-check"></i> ตรวจรับพัสดุ
                </a>
                <a href="<?php echo h(publicUrl('pm/contract/disbursement')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-money-check-dollar"></i> ตั้งเบิกจ่ายเงิน
                </a>
            </div>
        </div>
    </section>

    <!-- ============= งวดงาน ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-list-ol fl-t-brand"></i> งวดงาน (<?php echo count($contract['milestones']); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table" style="min-width: 940px;">
                <thead>
                    <tr>
                        <th>งวดที่</th>
                        <th class="pm-num-r">ร้อยละ</th>
                        <th class="pm-num-r">มูลค่างวด</th>
                        <th>วันครบกำหนด</th>
                        <th>วันที่ส่งมอบจริง</th>
                        <th class="pm-num-r">ค่าปรับ</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($contract['milestones'])): ?>
                    <tr><td colspan="8">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <p class="pm-th">ไม่มีงวดงานในสัญญานี้</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($contract['milestones'] as $ms): $msMeta = ctMilestoneStatusMeta($ms['status']); ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num"><?php echo (int)$ms['milestone_no']; ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$ms['percent'], 2); ?>%</td>
                        <td class="pm-num-r"><?php echo number_format((float)$ms['amount'], 2); ?></td>
                        <td class="pm-num"><?php echo h(thaiDate($ms['due_date'], false)); ?></td>
                        <td class="pm-num"><?php echo !empty($ms['delivered_date']) ? h(thaiDate($ms['delivered_date'], false)) : '-'; ?></td>
                        <td class="pm-num-r <?php echo (float)($ms['fine_amount'] ?? 0) > 0 ? 'font-semibold' : ''; ?>" <?php echo (float)($ms['fine_amount'] ?? 0) > 0 ? 'style="color:var(--danger-soft-ink);"' : ''; ?>>
                            <?php echo $ms['fine_amount'] !== null ? number_format((float)$ms['fine_amount'], 2) : '-'; ?>
                            <?php if (($ms['fine_days'] ?? 0) > 0): ?>
                            <span class="text-xs fl-t-sub">(<?php echo (int)$ms['fine_days']; ?> วัน)</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <span class="fl-status <?php echo h($msMeta['class']); ?>">
                                <i class="fa-solid <?php echo h($msMeta['icon']); ?>"></i> <?php echo h($msMeta['label']); ?>
                            </span>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <?php if ($canManageContracts && $ms['status'] === 'pending' && $contract['status'] === 'active'): ?>
                            <form method="POST" action="<?php echo h(publicUrl('pm/contract/contract')); ?>" class="ct-deliver-form flex items-center justify-end gap-2" data-milestone-no="<?php echo (int)$ms['milestone_no']; ?>">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="deliver">
                                <input type="hidden" name="id" value="<?php echo (int)$contract['id']; ?>">
                                <input type="hidden" name="milestone_id" value="<?php echo (int)$ms['id']; ?>">
                                <input type="date" name="delivered_date" required value="<?php echo h(date('Y-m-d')); ?>" class="cc-input pm-num" style="width:auto; height:32px; font-size:12.5px;">
                                <button type="submit" class="cc-btn cc-btn-primary cc-btn-sm">
                                    <i class="fa-solid fa-truck-ramp-box"></i> บันทึกส่งมอบ
                                </button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php if ($canManageContracts && $contract['status'] === 'active'):
        $allDelivered = !empty($contract['milestones']);
        foreach ($contract['milestones'] as $ms) {
            if ($ms['status'] !== 'delivered') { $allDelivered = false; break; }
        }
    ?>
    <!-- ============= จัดการสถานะสัญญา ============= -->
    <section class="fl-box">
        <div class="fl-box-body flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <p class="text-sm font-bold fl-t-strong">จัดการสถานะสัญญา</p>
                <p class="text-xs fl-t-sub mt-1 pm-th">ปิดสัญญาเป็น "เสร็จสิ้น" ได้เมื่อส่งมอบครบทุกงวดงานแล้ว หรือยกเลิกสัญญาเมื่อจำเป็น (ทำกลับคืนไม่ได้)</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <form method="POST" id="ctCompleteForm" action="<?php echo h(publicUrl('pm/contract/contract')); ?>">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="complete">
                    <input type="hidden" name="id" value="<?php echo (int)$contract['id']; ?>">
                    <button type="submit" id="ctCompleteBtn" class="cc-btn cc-btn-primary" <?php echo $allDelivered ? '' : 'disabled title="ต้องส่งมอบครบทุกงวดก่อน"'; ?>>
                        <i class="fa-solid fa-circle-check"></i>
                        <span id="ctCompleteLabel">ปิดสัญญา (เสร็จสิ้น)</span>
                    </button>
                </form>
                <form method="POST" id="ctTerminateForm" action="<?php echo h(publicUrl('pm/contract/contract')); ?>">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="terminate">
                    <input type="hidden" name="id" value="<?php echo (int)$contract['id']; ?>">
                    <button type="submit" id="ctTerminateBtn" class="cc-btn cc-btn-danger">
                        <i class="fa-solid fa-ban"></i>
                        <span id="ctTerminateLabel">ยกเลิกสัญญา</span>
                    </button>
                </form>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <script>
    (function () {
        document.querySelectorAll('.ct-deliver-form').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var msNo = form.getAttribute('data-milestone-no') || '';
                pmConfirm('ยืนยันบันทึกการส่งมอบงวดงานที่ ' + msNo + '? ระบบจะคำนวณค่าปรับอัตโนมัติหากส่งช้ากว่ากำหนด', {
                    title: 'ยืนยันบันทึกการส่งมอบ',
                    confirmText: 'บันทึกส่งมอบ',
                    danger: false
                }).then(function (ok) {
                    if (!ok) { return; }
                    var btn = form.querySelector('button[type="submit"]');
                    if (btn) { btn.disabled = true; }
                    form.submit();
                });
            });
        });

        var cForm = document.getElementById('ctCompleteForm');
        if (cForm) {
            cForm.addEventListener('submit', function (e) {
                e.preventDefault();
                pmConfirm('ยืนยันปิดสัญญาฉบับนี้เป็น "เสร็จสิ้น"?', {
                    title: 'ยืนยันการปิดสัญญา',
                    confirmText: 'ปิดสัญญา',
                    danger: false
                }).then(function (ok) {
                    if (!ok) { return; }
                    var btn = document.getElementById('ctCompleteBtn');
                    var lbl = document.getElementById('ctCompleteLabel');
                    btn.disabled = true;
                    lbl.textContent = 'กำลังบันทึก...';
                    cForm.submit();
                });
            });
        }

        var tForm = document.getElementById('ctTerminateForm');
        if (tForm) {
            tForm.addEventListener('submit', function (e) {
                e.preventDefault();
                pmConfirm('ยืนยันยกเลิกสัญญาฉบับนี้? ทำกลับคืนไม่ได้', {
                    title: 'ยืนยันการยกเลิกสัญญา',
                    confirmText: 'ยกเลิกสัญญา',
                    danger: true
                }).then(function (ok) {
                    if (!ok) { return; }
                    var btn = document.getElementById('ctTerminateBtn');
                    var lbl = document.getElementById('ctTerminateLabel');
                    btn.disabled = true;
                    lbl.textContent = 'กำลังยกเลิก...';
                    tForm.submit();
                });
            });
        }
    })();
    </script>

    <?php endif; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
