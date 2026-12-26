<?php
// public/pm/procurement/request.php — รายงานขอซื้อขอจ้าง
$pageTitle = 'รายงานขอซื้อขอจ้าง';
require __DIR__ . '/../../../src/init.php';

if (!can('procurement.request.create') && !can('procurement.request.approve') && !can('procurement.plan.view')) {
    $_SESSION['error'] = 'คุณไม่มีสิทธิ์ดำเนินการนี้';
    header('Location: ' . homeUrl());
    exit;
}

$canCreateRequest = can('procurement.request.create');

require_once __DIR__ . '/../../../src/modules/procurement/requests.php';
require_once __DIR__ . '/../../../src/modules/procurement/plans.php';
require_once __DIR__ . '/../../../src/modules/procurement/vendors.php';
require_once __DIR__ . '/../../../src/modules/shared/doc_number.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function prStatusMeta(string $status): array
{
    static $map = [
        'pending'  => ['label' => 'รอพิจารณา',  'class' => 'fl-tone-info', 'icon' => 'fa-hourglass-half'],
        'approved' => ['label' => 'อนุมัติแล้ว', 'class' => 'fl-tone-ok',   'icon' => 'fa-circle-check'],
        'rejected' => ['label' => 'ไม่อนุมัติ',  'class' => 'fl-tone-bad',  'icon' => 'fa-circle-xmark'],
    ];
    return $map[$status] ?? ['label' => $status, 'class' => 'fl-tone-neutral', 'icon' => 'fa-circle-question'];
}

