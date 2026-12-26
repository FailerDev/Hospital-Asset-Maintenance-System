<?php
// public/pm/document/form.php — จัดการแม่แบบเอกสาร (F01 Task 4, แผนสุดท้ายของ F01)
//
// *** สองโหมดในไฟล์เดียว — แยกด้วย $_GET['id'] ***
//   ไม่มี id (หรือ <= 0): โหมดรายการ — ตัวกรอง is_active + ตาราง templateList() พร้อมฟอร์มสร้างแม่แบบใหม่
//   มี id: โหมดดูรายละเอียดแม่แบบฉบับเดียว — แก้เนื้อหาด้วย HTML/Quill.js, จัดการ placeholder fields, เปิด/ปิดใช้งาน
//
// *** โหลดข้อมูลและตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ ***
$pageTitle = 'จัดการแม่แบบเอกสาร';
require __DIR__ . '/../../../src/init.php';

requirePermission('document.template.manage');

require_once __DIR__ . '/../../../src/modules/documents/templates.php';
require_once __DIR__ . '/../../../src/modules/documents/template_engine.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * meta ของสถานะการใช้งานหนึ่งสถานะ (สี/ข้อความ/ไอคอน) — doc_templates.is_active มีแค่ 0/1
 */
function tplActiveMeta(bool $isActive): array
{
    return $isActive
        ? ['label' => 'ใช้งานอยู่', 'class' => 'fl-tone-ok', 'icon' => 'fa-circle-check']
        : ['label' => 'ปิดใช้งาน', 'class' => 'fl-tone-neutral', 'icon' => 'fa-circle-xmark'];
}

/**
 * ป้ายชื่อขนาดกระดาษ — doc_templates.paper_size มีแค่ A4/A4-landscape
 */
function tplPaperSizeLabel(string $paperSize): string
{
    return $paperSize === 'A4-landscape' ? 'A4 (แนวนอน)' : 'A4 (แนวตั้ง)';
}

$userId     = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$templateId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$error      = null;

// ค่าเดิมของฟอร์มสร้างแม่แบบ/เพิ่ม field กรณี validation error
$oldCreate = ['code' => '', 'name_th' => '', 'paper_size' => 'A4'];
$oldField  = ['field_key' => '', 'label_th' => '', 'is_loop' => false];

