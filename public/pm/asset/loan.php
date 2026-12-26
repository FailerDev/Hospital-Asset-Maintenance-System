<?php
// public/pm/asset/loan.php — ระบบยืม-คืนครุภัณฑ์ คลังเครื่องมือแพทย์สำรอง และผู้ป่วยยืมกลับบ้าน Home-Ward / PCU (ยอ. — Module A2)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'ยืม-คืนครุภัณฑ์ เครื่องสำรองซ่อม และ Home-Ward (ยอ.)';
require __DIR__ . '/../../../src/init.php';

if (!can('asset.asset.view') && !can('asset.asset.manage')) {
    $_SESSION['error'] = 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้';
    header('Location: ' . homeUrl());
    exit;
}

require_once __DIR__ . '/../../../src/modules/assets/loans.php';
require_once __DIR__ . '/../../../src/modules/shared/doc_number.php';
require_once __DIR__ . '/../../../src/modules/shared/attachments.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId    = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$canManage = can('asset.asset.manage');

$prefillAssetId  = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : 0;
$prefillRepairId = isset($_GET['repair_id']) ? (int)$_GET['repair_id'] : 0;
$prefillKind     = (string)($_GET['kind'] ?? ($prefillRepairId > 0 ? 'repair_backup' : 'inter_ward'));
if (!in_array($prefillKind, ASSET_LOAN_KINDS, true)) {
    $prefillKind = 'inter_ward';
}

$loanKindMeta = [
    'inter_ward'       => ['label' => 'ยืม-คืนระหว่างหอผู้ป่วย / แผนก', 'icon' => 'fa-hospital-user',        'tone' => 'fl-tone-info'],
    'repair_backup'    => ['label' => 'เครื่องสำรองทดแทนระหว่างรอซ่อม',   'icon' => 'fa-screwdriver-wrench',    'tone' => 'fl-tone-warn'],
    'patient_homeward' => ['label' => 'ผู้ป่วยยืมกลับบ้าน (Home-Ward / PCU)', 'icon' => 'fa-hand-holding-medical', 'tone' => 'fl-tone-ok'],
];

$returnCondLabels = [
    'good'           => 'สภาพสมบูรณ์ พร้อมใช้งานต่อ',
    'needs_cleaning' => 'รับคืนแล้ว — รอทำความสะอาด/ฆ่าเชื้อก่อนปล่อยยืม',
    'damaged'        => 'ชำรุดเสียหาย (เปลี่ยนสถานะครุภัณฑ์เป็น "ชำรุด" ทันที)',
];

