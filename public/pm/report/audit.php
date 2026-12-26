<?php
// public/pm/report/audit.php — สรุปผลตรวจ สตง./ว.804 รายหมวด + บันทึกผล + แนบไฟล์หลักฐาน
// (G02 Task 1, แผนสุดท้ายของระบบชุดตรวจ สตง./ว.804)
$pageTitle = 'ชุดตรวจ สตง./ว.804';
require __DIR__ . '/../../../src/init.php';

requirePermission('report.audit.view|report.audit.manage');

require_once __DIR__ . '/../../../src/modules/reports/audit_checklist.php';
require_once __DIR__ . '/../../../src/modules/shared/attachments.php';
require_once __DIR__ . '/../../../src/modules/shared/fiscal_year.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function auditResultBadgeMeta(?string $result): array
{
    if ($result === 'ผ่าน') {
        return ['label' => 'ผ่าน', 'tone' => 'fl-tone-ok', 'icon' => 'fa-circle-check', 'key' => 'pass'];
    }
    if ($result === 'ไม่ผ่าน') {
        return ['label' => 'ไม่ผ่าน', 'tone' => 'fl-tone-bad', 'icon' => 'fa-circle-xmark', 'key' => 'fail'];
    }
    if ($result === 'ไม่เกี่ยวข้อง') {
        return ['label' => 'ไม่เกี่ยวข้อง', 'tone' => 'fl-tone-neutral', 'icon' => 'fa-circle-minus', 'key' => 'na'];
    }
    return ['label' => 'ยังไม่ตรวจ', 'tone' => 'fl-tone-warn', 'icon' => 'fa-circle-question', 'key' => 'unchecked'];
}

$userId       = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$canEditAudit = can('report.audit.manage');
$error        = null;

$fiscalYearId = isset($_GET['fiscal_year_id']) && $_GET['fiscal_year_id'] !== ''
    ? (int)$_GET['fiscal_year_id']
    : viewingFiscalYearId();