// ---------------------------------------------------------------------------
// รับ POST ทั้งห้าชนิด (สร้างแม่แบบใหม่ / เปิด-ปิดใช้งาน / บันทึกเนื้อหา / เพิ่ม field / ลบ field)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create') {
        $oldCreate = [
            'code'       => (string)($_POST['code'] ?? ''),
            'name_th'    => (string)($_POST['name_th'] ?? ''),
            'paper_size' => (string)($_POST['paper_size'] ?? 'A4'),
        ];
    } elseif ($action === 'add_field') {
        $oldField = [
            'field_key' => (string)($_POST['field_key'] ?? ''),
            'label_th'  => (string)($_POST['label_th'] ?? ''),
            'is_loop'   => isset($_POST['is_loop']),
        ];
    }

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if ($action !== 'create') {
            $templateId = (int)($_POST['id'] ?? 0);
        }
    } elseif ($action === 'create') {
        try {
            $data = [
                'code'       => $_POST['code'] ?? '',
                'name_th'    => $_POST['name_th'] ?? '',
                'paper_size' => $_POST['paper_size'] ?? 'A4',
                'body_html'  => '',
            ];

            $newId = createTemplate($data, $userId);
            $_SESSION['tpl_success'] = 'สร้างแม่แบบเอกสารใหม่เรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/document/form?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            error_log('form.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('form.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'toggle_active') {
        $templateId   = (int)($_POST['id'] ?? 0);
        $newActive    = ((string)($_POST['active'] ?? '1')) === '1';
        $redirectMode = (string)($_POST['redirect_mode'] ?? 'detail');
        if (!in_array($redirectMode, ['list', 'detail'], true)) {
            $redirectMode = 'detail';
        }
        $filterBack = (string)($_POST['filter'] ?? '');
        if (!in_array($filterBack, ['', '0', '1'], true)) {
            $filterBack = '';
        }

        try {
            setTemplateActive($templateId, $newActive);
            $_SESSION['tpl_success'] = $newActive
                ? 'เปิดใช้งานแม่แบบเรียบร้อยแล้ว'
                : 'ปิดใช้งานแม่แบบเรียบร้อยแล้ว';

            if ($redirectMode === 'list') {
                $target = 'pm/document/form' . ($filterBack !== '' ? '?is_active=' . $filterBack : '');
            } else {
                $target = 'pm/document/form?id=' . $templateId;
            }
            header('Location: ' . publicUrl($target));
            exit;
        } catch (PDOException $e) {
            error_log('form.php (toggle_active): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('form.php (toggle_active): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'update_body') {
        $templateId = (int)($_POST['id'] ?? 0);
        try {
            $existingTpl = templateGet($templateId);
            if ($existingTpl === null) {
                throw new InvalidArgumentException("ไม่พบแม่แบบรหัส {$templateId}");
            }
            $bodyHtml = sanitizeTemplateHtml((string)($_POST['body_html'] ?? ''));
            validateTemplateSyntax($bodyHtml, $existingTpl['fields'] ?? []);
            updateTemplateBody($templateId, $bodyHtml, $userId);

            $_SESSION['tpl_success'] = 'บันทึกเนื้อหาแม่แบบเรียบร้อยแล้ว (เพิ่มเวอร์ชันอัตโนมัติ)';
            header('Location: ' . publicUrl('pm/document/form?id=' . $templateId));
            exit;
        } catch (PDOException $e) {
            error_log('form.php (update_body): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('form.php (update_body): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'add_field') {
        $templateId = (int)($_POST['id'] ?? 0);
        try {
            $field = [
                'field_key' => $_POST['field_key'] ?? '',
                'label_th'  => $_POST['label_th'] ?? '',
                'is_loop'   => isset($_POST['is_loop']) ? 1 : 0,
            ];
            addTemplateField($templateId, $field, $userId);

            $_SESSION['tpl_success'] = 'เพิ่ม placeholder เรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/document/form?id=' . $templateId));
            exit;
        } catch (PDOException $e) {
            error_log('form.php (add_field): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('form.php (add_field): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'remove_field') {
        $templateId = (int)($_POST['id'] ?? 0);
        try {
            $fieldId = (int)($_POST['field_id'] ?? 0);
            removeTemplateField($fieldId, $templateId);

            $_SESSION['tpl_success'] = 'ลบ placeholder เรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/document/form?id=' . $templateId));
            exit;
        } catch (PDOException $e) {
            error_log('form.php (remove_field): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('form.php (remove_field): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

$successMsg = $_SESSION['tpl_success'] ?? null;
unset($_SESSION['tpl_success']);

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดที่นี่ — ก่อน include header.php เสมอ
// =============================================================================
$template     = null;
$loadError    = null;
$rows         = [];
$activeFilter = (string)($_GET['is_active'] ?? '');

if ($templateId <= 0) {
    try {
        $listFilter = [];
        if (in_array($activeFilter, ['0', '1'], true)) {
            $listFilter['is_active'] = (int)$activeFilter;
        }
        $rows = templateList($listFilter);
    } catch (PDOException $e) {
        error_log('form.php (load list): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} else {
    try {
        $template = templateGet($templateId);
    } catch (PDOException $e) {
        error_log('form.php (load detail): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลแม่แบบนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $template === null) {
        http_response_code(404);
    }
}

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .tpl-form-summary { cursor: pointer; list-style: none; }
    .tpl-form-summary::-webkit-details-marker { display: none; }
    .tpl-form-summary::marker { content: ""; }
    .tpl-form-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .tpl-form-summary .tpl-form-chevron { transform: rotate(180deg); }

    .tpl-placeholder-panel { display: flex; flex-wrap: wrap; gap: .5rem; margin-bottom: .75rem; }
    .tpl-placeholder-btn {
        background: var(--t-gold);
        color: var(--k-gold);
        border: 1px solid var(--border);
        border-radius: 8px;
        padding: .35rem .65rem;
        font-size: .75rem;
        font-weight: 500;
        cursor: pointer;
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        transition: opacity .15s ease;
    }
    .tpl-placeholder-btn:hover { opacity: .85; }

    #tplEditor { border-bottom-left-radius: 10px; border-bottom-right-radius: 10px; min-height: 400px; background: var(--surface); color: var(--ink); }
    .ql-toolbar.ql-snow { border-top-left-radius: 10px; border-top-right-radius: 10px; border-color: var(--border); background: var(--sunken); }
    .ql-container.ql-snow { border-color: var(--border); }
    .dark .ql-snow .ql-stroke { stroke: var(--ink); }
    .dark .ql-snow .ql-fill { fill: var(--ink); }
    .dark .ql-snow .ql-picker { color: var(--ink); }
</style>

<?php if ($templateId <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: รายการแม่แบบทั้งหมด + ฟอร์มสร้างแม่แบบใหม่
     ===================================================================== -->
<div class="space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'จัดการแม่แบบเอกสาร'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-semibold fl-t-strong tracking-tight">จัดการแม่แบบเอกสาร</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">สร้างและแก้ไขแม่แบบสำหรับพิมพ์เอกสาร กำหนด placeholder ที่แทนค่าได้อัตโนมัติเมื่อพิมพ์เอกสารจริง</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost shrink-0">
            <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
        </a>
    </div>

    <?php if ($successMsg !== null): echo renderFlash('ok', $successMsg); endif; ?>
    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>
    <?php if ($loadError !== null): echo renderFlash('bad', $loadError); endif; ?>

    <!-- ============= ตัวกรองสถานะการใช้งาน ============= -->
    <section class="fl-box">
        <div class="fl-box-body">
            <form method="GET" action="<?php echo h(publicUrl('pm/document/form')); ?>"
                  class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                <div class="fl-field">
                    <label for="fltActive" class="cc-label">สถานะการใช้งาน</label>
                    <select id="fltActive" name="is_active" class="cc-select">
                        <option value="" <?php echo $activeFilter === '' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <option value="1" <?php echo $activeFilter === '1' ? 'selected' : ''; ?>>ใช้งานอยู่</option>
                        <option value="0" <?php echo $activeFilter === '0' ? 'selected' : ''; ?>>ปิดใช้งาน</option>
                    </select>
                </div>
                <div class="flex items-center gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-magnifying-glass"></i> ค้นหา</button>
                    <a href="<?php echo h(publicUrl('pm/document/form')); ?>" class="cc-btn cc-btn-ghost"><i class="fa-solid fa-rotate-left"></i> ล้างตัวกรอง</a>
                </div>
            </form>
        </div>
    </section>

    <!-- ============= ฟอร์มสร้างแม่แบบใหม่ ============= -->
    <details id="tplFormDetails" class="fl-box overflow-hidden" <?php echo $error !== null ? 'open' : ''; ?>>
        <summary class="tpl-form-summary fl-box-head flex items-center gap-3">
            <i class="fa-solid fa-plus fl-t-brand"></i>
            <div>
                <h3 class="text-base font-semibold fl-t-strong">สร้างแม่แบบใหม่</h3>
                <p class="text-xs fl-t-sub pm-th">กำหนดรหัสและชื่อแม่แบบก่อน — เนื้อหาและ placeholder แก้ไขเพิ่มเติมได้ในหน้ารายละเอียดหลังสร้าง</p>
            </div>
            <i class="fa-solid fa-chevron-down tpl-form-chevron" aria-hidden="true"></i>
        </summary>

        <form method="POST" id="tplCreateForm" action="<?php echo h(publicUrl('pm/document/form')); ?>" class="fl-box-body space-y-4">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="fl-field">
                    <label for="f_code" class="cc-label">รหัสแม่แบบ (code)</label>
                    <input type="text" id="f_code" name="code" required maxlength="50"
                           pattern="[a-z0-9_]+" placeholder="เช่น po_contract"
                           value="<?php echo h($oldCreate['code']); ?>"
                           title="ตัวอักษรภาษาอังกฤษพิมพ์เล็ก ตัวเลข หรือ _ เท่านั้น"
                           class="cc-input">
                </div>
                <div class="fl-field">
                    <label for="f_paper_size" class="cc-label">ขนาดกระดาษ</label>
                    <select id="f_paper_size" name="paper_size" class="cc-select">
                        <option value="A4" <?php echo $oldCreate['paper_size'] !== 'A4-landscape' ? 'selected' : ''; ?>>A4 (แนวตั้ง)</option>
                        <option value="A4-landscape" <?php echo $oldCreate['paper_size'] === 'A4-landscape' ? 'selected' : ''; ?>>A4 (แนวนอน)</option>
                    </select>
                </div>
                <div class="fl-field sm:col-span-2">
                    <label for="f_name_th" class="cc-label">ชื่อแม่แบบ</label>
                    <input type="text" id="f_name_th" name="name_th" required maxlength="255"
                           value="<?php echo h($oldCreate['name_th']); ?>"
                           class="cc-input pm-th" placeholder="เช่น สัญญาจ้างเหมาบริการ">
                </div>
            </div>

            <div>
                <button type="submit" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i> สร้างแม่แบบ
                </button>
            </div>
        </form>
    </details>

    <!-- ============= ตารางรายการแม่แบบ ============= -->
    <section class="fl-box overflow-hidden">
        <div class="fl-box-head flex items-center justify-between">
            <h3 class="text-base font-semibold fl-t-strong">รายการแม่แบบ (<?php echo count($rows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[820px]">
                <thead>
                    <tr>
                        <th class="pm-label">รหัส (code)</th>
                        <th class="pm-label">ชื่อแม่แบบ</th>
                        <th class="pm-label">ขนาดกระดาษ</th>
                        <th class="pm-label text-right">เวอร์ชัน</th>
                        <th class="pm-label">สถานะ</th>
                        <th class="pm-label text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="6" class="text-center py-10 fl-t-sub pm-th">ยังไม่มีแม่แบบเอกสาร</td></tr>
                    <?php else: foreach ($rows as $row):
                        $meta = tplActiveMeta((bool)$row['is_active']);
                        $nextActive = $row['is_active'] ? '0' : '1';
                    ?>
                    <tr>
                        <td class="font-medium fl-t-strong pm-num font-mono text-xs"><?php echo h($row['code']); ?></td>
                        <td class="pm-th"><?php echo h($row['name_th']); ?></td>
                        <td><?php echo h(tplPaperSizeLabel($row['paper_size'])); ?></td>
                        <td class="pm-num-r">v<?php echo (int)$row['version']; ?></td>
                        <td>
                            <span class="fl-status <?php echo $meta['class']; ?>">
                                <i class="fa-solid <?php echo $meta['icon']; ?>"></i> <?php echo $meta['label']; ?>
                            </span>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <a href="<?php echo h(publicUrl('pm/document/form?id=' . (int)$row['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                    <i class="fa-solid fa-circle-info"></i> ดูรายละเอียด
                                </a>
                                <form method="POST" action="<?php echo h(publicUrl('pm/document/form')); ?>" class="inline-block">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                    <input type="hidden" name="active" value="<?php echo h($nextActive); ?>">
                                    <input type="hidden" name="redirect_mode" value="list">
                                    <input type="hidden" name="filter" value="<?php echo h($activeFilter); ?>">
                                    <?php if ($row['is_active']): ?>
                                    <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm">
                                        <i class="fa-solid fa-toggle-off"></i> ปิดใช้งาน
                                    </button>
                                    <?php else: ?>
                                    <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm">
                                        <i class="fa-solid fa-toggle-on"></i> เปิดใช้งาน
                                    </button>
                                    <?php endif; ?>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: รายละเอียดแม่แบบฉบับเดียว
     ===================================================================== -->
<div class="space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'จัดการแม่แบบเอกสาร', 'href' => publicUrl('pm/document/form')],
        ['label' => $template !== null ? (string)$template['code'] : 'ไม่พบแม่แบบ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-semibold fl-t-strong tracking-tight">รายละเอียดแม่แบบเอกสาร</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">แก้ไขเนื้อหาแม่แบบและจัดการ placeholder ที่ใช้แทนค่าอัตโนมัติตอนพิมพ์เอกสารจริง</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/document/form')); ?>" class="cc-btn cc-btn-ghost shrink-0">
            <i class="fa-solid fa-arrow-left"></i> กลับไปรายการแม่แบบ
        </a>
    </div>

    <?php if ($successMsg !== null): echo renderFlash('ok', $successMsg); endif; ?>
    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>

    <?php if ($loadError !== null): ?>
        <section class="fl-box">
            <div class="fl-box-body">
                <div class="fl-empty">
                    <i class="fa-solid fa-circle-exclamation text-3xl mb-2" style="color: var(--danger-soft-ink);"></i>
                    <p class="fl-t-sub"><?php echo h($loadError); ?></p>
                </div>
            </div>
        </section>
    <?php elseif ($template === null): ?>
        <section class="fl-box">
            <div class="fl-box-body">
                <div class="fl-empty">
                    <i class="fa-solid fa-file-circle-question text-3xl mb-2 fl-t-sub"></i>
                    <p class="fl-t-sub pm-th">ไม่พบแม่แบบนี้ หรือถูกลบไปแล้ว</p>
                    <div class="mt-4">
                        <a href="<?php echo h(publicUrl('pm/document/form')); ?>" class="cc-btn cc-btn-ghost">
                            <i class="fa-solid fa-arrow-left"></i> กลับไปรายการแม่แบบ
                        </a>
                    </div>
                </div>
            </div>
        </section>
    <?php else:
        $meta = tplActiveMeta((bool)$template['is_active']);
        $nextActive = $template['is_active'] ? '0' : '1';
    ?>

    <!-- ============= ข้อมูลหัวแม่แบบ ============= -->
    <section class="fl-box">
        <div class="fl-box-head flex flex-wrap items-center justify-between gap-3">
            <span class="text-lg font-semibold fl-t-strong font-mono"><?php echo h($template['code']); ?></span>
            <span class="fl-status <?php echo $meta['class']; ?>">
                <i class="fa-solid <?php echo $meta['icon']; ?>"></i> <?php echo $meta['label']; ?>
            </span>
        </div>
        <div class="fl-box-body space-y-4">
            <dl class="fl-details">
                <dt>ชื่อแม่แบบ</dt>
                <dd class="pm-th"><?php echo h($template['name_th']); ?></dd>

                <dt>ขนาดกระดาษ</dt>
                <dd><?php echo h(tplPaperSizeLabel($template['paper_size'])); ?></dd>

                <dt>เวอร์ชัน</dt>
                <dd class="pm-num">v<?php echo (int)$template['version']; ?></dd>
            </dl>
            <form method="POST" action="<?php echo h(publicUrl('pm/document/form')); ?>">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="toggle_active">
                <input type="hidden" name="id" value="<?php echo (int)$template['id']; ?>">
                <input type="hidden" name="active" value="<?php echo h($nextActive); ?>">
                <input type="hidden" name="redirect_mode" value="detail">
                <?php if ($template['is_active']): ?>
                <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-toggle-off"></i> ปิดใช้งานแม่แบบนี้
                </button>
                <?php else: ?>
                <button type="submit" class="cc-btn cc-btn-primary cc-btn-sm">
                    <i class="fa-solid fa-toggle-on"></i> เปิดใช้งานแม่แบบนี้
                </button>
                <?php endif; ?>
            </form>
        </div>
    </section>

    <?php
        $editorBodyHtml = ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'update_body' && $error !== null)
            ? sanitizeTemplateHtml((string)($_POST['body_html'] ?? ''))
            : sanitizeTemplateHtml((string)$template['body_html']);
        $hasTableOrLoop = (stripos($editorBodyHtml, '<table') !== false) || (strpos($editorBodyHtml, '{{#') !== false);
    ?>
    <!-- ============= ตัวแก้ไขเนื้อหา (HTML Source Mode + Quill.js WYSIWYG) ============= -->
    <link rel="stylesheet" href="assets/js/quill/quill.snow.css">
    <section class="fl-box">
        <div class="fl-box-head flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h3 class="text-base font-semibold fl-t-strong">เนื้อหาแม่แบบ</h3>
                <p class="text-xs fl-t-sub pm-th">คลิกปุ่ม placeholder ด้านล่างเพื่อแทรกตำแหน่งที่ระบบจะแทนค่าอัตโนมัติตอนพิมพ์เอกสารจริง — บันทึกแล้วเวอร์ชันของแม่แบบจะเพิ่มขึ้นอัตโนมัติ</p>
            </div>
            <div class="fl-segmented shrink-0">
                <button type="button" id="tplModeSourceBtn" class="<?php echo $hasTableOrLoop ? 'fl-on' : ''; ?>">
                    <i class="fa-solid fa-code mr-1"></i> โหมด HTML
                </button>
                <button type="button" id="tplModeVisualBtn" class="<?php echo !$hasTableOrLoop ? 'fl-on' : ''; ?>">
                    <i class="fa-solid fa-pen-nib mr-1"></i> โหมด WYSIWYG
                </button>
                <button type="button" id="tplModePreviewBtn">
                    <i class="fa-solid fa-eye mr-1"></i> ตัวอย่าง
                </button>
            </div>
        </div>

        <div class="fl-box-body space-y-4">
            <?php if ($hasTableOrLoop): ?>
            <?php echo renderFlash('warn', 'แม่แบบนี้มีตาราง (<table>) หรือบล็อกวนซ้ำ ({{#...}}) — ระบบเปิดเป็นโหมด HTML โดยอัตโนมัติเพื่อรักษาโครงสร้างตารางและบล็อกวนซ้ำไม่ให้เสียหาย'); ?>
            <?php endif; ?>

            <form id="tplBodyForm" method="post" action="<?php echo h(publicUrl('pm/document/form')); ?>">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="update_body">
                <input type="hidden" name="id" value="<?php echo (int)$template['id']; ?>">
                <input type="hidden" name="body_html" id="tplBodyHtmlInput">

                <div id="tplEditorPlaceholders" class="tpl-placeholder-panel">
                    <?php if (empty($template['fields'])): ?>
                    <span class="text-xs fl-t-sub pm-th">ยังไม่มี placeholder — เพิ่มได้ในส่วนด้านล่าง</span>
                    <?php endif; ?>
                    <?php foreach ($template['fields'] as $field): ?>
                        <button type="button" class="tpl-placeholder-btn"
                                data-key="<?php echo h($field['field_key']); ?>"
                                data-loop="<?php echo $field['is_loop'] ? '1' : '0'; ?>">
                            <?php echo h($field['label_th']); ?>
                            (<?php echo $field['is_loop'] ? h('{{#' . $field['field_key'] . '}}') : h('{{' . $field['field_key'] . '}}'); ?>)
                        </button>
                    <?php endforeach; ?>
                </div>

                <div id="tplSourceWrap" style="<?php echo $hasTableOrLoop ? '' : 'display:none;'; ?>">
                    <textarea id="tplSourceEditor" rows="18" class="cc-textarea w-full text-xs font-mono leading-relaxed"
                              style="min-height:400px;"><?php echo h($editorBodyHtml); ?></textarea>
                </div>

                <div id="tplVisualWrap" style="<?php echo !$hasTableOrLoop ? '' : 'display:none;'; ?>">
                    <div id="tplEditor"><?php echo !$hasTableOrLoop ? $editorBodyHtml : ''; ?></div>
                </div>

                <div id="tplPreviewWrap" class="rounded-lg border fl-bd p-6" style="display:none; min-height:400px; background: var(--surface);">
                    <div id="tplPreviewBox"></div>
                </div>

                <div class="mt-4">
                    <button type="submit" id="tplSaveBodyBtn" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk"></i> บันทึกเนื้อหา (เพิ่มเวอร์ชัน)
                    </button>
                </div>
            </form>
        </div>
    </section>

    <script src="assets/js/quill/quill.min.js"></script>
    <script>
    (function () {
        var currentMode = <?php echo $hasTableOrLoop ? "'source'" : "'visual'"; ?>;
        var sourceEl = document.getElementById('tplSourceEditor');
        var sourceWrap = document.getElementById('tplSourceWrap');
        var visualWrap = document.getElementById('tplVisualWrap');
        var previewWrap = document.getElementById('tplPreviewWrap');
        var previewBox = document.getElementById('tplPreviewBox');
        var btnSource = document.getElementById('tplModeSourceBtn');
        var btnVisual = document.getElementById('tplModeVisualBtn');
        var btnPreview = document.getElementById('tplModePreviewBtn');
        var quill = null;

        function ensureQuill() {
            if (quill) { return quill; }
            quill = new Quill('#tplEditor', {
                theme: 'snow',
                modules: {
                    toolbar: [
                        ['bold', 'italic', 'underline'],
                        [{ list: 'ordered' }, { list: 'bullet' }],
                        [{ align: [] }],
                        ['link'],
                        ['clean']
                    ]
                }
            });
            return quill;
        }

        if (currentMode === 'visual') {
            ensureQuill();
        }

        function setActiveBtn(activeBtn) {
            [btnSource, btnVisual, btnPreview].forEach(function (b) {
                b.classList.toggle('fl-on', b === activeBtn);
            });
        }

        function getCurrentHtml() {
            if (currentMode === 'visual' && quill) {
                return quill.root.innerHTML;
            }
            return sourceEl.value;
        }

        function switchToVisual(html) {
            var q = ensureQuill();
            q.clipboard.dangerouslyPasteHTML(html);
            currentMode = 'visual';
            sourceWrap.style.display = 'none';
            visualWrap.style.display = '';
            previewWrap.style.display = 'none';
            setActiveBtn(btnVisual);
        }

        btnSource.addEventListener('click', function () {
            if (currentMode === 'visual' && quill) {
                sourceEl.value = quill.root.innerHTML;
            }
            currentMode = 'source';
            sourceWrap.style.display = '';
            visualWrap.style.display = 'none';
            previewWrap.style.display = 'none';
            setActiveBtn(btnSource);
        });

        btnVisual.addEventListener('click', function () {
            if (currentMode === 'visual') { return; }
            var html = sourceEl.value;
            if (/<table/i.test(html) || /\{\{#/.test(html)) {
                window.pmConfirm(
                    'แม่แบบนี้มีตารางหรือบล็อกวนซ้ำ โหมด WYSIWYG อาจทำให้โครงสร้างตารางและบล็อกวนซ้ำเสียหาย ยืนยันสลับหรือไม่?',
                    { title: 'ยืนยันสลับโหมดแก้ไข', confirmText: 'สลับโหมด', danger: true }
                ).then(function (ok) {
                    if (ok) { switchToVisual(html); }
                });
                return;
            }
            switchToVisual(html);
        });

        btnPreview.addEventListener('click', function () {
            if (currentMode === 'visual' && quill) {
                sourceEl.value = quill.root.innerHTML;
            }
            var doc = new DOMParser().parseFromString(sourceEl.value, 'text/html');
            doc.querySelectorAll('script,style,iframe,object,embed,svg,math,form').forEach(function (n) { n.remove(); });
            doc.querySelectorAll('*').forEach(function (el) {
                Array.from(el.attributes).forEach(function (attr) {
                    if (/^on/i.test(attr.name) || (/^(href|src)$/i.test(attr.name) && /^\s*javascript:/i.test(attr.value))) {
                        el.removeAttribute(attr.name);
                    }
                });
            });
            previewBox.innerHTML = doc.body.innerHTML;
            currentMode = 'preview';
            sourceWrap.style.display = 'none';
            visualWrap.style.display = 'none';
            previewWrap.style.display = '';
            setActiveBtn(btnPreview);
        });

        document.querySelectorAll('.tpl-placeholder-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var key = btn.getAttribute('data-key');
                var isLoop = btn.getAttribute('data-loop') === '1';
                var text = isLoop ? ('{{#' + key + '}}\n\n{{/' + key + '}}') : ('{{' + key + '}}');
                if (currentMode === 'visual' && quill) {
                    var range = quill.getSelection(true);
                    quill.insertText(range.index, text, 'user');
                    quill.setSelection(range.index + text.length);
                } else {
                    if (currentMode === 'preview') {
                        btnSource.click();
                    }
                    var start = sourceEl.selectionStart || 0;
                    var end = sourceEl.selectionEnd || 0;
                    sourceEl.value = sourceEl.value.slice(0, start) + text + sourceEl.value.slice(end);
                    sourceEl.focus();
                    sourceEl.selectionStart = sourceEl.selectionEnd = start + text.length;
                }
            });
        });

        document.getElementById('tplBodyForm').addEventListener('submit', function () {
            document.getElementById('tplBodyHtmlInput').value = getCurrentHtml();
            var btn = document.getElementById('tplSaveBodyBtn');
            if (btn) { btn.disabled = true; }
        });

        document.querySelectorAll('form.tpl-remove-field-form').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                window.pmConfirm(
                    'ยืนยันลบ placeholder นี้? ถ้าเนื้อหาแม่แบบยังมีการอ้างอิงอยู่ การพิมพ์เอกสารจะผิดพลาด',
                    { title: 'ยืนยันการลบ Placeholder', confirmText: 'ลบ Placeholder', danger: true }
                ).then(function (ok) {
                    if (ok) { form.submit(); }
                });
            });
        });
    })();
    </script>

    <!-- ============= จัดการ placeholder fields (doc_template_fields) ============= -->
    <section class="fl-box overflow-hidden">
        <div class="fl-box-head">
            <h3 class="text-base font-semibold fl-t-strong">Placeholder ของแม่แบบนี้ (<?php echo count($template['fields']); ?>)</h3>
            <p class="text-xs fl-t-sub mt-0.5 pm-th">field_key ต้องตรงกับข้อมูลที่ส่งเข้า renderTemplate() ตอนพิมพ์เอกสารจริง — ทำเครื่องหมาย "วนซ้ำ" เมื่อ placeholder นี้ใช้สำหรับตารางรายการ (loop)</p>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[640px]">
                <thead>
                    <tr>
                        <th class="pm-label">field_key</th>
                        <th class="pm-label">คำอธิบาย</th>
                        <th class="pm-label">ชนิด</th>
                        <th class="pm-label text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($template['fields'])): ?>
                    <tr><td colspan="4" class="text-center py-8 fl-t-sub pm-th">ยังไม่มี placeholder — เพิ่มด้วยฟอร์มด้านล่าง</td></tr>
                    <?php else: foreach ($template['fields'] as $field): ?>
                    <tr>
                        <td class="pm-num font-mono text-xs"><?php echo h($field['field_key']); ?></td>
                        <td class="pm-th"><?php echo h($field['label_th']); ?></td>
                        <td>
                            <span class="fl-status <?php echo $field['is_loop'] ? 'fl-tone-info' : 'fl-tone-neutral'; ?>">
                                <?php echo $field['is_loop'] ? 'วนซ้ำ (loop)' : 'ค่าเดี่ยว'; ?>
                            </span>
                        </td>
                        <td class="text-right">
                            <form method="POST" action="<?php echo h(publicUrl('pm/document/form')); ?>" class="inline-block tpl-remove-field-form">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="remove_field">
                                <input type="hidden" name="id" value="<?php echo (int)$template['id']; ?>">
                                <input type="hidden" name="field_id" value="<?php echo (int)$field['id']; ?>">
                                <button type="submit" class="cc-btn cc-btn-danger cc-btn-sm">
                                    <i class="fa-solid fa-trash-can"></i> ลบ
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <!-- ============= ฟอร์มเพิ่ม placeholder ใหม่ ============= -->
        <form method="POST" action="<?php echo h(publicUrl('pm/document/form')); ?>" class="fl-box-body border-t fl-bd space-y-4">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="add_field">
            <input type="hidden" name="id" value="<?php echo (int)$template['id']; ?>">

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-end">
                <div class="fl-field">
                    <label for="f_field_key" class="cc-label">field_key</label>
                    <input type="text" id="f_field_key" name="field_key" required maxlength="100"
                           pattern="[a-zA-Z0-9_]+" placeholder="เช่น vendor_name"
                           value="<?php echo h($oldField['field_key']); ?>"
                           title="ตัวอักษร ตัวเลข หรือ _ เท่านั้น"
                           class="cc-input font-mono">
                </div>
                <div class="fl-field">
                    <label for="f_label_th" class="cc-label">คำอธิบาย</label>
                    <input type="text" id="f_label_th" name="label_th" required maxlength="255"
                           value="<?php echo h($oldField['label_th']); ?>"
                           class="cc-input pm-th" placeholder="เช่น ชื่อคู่สัญญา">
                </div>
                <div class="flex items-center gap-2 pb-2">
                    <input type="checkbox" id="f_is_loop" name="is_loop" value="1" <?php echo $oldField['is_loop'] ? 'checked' : ''; ?>>
                    <label for="f_is_loop" class="text-sm fl-t pm-th cursor-pointer">เป็นตัวแปรวนซ้ำ (loop)</label>
                </div>
            </div>

            <div>
                <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-plus"></i> เพิ่ม placeholder
                </button>
            </div>
        </form>
    </section>

    <?php endif; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