$error   = null;
$success = $_SESSION['pm_asset_loan_ok'] ?? null;
unset($_SESSION['pm_asset_loan_ok']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        http_response_code(400);
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } else {
        try {
            requirePermission('asset.asset.manage');

            if ($action === 'create') {
                $newLoanId = createAssetLoan([
                    'loan_kind'              => $_POST['loan_kind'] ?? 'inter_ward',
                    'asset_id'               => (int)($_POST['asset_id'] ?? 0),
                    'borrower_department_id' => !empty($_POST['borrower_department_id']) ? (int)$_POST['borrower_department_id'] : null,
                    'borrower_name'          => $_POST['borrower_name'] ?? '',
                    'borrower_phone'         => $_POST['borrower_phone'] ?? null,
                    'patient_hn'             => $_POST['patient_hn'] ?? null,
                    'patient_cid'            => $_POST['patient_cid'] ?? null,
                    'caregiver_address'      => $_POST['caregiver_address'] ?? null,
                    'linked_repair_id'       => !empty($_POST['linked_repair_id']) ? (int)$_POST['linked_repair_id'] : null,
                    'loan_date'              => $_POST['loan_date'] ?? date('Y-m-d'),
                    'due_date'               => $_POST['due_date'] ?? '',
                    'out_condition'          => $_POST['out_condition'] ?? 'พร้อมใช้งาน',
                    'note'                   => $_POST['note'] ?? null,
                ], $userId);

                if (!empty($_FILES['loan_doc']['name']) && (int)($_FILES['loan_doc']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    attachFile('asset_loan', $newLoanId, $_FILES['loan_doc'], $userId);
                }

                $_SESSION['pm_asset_loan_ok'] = 'บันทึกใบยืมครุภัณฑ์ (ยอ.) เรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/asset/loan'));
                exit;
            } elseif ($action === 'return') {
                $loanId = (int)($_POST['loan_id'] ?? 0);
                returnAssetLoan($loanId, [
                    'return_condition' => $_POST['return_condition'] ?? 'good',
                    'returned_at'      => $_POST['returned_at'] ?? date('Y-m-d'),
                    'note'             => $_POST['note'] ?? null,
                ], $userId);

                $_SESSION['pm_asset_loan_ok'] = 'บันทึกรับคืนครุภัณฑ์และตรวจสภาพหลังใช้งานเรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/asset/loan'));
                exit;
            } elseif ($action === 'cancel') {
                $loanId = (int)($_POST['loan_id'] ?? 0);
                cancelAssetLoan($loanId, $_POST['reason'] ?? 'ยกเลิกรายการยืม', $userId);

                $_SESSION['pm_asset_loan_ok'] = 'ยกเลิกใบยืมครุภัณฑ์และปลดสถานะเครื่องกลับเป็นปกติเรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/asset/loan'));
                exit;
            } else {
                http_response_code(400);
                $error = 'คำสั่งไม่ถูกต้อง';
            }
        } catch (PDOException $e) {
            error_log('pm/asset/loan.php (' . $action . '): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            http_response_code(400);
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('pm/asset/loan.php (' . $action . '): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
}

$fltTab    = (string)($_GET['filter'] ?? 'active');
$fltSearch = trim((string)($_GET['q'] ?? ''));

$listFilters = ['search' => $fltSearch !== '' ? $fltSearch : null];
if ($fltTab === 'active') {
    $listFilters['status'] = 'active';
} elseif ($fltTab === 'overdue') {
    $listFilters['overdue_only'] = true;
} elseif (in_array($fltTab, ASSET_LOAN_KINDS, true)) {
    $listFilters['loan_kind'] = $fltTab;
} elseif ($fltTab === 'returned') {
    $listFilters['status'] = 'returned';
}

$metrics     = ['active_total' => 0, 'overdue_count' => 0, 'active_inter_ward' => 0, 'active_repair_backup' => 0, 'active_homeward' => 0, 'returned_total' => 0];
$loansList   = [];
$departments = getActiveDepartments();
$assetsJs    = [];
$openRepairs = [];
$docPreview  = null;
$prefillLabel = '';
$loadError   = null;

try {
    $metrics    = assetLoanMetrics();
    $loansList  = assetLoanList(array_filter($listFilters, fn($v) => $v !== null && $v !== ''));
    $docPreview = peekDocNo('aln');

    $assetRows = $pdo->query(
        "SELECT a.id, a.asset_code, a.name, a.serial_number, a.location, d.name AS department_name
         FROM `assets` a
         LEFT JOIN `departments` d ON d.id = a.department_id
         WHERE a.deleted_at IS NULL AND a.status = 'ใช้งานได้' AND a.loan_status = 'none'
         ORDER BY a.asset_code ASC, a.id DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($assetRows as $ar) {
        $aid = (int)$ar['id'];
        $lbl = ($ar['asset_code'] ? $ar['asset_code'] . ' — ' : '') . $ar['name'];
        if ($aid === $prefillAssetId) {
            $prefillLabel = $lbl;
        }
        $assetsJs[] = [
            'id'   => $aid,
            'code' => (string)($ar['asset_code'] ?: ('#' . $aid)),
            'name' => (string)$ar['name'],
            'sn'   => (string)($ar['serial_number'] ?? ''),
            'dept' => (string)($ar['department_name'] ?? '-'),
            'loc'  => (string)($ar['location'] ?? '-'),
        ];
    }

    $openRepairs = $pdo->query(
        "SELECT id, doc_no, model, department, status
         FROM `repairs`
         WHERE status NOT IN ('ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก')
         ORDER BY id DESC LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('pm/asset/loan.php (load): ' . $e->getMessage());
    $loadError = 'ไม่สามารถโหลดข้อมูลทะเบียนยืม-คืนครุภัณฑ์ได้ในขณะนี้';
}

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .aln-kind-card {
        display: flex; align-items: flex-start; gap: .75rem; padding: .85rem 1rem;
        border-radius: var(--radius-card); border: 1.5px solid var(--border); background: var(--surface);
        cursor: pointer; text-align: left; transition: all .15s ease;
    }
    .aln-kind-card.is-selected {
        border-color: var(--from);
        background: color-mix(in srgb, var(--from) 8%, var(--surface));
        box-shadow: 0 0 0 2px color-mix(in srgb, var(--from) 20%, transparent);
    }
    .aln-combo-pop {
        position: fixed; z-index: 9999;
        background: var(--surface); border: 1px solid var(--card-border); border-radius: var(--radius-btn);
        box-shadow: var(--shadow-hover); max-height: 18rem; overflow-y: auto;
    }
    .aln-combo-opt {
        display: flex; align-items: center; justify-content: space-between; gap: .75rem;
        padding: .55rem .85rem; cursor: pointer; font-size: .85rem; border-bottom: 1px solid var(--border);
    }
    .aln-combo-opt:last-child { border-bottom: 0; }
    .aln-combo-opt:hover, .aln-combo-opt.is-active { background: var(--sunken); }
</style>

<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ครุภัณฑ์', 'href' => publicUrl('asset_list')],
        ['label' => 'ยืม-คืนครุภัณฑ์ และ Home-Ward (ยอ.)'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ยืม-คืนครุภัณฑ์ · คลังเครื่องสำรองซ่อม · ผู้ป่วย Home-Ward / PCU (ยอ.)</h2>
            <p class="text-sm fl-t-sub mt-0.5">บริหารเครื่องมือแพทย์ส่วนกลาง เครื่องสำรองระหว่างซ่อม และอุปกรณ์ดูแลผู้ป่วยติดเตียงต่อเนื่องที่บ้านอย่างเป็นระบบและปลอดภัยตามหลัก PDPA</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($docPreview !== null): ?>
            <span class="fl-status fl-tone-brand"><i class="fa-solid fa-hashtag"></i> เลขที่ตัวอย่าง: <span class="pm-num"><?php echo h($docPreview); ?></span></span>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('asset_list')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> ทะเบียนครุภัณฑ์
            </a>
        </div>
    </div>

    <?php if ($success !== null): echo renderFlash('ok', $success); endif; ?>
    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>
    <?php if ($loadError !== null): echo renderFlash('bad', $loadError); endif; ?>

    <!-- KPI สรุปสถานะยืม-คืน -->
    <div class="fl-kpis">
        <div class="fl-kpi fl-tone-brand">
            <div class="fl-tile"><i class="fa-solid fa-hand-holding-medical"></i></div>
            <div class="fl-kpi-body">
                <small>กำลังยืมใช้งานทั้งหมด</small>
                <b class="pm-num"><?php echo (int)$metrics['active_total']; ?></b>
                <em>รายการที่ยังไม่คืน</em>
            </div>
        </div>
        <div class="fl-kpi <?php echo $metrics['overdue_count'] > 0 ? 'fl-tone-bad' : 'fl-tone-ok'; ?>">
            <div class="fl-tile"><i class="fa-solid fa-bell"></i></div>
            <div class="fl-kpi-body">
                <small>เกินกำหนดส่งคืน</small>
                <b class="pm-num"><?php echo (int)$metrics['overdue_count']; ?></b>
                <em>ต้องติดตามทวงถาม/ต่ออายุ</em>
            </div>
        </div>
        <div class="fl-kpi fl-tone-ok">
            <div class="fl-tile"><i class="fa-solid fa-house-medical-circle-check"></i></div>
            <div class="fl-kpi-body">
                <small>ผู้ป่วยยืมกลับบ้าน (Home-Ward)</small>
                <b class="pm-num"><?php echo (int)$metrics['active_homeward']; ?></b>
                <em>เครื่องผลิต O2 / เตียง / Suction</em>
            </div>
        </div>
        <div class="fl-kpi fl-tone-warn">
            <div class="fl-tile"><i class="fa-solid fa-screwdriver-wrench"></i></div>
            <div class="fl-kpi-body">
                <small>เครื่องสำรองทดแทนงานซ่อม</small>
                <b class="pm-num"><?php echo (int)$metrics['active_repair_backup']; ?></b>
                <em>วางประจำหอผู้ป่วยระหว่างซ่อม</em>
            </div>
        </div>
    </div>

    <?php if ($canManage): ?>
    <details class="fl-box" <?php echo ($error !== null || $prefillAssetId > 0 || $prefillRepairId > 0 || empty($loansList)) ? 'open' : ''; ?>>
        <summary class="fl-box-head cursor-pointer" style="list-style:none;">
            <div class="flex items-center gap-2">
                <i class="fa-solid fa-plus fl-t-brand"></i>
                <h3 class="font-bold fl-t-strong">บันทึกการให้ยืมครุภัณฑ์ / จ่ายเครื่องสำรอง / ให้ผู้ป่วยยืมกลับบ้าน</h3>
            </div>
            <span class="text-xs fl-t-sub">คลิกเพื่อพับ/กางฟอร์ม</span>
        </summary>
        <form method="POST" enctype="multipart/form-data" id="alnCreateForm" action="<?php echo h(publicUrl('pm/asset/loan')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="loan_kind" id="alnLoanKind" value="<?php echo h($prefillKind); ?>">

            <!-- เลือกรูปแบบการยืม 3 รูปแบบ -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3" id="alnKindGroup">
                <?php foreach ($loanKindMeta as $kk => $km): ?>
                <button type="button" class="aln-kind-card <?php echo $prefillKind === $kk ? 'is-selected' : ''; ?>" data-kind="<?php echo h($kk); ?>">
                    <div class="fl-tile <?php echo h($km['tone']); ?> shrink-0"><i class="fa-solid <?php echo h($km['icon']); ?>"></i></div>
                    <div>
                        <div class="text-sm font-bold fl-t-strong"><?php echo h($km['label']); ?></div>
                        <div class="text-xs fl-t-sub mt-0.5">
                            <?php if ($kk === 'inter_ward'): ?>ยืมเครื่องมือแพทย์ข้ามวอร์ดชั่วคราว<?php elseif ($kk === 'repair_backup'): ?>ผูกกับใบซ่อมที่กำลังดำเนินการอยู่<?php else: ?>บันทึก HN และเข้ารหัสเลขบัตร 13 หลักตาม PDPA<?php endif; ?>
                        </div>
                    </div>
                </button>
                <?php endforeach; ?>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="fl-field sm:col-span-2">
                    <label class="cc-label" for="alnAssetInput">ครุภัณฑ์ที่พร้อมให้ยืม (เฉพาะสถานะใช้งานได้และไม่ติดยืมซ้อน) <span style="color:var(--danger-bg);">*</span></label>
                    <input type="text" id="alnAssetInput" autocomplete="off" value="<?php echo h($prefillLabel); ?>" class="cc-input" placeholder="พิมพ์เลขครุภัณฑ์ ชื่อเครื่อง หรือ S/N...">
                    <input type="hidden" id="alnAssetId" name="asset_id" value="<?php echo $prefillAssetId > 0 ? (int)$prefillAssetId : ''; ?>">
                </div>
                <div class="fl-field">
                    <label class="cc-label" for="alnDate">วันที่ให้ยืม <span style="color:var(--danger-bg);">*</span></label>
                    <input type="date" id="alnDate" name="loan_date" required value="<?php echo h(date('Y-m-d')); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label class="cc-label" for="alnDueDate">วันครบกำหนดส่งคืน <span style="color:var(--danger-bg);">*</span></label>
                    <input type="date" id="alnDueDate" name="due_date" required value="<?php echo h(date('Y-m-d', strtotime('+14 days'))); ?>" class="cc-input pm-num">
                </div>

                <div class="fl-field" id="alnDeptBox">
                    <label class="cc-label" for="alnBorrowerDept">หอผู้ป่วย / แผนกที่ขอยืม / PCU ผู้ดูแล</label>
                    <select id="alnBorrowerDept" name="borrower_department_id" class="cc-select">
                        <option value="">— เลือกแผนก —</option>
                        <?php foreach ($departments as $d): ?>
                        <option value="<?php echo (int)$d['id']; ?>"><?php echo h($d['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label class="cc-label" for="alnBorrowerName">ชื่อผู้ยืม / ญาติผู้รับมอบอุปกรณ์ <span style="color:var(--danger-bg);">*</span></label>
                    <input type="text" id="alnBorrowerName" name="borrower_name" required maxlength="150" class="cc-input" placeholder="ชื่อ-นามสกุล ผู้รับเครื่อง">
                </div>
                <div class="fl-field">
                    <label class="cc-label" for="alnPhone">เบอร์โทรศัพท์ติดต่อ</label>
                    <input type="text" id="alnPhone" name="borrower_phone" maxlength="30" class="cc-input pm-num" placeholder="08X-XXX-XXXX">
                </div>
                <div class="fl-field">
                    <label class="cc-label" for="alnOutCond">สภาพครุภัณฑ์ก่อนส่งมอบ</label>
                    <input type="text" id="alnOutCond" name="out_condition" maxlength="255" value="พร้อมใช้งาน อุปกรณ์ครบชุด" class="cc-input">
                </div>

                <!-- ฟิลด์เฉพาะ เครื่องสำรองระหว่างซ่อม -->
                <div class="fl-field sm:col-span-2 <?php echo $prefillKind === 'repair_backup' ? '' : 'hidden'; ?>" id="alnRepairBox">
                    <label class="cc-label" for="alnRepairId">ผูกกับใบแจ้งซ่อมที่รอซ่อมอยู่</label>
                    <select id="alnRepairId" name="linked_repair_id" class="cc-select">
                        <option value="">— เลือกใบแจ้งซ่อม —</option>
                        <?php foreach ($openRepairs as $rp):
                            $rpCode = $rp['doc_no'] ?: ('R' . str_pad((string)(int)$rp['id'], 4, '0', STR_PAD_LEFT));
                        ?>
                        <option value="<?php echo (int)$rp['id']; ?>" <?php echo ($prefillRepairId === (int)$rp['id']) ? 'selected' : ''; ?>>
                            <?php echo h($rpCode . ' — ' . $rp['model'] . ' (' . ($rp['department'] ?: '-') . ' · ' . $rp['status'] . ')'); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- ฟิลด์เฉพาะ Home-Ward ผู้ป่วยยืมกลับบ้าน -->
                <div class="sm:col-span-4 grid grid-cols-1 sm:grid-cols-3 gap-4 p-4 rounded-xl border fl-bd fl-bg-sunken <?php echo $prefillKind === 'patient_homeward' ? '' : 'hidden'; ?>" id="alnPatientBox">
                    <div class="fl-field">
                        <label class="cc-label" for="alnHn">HN ผู้ป่วย <span style="color:var(--danger-bg);">*</span></label>
                        <input type="text" id="alnHn" name="patient_hn" maxlength="30" class="cc-input font-mono" placeholder="เช่น 67001234">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="alnCid">เลขบัตรประชาชน 13 หลัก (ระบบแปลงเป็น SHA-256 ทันทีตาม PDPA)</label>
                        <input type="text" id="alnCid" name="patient_cid" maxlength="17" class="cc-input font-mono" placeholder="กรอกเฉพาะกรณีต้องการอ้างอิงสัญญา">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="alnAddr">ที่อยู่บ้านผู้ป่วย / รพ.สต. เขตรับผิดชอบ</label>
                        <input type="text" id="alnAddr" name="caregiver_address" maxlength="500" class="cc-input" placeholder="บ้านเลขที่ หมู่ ตำบล / รพ.สต. ที่ติดตามเยี่ยมบ้าน">
                    </div>
                </div>

                <div class="fl-field sm:col-span-2">
                    <label class="cc-label" for="alnNote">หมายเหตุ / อุปกรณ์ควบที่ให้ยืมไปด้วย</label>
                    <input type="text" id="alnNote" name="note" maxlength="500" class="cc-input" placeholder="เช่น พร้อมสายออกซิเจน กระบอกทำความชื้น 1 ชุด">
                </div>
                <div class="fl-field sm:col-span-2">
                    <label class="cc-label" for="alnDoc">แนบใบสัญญายืม / ภาพถ่าย (PDF, รูปภาพ)</label>
                    <input type="file" id="alnDoc" name="loan_doc" accept=".pdf,.jpg,.jpeg,.png,.webp" class="cc-input">
                </div>
            </div>

            <div>
                <button type="submit" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i> บันทึกใบยืมครุภัณฑ์ (ออกเลข ยอ.)
                </button>
            </div>
        </form>
    </details>
    <?php endif; ?>

    <!-- ตารางรายการยืม-คืน -->
    <section class="fl-box">
        <div class="fl-box-head flex-wrap gap-3">
            <div class="fl-tabs" style="margin-bottom:0;">
                <?php
                $tabDefs = [
                    'active'           => 'กำลังยืม (' . (int)$metrics['active_total'] . ')',
                    'overdue'          => 'เกินกำหนดคืน (' . (int)$metrics['overdue_count'] . ')',
                    'patient_homeward' => 'Home-Ward ผู้ป่วย',
                    'repair_backup'    => 'เครื่องสำรองซ่อม',
                    'inter_ward'       => 'ระหว่างแผนก',
                    'returned'         => 'คืนแล้ว',
                    'all'              => 'ทั้งหมด',
                ];
                foreach ($tabDefs as $tk => $tl):
                ?>
                <a href="<?php echo h(publicUrl('pm/asset/loan?filter=' . $tk . ($fltSearch !== '' ? '&q=' . urlencode($fltSearch) : ''))); ?>"
                   class="<?php echo $fltTab === $tk ? 'fl-on' : ''; ?>"><?php echo h($tl); ?></a>
                <?php endforeach; ?>
            </div>
            <form method="GET" action="<?php echo h(publicUrl('pm/asset/loan')); ?>" class="flex items-center gap-2">
                <input type="hidden" name="filter" value="<?php echo h($fltTab); ?>">
                <input type="search" name="q" value="<?php echo h($fltSearch); ?>" placeholder="ค้นหาเลข ยอ. / ผู้ยืม / HN / รหัสเครื่อง..." class="cc-input" style="width:230px;">
                <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm"><i class="fa-solid fa-magnifying-glass"></i></button>
            </form>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[880px]">
                <thead>
                    <tr>
                        <th>เลขที่ (ยอ.)</th>
                        <th>ประเภทการยืม</th>
                        <th>ครุภัณฑ์ที่ยืม</th>
                        <th>ผู้ยืม / แผนก / HN</th>
                        <th>วันที่ยืม - กำหนดคืน</th>
                        <th>สถานะ</th>
                        <th class="text-right">รับคืน / จัดการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($loansList)): ?>
                    <tr><td colspan="7"><div class="fl-empty"><i class="fa-solid fa-hand-holding-medical"></i><b>ไม่พบรายการยืมครุภัณฑ์ตามตัวกรอง</b></div></td></tr>
                    <?php else: foreach ($loansList as $ln):
                        $km = $loanKindMeta[$ln['loan_kind']] ?? $loanKindMeta['inter_ward'];
                        $daysLeft = (int)$ln['days_until_due'];
                        $isOverdue = ($ln['status'] === 'active' && $daysLeft < 0);
                    ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num"><?php echo h($ln['doc_no']); ?></td>
                        <td>
                            <span class="fl-status <?php echo h($km['tone']); ?>">
                                <i class="fa-solid <?php echo h($km['icon']); ?>"></i> <?php echo h($km['label']); ?>
                            </span>
                            <?php if (!empty($ln['linked_repair_id'])): ?>
                                <div class="text-xs fl-t-sub mt-0.5 pm-num">ใบซ่อม: <?php echo h($ln['linked_repair_doc_no'] ?: ('#R' . (int)$ln['linked_repair_id'])); ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . (int)$ln['asset_id'])); ?>" class="font-semibold fl-t-brand hover:underline pm-num">
                                <?php echo h($ln['asset_code'] ?? ('#' . (int)$ln['asset_id'])); ?>
                            </a>
                            <div class="text-sm fl-t-strong"><?php echo h($ln['asset_name']); ?></div>
                        </td>
                        <td class="text-xs">
                            <div class="font-semibold text-sm fl-t-strong"><?php echo h($ln['borrower_name']); ?></div>
                            <?php if (!empty($ln['patient_hn'])): ?>
                                <span class="fl-status fl-tone-ok pm-num">HN: <?php echo h($ln['patient_hn']); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($ln['borrower_department_name'])): ?>
                                <span class="fl-t-sub"><?php echo h($ln['borrower_department_name']); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($ln['borrower_phone'])): ?>
                                <div class="fl-t-sub pm-num"><i class="fa-solid fa-phone text-[10px]"></i> <?php echo h($ln['borrower_phone']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="pm-num text-xs">
                            <div>ยืม: <?php echo h(thaiDate($ln['loan_date'], false)); ?></div>
                            <div class="<?php echo $isOverdue ? 'font-bold' : 'fl-t-sub'; ?>" style="<?php echo $isOverdue ? 'color:var(--danger-soft-ink);' : ''; ?>">
                                กำหนดคืน: <?php echo h(thaiDate($ln['due_date'], false)); ?>
                            </div>
                        </td>
                        <td>
                            <?php if ($ln['status'] === 'returned'): ?>
                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> คืนแล้ว</span>
                                <div class="text-[11px] fl-t-sub mt-0.5"><?php echo h($ln['return_condition'] ?? ''); ?></div>
                            <?php elseif ($ln['status'] === 'cancelled'): ?>
                                <span class="fl-status fl-tone-neutral">ยกเลิก</span>
                            <?php elseif ($isOverdue): ?>
                                <span class="fl-status fl-tone-bad"><i class="fa-solid fa-bell"></i> เกินกำหนด <?php echo abs($daysLeft); ?> วัน</span>
                            <?php else: ?>
                                <span class="fl-status fl-tone-info"><i class="fa-solid fa-clock"></i> อีก <?php echo $daysLeft; ?> วัน</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <?php if ($ln['status'] === 'active' && $canManage): ?>
                            <button type="button" class="cc-btn cc-btn-primary cc-btn-sm"
                                    onclick="openReturnLoanModal(<?php echo (int)$ln['id']; ?>, '<?php echo h($ln['doc_no']); ?>', '<?php echo h($ln['asset_name']); ?>')">
                                <i class="fa-solid fa-rotate-left"></i> รับคืน / ตรวจเช็ค
                            </button>
                            <?php else: ?>
                            <span class="text-xs fl-t-sub"><?php echo !empty($ln['returned_at']) ? h(thaiDate($ln['returned_at'], false)) : '-'; ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Modal รับคืนและตรวจฆ่าเชื้อ/ความพร้อม -->
    <dialog id="returnLoanModal" class="fl-modal">
        <div class="fl-modal-card pm-th">
            <div class="fl-modal-head">
                <h3 class="font-bold fl-t-strong"><i class="fa-solid fa-rotate-left fl-t-brand"></i> รับคืนครุภัณฑ์และตรวจความพร้อม (<span id="retDocLabel" class="pm-num"></span>)</h3>
                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm" onclick="document.getElementById('returnLoanModal').close()"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <form method="POST" action="<?php echo h(publicUrl('pm/asset/loan')); ?>" class="fl-modal-body space-y-4">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="return">
                <input type="hidden" name="loan_id" id="retLoanId" value="">
                <p class="text-sm fl-t-sub">ครุภัณฑ์: <strong id="retAssetLabel" class="fl-t-strong"></strong></p>
                <div class="fl-field">
                    <label class="cc-label" for="retDate">วันที่รับคืน <span style="color:var(--danger-bg);">*</span></label>
                    <input type="date" id="retDate" name="returned_at" required value="<?php echo h(date('Y-m-d')); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label class="cc-label" for="retCond">ผลการตรวจสภาพและการทำความสะอาด/ฆ่าเชื้อ <span style="color:var(--danger-bg);">*</span></label>
                    <select id="retCond" name="return_condition" class="cc-select">
                        <?php foreach ($returnCondLabels as $ck => $cl): ?>
                        <option value="<?php echo h($ck); ?>"><?php echo h($cl); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label class="cc-label" for="retNote">บันทึกการตรวจรับคืน</label>
                    <input type="text" id="retNote" name="note" maxlength="300" class="cc-input" placeholder="เช่น ฆ่าเชื้อด้วยน้ำยาและทดสอบแรงดันออกซิเจนผ่านปกติ">
                </div>
                <div class="flex justify-end gap-2">
                    <button type="button" class="cc-btn cc-btn-ghost" onclick="document.getElementById('returnLoanModal').close()">ยกเลิก</button>
                    <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-check"></i> ยืนยันรับคืนเข้าคลังอุปกรณ์</button>
                </div>
            </form>
        </div>
    </dialog>
</div>

<script>
(function () {
    window.openReturnLoanModal = function (id, docNo, assetName) {
        var dlg = document.getElementById('returnLoanModal');
        if (!dlg) { return; }
        document.getElementById('retLoanId').value = String(id);
        document.getElementById('retDocLabel').textContent = docNo;
        document.getElementById('retAssetLabel').textContent = assetName;
        dlg.showModal();
    };

    var kindInput = document.getElementById('alnLoanKind');
    var repairBox = document.getElementById('alnRepairBox');
    var patientBox = document.getElementById('alnPatientBox');
    var hnInp = document.getElementById('alnHn');

    function applyKind(kind) {
        if (!kindInput) { return; }
        kindInput.value = kind;
        document.querySelectorAll('#alnKindGroup .aln-kind-card').forEach(function (c) {
            c.classList.toggle('is-selected', c.getAttribute('data-kind') === kind);
        });
        if (repairBox) { repairBox.classList.toggle('hidden', kind !== 'repair_backup'); }
        if (patientBox) { patientBox.classList.toggle('hidden', kind !== 'patient_homeward'); }
        if (hnInp) { hnInp.required = (kind === 'patient_homeward'); }
    }

    document.querySelectorAll('#alnKindGroup .aln-kind-card').forEach(function (btn) {
        btn.addEventListener('click', function () { applyKind(btn.getAttribute('data-kind')); });
    });
    if (kindInput) { applyKind(kindInput.value); }

    var ASSETS = <?php echo json_encode($assetsJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    var inp = document.getElementById('alnAssetInput');
    var hid = document.getElementById('alnAssetId');
    if (!inp || !hid) { return; }

    function esc(s) { var d = document.createElement('div'); d.textContent = String(s); return d.innerHTML; }

    var pop = document.createElement('div');
    pop.className = 'aln-combo-pop pm-th';
    pop.hidden = true;
    document.body.appendChild(pop);
    var slice = [];
    var activeIdx = -1;

    function posPop() {
        if (pop.hidden) { return; }
        var rect = inp.getBoundingClientRect();
        var vw = window.innerWidth || document.documentElement.clientWidth;
        var vh = window.innerHeight || document.documentElement.clientHeight;
        if (rect.bottom < 0 || rect.top > vh || (rect.width === 0 && rect.height === 0)) {
            pop.hidden = true;
            return;
        }
        var w = Math.min(Math.max(rect.width, 320), vw - 16);
        var left = Math.max(8, Math.min(rect.left, vw - w - 8));
        var sb = vh - rect.bottom - 12;
        var sa = rect.top - 12;
        pop.style.left = left + 'px';
        pop.style.width = w + 'px';
        if (sb < 200 && sa > sb) {
            pop.style.top = 'auto';
            pop.style.bottom = (vh - rect.top + 4) + 'px';
            pop.style.maxHeight = Math.min(280, Math.max(120, sa)) + 'px';
        } else {
            pop.style.bottom = 'auto';
            pop.style.top = (rect.bottom + 4) + 'px';
            pop.style.maxHeight = Math.min(280, Math.max(150, sb)) + 'px';
        }
    }

    function paintPop() {
        if (slice.length === 0) {
            pop.innerHTML = '<div class="p-3 text-center text-xs fl-t-sub">ไม่พบครุภัณฑ์ที่ว่างพร้อมให้ยืม</div>';
            return;
        }
        var html = '';
        slice.forEach(function (a, i) {
            html += '<div class="aln-combo-opt' + (i === activeIdx ? ' is-active' : '') + '" data-id="' + a.id + '">'
                + '<div><div class="font-semibold fl-t-strong pm-num">' + esc(a.code) + ' — <span class="font-normal pm-th">' + esc(a.name) + '</span></div>'
                + '<div class="text-xs fl-t-sub">' + esc(a.dept) + ' · ' + esc(a.loc) + (a.sn ? ' · S/N ' + esc(a.sn) : '') + '</div></div>'
                + '<span class="fl-status fl-tone-ok text-[11px]">พร้อมยืม</span></div>';
        });
        pop.innerHTML = html;
    }

    function pick(a) {
        inp.value = a.code + ' — ' + a.name;
        hid.value = String(a.id);
        pop.hidden = true;
    }

    function openPop() {
        var q = inp.value.trim().toLowerCase();
        slice = ASSETS.filter(function (a) {
            return q === '' || (a.code + ' ' + a.name + ' ' + a.sn + ' ' + a.dept).toLowerCase().indexOf(q) !== -1;
        }).slice(0, 50);
        activeIdx = -1;
        paintPop();
        pop.hidden = false;
        posPop();
    }

    inp.addEventListener('focus', openPop);
    inp.addEventListener('input', function () { hid.value = ''; openPop(); });
    inp.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); if (pop.hidden) { openPop(); } activeIdx = Math.min(activeIdx + 1, slice.length - 1); paintPop(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); activeIdx = Math.max(activeIdx - 1, 0); paintPop(); }
        else if (e.key === 'Enter' && !pop.hidden && activeIdx >= 0 && slice[activeIdx]) { e.preventDefault(); pick(slice[activeIdx]); }
        else if (e.key === 'Escape') { pop.hidden = true; }
    });
    pop.addEventListener('mousedown', function (e) {
        var opt = e.target.closest('.aln-combo-opt');
        if (!opt) { return; }
        e.preventDefault();
        var id = parseInt(opt.getAttribute('data-id'), 10);
        var found = ASSETS.find(function (a) { return a.id === id; });
        if (found) { pick(found); }
    });
    document.addEventListener('mousedown', function (e) {
        if (!pop.hidden && e.target !== inp && !pop.contains(e.target)) {
            pop.hidden = true;
            if (!hid.value && inp.value.trim() !== '') { inp.value = ''; }
        }
    });
    document.addEventListener('focusin', function (e) {
        if (!pop.hidden && e.target !== inp && !pop.contains(e.target)) {
            pop.hidden = true;
            if (!hid.value && inp.value.trim() !== '') { inp.value = ''; }
        }
    });
    window.addEventListener('scroll', function (e) { if (!pop.hidden && e.target !== pop && !pop.contains(e.target)) { posPop(); } }, true);
    window.addEventListener('resize', posPop);

    document.getElementById('alnCreateForm').addEventListener('submit', function (e) {
        if (!hid.value) {
            e.preventDefault();
            window.pmAlert('กรุณาเลือกครุภัณฑ์ที่ต้องการให้ยืมจากรายการค้นหา', 'warning');
        }
    });
})();
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
