<?php
// public/pm/contract/inspection.php — ตรวจรับพัสดุ
$pageTitle = 'ตรวจรับพัสดุ';
require __DIR__ . '/../../../src/init.php';

require_once __DIR__ . '/../../../src/modules/contract/inspections.php';
require_once __DIR__ . '/../../../src/modules/contract/inspections_finalize.php';
require_once __DIR__ . '/../../../src/modules/contract/contracts.php';
require_once __DIR__ . '/../../../src/modules/procurement/committees.php';
require_once __DIR__ . '/../../../src/modules/inventory/materials.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function inspStatusMeta(string $status): array
{
    static $map = [
        'draft'     => ['label' => 'ร่าง — ยังเพิ่มรายการได้', 'short' => 'ร่าง',    'class' => 'fl-tone-warn', 'icon' => 'fa-pen'],
        'finalized' => ['label' => 'ปิดการตรวจรับแล้ว',       'short' => 'ปิดแล้ว', 'class' => 'fl-tone-ok',   'icon' => 'fa-lock'],
    ];
    return $map[$status] ?? ['label' => $status, 'short' => $status, 'class' => 'fl-tone-info', 'icon' => 'fa-circle-question'];
}

function inspResultMeta(string $result): array
{
    static $map = [
        'ผ่าน'    => ['label' => 'ผ่าน',    'class' => 'fl-tone-ok',  'icon' => 'fa-circle-check'],
        'ไม่ผ่าน' => ['label' => 'ไม่ผ่าน', 'class' => 'fl-tone-bad', 'icon' => 'fa-circle-xmark'],
    ];
    return $map[$result] ?? ['label' => $result, 'class' => 'fl-tone-info', 'icon' => 'fa-circle-question'];
}

$userId    = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$canManage = can('contract.inspection.perform');

$inspectionId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$canManage) {
    $allowedAsMember = false;
    if ($userId !== null && $userId > 0) {
        $checkId = $inspectionId > 0
            ? $inspectionId
            : (($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'signoff')
                ? (int)($_POST['inspection_id'] ?? 0)
                : 0);
        if ($checkId > 0) {
            $allowedAsMember = isInspectionCommitteeMember($checkId, $userId);
        } else {
            $allowedAsMember = userHasAssignedInspections($userId);
        }
    }
    if (!$allowedAsMember) {
        $_SESSION['error'] = 'คุณไม่มีสิทธิ์ดำเนินการนี้';
        header('Location: ' . homeUrl());
        exit;
    }
}

$error = null;