// -----------------------------------------------------------------------------------------------
// รับ POST ทั้งสองชนิด (บันทึกผล+แนบไฟล์ในคำขอเดียว / ลบไฟล์แนบ)
// -----------------------------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } elseif ($action === 'record_result') {
        requirePermission('report.audit.manage');
        $checklistId  = (int)($_POST['checklist_id'] ?? 0);
        $postFyId     = (int)($_POST['fiscal_year_id'] ?? 0);
        try {
            $resultId = recordAuditResult($checklistId, $postFyId, [
                'result' => $_POST['result'] ?? '',
                'note'   => $_POST['note'] ?? '',
            ], $userId);

            if (isset($_FILES['evidence']) && (int)$_FILES['evidence']['error'] !== UPLOAD_ERR_NO_FILE) {
                attachFile('audit_checklist_result', $resultId, $_FILES['evidence'], $userId);
            }

            $_SESSION['adt_success'] = 'บันทึกผลตรวจเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/report/audit?fiscal_year_id=' . $postFyId));
            exit;
        } catch (PDOException $e) {
            error_log('audit.php (record_result): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
            $fiscalYearId = $postFyId;
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
            $fiscalYearId = $postFyId;
        } catch (Throwable $e) {
            error_log('audit.php (record_result): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
            $fiscalYearId = $postFyId;
        }
    } elseif ($action === 'remove_attachment') {
        requirePermission('report.audit.manage');
        $attachmentId = (int)($_POST['attachment_id'] ?? 0);
        $postFyId     = (int)($_POST['fiscal_year_id'] ?? 0);
        try {
            $att = getAttachment($attachmentId);
            if ($att === null || ($att['entity_type'] ?? '') !== 'audit_checklist_result' || !empty($att['deleted_at'])) {
                throw new InvalidArgumentException('ไม่พบไฟล์แนบหลักฐานของชุดตรวจนี้ หรือถูกลบไปแล้ว');
            }
            removeAttachment($attachmentId, $userId);
            $_SESSION['adt_success'] = 'ลบไฟล์แนบหลักฐานเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/report/audit?fiscal_year_id=' . $postFyId));
            exit;
        } catch (PDOException $e) {
            error_log('audit.php (remove_attachment): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
            $fiscalYearId = $postFyId;
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
            $fiscalYearId = $postFyId;
        } catch (Throwable $e) {
            error_log('audit.php (remove_attachment): ' . $e->getMessage());
            $error = 'ลบไฟล์แนบไม่สำเร็จ กรุณาลองใหม่อีกครั้ง';
            $fiscalYearId = $postFyId;
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

$successMsg = $_SESSION['adt_success'] ?? null;
unset($_SESSION['adt_success']);

// =============================================================================
// โหลดข้อมูลก่อน include header.php
// =============================================================================
$fiscalYears = listFiscalYears();
$summary     = auditSummaryForYear($fiscalYearId);

foreach ($summary as $category => &$group) {
    foreach ($group['items'] as &$item) {
        $item['attachments'] = ($item['result_id'] !== null)
            ? listAttachments('audit_checklist_result', (int)$item['result_id'])
            : [];
    }
    unset($item);
}
unset($group);

$totalPass      = array_sum(array_column($summary, 'pass_count'));
$totalFail      = array_sum(array_column($summary, 'fail_count'));
$totalNa        = array_sum(array_column($summary, 'na_count'));
$totalUnchecked = array_sum(array_column($summary, 'unchecked_count'));
$totalAll       = $totalPass + $totalFail + $totalNa + $totalUnchecked;

include __DIR__ . '/../../../src/header.php';
?>
<link rel="stylesheet" href="assets/css/print.css">
<style>
    .adt-cat-summary, .adt-form-summary { cursor: pointer; list-style: none; }
    .adt-cat-summary::-webkit-details-marker,
    .adt-form-summary::-webkit-details-marker { display: none; }
    .adt-cat-summary::marker,
    .adt-form-summary::marker { content: ""; }
    .adt-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > summary > .adt-chevron { transform: rotate(180deg); }

    .adt-item { border-top: 1px solid var(--border); padding-top: 1rem; }
    .adt-item:first-child { border-top: 0; padding-top: 0; }
</style>

<div class="space-y-6">
    <div class="no-print">
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'ชุดตรวจ สตง./ว.804'],
        ]); ?>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-semibold fl-t-strong tracking-tight">ชุดตรวจ สตง./ว.804</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">สรุปผลตรวจสอบตนเองตามหลักเกณฑ์ สตง./ว.804 รายหมวด — บันทึกผลและแนบหลักฐานได้ในหน้านี้</p>
        </div>
        <div class="flex flex-wrap items-center gap-2 no-print">
            <?php if (!empty($fiscalYears)): ?>
            <form method="GET" action="<?php echo h(publicUrl('pm/report/audit')); ?>" class="flex items-center gap-2">
                <label for="f_fy" class="sr-only">ปีงบประมาณ</label>
                <select id="f_fy" name="fiscal_year_id" class="cc-select" onchange="this.form.submit()">
                    <?php foreach ($fiscalYears as $fy): ?>
                    <option value="<?php echo (int)$fy['id']; ?>" <?php echo (int)$fy['id'] === $fiscalYearId ? 'selected' : ''; ?>>
                        ปีงบประมาณ <?php echo (int)$fy['year_be']; ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm">แสดง</button></noscript>
            </form>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-primary cc-btn-sm">
                <i class="fa-solid fa-print"></i> พิมพ์รายงาน
            </button>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
            </a>
        </div>
    </div>

    <?php if ($successMsg !== null): echo renderFlash('ok', $successMsg); endif; ?>
    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>

    <?php if (empty($fiscalYears)): ?>
        <section class="fl-box">
            <div class="fl-box-body">
                <div class="fl-empty">
                    <i class="fa-solid fa-calendar-xmark text-3xl mb-3 fl-t-sub"></i>
                    <p class="fl-t-sub pm-th">ยังไม่มีปีงบประมาณในระบบ กรุณาเพิ่มปีงบประมาณก่อนที่หน้า "ข้อมูลหลัก" (แท็บปีงบประมาณ) ในตั้งค่าพัสดุ</p>
                </div>
            </div>
        </section>
    <?php else: ?>

    <!-- ============= แถบสรุปรวม 4 การ์ด KPI ============= -->
    <div class="fl-kpis">
        <div class="fl-kpi">
            <div class="fl-tile fl-toned fl-tone-ok"><i class="fa-solid fa-circle-check"></i></div>
            <div class="fl-kpi-body">
                <small>ผ่าน</small>
                <b class="pm-num"><?php echo (int)$totalPass; ?></b>
            </div>
        </div>
        <div class="fl-kpi">
            <div class="fl-tile fl-toned fl-tone-bad"><i class="fa-solid fa-circle-xmark"></i></div>
            <div class="fl-kpi-body">
                <small>ไม่ผ่าน</small>
                <b class="pm-num"><?php echo (int)$totalFail; ?></b>
            </div>
        </div>
        <div class="fl-kpi">
            <div class="fl-tile fl-toned fl-tone-neutral"><i class="fa-solid fa-circle-minus"></i></div>
            <div class="fl-kpi-body">
                <small>ไม่เกี่ยวข้อง</small>
                <b class="pm-num"><?php echo (int)$totalNa; ?></b>
            </div>
        </div>
        <div class="fl-kpi">
            <div class="fl-tile fl-toned fl-tone-warn"><i class="fa-solid fa-circle-question"></i></div>
            <div class="fl-kpi-body">
                <small>ยังไม่ตรวจ</small>
                <b class="pm-num"><?php echo (int)$totalUnchecked; ?></b>
            </div>
        </div>
    </div>

    <?php if (empty($summary)): ?>
        <section class="fl-box">
            <div class="fl-box-body">
                <div class="fl-empty">
                    <i class="fa-solid fa-clipboard-question text-3xl mb-3 fl-t-sub"></i>
                    <p class="fl-t-sub pm-th">ยังไม่มีข้อตรวจในระบบ</p>
                </div>
            </div>
        </section>
    <?php else: ?>

    <!-- ============= แถบตัวกรองสถานะ + ปุ่มขยาย/ย่อทุกหมวด ============= -->
    <div class="flex flex-wrap items-center justify-between gap-3 no-print">
        <div class="fl-segmented" id="adtFilterBar" role="group" aria-label="กรองตามสถานะผลตรวจ">
            <button type="button" data-filter="all" class="fl-on">ทั้งหมด (<?php echo (int)$totalAll; ?>)</button>
            <button type="button" data-filter="pass">ผ่าน (<?php echo (int)$totalPass; ?>)</button>
            <button type="button" data-filter="fail">ไม่ผ่าน (<?php echo (int)$totalFail; ?>)</button>
            <button type="button" data-filter="na">ไม่เกี่ยวข้อง (<?php echo (int)$totalNa; ?>)</button>
            <button type="button" data-filter="unchecked">ยังไม่ตรวจ (<?php echo (int)$totalUnchecked; ?>)</button>
        </div>
        <button type="button" id="adtToggleAllBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
            <i class="fa-solid fa-compress"></i> ย่อทุกหมวด
        </button>
    </div>

    <!-- ============= รายการตามหมวด ============= -->
    <div id="adtCategoryList" class="space-y-4">
        <?php foreach ($summary as $categoryName => $group): ?>
        <details open class="fl-box overflow-hidden adt-cat-box">
            <summary class="adt-cat-summary fl-box-head flex items-center gap-3">
                <i class="fa-solid fa-layer-group fl-t-brand"></i>
                <div class="flex-1 min-w-0">
                    <h3 class="text-base font-semibold fl-t-strong pm-th">
                        <?php echo h($categoryName); ?>
                        <span class="text-xs font-normal fl-t-sub">(<?php echo count($group['items']); ?> ข้อ)</span>
                    </h3>
                    <p class="text-xs fl-t-sub mt-0.5 pm-th">
                        <?php echo (int)$group['pass_count']; ?> ผ่าน ·
                        <?php echo (int)$group['fail_count']; ?> ไม่ผ่าน ·
                        <?php echo (int)$group['na_count']; ?> ไม่เกี่ยวข้อง ·
                        <?php echo (int)$group['unchecked_count']; ?> ยังไม่ตรวจ
                    </p>
                </div>
                <i class="fa-solid fa-chevron-down adt-chevron" aria-hidden="true"></i>
            </summary>

            <div class="fl-box-body space-y-5">
                <?php foreach ($group['items'] as $item):
                    $badge = auditResultBadgeMeta($item['result']);
                ?>
                <div class="adt-item space-y-3" data-status="<?php echo h($badge['key']); ?>">
                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-2">
                        <div class="min-w-0">
                            <p class="text-xs font-bold fl-t-brand tracking-wide pm-num"><?php echo h($item['code']); ?></p>
                            <p class="text-sm font-medium fl-t-strong pm-th mt-0.5"><?php echo h($item['question_th']); ?></p>
                        </div>
                        <div class="flex flex-col items-start sm:items-end gap-1 shrink-0">
                            <span class="fl-status <?php echo h($badge['tone']); ?>">
                                <i class="fa-solid <?php echo h($badge['icon']); ?>"></i> <?php echo h($badge['label']); ?>
                            </span>
                            <?php if ($item['result'] !== null): ?>
                            <span class="text-xs fl-t-sub pm-th">
                                โดย <?php echo h($item['checked_by_name'] ?? 'ไม่ทราบผู้บันทึก'); ?>
                                · <?php echo h(thaiDate($item['checked_at'])); ?>
                            </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($item['note'] !== null && trim((string)$item['note']) !== ''): ?>
                    <p class="text-sm fl-t pm-th">
                        <i class="fa-solid fa-note-sticky fl-t-sub mr-1"></i><?php echo nl2br(h($item['note'])); ?>
                    </p>
                    <?php endif; ?>

                    <!-- ============= ไฟล์แนบที่มีอยู่แล้ว ============= -->
                    <?php if (!empty($item['attachments'])): ?>
                    <ul class="text-sm divide-y" style="border-color: var(--border);">
                        <?php foreach ($item['attachments'] as $a): ?>
                        <li class="py-1.5 flex items-center justify-between gap-3">
                            <div class="flex items-center gap-2 min-w-0">
                                <i class="fa-solid fa-paperclip fl-t-sub"></i>
                                <a href="<?php echo h(publicUrl('pm/attachment?id=' . (int)$a['id'])); ?>"
                                   class="fl-t-brand hover:underline truncate">
                                    <?php echo h($a['original_name']); ?>
                                </a>
                                <span class="text-xs fl-t-sub whitespace-nowrap pm-num"><?php echo number_format((int)$a['size_bytes'] / 1024, 1); ?> KB</span>
                            </div>
                            <?php if ($canEditAudit): ?>
                            <form method="POST" action="<?php echo h(publicUrl('pm/report/audit')); ?>" class="adt-remove-att-form no-print">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="remove_attachment">
                                <input type="hidden" name="attachment_id" value="<?php echo (int)$a['id']; ?>">
                                <input type="hidden" name="fiscal_year_id" value="<?php echo (int)$fiscalYearId; ?>">
                                <button type="submit" class="cc-btn cc-btn-danger cc-btn-sm" title="ลบไฟล์แนบ">
                                    <i class="fa-solid fa-trash-can"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>

                    <?php if ($canEditAudit): ?>
                    <!-- ============= ฟอร์มบันทึก/แก้ไขผล — ย่อไว้เป็นค่าเริ่มต้นเสมอ ============= -->
                    <details class="no-print">
                        <summary class="adt-form-summary text-sm font-semibold fl-t-brand flex items-center gap-2 py-1">
                            <i class="fa-solid fa-pen"></i>
                            <span><?php echo $item['result'] === null ? 'บันทึกผลตรวจ' : 'แก้ไขผลตรวจ'; ?></span>
                            <i class="fa-solid fa-chevron-down adt-chevron" aria-hidden="true"></i>
                        </summary>

                        <form method="POST" action="<?php echo h(publicUrl('pm/report/audit')); ?>"
                              enctype="multipart/form-data" class="mt-3 space-y-3 adt-record-form">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="record_result">
                            <input type="hidden" name="checklist_id" value="<?php echo (int)$item['id']; ?>">
                            <input type="hidden" name="fiscal_year_id" value="<?php echo (int)$fiscalYearId; ?>">

                            <div class="flex flex-wrap gap-4 text-sm fl-t">
                                <label class="flex items-center gap-1.5 cursor-pointer">
                                    <input type="radio" name="result" value="ผ่าน" required <?php echo $item['result'] === 'ผ่าน' ? 'checked' : ''; ?>>
                                    ผ่าน
                                </label>
                                <label class="flex items-center gap-1.5 cursor-pointer">
                                    <input type="radio" name="result" value="ไม่ผ่าน" <?php echo $item['result'] === 'ไม่ผ่าน' ? 'checked' : ''; ?>>
                                    ไม่ผ่าน
                                </label>
                                <label class="flex items-center gap-1.5 cursor-pointer">
                                    <input type="radio" name="result" value="ไม่เกี่ยวข้อง" <?php echo $item['result'] === 'ไม่เกี่ยวข้อง' ? 'checked' : ''; ?>>
                                    ไม่เกี่ยวข้อง
                                </label>
                            </div>

                            <textarea name="note" rows="2" class="cc-textarea w-full"
                                      placeholder="หมายเหตุ (ไม่บังคับ)"><?php echo h((string)($item['note'] ?? '')); ?></textarea>

                            <div>
                                <label class="cc-label">แนบไฟล์หลักฐาน (ไม่บังคับ)</label>
                                <input type="file" name="evidence" class="cc-input w-full text-sm">
                                <p class="text-xs fl-t-sub mt-1">รองรับ PDF, JPG, PNG, WEBP, DOC(X), XLS(X) ขนาดไม่เกิน 20 MB</p>
                            </div>

                            <button type="submit" class="cc-btn cc-btn-primary cc-btn-sm">
                                <i class="fa-solid fa-floppy-disk"></i> บันทึกผล
                            </button>
                        </form>
                    </details>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </details>
        <?php endforeach; ?>
    </div>

    <div id="adtFilterEmpty" class="fl-box hidden">
        <div class="fl-box-body">
            <div class="fl-empty">
                <i class="fa-solid fa-filter-circle-xmark text-2xl mb-2 fl-t-sub"></i>
                <p class="fl-t-sub pm-th">ไม่พบข้อตรวจที่ตรงกับสถานะที่เลือก</p>
            </div>
        </div>
    </div>

    <script>
    (function () {
        // กรองข้อตรวจตามสถานะ
        var filterBar = document.getElementById('adtFilterBar');
        var emptyBox = document.getElementById('adtFilterEmpty');
        var catBoxes = Array.from(document.querySelectorAll('.adt-cat-box'));

        if (filterBar) {
            filterBar.querySelectorAll('button[data-filter]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var status = btn.getAttribute('data-filter');
                    filterBar.querySelectorAll('button[data-filter]').forEach(function (b) {
                        b.classList.toggle('fl-on', b === btn);
                    });
                    var visibleCats = 0;
                    catBoxes.forEach(function (box) {
                        var items = box.querySelectorAll('.adt-item');
                        var visibleItems = 0;
                        items.forEach(function (item) {
                            var match = (status === 'all') || (item.getAttribute('data-status') === status);
                            item.style.display = match ? '' : 'none';
                            if (match) { visibleItems++; }
                        });
                        box.style.display = visibleItems > 0 ? '' : 'none';
                        if (visibleItems > 0) { visibleCats++; }
                    });
                    if (emptyBox) {
                        emptyBox.classList.toggle('hidden', visibleCats > 0);
                    }
                });
            });
        }

        // ขยาย/ย่อทุกหมวด
        var toggleAllBtn = document.getElementById('adtToggleAllBtn');
        if (toggleAllBtn) {
            toggleAllBtn.addEventListener('click', function () {
                var allOpen = catBoxes.every(function (b) { return b.open; });
                var nextOpen = !allOpen;
                catBoxes.forEach(function (b) { b.open = nextOpen; });
                toggleAllBtn.innerHTML = nextOpen
                    ? '<i class="fa-solid fa-compress"></i> ย่อทุกหมวด'
                    : '<i class="fa-solid fa-expand"></i> ขยายทุกหมวด';
            });
        }

        // ป้องกันการกดบันทึกผลซ้ำ
        document.querySelectorAll('form.adt-record-form').forEach(function (form) {
            form.addEventListener('submit', function () {
                var btn = form.querySelector('button[type="submit"]');
                if (btn && typeof setLoading === 'function') {
                    setLoading(btn, true);
                } else if (btn) {
                    btn.disabled = true;
                }
            });
        });

        // ยืนยันลบไฟล์แนบด้วย pmConfirm()
        document.querySelectorAll('form.adt-remove-att-form').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                window.pmConfirm(
                    'ยืนยันลบไฟล์แนบหลักฐานนี้? การลบจะไม่สามารถย้อนกลับได้',
                    { title: 'ยืนยันการลบไฟล์แนบ', confirmText: 'ลบไฟล์แนบ', danger: true }
                ).then(function (ok) {
                    if (ok) { form.submit(); }
                });
            });
        });
    })();
    </script>

    <?php endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