function prRenderItemRow(string $itemName = '', $qty = '', string $unit = '', $price = ''): void
{
    ?>
    <div class="pr-item-row grid grid-cols-1 md:grid-cols-12 gap-3 items-end pb-4 mb-4 border-b fl-bd">
        <div class="md:col-span-4 fl-field">
            <label class="cc-label">ชื่อรายการ</label>
            <input type="text" name="item_name[]" maxlength="255" required
                   value="<?php echo h((string)$itemName); ?>" class="cc-input pm-th" placeholder="เช่น เครื่องคอมพิวเตอร์สำนักงาน">
        </div>
        <div class="md:col-span-2 fl-field">
            <label class="cc-label">จำนวน</label>
            <input type="number" name="quantity[]" step="0.001" min="0.001" required
                   value="<?php echo h((string)$qty); ?>" class="cc-input pm-num pr-qty" oninput="prRecalcTotals()">
        </div>
        <div class="md:col-span-1 fl-field">
            <label class="cc-label">หน่วยนับ</label>
            <input type="text" name="unit[]" maxlength="50"
                   value="<?php echo h((string)$unit); ?>" class="cc-input pm-th" placeholder="เครื่อง">
        </div>
        <div class="md:col-span-2 fl-field">
            <label class="cc-label">ราคาต่อหน่วย (บาท)</label>
            <input type="number" name="estimated_unit_price[]" step="0.01" min="0" required
                   value="<?php echo h((string)$price); ?>" class="cc-input pm-num pr-price" oninput="prRecalcTotals()">
        </div>
        <div class="md:col-span-2 fl-field">
            <label class="cc-label">รวม (บาท)</label>
            <div class="cc-input pm-num-r flex items-center justify-end fl-bg-sunken pr-line-total" style="font-weight:600;">0.00</div>
        </div>
        <div class="md:col-span-1 flex justify-end">
            <button type="button" class="cc-btn cc-btn-danger cc-btn-sm pr-remove-btn" onclick="prRemoveRow(this)" title="ลบแถวนี้">
                <i class="fa-solid fa-trash"></i>
            </button>
        </div>
    </div>
    <?php
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id     = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$error = null;
$postedItems = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if ($action === 'decide') {
            $id = (int)($_POST['id'] ?? 0);
        }
    } elseif ($action === 'create') {
        requirePermission('procurement.request.create');
        $rawItemNames = $_POST['item_name'] ?? [];
        $rawQty       = $_POST['quantity'] ?? [];
        $rawUnit      = $_POST['unit'] ?? [];
        $rawPrice     = $_POST['estimated_unit_price'] ?? [];
        $rowCount = max(count($rawItemNames), count($rawQty), count($rawUnit), count($rawPrice));

        for ($i = 0; $i < $rowCount; $i++) {
            $itemNameRaw = trim((string)($rawItemNames[$i] ?? ''));
            $qtyRaw      = trim((string)($rawQty[$i] ?? ''));
            $unitRaw     = trim((string)($rawUnit[$i] ?? ''));
            $priceRaw    = trim((string)($rawPrice[$i] ?? ''));

            if ($itemNameRaw === '' && $qtyRaw === '' && $unitRaw === '' && $priceRaw === '') {
                continue;
            }

            $postedItems[] = [
                'item_name'             => $itemNameRaw,
                'quantity'              => $qtyRaw,
                'unit'                  => $unitRaw,
                'estimated_unit_price'  => $priceRaw,
            ];
        }

        try {
            $header = [
                'title'               => $_POST['title'] ?? '',
                'procurement_plan_id' => $_POST['procurement_plan_id'] ?? '',
                'vendor_id'           => $_POST['vendor_id'] ?? '',
                'procurement_method'  => $_POST['procurement_method'] ?? '',
                'reason'              => $_POST['reason'] ?? '',
            ];
            $newId = createProcurementRequest($header, $postedItems, $userId);

            $_SESSION['pr_flash'] = 'บันทึกรายงานขอซื้อขอจ้างเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/procurement/request?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            error_log('request.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('request.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'decide') {
        $id = (int)($_POST['id'] ?? 0);
        requirePermission('procurement.request.approve');

        $decision   = (string)($_POST['decision'] ?? '');
        $commentRaw = trim((string)($_POST['comment'] ?? ''));
        $comment    = ($commentRaw !== '') ? $commentRaw : null;

        try {
            decideProcurementRequest($id, $decision, $comment, $userId);

            $_SESSION['pr_flash'] = $decision === 'approve'
                ? 'อนุมัติรายงานขอซื้อขอจ้างเรียบร้อยแล้ว'
                : 'บันทึกผลการไม่อนุมัติรายงานขอซื้อขอจ้างเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/procurement/request?id=' . $id));
            exit;
        } catch (PDOException $e) {
            error_log('request.php (decide): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('request.php (decide): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$request         = null;
$loadError       = null;
$rows            = [];
$plans           = [];
$vendors         = [];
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
        $rows = procurementRequestList($listFilter);

        $plans   = procurementPlanList(['status' => 'approved']);
        $vendors = vendorList(['active_only' => true]);

        $fiscalYears = listFiscalYears();
    } catch (PDOException $e) {
        error_log('request.php (load list): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    foreach ($fiscalYears as $fy) {
        $fyLabelById[(int)$fy['id']] = 'พ.ศ. ' . $fy['year_be'];
    }

    try {
        $docNoPreview = peekDocNo('proc');
    } catch (Throwable $e) {
        error_log('request.php (peekDocNo): ' . $e->getMessage());
    }
} else {
    try {
        $request = procurementRequestGet($id);
    } catch (PDOException $e) {
        error_log('request.php (load detail): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดรายงานขอซื้อขอจ้างนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $request === null) {
        http_response_code(404);
    }

    if ($request !== null) {
        $canDecide = ($request['status'] === 'pending')
            && canApprove('procurement.request.approve', $request['created_by'], $userId);
    }
}

$displayItems = $postedItems;
if (!$displayItems) {
    $displayItems = [['item_name' => '', 'quantity' => '', 'unit' => '', 'estimated_unit_price' => '']];
}

ob_start();
prRenderItemRow();
$prRowTemplateHtml = ob_get_clean();

$flashSuccess = $_SESSION['pr_flash'] ?? null;
unset($_SESSION['pr_flash']);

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
     โหมดที่ 1: รายการรายงานขอซื้อขอจ้างทั้งหมด + ฟอร์มสร้างรายงานใหม่
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'รายงานขอซื้อขอจ้าง'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายงานขอซื้อขอจ้าง</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">เอกสารเสนอขอจัดซื้อ/จัดจ้างจริง — อาจอ้างอิงแผนจัดซื้อประจำปีและระบุผู้ขายที่คาดว่าจะติดต่อได้ (ทั้งสองไม่บังคับ)</p>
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
            <form method="GET" action="<?php echo h(publicUrl('pm/procurement/request')); ?>"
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
                    <a href="<?php echo h(publicUrl('pm/procurement/request')); ?>" class="cc-btn cc-btn-ghost"><i class="fa-solid fa-rotate-left"></i> ล้างตัวกรอง</a>
                </div>
            </form>
        </div>
    </section>

    <?php if ($canCreateRequest): ?>
    <!-- ============= ฟอร์มสร้างรายงานขอซื้อขอจ้างใหม่ ============= -->
    <details id="prFormDetails" class="fl-box" <?php echo $error !== null ? 'open' : ''; ?>>
        <summary class="fl-box-head pm-details-summary">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-plus fl-t-brand"></i>
                <div>
                    <h3 class="text-base font-bold fl-t-strong">สร้างรายงานขอซื้อขอจ้างใหม่</h3>
                    <p class="text-xs fl-t-sub pm-th">แผนอ้างอิงและผู้ขายไม่บังคับกรอก — ยอดรวมคำนวณจากรายการย่อยด้านล่างโดยอัตโนมัติ</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down pm-details-chevron" aria-hidden="true"></i>
        </summary>
        <form method="POST" id="prForm" action="<?php echo h(publicUrl('pm/procurement/request')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">
            <?php
                $oldPlanId   = (string)($_POST['procurement_plan_id'] ?? '');
                $oldVendorId = (string)($_POST['vendor_id'] ?? '');
                $oldMethod   = (string)($_POST['procurement_method'] ?? '');
                $oldReason   = (string)($_POST['reason'] ?? '');
            ?>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                <div class="fl-field lg:col-span-3">
                    <label for="f_title" class="cc-label">ชื่อเรื่อง</label>
                    <input type="text" id="f_title" name="title" maxlength="255" required
                           value="<?php echo h((string)($_POST['title'] ?? '')); ?>"
                           placeholder="เช่น ขอซื้อเครื่องคอมพิวเตอร์สำนักงาน 5 เครื่อง" class="cc-input pm-th">
                </div>
                <div class="fl-field">
                    <label for="f_procurement_plan_id" class="cc-label">อ้างอิงแผนจัดซื้อ</label>
                    <select id="f_procurement_plan_id" name="procurement_plan_id" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <?php foreach ($plans as $p): ?>
                        <option value="<?php echo (int)$p['id']; ?>" <?php echo $oldPlanId === (string)(int)$p['id'] ? 'selected' : ''; ?>>
                            <?php echo h($p['doc_no'] . ' — ' . mb_strimwidth($p['item_name'], 0, 40, '…')); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_vendor_id" class="cc-label">ผู้ขายที่คาดว่าจะติดต่อ</label>
                    <select id="f_vendor_id" name="vendor_id" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <?php foreach ($vendors as $v): ?>
                        <option value="<?php echo (int)$v['id']; ?>" <?php echo $oldVendorId === (string)(int)$v['id'] ? 'selected' : ''; ?>>
                            <?php echo h($v['vendor_code'] . ' — ' . $v['name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_procurement_method" class="cc-label">วิธีจัดซื้อ/จ้าง</label>
                    <input type="text" id="f_procurement_method" name="procurement_method" maxlength="100"
                           value="<?php echo h($oldMethod); ?>"
                           list="prMethodSuggestions" placeholder="เช่น วิธีเฉพาะเจาะจง" class="cc-input pm-th">
                    <datalist id="prMethodSuggestions">
                        <option value="วิธีเฉพาะเจาะจง">
                        <option value="วิธีประกาศเชิญชวนทั่วไป (e-bidding)">
                        <option value="วิธีคัดเลือก">
                    </datalist>
                </div>
                <div class="fl-field lg:col-span-3">
                    <label for="f_reason" class="cc-label">เหตุผลความจำเป็น</label>
                    <textarea id="f_reason" name="reason" rows="2" maxlength="500"
                              placeholder="เช่น เครื่องเดิมชำรุดใช้งานไม่ได้ ต้องจัดหาทดแทน" class="cc-textarea pm-th"><?php echo h($oldReason); ?></textarea>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t fl-bd">
                <h4 class="text-sm font-bold fl-t-strong flex items-center gap-2">
                    <i class="fa-solid fa-boxes-packing fl-t-brand"></i> รายการที่ขอซื้อ/จ้าง
                </h4>
                <button type="button" id="prAddRowBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-plus"></i> เพิ่มรายการ
                </button>
            </div>

            <div id="prItemsContainer">
                <?php foreach ($displayItems as $it): ?>
                    <?php prRenderItemRow($it['item_name'], $it['quantity'], $it['unit'], $it['estimated_unit_price']); ?>
                <?php endforeach; ?>
            </div>

            <div class="flex flex-wrap items-center justify-end gap-2 rounded-xl px-4 py-3 fl-bg-sunken border fl-bd">
                <span class="text-sm font-semibold fl-t-sub">ยอดรวมประมาณการทั้งสิ้น:</span>
                <span id="prGrandTotal" class="text-lg font-bold fl-t-strong pm-num">0.00</span>
                <span class="text-sm fl-t-sub">บาท</span>
            </div>

            <div class="fl-flash fl-flash-info" style="margin-bottom: 0;">
                <i class="fa-solid fa-circle-info"></i>
                <span class="pm-th">บันทึกแล้วออกเลขที่เอกสารทันที ยอดรวมคำนวณจากรายการที่ขอด้านบนเสมอ และส่งไปยังผู้มีสิทธิ์อนุมัติรายงานขอซื้อขอจ้างเพื่อพิจารณาต่อไป</span>
            </div>

            <div>
                <button type="submit" id="prSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i>
                    <span id="prSubmitLabel">บันทึกรายงาน</span>
                </button>
            </div>
        </form>
    </details>
    <?php endif; ?>

    <!-- ============= ตารางรายการรายงานขอซื้อขอจ้าง ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-file-invoice fl-t-brand"></i> รายการรายงานขอซื้อขอจ้าง (<?php echo count($rows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[820px]">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร</th>
                        <th>ชื่อเรื่อง</th>
                        <th>ปีงบประมาณ</th>
                        <th class="pm-num-r">ยอดรวมประมาณการ</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="6">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ไม่พบรายงานขอซื้อขอจ้าง</b>
                            <p class="pm-th">ไม่พบรายงานขอซื้อขอจ้างตามเงื่อนไขที่กำหนด</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($rows as $row): $meta = prStatusMeta($row['status']); ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num"><?php echo h($row['doc_no']); ?></td>
                        <td class="pm-th"><?php echo h(mb_strimwidth($row['title'], 0, 60, '…')); ?></td>
                        <td><?php echo h($fyLabelById[(int)$row['fiscal_year_id']] ?? (string)$row['fiscal_year_id']); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['total_amount'], 2); ?></td>
                        <td class="text-center">
                            <span class="fl-status <?php echo h($meta['class']); ?>">
                                <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
                            </span>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo h(publicUrl('pm/procurement/request?id=' . (int)$row['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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
var PR_ROW_TEMPLATE = JSON.parse(<?php echo json_encode(json_encode($prRowTemplateHtml, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>);

function prFormatMoney(n) {
    return n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function prUpdateRemoveButtons() {
    var container = document.getElementById('prItemsContainer');
    if (!container) { return; }
    var rows = container.querySelectorAll('.pr-item-row');
    var disable = rows.length <= 1;
    rows.forEach(function (row) {
        var btn = row.querySelector('.pr-remove-btn');
        if (btn) { btn.disabled = disable; }
    });
}

function prRecalcTotals() {
    var container = document.getElementById('prItemsContainer');
    if (!container) { return; }
    var grand = 0;
    container.querySelectorAll('.pr-item-row').forEach(function (row) {
        var qtyEl = row.querySelector('.pr-qty');
        var priceEl = row.querySelector('.pr-price');
        var totalEl = row.querySelector('.pr-line-total');
        var q = parseFloat(qtyEl ? qtyEl.value : '');
        var p = parseFloat(priceEl ? priceEl.value : '');
        var line = (!isNaN(q) && !isNaN(p) && q > 0 && p >= 0) ? (q * p) : 0;
        grand += line;
        if (totalEl) { totalEl.textContent = prFormatMoney(line); }
    });
    var grandEl = document.getElementById('prGrandTotal');
    if (grandEl) { grandEl.textContent = prFormatMoney(grand); }
}

function prRemoveRow(btn) {
    var container = document.getElementById('prItemsContainer');
    var rows = container.querySelectorAll('.pr-item-row');
    if (rows.length <= 1) { return; }
    btn.closest('.pr-item-row').remove();
    prUpdateRemoveButtons();
    prRecalcTotals();
}

var prAddRowBtn = document.getElementById('prAddRowBtn');
if (prAddRowBtn) {
    prAddRowBtn.addEventListener('click', function () {
        document.getElementById('prItemsContainer').insertAdjacentHTML('beforeend', PR_ROW_TEMPLATE);
        prUpdateRemoveButtons();
        prRecalcTotals();
    });
}

prUpdateRemoveButtons();
prRecalcTotals();

var prForm = document.getElementById('prForm');
if (prForm) {
    prForm.addEventListener('submit', function () {
        var btn = document.getElementById('prSubmitBtn');
        var label = document.getElementById('prSubmitLabel');
        btn.disabled = true;
        label.textContent = 'กำลังบันทึก...';
    });
}
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: รายละเอียดรายงานฉบับเดียว + รายการย่อย + ประวัติการพิจารณา
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'รายงานขอซื้อขอจ้าง', 'href' => publicUrl('pm/procurement/request')],
        ['label' => $request !== null ? (string)$request['doc_no'] : 'รายละเอียดรายงาน'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดรายงานขอซื้อขอจ้าง</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">ข้อมูลรายการที่ขอ ยอดรวมประมาณการ และประวัติการพิจารณา</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($request !== null && can('document.generate')): ?>
            <form method="POST" action="<?php echo h(publicUrl('pm/document/generate')); ?>" class="inline-block">
                <?php echo csrfField(); ?>
                <input type="hidden" name="template_code" value="pr_form">
                <input type="hidden" name="source_type" value="procurement_request">
                <input type="hidden" name="source_id" value="<?php echo (int)$request['id']; ?>">
                <input type="hidden" name="return_url" value="<?php echo h(publicUrl('pm/procurement/request?id=' . (int)$request['id'])); ?>">
                <button type="submit" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-print"></i> พิมพ์เอกสาร
                </button>
            </form>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/procurement/request')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับไปรายการ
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
    <?php elseif ($request === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบรายงานขอซื้อขอจ้างนี้</b>
                <p class="pm-th">ไม่พบรายงานขอซื้อขอจ้างนี้ หรือถูกลบไปแล้ว</p>
                <a href="<?php echo h(publicUrl('pm/procurement/request')); ?>" class="cc-btn cc-btn-ghost mt-2">
                    <i class="fa-solid fa-arrow-left"></i> กลับไปรายการ
                </a>
            </div>
        </section>
    <?php else:
        $meta = prStatusMeta($request['status']);
    ?>

    <!-- ============= หัวรายงาน ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <div class="text-xs fl-t-sub">รายงานขอซื้อขอจ้างเลขที่</div>
                <div class="text-lg font-bold fl-t-strong pm-num"><?php echo h($request['doc_no']); ?></div>
            </div>
            <span class="fl-status <?php echo h($meta['class']); ?>">
                <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
            </span>
        </div>
        <div class="fl-box-body space-y-4">
            <div>
                <div class="cc-label">ชื่อเรื่อง</div>
                <div class="text-base font-semibold fl-t-strong pm-th"><?php echo h($request['title']); ?></div>
            </div>
            <dl class="fl-details">
                <div>
                    <dt>ยอดรวมประมาณการ</dt>
                    <dd class="pm-num"><?php echo number_format((float)$request['total_amount'], 2); ?> บาท</dd>
                </div>
                <div>
                    <dt>อ้างอิงแผนจัดซื้อ</dt>
                    <dd class="pm-th">
                        <?php if (!empty($request['procurement_plan_id']) && !empty($request['plan_doc_no'])): ?>
                            <a href="<?php echo h(publicUrl('pm/procurement/plan?id=' . (int)$request['procurement_plan_id'])); ?>" class="fl-t-brand hover:underline pm-num">
                                <?php echo h($request['plan_doc_no']); ?> <i class="fa-solid fa-arrow-up-right-from-square text-xs"></i>
                            </a>
                        <?php else: ?>
                            <?php echo h($request['plan_doc_no'] ?? '— ไม่ระบุ —'); ?>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>ผู้ขายที่คาดว่าจะติดต่อ</dt>
                    <dd class="pm-th">
                        <?php if (!empty($request['vendor_id']) && !empty($request['vendor_name'])): ?>
                            <a href="<?php echo h(publicUrl('pm/procurement/vendor_view?id=' . (int)$request['vendor_id'])); ?>" class="fl-t-brand hover:underline">
                                <?php echo h($request['vendor_name']); ?> <i class="fa-solid fa-arrow-up-right-from-square text-xs"></i>
                            </a>
                        <?php else: ?>
                            <?php echo h($request['vendor_name'] ?? '— ไม่ระบุ —'); ?>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>วิธีจัดซื้อ/จ้าง</dt>
                    <dd class="pm-th"><?php echo h($request['procurement_method'] ?? '— ไม่ระบุ —'); ?></dd>
                </div>
                <div class="sm:col-span-2">
                    <dt>เหตุผลความจำเป็น</dt>
                    <dd class="pm-th"><?php echo h($request['reason'] ?? '— ไม่ระบุ —'); ?></dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= รายการที่ขอซื้อ/จ้าง ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-boxes-packing fl-t-brand"></i> รายการที่ขอ (<?php echo count($request['items']); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[700px]">
                <thead>
                    <tr>
                        <th>ชื่อรายการ</th>
                        <th class="pm-num-r">จำนวน</th>
                        <th>หน่วยนับ</th>
                        <th class="pm-num-r">ราคาประมาณต่อหน่วย</th>
                        <th class="pm-num-r">รวม</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($request['items'])): ?>
                    <tr><td colspan="5">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <p class="pm-th">ไม่มีรายการในรายงานนี้</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($request['items'] as $it): ?>
                    <tr>
                        <td class="pm-th"><?php echo h($it['item_name']); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($it['quantity'])); ?></td>
                        <td class="pm-th"><?php echo h($it['unit'] ?? '-'); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$it['estimated_unit_price'], 2); ?></td>
                        <td class="pm-num-r font-semibold fl-t-strong"><?php echo number_format((float)$it['estimated_total'], 2); ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
                <?php if (!empty($request['items'])): ?>
                <tfoot>
                    <tr>
                        <td colspan="4" class="text-right">ยอดรวมทั้งสิ้น</td>
                        <td class="pm-num-r"><?php echo number_format((float)$request['total_amount'], 2); ?></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </section>

    <!-- ============= ประวัติการพิจารณา ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-clock-rotate-left fl-t-brand"></i> ประวัติการพิจารณา</h3>
        </div>
        <?php if (empty($request['approvals'])): ?>
        <div class="fl-box-body text-sm fl-t-sub pm-th">ยังไม่มีการพิจารณารายงานนี้</div>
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
                    <?php foreach ($request['approvals'] as $ap): ?>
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
            <h3><i class="fa-solid fa-gavel fl-t-brand"></i> พิจารณารายงานนี้</h3>
        </div>
        <form method="POST" id="prDecideForm" action="<?php echo h(publicUrl('pm/procurement/request')); ?>" class="fl-box-body space-y-4">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="decide">
            <input type="hidden" name="id" value="<?php echo (int)$request['id']; ?>">
            <input type="hidden" name="decision" id="prDecisionInput" value="">
            <div class="fl-field">
                <label for="f_comment" class="cc-label">ความเห็นประกอบการพิจารณา (ไม่บังคับ — แนะนำให้กรอกกรณีไม่อนุมัติ)</label>
                <textarea id="f_comment" name="comment" rows="2" maxlength="1000"
                          placeholder="เช่น เหตุผลที่ไม่อนุมัติ หรือหมายเหตุเพิ่มเติม" class="cc-textarea pm-th"></textarea>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" name="decision_btn" value="approve" class="cc-btn cc-btn-primary pr-decide-btn">
                    <i class="fa-solid fa-check"></i> อนุมัติ
                </button>
                <button type="submit" name="decision_btn" value="reject" class="cc-btn cc-btn-danger pr-decide-btn">
                    <i class="fa-solid fa-xmark"></i> ไม่อนุมัติ
                </button>
            </div>
        </form>
        <script>
        (function () {
            var form = document.getElementById('prDecideForm');
            if (!form) { return; }
            var decisionInput = document.getElementById('prDecisionInput');
            var btns = form.querySelectorAll('.pr-decide-btn');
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
                    ? 'ยืนยันอนุมัติรายงานขอซื้อขอจ้างฉบับนี้?'
                    : 'ยืนยันไม่อนุมัติรายงานขอซื้อขอจ้างฉบับนี้?';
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
    <?php elseif ($request['status'] === 'pending'): ?>
    <div class="fl-flash fl-flash-info">
        <i class="fa-solid fa-circle-info"></i>
        <span class="pm-th">รายงานนี้ยังรอพิจารณาอยู่ — คุณอาจไม่มีสิทธิ์อนุมัติรายงานขอซื้อขอจ้าง หรือเป็นผู้สร้างรายงานฉบับนี้เอง (ห้ามอนุมัติหรือไม่อนุมัติรายงานที่ตนเองสร้าง)</span>
    </div>
    <?php endif; ?>

    <?php endif; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