// ---------------------------------------------------------------------------
// รับ POST ทั้งสี่ชนิด (สร้างใบตรวจรับใหม่ / เพิ่มรายการ / ลงนามกรรมการ / ปิดการตรวจรับ)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if ($action !== 'create') {
            $inspectionId = (int)($_POST['inspection_id'] ?? 0);
        }
    } elseif ($action === 'create') {
        requirePermission('contract.inspection.perform');
        try {
            $header = [
                'committee_id'     => (int)($_POST['committee_id'] ?? 0),
                'contract_id'      => (isset($_POST['contract_id']) && $_POST['contract_id'] !== '')
                    ? (int)$_POST['contract_id'] : null,
                'inspection_date'  => $_POST['inspection_date'] ?? '',
                'delivery_note_no' => $_POST['delivery_note_no'] ?? null,
                'invoice_no'       => $_POST['invoice_no'] ?? null,
            ];

            $newId = createInspection($header, $userId);

            $_SESSION['insp_flash'] = 'สร้างร่างใบตรวจรับพัสดุเรียบร้อยแล้ว สามารถเพิ่มรายการตรวจรับได้ทันที';
            header('Location: ' . publicUrl('pm/contract/inspection?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            error_log('inspection.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('inspection.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'add_item') {
        requirePermission('contract.inspection.perform');
        $inspectionId = (int)($_POST['inspection_id'] ?? 0);
        try {
            $item = [
                'target_type'       => $_POST['target_type'] ?? '',
                'material_id'       => $_POST['material_id'] ?? null,
                'asset_name'        => $_POST['asset_name'] ?? null,
                'asset_category_id' => $_POST['asset_category_id'] ?? null,
                'qty'               => $_POST['qty'] ?? null,
                'unit_cost'         => $_POST['unit_cost'] ?? null,
                'note'              => $_POST['note'] ?? null,
            ];
            addInspectionItem($inspectionId, $item, $userId);

            $_SESSION['insp_flash'] = 'เพิ่มรายการตรวจรับเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/contract/inspection?id=' . $inspectionId));
            exit;
        } catch (PDOException $e) {
            error_log('inspection.php (add_item): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('inspection.php (add_item): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'signoff') {
        $inspectionId = (int)($_POST['inspection_id'] ?? 0);
        if (!$canManage && ($userId === null || !isInspectionCommitteeMember($inspectionId, $userId))) {
            requirePermission('contract.inspection.perform');
        }
        $decision     = (string)($_POST['decision'] ?? '');
        $noteRaw      = trim((string)($_POST['note'] ?? ''));
        $note         = ($noteRaw !== '') ? $noteRaw : null;
        try {
            if ($userId === null) {
                throw new InvalidArgumentException('ต้องเข้าสู่ระบบก่อนจึงจะลงนามได้');
            }
            recordInspectionSignoff($inspectionId, $userId, $decision, $note);

            $_SESSION['insp_flash'] = 'บันทึกการลงนามกรรมการเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/contract/inspection?id=' . $inspectionId));
            exit;
        } catch (PDOException $e) {
            error_log('inspection.php (signoff): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('inspection.php (signoff): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'finalize') {
        requirePermission('contract.inspection.perform');
        $inspectionId = (int)($_POST['inspection_id'] ?? 0);
        try {
            finalizeInspection($inspectionId, $userId);

            $_SESSION['insp_flash'] = 'ปิดการตรวจรับพัสดุและออกเลขที่เอกสารเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/contract/inspection?id=' . $inspectionId));
            exit;
        } catch (PDOException $e) {
            error_log('inspection.php (finalize): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('inspection.php (finalize): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$inspection          = null;
$loadError           = null;
$rows                = [];
$activeCommittees    = [];
$activeContracts     = [];
$committeeTypeById   = [];
$activeMaterials     = [];
$assetCategories     = [];
$myCommitteeMemberId = false;
$alreadySigned       = false;
$canSignoff          = false;
$statusFilter        = (string)($_GET['status'] ?? '');

if ($inspectionId <= 0) {
    try {
        $listFilter = [];
        if ($statusFilter === 'draft' || $statusFilter === 'finalized') {
            $listFilter['status'] = $statusFilter;
        }
        $rows = $canManage
            ? inspectionList($listFilter)
            : inspectionListForMember((int)$userId, $listFilter);

        if ($canManage) {
            $activeCommittees = committeeList(['status' => 'active']);
            $activeContracts  = contractList(['status' => 'active']);
        }

        foreach (committeeList() as $c) {
            $committeeTypeById[(int)$c['id']] = (string)$c['committee_type'];
        }
    } catch (PDOException $e) {
        error_log('inspection.php (load list): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} else {
    try {
        $inspection = inspectionGet($inspectionId);
    } catch (PDOException $e) {
        error_log('inspection.php (load detail): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดใบตรวจรับนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $inspection === null) {
        http_response_code(404);
    }

    if ($loadError === null && $inspection !== null) {
        if ($inspection['status'] === 'draft' && $canManage) {
            try {
                $activeMaterials = materialList(['is_active' => 1]);
                $assetCategories = masterList('asset_categories', true);
            } catch (PDOException $e) {
                error_log('inspection.php (load draft aux): ' . $e->getMessage());
                $loadError = 'ไม่สามารถโหลดข้อมูลประกอบฟอร์มได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
            }
        }

        if ($userId !== null) {
            try {
                $memberStmt = $pdo->prepare(
                    "SELECT id FROM `committee_members` WHERE committee_id = ? AND user_id = ?"
                );
                $memberStmt->execute([$inspection['committee_id'], $userId]);
                $myCommitteeMemberId = $memberStmt->fetchColumn();
            } catch (PDOException $e) {
                error_log('inspection.php (load committee membership): ' . $e->getMessage());
                $myCommitteeMemberId = false;
            }

            if ($myCommitteeMemberId !== false) {
                foreach ($inspection['signoffs'] as $s) {
                    if ((int)$s['committee_member_id'] === (int)$myCommitteeMemberId) {
                        $alreadySigned = true;
                        break;
                    }
                }
            }
        }

        $canSignoff = ($inspection['status'] === 'draft')
            && $myCommitteeMemberId !== false
            && !$alreadySigned;
    }
}

$flashSuccess = $_SESSION['insp_flash'] ?? null;
unset($_SESSION['insp_flash']);

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .pm-details-summary { cursor: pointer; list-style: none; }
    .pm-details-summary::-webkit-details-marker { display: none; }
    .pm-details-summary::marker { content: ""; }
    .pm-details-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .pm-details-summary .pm-details-chevron { transform: rotate(180deg); }
    .insp-row-draft td:first-child     { border-left: 3px solid var(--status-warn); }
    .insp-row-finalized td:first-child { border-left: 3px solid var(--status-ok); }
</style>

<?php if ($inspectionId <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: รายการใบตรวจรับทั้งหมด + ฟอร์มสร้างใบใหม่
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ตรวจรับพัสดุ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ตรวจรับพัสดุ</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">ใบตรวจรับทุกฉบับ — สร้างร่าง เพิ่มรายการและให้กรรมการลงนามจนครบองค์ประชุม แล้วปิดการตรวจรับเพื่อลงทะเบียนครุภัณฑ์/รับวัสดุเข้าคลังอัตโนมัติ</p>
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
            <form method="GET" action="<?php echo h(publicUrl('pm/contract/inspection')); ?>"
                  class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                <div class="fl-field">
                    <label for="fltStatus" class="cc-label">สถานะ</label>
                    <select id="fltStatus" name="status" class="cc-select">
                        <option value="" <?php echo $statusFilter === '' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <option value="draft" <?php echo $statusFilter === 'draft' ? 'selected' : ''; ?>>ร่าง</option>
                        <option value="finalized" <?php echo $statusFilter === 'finalized' ? 'selected' : ''; ?>>ปิดการตรวจรับแล้ว</option>
                    </select>
                </div>
                <div class="flex items-center gap-2 sm:col-span-2">
                    <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-magnifying-glass"></i> ค้นหา</button>
                    <a href="<?php echo h(publicUrl('pm/contract/inspection')); ?>" class="cc-btn cc-btn-ghost"><i class="fa-solid fa-rotate-left"></i> ล้างตัวกรอง</a>
                </div>
            </form>
        </div>
    </section>

    <?php if ($canManage): ?>
    <!-- ============= ฟอร์มสร้างใบตรวจรับใหม่ ============= -->
    <details id="inspFormDetails" class="fl-box" <?php echo $error !== null ? 'open' : ''; ?>>
        <summary class="fl-box-head pm-details-summary">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-plus fl-t-brand"></i>
                <div>
                    <h3 class="text-base font-bold fl-t-strong">สร้างใบตรวจรับใหม่</h3>
                    <p class="text-xs fl-t-sub pm-th">ยังไม่จ่ายเลขที่เอกสารตอนนี้ — จ่ายเลขที่ตอนปิดการตรวจรับเท่านั้น (ทั้งกรณีผ่านและไม่ผ่าน)</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down pm-details-chevron" aria-hidden="true"></i>
        </summary>

        <?php if (empty($activeCommittees)): ?>
        <div class="fl-empty">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <p class="pm-th">ยังไม่มีคณะกรรมการที่ยังดำเนินการอยู่ — ต้องมีคณะกรรมการสถานะ "ดำเนินการอยู่" อย่างน้อยหนึ่งชุดก่อนจึงจะสร้างใบตรวจรับได้</p>
        </div>
        <?php else: ?>
        <?php
            $isCreateErr = ($error !== null && ($_POST['action'] ?? '') === 'create');
            $oldCmtId    = $isCreateErr ? (string)($_POST['committee_id'] ?? '') : '';
            $oldCtId     = $isCreateErr ? (string)($_POST['contract_id'] ?? '') : '';
            $oldInspDt   = $isCreateErr ? (string)($_POST['inspection_date'] ?? date('Y-m-d')) : date('Y-m-d');
            $oldDnNo     = $isCreateErr ? (string)($_POST['delivery_note_no'] ?? '') : '';
            $oldInvNo    = $isCreateErr ? (string)($_POST['invoice_no'] ?? '') : '';
        ?>
        <form method="POST" id="inspForm" action="<?php echo h(publicUrl('pm/contract/inspection')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="fl-field sm:col-span-2">
                    <label for="f_committee_id" class="cc-label">คณะกรรมการตรวจรับ <span style="color:var(--danger-bg);">*</span></label>
                    <select id="f_committee_id" name="committee_id" required class="cc-select">
                        <option value="">— เลือกคณะกรรมการ —</option>
                        <?php foreach ($activeCommittees as $c): ?>
                        <option value="<?php echo (int)$c['id']; ?>" <?php echo $oldCmtId === (string)(int)$c['id'] ? 'selected' : ''; ?>>
                            <?php echo h($c['doc_no'] . ' — ' . $c['committee_type']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field sm:col-span-2">
                    <label for="f_contract_id" class="cc-label">สัญญาที่เกี่ยวข้อง (ถ้ามี)</label>
                    <select id="f_contract_id" name="contract_id" class="cc-select">
                        <option value="">— ไม่ผูกกับสัญญา —</option>
                        <?php foreach ($activeContracts as $c): ?>
                        <option value="<?php echo (int)$c['id']; ?>" <?php echo $oldCtId === (string)(int)$c['id'] ? 'selected' : ''; ?>>
                            <?php echo h($c['doc_no'] . ' — ' . mb_strimwidth((string)$c['title'], 0, 50, '…')); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_inspection_date" class="cc-label">วันที่ตรวจรับ <span style="color:var(--danger-bg);">*</span></label>
                    <input type="date" id="f_inspection_date" name="inspection_date" class="cc-input pm-num" required
                           value="<?php echo h($oldInspDt); ?>">
                </div>
                <div class="fl-field">
                    <label for="f_delivery_note_no" class="cc-label">เลขที่ใบส่งของ</label>
                    <input type="text" id="f_delivery_note_no" name="delivery_note_no" maxlength="100" value="<?php echo h($oldDnNo); ?>" placeholder="ไม่บังคับ" class="cc-input pm-th">
                </div>
                <div class="fl-field">
                    <label for="f_invoice_no" class="cc-label">เลขที่ใบแจ้งหนี้/ใบกำกับภาษี</label>
                    <input type="text" id="f_invoice_no" name="invoice_no" maxlength="100" value="<?php echo h($oldInvNo); ?>" placeholder="ไม่บังคับ" class="cc-input pm-th">
                </div>
            </div>

            <div class="fl-flash fl-flash-info" style="margin-bottom: 0;">
                <i class="fa-solid fa-circle-info"></i>
                <span class="pm-th">สร้างแล้วจะพาไปหน้ารายละเอียดทันทีเพื่อเริ่มเพิ่มรายการ — เพิ่มรายการและให้กรรมการลงนามได้เรื่อย ๆ จนกว่าจะปิดการตรวจรับ</span>
            </div>

            <div>
                <button type="submit" id="inspSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-clipboard-check"></i>
                    <span id="inspSubmitLabel">สร้างใบตรวจรับ</span>
                </button>
            </div>
        </form>
        <?php endif; ?>
    </details>
    <?php endif; ?>

    <!-- ============= ตารางรายการใบตรวจรับ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-clipboard-check fl-t-brand"></i> รายการใบตรวจรับ (<?php echo count($rows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[860px]">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร</th>
                        <th>คณะกรรมการ</th>
                        <th>วันที่ตรวจรับ</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-center">ผล</th>
                        <th class="text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="6">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ไม่พบใบตรวจรับ</b>
                            <p class="pm-th">ไม่พบใบตรวจรับตามเงื่อนไขที่กำหนด</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($rows as $row):
                        $sMeta  = inspStatusMeta((string)$row['status']);
                        $rowCls = $row['status'] === 'draft' ? 'insp-row-draft' : 'insp-row-finalized';
                        $cName  = $committeeTypeById[(int)$row['committee_id']] ?? ('#' . (int)$row['committee_id']);
                    ?>
                    <tr class="<?php echo $rowCls; ?>">
                        <td class="font-semibold fl-t-strong pm-num">
                            <?php echo $row['doc_no'] !== null ? h($row['doc_no']) : '<span class="fl-t-sub font-normal">— ยังไม่จ่ายเลข —</span>'; ?>
                        </td>
                        <td class="pm-th"><?php echo h($cName); ?></td>
                        <td class="pm-num"><?php echo h(thaiDate($row['inspection_date'], false)); ?></td>
                        <td class="text-center">
                            <span class="fl-status <?php echo h($sMeta['class']); ?>">
                                <i class="fa-solid <?php echo h($sMeta['icon']); ?>"></i> <?php echo h($sMeta['short']); ?>
                            </span>
                        </td>
                        <td class="text-center">
                            <?php if ($row['result'] === 'pending'): ?>
                                <span class="fl-t-sub text-xs pm-th">ยังไม่ตัดสิน</span>
                            <?php else:
                                $rMeta = inspResultMeta((string)$row['result']);
                            ?>
                                <span class="fl-status <?php echo h($rMeta['class']); ?>">
                                    <i class="fa-solid <?php echo h($rMeta['icon']); ?>"></i> <?php echo h($rMeta['label']); ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo h(publicUrl('pm/contract/inspection?id=' . (int)$row['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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
var inspForm = document.getElementById('inspForm');
if (inspForm) {
    inspForm.addEventListener('submit', function () {
        var btn = document.getElementById('inspSubmitBtn');
        var label = document.getElementById('inspSubmitLabel');
        btn.disabled = true;
        label.textContent = 'กำลังสร้าง...';
    });
}
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: รายละเอียดใบตรวจรับฉบับเดียว
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ตรวจรับพัสดุ', 'href' => publicUrl('pm/contract/inspection')],
        ['label' => $inspection !== null ? ($inspection['doc_no'] ?? ('ร่าง #' . (int)$inspection['id'])) : 'รายละเอียดใบตรวจรับ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดใบตรวจรับ</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">หัวเอกสาร รายการ และการลงนามของคณะกรรมการทั้งหมดของฉบับนี้</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/contract/inspection')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับไปรายการใบตรวจรับ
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
    <?php elseif ($inspection === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบใบตรวจรับนี้</b>
                <p class="pm-th">ไม่พบใบตรวจรับนี้ หรือถูกลบไปแล้ว</p>
                <a href="<?php echo h(publicUrl('pm/contract/inspection')); ?>" class="cc-btn cc-btn-ghost mt-2">
                    <i class="fa-solid fa-arrow-left"></i> กลับไปรายการใบตรวจรับ
                </a>
            </div>
        </section>
    <?php else:
        $isDraft = $inspection['status'] === 'draft';
        $sMeta   = inspStatusMeta((string)$inspection['status']);
        $quorum  = $inspection['quorum'];
    ?>

    <!-- ============= ข้อมูลหัวเอกสาร ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <span class="text-lg font-bold fl-t-strong pm-num">
                <?php echo $inspection['doc_no'] !== null ? h($inspection['doc_no']) : '<span class="fl-t-sub font-normal pm-th">— ยังไม่จ่ายเลขที่เอกสาร —</span>'; ?>
            </span>
            <div class="flex items-center gap-2 flex-wrap">
                <span class="fl-status <?php echo h($sMeta['class']); ?>">
                    <i class="fa-solid <?php echo h($sMeta['icon']); ?>"></i> <?php echo h($sMeta['label']); ?>
                </span>
                <?php if ($inspection['result'] !== 'pending'):
                    $rMeta = inspResultMeta((string)$inspection['result']);
                ?>
                <span class="fl-status <?php echo h($rMeta['class']); ?>">
                    <i class="fa-solid <?php echo h($rMeta['icon']); ?>"></i> ผลตรวจรับ: <?php echo h($rMeta['label']); ?>
                </span>
                <?php endif; ?>
            </div>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <div>
                    <dt>วันที่ตรวจรับ</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($inspection['inspection_date'], false)); ?></dd>
                </div>
                <?php if (!$isDraft): ?>
                <div>
                    <dt>วันที่ปิดการตรวจรับ</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($inspection['finalized_at'], true)); ?></dd>
                </div>
                <?php endif; ?>
                <div>
                    <dt>คณะกรรมการตรวจรับ</dt>
                    <dd class="pm-th">
                        <?php if (!empty($inspection['committee_id'])): ?>
                            <a href="<?php echo h(publicUrl('pm/procurement/committee?id=' . (int)$inspection['committee_id'])); ?>" class="fl-t-brand hover:underline">
                                <?php echo h(($inspection['committee_doc_no'] ?? '') . ' — ' . ($inspection['committee_type'] ?? '-')); ?> <i class="fa-solid fa-arrow-up-right-from-square text-xs"></i>
                            </a>
                        <?php else: ?>
                            <?php echo h(($inspection['committee_doc_no'] ?? '') . ' — ' . ($inspection['committee_type'] ?? '-')); ?>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>สัญญาที่เกี่ยวข้อง</dt>
                    <dd class="pm-num">
                        <?php if (!empty($inspection['contract_id']) && !empty($inspection['contract_doc_no'])): ?>
                            <a href="<?php echo h(publicUrl('pm/contract/contract?id=' . (int)$inspection['contract_id'])); ?>" class="fl-t-brand hover:underline">
                                <?php echo h($inspection['contract_doc_no']); ?> <i class="fa-solid fa-arrow-up-right-from-square text-xs"></i>
                            </a>
                        <?php else: ?>
                            <?php echo h($inspection['contract_doc_no'] ?? '— ไม่ผูกกับสัญญา —'); ?>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>เลขที่ใบส่งของ</dt>
                    <dd class="pm-th"><?php echo h($inspection['delivery_note_no'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>เลขที่ใบแจ้งหนี้/ใบกำกับภาษี</dt>
                    <dd class="pm-th"><?php echo h($inspection['invoice_no'] ?? '-'); ?></dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= แถบสรุปองค์ประชุม ============= -->
    <div class="fl-toned <?php echo $quorum['complete'] ? 'fl-tone-ok' : 'fl-tone-warn'; ?> rounded-xl px-4 py-3 text-sm font-medium flex items-center gap-2.5">
        <i class="fa-solid <?php echo $quorum['complete'] ? 'fa-circle-check' : 'fa-users'; ?>"></i>
        <span class="pm-th">กรรมการลงนามแล้ว <strong class="pm-num"><?php echo (int)$quorum['signed']; ?>/<?php echo (int)$quorum['total_members']; ?></strong> คน
        <?php if ($quorum['complete']): ?>
            — ครบองค์ประชุมแล้ว
        <?php else: ?>
            — ยังไม่ครบองค์ประชุม
        <?php endif; ?>
        </span>
    </div>

    <!-- ============= ตารางรายการ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-boxes-stacked fl-t-brand"></i> รายการตรวจรับ (<?php echo count($inspection['items']); ?> รายการ)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[820px]">
                <thead>
                    <tr>
                        <th style="width:4rem;">ที่</th>
                        <th>รายการ</th>
                        <th class="pm-num-r">จำนวน</th>
                        <th class="pm-num-r">ราคาต่อหน่วย</th>
                        <th>หมายเหตุ</th>
                        <th>การลงทะเบียน</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($inspection['items'])): ?>
                    <tr><td colspan="6">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <p class="pm-th">ยังไม่มีรายการในใบตรวจรับนี้</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($inspection['items'] as $it):
                        if ($it['target_type'] === 'material') {
                            $desc = h($it['material_code'] . ' — ' . $it['material_name']);
                        } else {
                            $desc = h($it['asset_name'] . ' (' . ($it['asset_category_name'] ?? '-') . ')');
                        }
                    ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num"><?php echo (int)$it['item_no']; ?></td>
                        <td class="pm-th"><?php echo $desc; ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($it['qty'])); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$it['unit_cost'], 4); ?></td>
                        <td class="pm-th"><?php echo h($it['note'] ?? '-'); ?></td>
                        <td class="pm-th">
                            <?php if ($it['registered_at'] !== null): ?>
                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-check"></i> ลงทะเบียนแล้ว (รหัส <?php echo (int)$it['target_id']; ?>)</span>
                            <?php else: ?>
                                <span class="fl-t-sub text-xs">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ============= ตารางลงนามกรรมการ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-signature fl-t-brand"></i> การลงนามของคณะกรรมการ (<?php echo count($inspection['signoffs']); ?> คน)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[700px]">
                <thead>
                    <tr>
                        <th>ชื่อกรรมการ</th>
                        <th>ตำแหน่งในคณะกรรมการ</th>
                        <th class="text-center">ผลการพิจารณา</th>
                        <th>หมายเหตุ</th>
                        <th>วันที่ลงนาม</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($inspection['signoffs'])): ?>
                    <tr><td colspan="5">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <p class="pm-th">ยังไม่มีกรรมการลงนาม</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($inspection['signoffs'] as $s): ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-th"><?php echo h($s['fullname'] ?? $s['username']); ?></td>
                        <td class="pm-th"><?php echo h($s['role_in_committee']); ?></td>
                        <td class="text-center">
                            <?php if ($s['decision'] === 'accept'): ?>
                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-check"></i> รับ</span>
                            <?php else: ?>
                                <span class="fl-status fl-tone-bad"><i class="fa-solid fa-xmark"></i> ไม่รับ</span>
                            <?php endif; ?>
                        </td>
                        <td class="pm-th"><?php echo h($s['note'] ?? '-'); ?></td>
                        <td class="pm-num"><?php echo h(thaiDate($s['signed_at'], true)); ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php if ($isDraft): ?>
    <?php if ($canManage): ?>
    <!-- ============= ฟอร์มเพิ่มรายการ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <h3><i class="fa-solid fa-plus fl-t-brand"></i> เพิ่มรายการตรวจรับ</h3>
                <p class="text-xs fl-t-sub mt-0.5 pm-th">ลำดับที่ (item_no) กำหนดให้อัตโนมัติเรียงจาก 1 — เลือกประเภทรายการก่อนกรอกรายละเอียด</p>
            </div>
        </div>

        <?php if (empty($activeMaterials) && empty($assetCategories)): ?>
        <div class="fl-empty">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <p class="pm-th">ยังไม่มีวัสดุที่ใช้งานอยู่และยังไม่มีหมวดครุภัณฑ์ในระบบ — ต้องมีอย่างน้อยหนึ่งอย่างก่อนจึงจะเพิ่มรายการได้</p>
        </div>
        <?php else: ?>
        <?php
            $isItemErr     = ($error !== null && ($_POST['action'] ?? '') === 'add_item');
            $oldTargetType = $isItemErr ? (string)($_POST['target_type'] ?? 'material') : 'material';
            $oldMatId      = $isItemErr ? (string)($_POST['material_id'] ?? '') : '';
            $oldAssetName  = $isItemErr ? (string)($_POST['asset_name'] ?? '') : '';
            $oldAssetCatId = $isItemErr ? (string)($_POST['asset_category_id'] ?? '') : '';
            $oldItemQty    = $isItemErr ? (string)($_POST['qty'] ?? '') : '';
            $oldUnitCost   = $isItemErr ? (string)($_POST['unit_cost'] ?? '') : '';
            $oldItemNote   = $isItemErr ? (string)($_POST['note'] ?? '') : '';
        ?>
        <form method="POST" id="inspItemForm" action="<?php echo h(publicUrl('pm/contract/inspection')); ?>" class="fl-box-body space-y-4">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="add_item">
            <input type="hidden" name="inspection_id" value="<?php echo (int)$inspection['id']; ?>">

            <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
                <div class="fl-field sm:col-span-4">
                    <label for="i_target_type" class="cc-label">ประเภทรายการ <span style="color:var(--danger-bg);">*</span></label>
                    <select id="i_target_type" name="target_type" required onchange="inspToggleTargetType()" class="cc-select">
                        <option value="material" <?php echo $oldTargetType !== 'asset' ? 'selected' : ''; ?>>วัสดุ (รับเข้าคลัง)</option>
                        <option value="asset" <?php echo $oldTargetType === 'asset' ? 'selected' : ''; ?>>ครุภัณฑ์ (ลงทะเบียนใหม่)</option>
                    </select>
                </div>

                <div class="fl-field sm:col-span-4" id="inspMaterialField">
                    <label for="i_material_id" class="cc-label">วัสดุ <span style="color:var(--danger-bg);">*</span></label>
                    <select id="i_material_id" name="material_id" class="cc-select">
                        <option value="">— เลือกวัสดุ —</option>
                        <?php foreach ($activeMaterials as $m): ?>
                        <option value="<?php echo (int)$m['id']; ?>" <?php echo $oldMatId === (string)(int)$m['id'] ? 'selected' : ''; ?>><?php echo h($m['code'] . ' — ' . $m['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="fl-field sm:col-span-2" id="inspAssetNameField" style="display:none;">
                    <label for="i_asset_name" class="cc-label">ชื่อครุภัณฑ์ <span style="color:var(--danger-bg);">*</span></label>
                    <input type="text" id="i_asset_name" name="asset_name" maxlength="255" value="<?php echo h($oldAssetName); ?>" class="cc-input pm-th" placeholder="เช่น เครื่องคอมพิวเตอร์ All-in-one">
                </div>
                <div class="fl-field sm:col-span-2" id="inspAssetCategoryField" style="display:none;">
                    <label for="i_asset_category_id" class="cc-label">หมวดครุภัณฑ์ <span style="color:var(--danger-bg);">*</span></label>
                    <select id="i_asset_category_id" name="asset_category_id" class="cc-select">
                        <option value="">— เลือกหมวดครุภัณฑ์ —</option>
                        <?php foreach ($assetCategories as $ac): ?>
                        <option value="<?php echo (int)$ac['id']; ?>" <?php echo $oldAssetCatId === (string)(int)$ac['id'] ? 'selected' : ''; ?>><?php echo h($ac['name_th']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="fl-field">
                    <label for="i_qty" class="cc-label">จำนวน <span style="color:var(--danger-bg);">*</span></label>
                    <input type="number" id="i_qty" name="qty" min="0.001" step="0.001" required value="<?php echo h($oldItemQty); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label for="i_unit_cost" class="cc-label">ราคาต่อหน่วย (บาท) <span style="color:var(--danger-bg);">*</span></label>
                    <input type="number" id="i_unit_cost" name="unit_cost" min="0" step="0.0001" required value="<?php echo h($oldUnitCost); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field sm:col-span-2">
                    <label for="i_note" class="cc-label">หมายเหตุ (ถ้ามี)</label>
                    <input type="text" id="i_note" name="note" maxlength="500" value="<?php echo h($oldItemNote); ?>" class="cc-input pm-th">
                </div>
            </div>

            <div>
                <button type="submit" id="inspItemSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-plus"></i>
                    <span id="inspItemSubmitLabel">เพิ่มรายการนี้</span>
                </button>
            </div>
        </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canSignoff): ?>
    <!-- ============= ฟอร์มลงนามกรรมการ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <h3><i class="fa-solid fa-pen-nib fl-t-brand"></i> ลงนามในฐานะกรรมการ</h3>
                <p class="text-xs fl-t-sub mt-0.5 pm-th">พิจารณารายการทั้งหมดด้านบนแล้วลงนามรับหรือไม่รับการตรวจรับครั้งนี้</p>
            </div>
        </div>
        <form method="POST" id="inspSignoffForm" action="<?php echo h(publicUrl('pm/contract/inspection')); ?>" class="fl-box-body space-y-4">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="signoff">
            <input type="hidden" name="inspection_id" value="<?php echo (int)$inspection['id']; ?>">
            <?php $oldSignNote = ($error !== null && ($_POST['action'] ?? '') === 'signoff') ? (string)($_POST['note'] ?? '') : ''; ?>
            <div class="fl-field">
                <label for="f_signoff_note" class="cc-label">ความเห็นประกอบการพิจารณา (ไม่บังคับ — แนะนำให้กรอกกรณีไม่รับ)</label>
                <textarea id="f_signoff_note" name="note" rows="2" maxlength="500" class="cc-textarea pm-th"
                          placeholder="เช่น เหตุผลที่ไม่รับ หรือหมายเหตุเพิ่มเติม"><?php echo h($oldSignNote); ?></textarea>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" name="decision" value="accept" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-check"></i> ลงนามรับ
                </button>
                <button type="submit" name="decision" value="reject" class="cc-btn cc-btn-danger">
                    <i class="fa-solid fa-xmark"></i> ลงนามไม่รับ
                </button>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($quorum['complete'] && $canManage): ?>
    <!-- ============= ปิดการตรวจรับ ============= -->
    <section class="fl-box">
        <div class="fl-box-body flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <p class="text-sm font-bold fl-t-strong">ปิดการตรวจรับ</p>
                <p class="text-xs fl-t-sub mt-1 pm-th">
                    กรรมการลงนามครบองค์ประชุมแล้ว — ปิดการตรวจรับแล้วแก้ไข/เพิ่มรายการเพิ่มไม่ได้อีก ระบบจะจ่ายเลขที่เอกสารให้ทันที
                    ถ้าผลตรวจรับคือ "ผ่าน" ระบบจะลงทะเบียนครุภัณฑ์และรับวัสดุเข้าคลังตามรายการที่ระบุไว้ทั้งหมดทันทีในขั้นตอนเดียวกัน
                </p>
            </div>
            <form method="POST" id="inspFinalizeForm" action="<?php echo h(publicUrl('pm/contract/inspection')); ?>">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="finalize">
                <input type="hidden" name="inspection_id" value="<?php echo (int)$inspection['id']; ?>">
                <button type="submit" id="inspFinalizeBtn" class="cc-btn cc-btn-danger" <?php echo empty($inspection['items']) ? 'disabled title="ต้องมีรายการตรวจรับอย่างน้อยหนึ่งรายการก่อนปิดการตรวจรับ"' : ''; ?>>
                    <i class="fa-solid fa-lock"></i>
                    <span id="inspFinalizeLabel">ปิดการตรวจรับ</span>
                </button>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <?php endif; ?>

    <?php endif; ?>
</div>
<script>
function inspToggleTargetType() {
    var typeSel = document.getElementById('i_target_type');
    if (!typeSel) { return; }
    var isAsset = typeSel.value === 'asset';

    var materialField = document.getElementById('inspMaterialField');
    var assetNameField = document.getElementById('inspAssetNameField');
    var assetCategoryField = document.getElementById('inspAssetCategoryField');
    var materialSelect = document.getElementById('i_material_id');
    var assetNameInput = document.getElementById('i_asset_name');
    var assetCategorySelect = document.getElementById('i_asset_category_id');
    var qtyInput = document.getElementById('i_qty');

    if (materialField) { materialField.style.display = isAsset ? 'none' : ''; }
    if (assetNameField) { assetNameField.style.display = isAsset ? '' : 'none'; }
    if (assetCategoryField) { assetCategoryField.style.display = isAsset ? '' : 'none'; }

    if (materialSelect) { materialSelect.required = !isAsset; }
    if (assetNameInput) { assetNameInput.required = isAsset; }
    if (assetCategorySelect) { assetCategorySelect.required = isAsset; }
    if (qtyInput) {
        qtyInput.step = isAsset ? '1' : '0.001';
        qtyInput.min = isAsset ? '1' : '0.001';
    }
}
if (document.getElementById('i_target_type')) {
    inspToggleTargetType();
}

var inspItemForm = document.getElementById('inspItemForm');
if (inspItemForm) {
    inspItemForm.addEventListener('submit', function () {
        var btn = document.getElementById('inspItemSubmitBtn');
        var label = document.getElementById('inspItemSubmitLabel');
        btn.disabled = true;
        label.textContent = 'กำลังเพิ่ม...';
    });
}

var inspFinalizeForm = document.getElementById('inspFinalizeForm');
if (inspFinalizeForm) {
    inspFinalizeForm.addEventListener('submit', function (e) {
        e.preventDefault();
        pmConfirm('ยืนยันปิดการตรวจรับ? ระบบจะลงทะเบียนครุภัณฑ์และรับวัสดุเข้าคลังตามรายการที่ระบุไว้ทันที ย้อนกลับไม่ได้', {
            title: 'ยืนยันการปิดการตรวจรับ',
            confirmText: 'ปิดการตรวจรับ',
            danger: true
        }).then(function (ok) {
            if (!ok) { return; }
            var btn = document.getElementById('inspFinalizeBtn');
            var label = document.getElementById('inspFinalizeLabel');
            btn.disabled = true;
            label.textContent = 'กำลังปิดการตรวจรับ...';
            inspFinalizeForm.submit();
        });
    });
}
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
