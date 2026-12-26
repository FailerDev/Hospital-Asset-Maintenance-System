<?php
// public/pm/settings/master.php — หน้าจัดการข้อมูลหลักของระบบพัสดุ (A06 Task 3)
$pageTitle = 'จัดการข้อมูลหลัก';
require __DIR__ . '/../../../src/init.php';

requirePermission('system.settings.manage');

require_once __DIR__ . '/../../../src/modules/shared/master_data.php';
require_once __DIR__ . '/../../../src/modules/shared/fiscal_year.php';

/** ป้ายภาษาไทยและชนิด input ของแต่ละคอลัมน์ที่โมดูลอนุญาตให้แก้ไขได้ */
function mdFieldSpec(): array
{
    return [
        'code'                    => ['label' => 'รหัส',                          'type' => 'text',     'note' => 'a-z, 0-9, _, - เท่านั้น'],
        'role_code'               => ['label' => 'รหัส',                          'type' => 'text',     'note' => 'a-z, 0-9, _, - เท่านั้น ไม่เกิน 30 ตัวอักษร'],
        'name_th'                 => ['label' => 'ชื่อภาษาไทย',                    'type' => 'text'],
        'fullname'                => ['label' => 'ชื่อ-สกุลผู้ลงนาม',              'type' => 'text'],
        'position_title'          => ['label' => 'ตำแหน่ง',                        'type' => 'text'],
        'signature_attachment_id' => ['label' => 'รหัสไฟล์ลายเซ็น (ถ้ามี)',         'type' => 'number'],
        'sort_order'              => ['label' => 'ลำดับการแสดงผล',                 'type' => 'number'],
        'default_life_years'      => ['label' => 'อายุใช้งานมาตรฐาน (ปี)',          'type' => 'number'],
        'default_salvage_rate'    => ['label' => 'มูลค่าซาก (ร้อยละ)',              'type' => 'number', 'step' => '0.01'],
        'label_th'                => ['label' => 'ชื่อชนิดเอกสาร (ภาษาไทย)',        'type' => 'text'],
        'prefix'                  => ['label' => 'คำนำหน้าเลขที่ (prefix)',         'type' => 'text',     'note' => 'ไม่เกิน 20 ตัวอักษร เช่น "จจ."'],
        'format_pattern'          => ['label' => 'รูปแบบเลขที่เอกสาร',              'type' => 'text',     'note' => 'ต้องมี {no} เสมอ ใช้ {prefix} {year} ประกอบได้ เช่น {prefix}{no}/{year}'],
        'number_padding'          => ['label' => 'จำนวนหลักเลขที่ (เติม 0 นำหน้า)',  'type' => 'number', 'min' => 1, 'max' => 10],
        'module'                  => ['label' => 'โมดูล',                          'type' => 'text',     'note' => 'เช่น procurement, contract, inventory, asset'],
        'is_active'               => ['label' => 'เปิดใช้งาน',                     'type' => 'checkbox'],
    ];
}

/** ลำดับฟิลด์ที่จะแสดงในฟอร์มของชุดข้อมูลนี้ */
function mdFieldOrder(array $meta): array
{
    $codeCol = $meta['code_column'];
    $nameCol = $meta['name_column'];
    $order = [$codeCol];
    if ($nameCol !== null) {
        $order[] = $nameCol;
    }
    foreach ($meta['columns'] as $col) {
        if (in_array($col, [$codeCol, $nameCol, 'is_active'], true)) {
            continue;
        }
        $order[] = $col;
    }
    if (in_array('is_active', $meta['columns'], true)) {
        $order[] = 'is_active';
    }
    return $order;
}

/** ดึงเฉพาะฟิลด์ที่ชุดข้อมูลนี้รู้จักจาก $_POST */
function mdCollectPostData(array $meta, array $post): array
{
    $data = [];
    foreach (mdFieldOrder($meta) as $col) {
        if ($col === 'is_active') {
            $data['is_active'] = ((int)($post['is_active'] ?? 0)) === 1 ? 1 : 0;
            continue;
        }
        $data[$col] = trim((string)($post[$col] ?? ''));
    }
    return $data;
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$masterSets = masterTables();
$setKeys    = array_keys($masterSets);

$set = (string)($_GET['set'] ?? $setKeys[0]);
$isFiscalYearTab = ($set === 'fiscal_year');

if (!$isFiscalYearTab && !masterIsValidSet($set)) {
    $set = $setKeys[0];
}
$meta = $isFiscalYearTab ? null : $masterSets[$set];

// ---------------------------------------------------------------------------
// รับ POST — เพิ่ม / แก้ไข / เปิดปิดการใช้งาน (เก็บ old input ไว้ใน session เมื่อเกิด error)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postSet = (string)($_POST['set'] ?? '');
    if (!masterIsValidSet($postSet)) {
        $_SESSION['md_error'] = 'ชุดข้อมูลที่ส่งมาไม่ถูกต้อง';
        header('Location: ' . publicUrl('pm/settings/master?set=' . urlencode($set)));
        exit;
    }
    $set  = $postSet;
    $meta = $masterSets[$set];
    $action = (string)($_POST['action'] ?? '');

    $saveOldInput = function () use ($set, $meta, $action): void {
        if (in_array($action, ['create', 'update'], true)) {
            $_SESSION['md_old'] = [
                'set'    => $set,
                'action' => $action,
                'id'     => (int)($_POST['id'] ?? 0),
                'data'   => mdCollectPostData($meta, $_POST),
            ];
        }
    };

    if (!verifyCsrfToken()) {
        $saveOldInput();
        $_SESSION['md_error'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        header('Location: ' . publicUrl('pm/settings/master?set=' . urlencode($set)));
        exit;
    }

    try {
        if ($action === 'create') {
            $data = mdCollectPostData($meta, $_POST);
            masterCreate($set, $data);
            $_SESSION['md_success'] = "เพิ่ม{$meta['label']}เรียบร้อยแล้ว";
        } elseif ($action === 'update') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                $saveOldInput();
                $_SESSION['md_error'] = 'รหัสอ้างอิงไม่ถูกต้อง';
            } else {
                $data = mdCollectPostData($meta, $_POST);
                if (masterUpdate($set, $id, $data)) {
                    $_SESSION['md_success'] = "แก้ไข{$meta['label']}เรียบร้อยแล้ว";
                } else {
                    $saveOldInput();
                    $_SESSION['md_error'] = "ไม่พบ{$meta['label']}ที่ต้องการแก้ไข";
                }
            }
        } elseif ($action === 'toggle_active') {
            $id     = (int)($_POST['id'] ?? 0);
            $active = ((int)($_POST['active'] ?? 0)) === 1;
            if ($id <= 0) {
                $_SESSION['md_error'] = 'รหัสอ้างอิงไม่ถูกต้อง';
            } elseif (!$active && masterInUse($set, $id)) {
                $_SESSION['md_error'] = "ปิดใช้งานไม่ได้ — {$meta['label']}นี้ถูกใช้งานอยู่ในระบบแล้ว";
            } else {
                if (masterToggleActive($set, $id, $active)) {
                    $_SESSION['md_success'] = $active
                        ? "เปิดใช้งาน{$meta['label']}เรียบร้อยแล้ว"
                        : "ปิดใช้งาน{$meta['label']}เรียบร้อยแล้ว";
                } else {
                    $_SESSION['md_error'] = "ไม่พบ{$meta['label']}ที่ต้องการเปลี่ยนสถานะ";
                }
            }
        } else {
            $_SESSION['md_error'] = 'คำสั่งไม่ถูกต้อง';
        }
    } catch (PDOException $e) {
        error_log('master.php: ' . $e->getMessage());
        $saveOldInput();
        $_SESSION['md_error'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $saveOldInput();
        $_SESSION['md_error'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('master.php: ' . $e->getMessage());
        $saveOldInput();
        $_SESSION['md_error'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    }

    header('Location: ' . publicUrl('pm/settings/master?set=' . urlencode($set)));
    exit;
}

// ---------------------------------------------------------------------------
// เตรียมข้อมูลแสดงผล (GET)
// ---------------------------------------------------------------------------
$rows                = [];
$fyRows              = [];
$fySuggestedNextYear = 0;

if ($isFiscalYearTab) {
    try {
        $fyRows = listFiscalYears();
    } catch (Throwable $e) {
        error_log('master.php (list fiscal_year): ' . $e->getMessage());
        $_SESSION['md_error'] = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้';
    }
    $maxYearBe = 0;
    foreach ($fyRows as $fyRow) {
        $maxYearBe = max($maxYearBe, (int)$fyRow['year_be']);
    }
    $fySuggestedNextYear = $maxYearBe > 0 ? $maxYearBe + 1 : (int)date('Y') + 543;
} else {
    try {
        $rows = masterList($set);
    } catch (Throwable $e) {
        error_log('master.php (list): ' . $e->getMessage());
        $_SESSION['md_error'] = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้';
    }
}

$inUseMap = [];
foreach ($rows as $row) {
    $id = (int)$row['id'];
    try {
        $inUseMap[$id] = masterInUse($set, $id);
    } catch (Throwable $e) {
        error_log('master.php (inuse): ' . $e->getMessage());
        $inUseMap[$id] = false;
    }
}

$successMsg = $_SESSION['md_success'] ?? null;
$errorMsg   = $_SESSION['md_error'] ?? null;
$oldSession = $_SESSION['md_old'] ?? null;
unset($_SESSION['md_success'], $_SESSION['md_error'], $_SESSION['md_old']);

$hasOldInput = (!$isFiscalYearTab && is_array($oldSession) && ($oldSession['set'] ?? '') === $set);
$oldAction   = $hasOldInput ? (string)($oldSession['action'] ?? 'create') : 'create';
$oldId       = $hasOldInput ? (int)($oldSession['id'] ?? 0) : 0;
$oldData     = $hasOldInput && is_array($oldSession['data'] ?? null) ? $oldSession['data'] : [];

$isAssetCategories = ($set === 'asset_categories');
$isDocTypes        = ($set === 'doc_types');
$isOrgSignatories  = ($set === 'org_signatories');
$fieldSpecs        = mdFieldSpec();
$formFields        = $isFiscalYearTab ? [] : mdFieldOrder($meta);
$codeCol           = $isFiscalYearTab ? null : $meta['code_column'];
$nameCol           = $isFiscalYearTab ? null : $meta['name_column'];

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .md-form-summary { cursor: pointer; list-style: none; }
    .md-form-summary::-webkit-details-marker { display: none; }
    .md-form-summary::marker { content: ""; }
    .md-form-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .md-form-summary .md-form-chevron { transform: rotate(180deg); }
</style>

<div class="space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'จัดการข้อมูลหลัก'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-semibold fl-t-strong tracking-tight">จัดการข้อมูลหลัก</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">ข้อมูลอ้างอิงกลางที่ทุกโมดูลของระบบพัสดุใช้ร่วมกัน แก้ไขที่นี่ที่เดียว</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost shrink-0">
            <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
        </a>
    </div>

    <?php if ($successMsg !== null): echo renderFlash('ok', $successMsg); endif; ?>
    <?php if ($errorMsg !== null): echo renderFlash('bad', $errorMsg); endif; ?>

    <!-- ============= แถบเลือกชุดข้อมูล ============= -->
    <nav class="fl-tabs" aria-label="ชุดข้อมูลหลัก">
        <?php foreach ($masterSets as $key => $m): ?>
        <a href="<?php echo h(publicUrl('pm/settings/master?set=' . urlencode($key))); ?>"
           class="<?php echo $key === $set ? 'fl-on' : ''; ?>">
            <?php echo h($m['label']); ?>
        </a>
        <?php endforeach; ?>
        <a href="<?php echo h(publicUrl('pm/settings/master?set=fiscal_year')); ?>"
           class="<?php echo $isFiscalYearTab ? 'fl-on' : ''; ?>">
            ปีงบประมาณ
        </a>
    </nav>

    <?php if ($isFiscalYearTab): ?>
    <!-- ============= แท็บ "ปีงบประมาณ" ============= -->
    <details class="fl-box overflow-hidden" <?php echo $errorMsg !== null ? 'open' : ''; ?>>
        <summary class="md-form-summary fl-box-head flex items-center gap-3">
            <i class="fa-solid fa-plus fl-t-brand"></i>
            <div>
                <h3 class="text-base font-semibold fl-t-strong">เพิ่มปีงบประมาณใหม่</h3>
                <p class="text-xs fl-t-sub pm-th">กรอกเฉพาะปี พ.ศ. — ระบบคำนวณช่วงวัน 1 ต.ค. ถึง 30 ก.ย. ให้อัตโนมัติตามสูตรมาตรฐาน</p>
            </div>
            <i class="fa-solid fa-chevron-down md-form-chevron" aria-hidden="true"></i>
        </summary>
        <form method="POST" action="<?php echo h(publicUrl('pm/settings/fiscal_year')); ?>" class="fl-box-body grid grid-cols-1 sm:grid-cols-3 gap-4">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">
            <div class="fl-field">
                <label for="f_year_be" class="cc-label">ปีงบประมาณ (พ.ศ.)</label>
                <input type="number" id="f_year_be" name="year_be" required min="2500" max="2700"
                       value="<?php echo (int)$fySuggestedNextYear; ?>" class="cc-input">
                <p class="text-xs fl-t-sub mt-1">เช่น <?php echo (int)$fySuggestedNextYear; ?> = 1 ต.ค. <?php echo (int)$fySuggestedNextYear - 1; ?> ถึง 30 ก.ย. <?php echo (int)$fySuggestedNextYear; ?> (พ.ศ.)</p>
            </div>
            <div class="fl-field sm:col-span-2">
                <label for="f_fy_note" class="cc-label">หมายเหตุ (ถ้ามี)</label>
                <input type="text" id="f_fy_note" name="note" maxlength="255" class="cc-input pm-th">
            </div>
            <div class="sm:col-span-3">
                <button type="submit" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i>
                    เพิ่มปีงบประมาณ
                </button>
            </div>
        </form>
    </details>

    <section class="fl-box overflow-hidden">
        <div class="fl-box-head flex items-center justify-between">
            <h3 class="text-base font-semibold fl-t-strong">ปีงบประมาณทั้งหมด (<?php echo count($fyRows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table" style="min-width: 780px;">
                <thead>
                    <tr>
                        <th class="pm-label">ปีงบประมาณ (พ.ศ.)</th>
                        <th class="pm-label">ช่วงวัน (พ.ศ.)</th>
                        <th class="pm-label text-center">สถานะ</th>
                        <th class="pm-label text-center">ปีปัจจุบัน</th>
                        <th class="pm-label text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($fyRows)): ?>
                    <tr><td colspan="5" class="text-center py-10 fl-t-sub pm-th">ยังไม่มีปีงบประมาณในระบบ</td></tr>
                    <?php else: foreach ($fyRows as $fyRow):
                        $fyYearBe    = (int)$fyRow['year_be'];
                        $fyIsCurrent = (int)$fyRow['is_current'] === 1;
                        $fyStatus    = (string)$fyRow['status'];
                        $fyTone      = $fyStatus === 'open' ? 'fl-tone-ok' : ($fyStatus === 'closed' ? 'fl-tone-warn' : 'fl-tone-neutral');
                    ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num"><?php echo $fyYearBe; ?></td>
                        <td class="pm-th whitespace-nowrap">
                            <?php echo h(thaiDate($fyRow['date_start'], false)); ?> &ndash; <?php echo h(thaiDate($fyRow['date_end'], false)); ?>
                        </td>
                        <td class="text-center">
                            <span class="fl-status <?php echo $fyTone; ?>"><?php echo h(fyStatusLabel($fyStatus)); ?></span>
                        </td>
                        <td class="text-center">
                            <?php if ($fyIsCurrent): ?>
                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-flag"></i> ปีปัจจุบัน</span>
                            <?php else: ?>
                                <form method="POST" action="<?php echo h(publicUrl('pm/settings/fiscal_year')); ?>"
                                      class="inline md-confirm-form"
                                      data-confirm-title="ยืนยันเปลี่ยนปีงบประมาณปัจจุบัน"
                                      data-confirm-msg="ยืนยันตั้งปีงบประมาณ <?php echo $fyYearBe; ?> เป็นปีปัจจุบัน? การเปลี่ยนปีปัจจุบันมีผลกับหน้าจอและเลขที่เอกสารใหม่ทั้งระบบ"
                                      data-confirm-btn="ตั้งเป็นปีปัจจุบัน"
                                      data-confirm-danger="1">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="action" value="set_current">
                                    <input type="hidden" name="year_be" value="<?php echo $fyYearBe; ?>">
                                    <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm" title="ตั้งเป็นปีปัจจุบัน">
                                        <i class="fa-solid fa-flag"></i> ตั้งเป็นปัจจุบัน
                                    </button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <form method="POST" action="<?php echo h(publicUrl('pm/settings/fiscal_year')); ?>"
                                      class="inline-flex items-center gap-1.5 md-fy-status-form"
                                      data-year-be="<?php echo $fyYearBe; ?>">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="action" value="set_status">
                                    <input type="hidden" name="year_be" value="<?php echo $fyYearBe; ?>">
                                    <select name="status" class="cc-select" style="padding: .35rem .6rem; font-size: .78rem; width: auto;" <?php echo $fyIsCurrent ? 'disabled' : ''; ?>>
                                        <option value="open" <?php echo $fyStatus === 'open' ? 'selected' : ''; ?>>เปิด</option>
                                        <option value="closed" <?php echo $fyStatus === 'closed' ? 'selected' : ''; ?>>ปิด</option>
                                        <option value="archived" <?php echo $fyStatus === 'archived' ? 'selected' : ''; ?>>เก็บถาวร</option>
                                    </select>
                                    <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm" <?php echo $fyIsCurrent ? 'disabled' : ''; ?>
                                            title="<?php echo $fyIsCurrent ? 'ปีปัจจุบันเปลี่ยนสถานะไม่ได้ ย้ายธงไปปีอื่นก่อน' : 'บันทึกสถานะ'; ?>">
                                        <i class="fa-solid fa-check"></i> บันทึก
                                    </button>
                                </form>
                            </div>
                            <?php if ($fyIsCurrent): ?>
                            <p class="text-[11px] mt-1" style="color: var(--warn-soft-ink);">
                                <i class="fa-solid fa-triangle-exclamation"></i> เป็นปีปัจจุบัน เปลี่ยนสถานะไม่ได้
                            </p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php else: ?>
    <!-- ============= ฟอร์มเพิ่ม/แก้ไข (ห่อใน <details> เปิดอัตโนมัติเมื่อแก้ไขหรือมี error) ============= -->
    <details id="mdFormDetails" class="fl-box overflow-hidden" <?php echo ($hasOldInput || $errorMsg !== null) ? 'open' : ''; ?>>
        <summary class="md-form-summary fl-box-head flex items-center gap-3">
            <i class="fa-solid fa-plus fl-t-brand"></i>
            <div>
                <h3 id="mdFormTitle" class="text-base font-semibold fl-t-strong">
                    <?php echo ($oldAction === 'update' && $oldId > 0) ? 'แก้ไข' . h($meta['label']) : 'เพิ่ม' . h($meta['label']) . 'ใหม่'; ?>
                </h3>
                <p class="text-xs fl-t-sub pm-th">กรอกข้อมูลแล้วกดบันทึก — แก้ไขได้ทุกเมื่อจากปุ่ม "แก้ไข" ในตารางด้านล่าง</p>
            </div>
            <i class="fa-solid fa-chevron-down md-form-chevron" aria-hidden="true"></i>
        </summary>
        <form method="POST" id="mdForm" class="fl-box-body grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            <?php echo csrfField(); ?>
            <input type="hidden" name="set" value="<?php echo h($set); ?>">
            <input type="hidden" name="action" id="mdAction" value="<?php echo h($oldAction); ?>">
            <input type="hidden" name="id" id="mdId" value="<?php echo (int)$oldId; ?>">

            <?php foreach ($formFields as $col):
                $spec = $fieldSpecs[$col] ?? ['label' => $col, 'type' => 'text'];
                $oldVal = $hasOldInput ? ($oldData[$col] ?? '') : '';
            ?>
                <?php if ($spec['type'] === 'checkbox'): ?>
                <?php $checked = $hasOldInput ? ((int)$oldVal === 1) : true; ?>
                <div class="fl-field flex items-center gap-2 pt-6">
                    <input type="hidden" name="is_active" value="0">
                    <input type="checkbox" id="f_is_active" name="is_active" value="1" <?php echo $checked ? 'checked' : ''; ?>
                           class="w-4 h-4 rounded">
                    <label for="f_is_active" class="text-sm fl-t cursor-pointer">เปิดใช้งาน</label>
                </div>
                <?php else: ?>
                <div class="fl-field">
                    <label for="f_<?php echo h($col); ?>" class="cc-label"><?php echo h($spec['label']); ?></label>
                    <input
                        type="<?php echo $spec['type'] === 'number' ? 'number' : 'text'; ?>"
                        id="f_<?php echo h($col); ?>"
                        name="<?php echo h($col); ?>"
                        value="<?php echo h((string)$oldVal); ?>"
                        <?php if ($spec['type'] === 'number'): ?>
                            min="<?php echo (int)($spec['min'] ?? 0); ?>"
                            <?php if (isset($spec['max'])): ?>max="<?php echo (int)$spec['max']; ?>"<?php endif; ?>
                            <?php if (isset($spec['step'])): ?>step="<?php echo h($spec['step']); ?>"<?php endif; ?>
                        <?php else: ?>
                            maxlength="<?php echo ($col === $codeCol) ? (int)($meta['code_max_length'] ?? 30) : 150; ?>"
                        <?php endif; ?>
                        <?php echo ($col === $codeCol || $col === $nameCol) ? 'required' : ''; ?>
                        class="cc-input">
                    <?php if (!empty($spec['note'])): ?>
                    <p class="text-[11px] fl-t-sub mt-1"><?php echo h($spec['note']); ?></p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            <?php endforeach; ?>

            <div class="flex items-end gap-2 sm:col-span-2 lg:col-span-3 pt-3 border-t fl-bd mt-1">
                <button type="submit" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i>
                    <span id="mdSubmitLabel"><?php echo ($oldAction === 'update' && $oldId > 0) ? 'บันทึกการแก้ไข' : 'เพิ่มรายการ'; ?></span>
                </button>
                <button type="button" id="mdCancelEdit" onclick="mdResetForm()"
                        class="cc-btn cc-btn-ghost <?php echo ($oldAction === 'update' && $oldId > 0) ? '' : 'hidden'; ?>">
                    <i class="fa-solid fa-xmark"></i> ยกเลิกการแก้ไข
                </button>
            </div>
        </form>
    </details>

    <!-- ============= ตารางรายการพร้อมช่องค้นหา ============= -->
    <section class="fl-box overflow-hidden">
        <div class="fl-box-head flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h3 class="text-base font-semibold fl-t-strong">
                    รายการ<?php echo h($meta['label']); ?>
                    <span id="mdRowCount" class="text-xs font-normal fl-t-sub pm-num">(<?php echo count($rows); ?>)</span>
                </h3>
            </div>
            <?php if (!empty($rows)): ?>
            <div class="w-full sm:w-72">
                <label for="mdSearchInput" class="sr-only">ค้นหารายการ</label>
                <input type="search" id="mdSearchInput" class="cc-input" placeholder="ค้นหารหัสหรือชื่อ...">
            </div>
            <?php endif; ?>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[720px]" id="mdDataTable">
                <thead>
                    <tr>
                        <th class="pm-label">รหัส</th>
                        <th class="pm-label"><?php echo $isOrgSignatories ? 'ชื่อ-สกุลผู้ลงนาม' : 'ชื่อภาษาไทย'; ?></th>
                        <?php if ($isOrgSignatories): ?>
                        <th class="pm-label">ตำแหน่ง</th>
                        <?php endif; ?>
                        <?php if ($isAssetCategories): ?>
                        <th class="pm-label text-right">อายุใช้งาน (ปี)</th>
                        <th class="pm-label text-right">มูลค่าซาก (%)</th>
                        <?php endif; ?>
                        <?php if ($isDocTypes): ?>
                        <th class="pm-label">Prefix</th>
                        <th class="pm-label">รูปแบบเลขที่</th>
                        <th class="pm-label text-right">จำนวนหลัก</th>
                        <th class="pm-label">โมดูล</th>
                        <?php endif; ?>
                        <th class="pm-label text-right">ลำดับ</th>
                        <th class="pm-label text-center">สถานะ</th>
                        <th class="pm-label text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="<?php echo $isAssetCategories ? 7 : ($isDocTypes ? 9 : ($isOrgSignatories ? 6 : 5)); ?>" class="text-center py-10 fl-t-sub pm-th">
                        ยังไม่มีข้อมูลใน<?php echo h($meta['label']); ?>
                    </td></tr>
                    <?php else: foreach ($rows as $row):
                        $id          = (int)$row['id'];
                        $active      = (int)$row['is_active'] === 1;
                        $inUse       = $inUseMap[$id] ?? false;
                        $blockOff    = $active && $inUse;
                        $displayName = $nameCol !== null ? ($row[$nameCol] ?? '') : ($row['fullname'] ?? '-');
                    ?>
                    <tr class="md-data-row">
                        <td class="font-medium fl-t-strong font-mono text-xs pm-num"><?php echo h((string)$row[$codeCol]); ?></td>
                        <td class="pm-th"><?php echo h((string)$displayName); ?></td>
                        <?php if ($isOrgSignatories): ?>
                        <td class="pm-th"><?php echo h((string)($row['position_title'] ?? '-')); ?></td>
                        <?php endif; ?>
                        <?php if ($isAssetCategories): ?>
                        <td class="pm-num-r"><?php echo (int)$row['default_life_years']; ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['default_salvage_rate'], 2); ?></td>
                        <?php endif; ?>
                        <?php if ($isDocTypes): ?>
                        <td><?php echo h((string)$row['prefix']); ?></td>
                        <td class="font-mono text-xs"><?php echo h((string)$row['format_pattern']); ?></td>
                        <td class="pm-num-r"><?php echo (int)$row['number_padding']; ?></td>
                        <td><?php echo h((string)$row['module']); ?></td>
                        <?php endif; ?>
                        <td class="pm-num-r fl-t-sub"><?php echo (int)$row['sort_order']; ?></td>
                        <td class="text-center">
                            <?php if ($active): ?>
                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> เปิดใช้งาน</span>
                            <?php else: ?>
                                <span class="fl-status fl-tone-neutral"><i class="fa-solid fa-circle-xmark"></i> ปิดใช้งาน</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm"
                                        data-row="<?php echo h(json_encode($row, JSON_UNESCAPED_UNICODE)); ?>"
                                        onclick="mdEdit(JSON.parse(this.dataset.row))">
                                    <i class="fa-solid fa-pen"></i> แก้ไข
                                </button>
                                <form method="POST"
                                      class="inline<?php echo ($active && !$blockOff) ? ' md-confirm-form' : ''; ?>"
                                      <?php if ($active && !$blockOff): ?>
                                      data-confirm-title="ยืนยันปิดใช้งานรายการ"
                                      data-confirm-msg="<?php echo h('ยืนยันปิดใช้งาน "' . $displayName . '" (' . $row[$codeCol] . ')? รายการที่ปิดใช้งานจะไม่แสดงให้เลือกในเอกสารใหม่'); ?>"
                                      data-confirm-btn="ปิดใช้งาน"
                                      data-confirm-danger="1"
                                      <?php endif; ?>>
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="set" value="<?php echo h($set); ?>">
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="id" value="<?php echo $id; ?>">
                                    <input type="hidden" name="active" value="<?php echo $active ? 0 : 1; ?>">
                                    <?php if ($active): ?>
                                    <button type="submit" class="cc-btn cc-btn-danger cc-btn-sm" <?php echo $blockOff ? 'disabled' : ''; ?>
                                            title="<?php echo $blockOff ? h("ปิดใช้งานไม่ได้ — {$meta['label']}นี้ถูกใช้งานอยู่ในระบบแล้ว") : 'ปิดใช้งานรายการนี้'; ?>">
                                        <i class="fa-solid fa-toggle-off"></i> ปิดใช้งาน
                                    </button>
                                    <?php else: ?>
                                    <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm" title="เปิดใช้งานรายการนี้">
                                        <i class="fa-solid fa-toggle-on"></i> เปิดใช้งาน
                                    </button>
                                    <?php endif; ?>
                                </form>
                            </div>
                            <?php if ($blockOff): ?>
                            <p class="text-[11px] mt-1" style="color: var(--warn-soft-ink);">
                                <i class="fa-solid fa-triangle-exclamation"></i> ถูกใช้งานอยู่ ปิดไม่ได้
                            </p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                    <tr id="mdSearchEmptyRow" class="hidden">
                        <td colspan="<?php echo $isAssetCategories ? 7 : ($isDocTypes ? 9 : ($isOrgSignatories ? 6 : 5)); ?>" class="text-center py-8 fl-t-sub pm-th">
                            ไม่พบรายการที่ตรงกับคำค้นหา
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
</div>

<script>
function mdEdit(row) {
    var details = document.getElementById('mdFormDetails');
    if (details) { details.open = true; }

    document.getElementById('mdAction').value = 'update';
    document.getElementById('mdId').value = row.id;
    document.getElementById('mdFormTitle').textContent = 'แก้ไข<?php echo h($meta['label'] ?? ''); ?>';
    document.getElementById('mdSubmitLabel').textContent = 'บันทึกการแก้ไข';
    document.getElementById('mdCancelEdit').classList.remove('hidden');

    <?php foreach ($formFields as $col): if ($col === 'is_active'): ?>
    document.getElementById('f_is_active').checked = !!(parseInt(row.is_active, 10) === 1);
    <?php else: ?>
    (function () {
        var el = document.getElementById('f_<?php echo $col; ?>');
        if (el) { el.value = (row['<?php echo $col; ?>'] === null || row['<?php echo $col; ?>'] === undefined) ? '' : row['<?php echo $col; ?>']; }
    })();
    <?php endif; endforeach; ?>

    var form = document.getElementById('mdForm');
    if (form) {
        form.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
    }
}

function mdResetForm() {
    var form = document.getElementById('mdForm');
    if (!form) { return; }
    form.reset();
    document.getElementById('mdAction').value = 'create';
    document.getElementById('mdId').value = '0';
    document.getElementById('mdFormTitle').textContent = 'เพิ่ม<?php echo h($meta['label'] ?? ''); ?>ใหม่';
    document.getElementById('mdSubmitLabel').textContent = 'เพิ่มรายการ';
    document.getElementById('mdCancelEdit').classList.add('hidden');
}

(function () {
    // ค้นหาในตารางข้อมูลหลักแบบ client-side
    var searchInput = document.getElementById('mdSearchInput');
    var dataRows = Array.from(document.querySelectorAll('tr.md-data-row'));
    var emptyRow = document.getElementById('mdSearchEmptyRow');
    var countEl = document.getElementById('mdRowCount');

    if (searchInput && dataRows.length > 0) {
        searchInput.addEventListener('input', function () {
            var q = searchInput.value.trim().toLowerCase();
            var visible = 0;
            dataRows.forEach(function (tr) {
                var match = (q === '') || (tr.textContent.toLowerCase().indexOf(q) !== -1);
                tr.style.display = match ? '' : 'none';
                if (match) { visible++; }
            });
            if (emptyRow) {
                emptyRow.classList.toggle('hidden', visible > 0);
            }
            if (countEl) {
                countEl.textContent = '(' + visible + (q !== '' ? ' / ' + dataRows.length : '') + ')';
            }
        });
    }

    // ยืนยันด้วย pmConfirm() สำหรับตั้งปีงบปัจจุบันและปิดใช้งานรายการข้อมูลหลัก
    document.querySelectorAll('form.md-confirm-form').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            window.pmConfirm(
                form.dataset.confirmMsg || 'ยืนยันการดำเนินการนี้?',
                {
                    title: form.dataset.confirmTitle || 'ยืนยัน',
                    confirmText: form.dataset.confirmBtn || 'ยืนยัน',
                    danger: form.dataset.confirmDanger === '1',
                }
            ).then(function (ok) {
                if (ok) { form.submit(); }
            });
        });
    });

    // ยืนยันด้วย pmConfirm() ก่อนเปลี่ยนสถานะปีงบประมาณ
    document.querySelectorAll('form.md-fy-status-form').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var yearBe = form.dataset.yearBe || '';
            var sel = form.querySelector('select[name="status"]');
            var statusLabel = sel && sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].text : '';
            var isDanger = sel && (sel.value === 'closed' || sel.value === 'archived');
            window.pmConfirm(
                'ยืนยันเปลี่ยนสถานะปีงบประมาณ ' + yearBe + ' เป็น "' + statusLabel + '"?',
                {
                    title: 'ยืนยันเปลี่ยนสถานะปีงบประมาณ',
                    confirmText: 'บันทึกสถานะ',
                    danger: isDanger,
                }
            ).then(function (ok) {
                if (ok) { form.submit(); }
            });
        });
    });
})();
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
