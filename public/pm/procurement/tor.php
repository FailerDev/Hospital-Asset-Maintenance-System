<?php
// public/pm/procurement/tor.php — ขอบเขตของงาน (TOR)
$pageTitle = 'ขอบเขตของงาน (TOR)';
require __DIR__ . '/../../../src/init.php';

requirePermission('document.generate');

require_once __DIR__ . '/../../../src/modules/procurement/tor.php';
require_once __DIR__ . '/../../../src/modules/procurement/requests.php';
require_once __DIR__ . '/../../../src/modules/procurement/committees.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId    = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$canManage = can('document.generate');

$torId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$error = null;

// ---------------------------------------------------------------------------
// รับ POST ทั้งสามชนิด (สร้างร่างใหม่ / เพิ่มสเปก / ปิดร่าง)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if ($action !== 'create') {
            $torId = (int)($_POST['tor_document_id'] ?? 0);
        }
    } elseif ($action === 'create') {
        try {
            $header = [
                'procurement_request_id' => $_POST['procurement_request_id'] ?? '',
                'committee_id'           => (isset($_POST['committee_id']) && $_POST['committee_id'] !== '')
                    ? (int)$_POST['committee_id'] : null,
                'title'                  => $_POST['title'] ?? '',
                'prepared_date'          => $_POST['prepared_date'] ?? '',
            ];

            $newId = createTorDocument($header, $userId);

            $_SESSION['tor_flash'] = 'สร้างร่างเอกสาร TOR เรียบร้อยแล้ว สามารถเพิ่มรายการสเปกได้ทันที';
            header('Location: ' . publicUrl('pm/procurement/tor?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            error_log('tor.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('tor.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'add_spec') {
        $torId = (int)($_POST['tor_document_id'] ?? 0);
        try {
            $spec = [
                'description' => $_POST['description'] ?? '',
                'quantity'    => (isset($_POST['quantity']) && trim((string)$_POST['quantity']) !== '')
                    ? $_POST['quantity'] : null,
                'unit'        => $_POST['unit'] ?? null,
                'note'        => $_POST['note'] ?? null,
            ];
            addTorSpec($torId, $spec);

            $_SESSION['tor_flash'] = 'เพิ่มรายการสเปกเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/procurement/tor?id=' . $torId));
            exit;
        } catch (PDOException $e) {
            error_log('tor.php (add_spec): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('tor.php (add_spec): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'finalize') {
        requirePermission('document.generate');
        $torId = (int)($_POST['tor_document_id'] ?? 0);
        try {
            finalizeTorDocument($torId, $userId);

            $_SESSION['tor_flash'] = 'ปิดร่างเอกสาร TOR และออกเลขที่เอกสารเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/procurement/tor?id=' . $torId));
            exit;
        } catch (PDOException $e) {
            error_log('tor.php (finalize): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('tor.php (finalize): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$tor               = null;
$loadError         = null;
$rows              = [];
$approvedRequests  = [];
$activeCommittees  = [];
$statusFilter      = (string)($_GET['status'] ?? '');

if ($torId <= 0) {
    try {
        $listFilter = [];
        if ($statusFilter === 'draft' || $statusFilter === 'finalized') {
            $listFilter['status'] = $statusFilter;
        }
        $rows = torDocumentList($listFilter);

        $approvedRequests = procurementRequestList(['status' => 'approved']);
        $activeCommittees = committeeList(['status' => 'active']);
    } catch (PDOException $e) {
        error_log('tor.php (load list): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} else {
    try {
        $tor = torDocumentGet($torId);
    } catch (PDOException $e) {
        error_log('tor.php (load detail): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดเอกสาร TOR นี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $tor === null) {
        http_response_code(404);
    }
}

$flashSuccess = $_SESSION['tor_flash'] ?? null;
unset($_SESSION['tor_flash']);

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .pm-details-summary { cursor: pointer; list-style: none; }
    .pm-details-summary::-webkit-details-marker { display: none; }
    .pm-details-summary::marker { content: ""; }
    .pm-details-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .pm-details-summary .pm-details-chevron { transform: rotate(180deg); }
    .tor-row-draft td:first-child     { border-left: 3px solid var(--status-warn); }
    .tor-row-finalized td:first-child { border-left: 3px solid var(--status-ok); }
</style>

<?php if ($torId <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: รายการ TOR ทั้งหมด + ฟอร์มสร้างร่างใหม่
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ขอบเขตของงาน (TOR)'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ขอบเขตของงาน (TOR)</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">เอกสาร TOR ทุกฉบับ — สร้างร่าง เพิ่มสเปกได้หลายรอบ แล้วปิดร่างเมื่อครบถ้วน ปิดร่างแล้วแก้ไขสเปกเพิ่มไม่ได้</p>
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
            <form method="GET" action="<?php echo h(publicUrl('pm/procurement/tor')); ?>"
                  class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                <div class="fl-field">
                    <label for="fltStatus" class="cc-label">สถานะ</label>
                    <select id="fltStatus" name="status" class="cc-select">
                        <option value="" <?php echo $statusFilter === '' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <option value="draft" <?php echo $statusFilter === 'draft' ? 'selected' : ''; ?>>ร่าง</option>
                        <option value="finalized" <?php echo $statusFilter === 'finalized' ? 'selected' : ''; ?>>ปิดร่างแล้ว</option>
                    </select>
                </div>
                <div class="flex items-center gap-2 sm:col-span-2">
                    <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-magnifying-glass"></i> ค้นหา</button>
                    <a href="<?php echo h(publicUrl('pm/procurement/tor')); ?>" class="cc-btn cc-btn-ghost"><i class="fa-solid fa-rotate-left"></i> ล้างตัวกรอง</a>
                </div>
            </form>
        </div>
    </section>

    <?php if ($canManage): ?>
    <!-- ============= ฟอร์มสร้างร่างใหม่ ============= -->
    <details id="torFormDetails" class="fl-box" <?php echo $error !== null ? 'open' : ''; ?>>
        <summary class="fl-box-head pm-details-summary">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-plus fl-t-brand"></i>
                <div>
                    <h3 class="text-base font-bold fl-t-strong">สร้างร่าง TOR ใหม่</h3>
                    <p class="text-xs fl-t-sub pm-th">ยังไม่จ่ายเลขที่เอกสารตอนนี้ — จ่ายเลขที่ตอนปิดร่างเมื่อเพิ่มสเปกครบแล้วเท่านั้น</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down pm-details-chevron" aria-hidden="true"></i>
        </summary>

        <?php if (empty($approvedRequests)): ?>
        <div class="fl-empty">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <p class="pm-th">ยังไม่มีรายงานขอซื้อขอจ้างที่อนุมัติแล้ว — ต้องมีรายงานที่อนุมัติแล้วอย่างน้อยหนึ่งฉบับก่อนจึงจะสร้าง TOR ได้</p>
        </div>
        <?php else: ?>
        <form method="POST" id="torForm" action="<?php echo h(publicUrl('pm/procurement/tor')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">
            <?php
                $oldReqId   = (string)($_POST['procurement_request_id'] ?? '');
                $oldCmtId   = (string)($_POST['committee_id'] ?? '');
                $oldTitle   = (string)($_POST['title'] ?? '');
                $oldPrepDt  = (string)($_POST['prepared_date'] ?? date('Y-m-d'));
            ?>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="fl-field sm:col-span-2">
                    <label for="f_procurement_request_id" class="cc-label">รายงานขอซื้อขอจ้าง <span style="color:var(--danger-bg);">*</span></label>
                    <select id="f_procurement_request_id" name="procurement_request_id" required class="cc-select">
                        <option value="">— เลือกรายงานขอซื้อขอจ้างที่อนุมัติแล้ว —</option>
                        <?php foreach ($approvedRequests as $r): ?>
                        <option value="<?php echo (int)$r['id']; ?>" <?php echo $oldReqId === (string)(int)$r['id'] ? 'selected' : ''; ?>>
                            <?php echo h($r['doc_no'] . ' — ' . $r['title']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field sm:col-span-2">
                    <label for="f_committee_id" class="cc-label">คณะกรรมการผู้จัดทำ (ถ้ามี)</label>
                    <select id="f_committee_id" name="committee_id" class="cc-select">
                        <option value="">— ไม่ผ่านคณะกรรมการ / จัดทำเอง —</option>
                        <?php foreach ($activeCommittees as $c): ?>
                        <option value="<?php echo (int)$c['id']; ?>" <?php echo $oldCmtId === (string)(int)$c['id'] ? 'selected' : ''; ?>>
                            <?php echo h($c['doc_no'] . ' — ' . $c['committee_type']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field sm:col-span-2">
                    <label for="f_title" class="cc-label">ชื่อเรื่อง TOR <span style="color:var(--danger-bg);">*</span></label>
                    <input type="text" id="f_title" name="title" maxlength="255" required class="cc-input pm-th"
                           value="<?php echo h($oldTitle); ?>"
                           placeholder="เช่น จ้างเหมาบริการบำรุงรักษาลิฟต์โดยสาร ประจำปีงบประมาณ...">
                </div>
                <div class="fl-field">
                    <label for="f_prepared_date" class="cc-label">วันที่จัดทำ <span style="color:var(--danger-bg);">*</span></label>
                    <input type="date" id="f_prepared_date" name="prepared_date" class="cc-input pm-num" required
                           value="<?php echo h($oldPrepDt); ?>">
                </div>
            </div>

            <div class="fl-flash fl-flash-info" style="margin-bottom: 0;">
                <i class="fa-solid fa-circle-info"></i>
                <span class="pm-th">สร้างร่างแล้วจะพาไปหน้ารายละเอียดทันทีเพื่อเริ่มเพิ่มสเปก — เพิ่ม/แก้สเปกได้เรื่อย ๆ จนกว่าจะกดปิดร่าง</span>
            </div>

            <div>
                <button type="submit" id="torSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-file-circle-plus"></i>
                    <span id="torSubmitLabel">สร้างร่าง TOR</span>
                </button>
            </div>
        </form>
        <?php endif; ?>
    </details>
    <?php endif; ?>

    <!-- ============= ตารางรายการ TOR ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-file-lines fl-t-brand"></i> รายการ TOR (<?php echo count($rows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table" style="min-width: 780px;">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร</th>
                        <th>ชื่อเรื่อง</th>
                        <th>วันที่จัดทำ</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="5">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ไม่พบเอกสาร TOR</b>
                            <p class="pm-th">ไม่พบเอกสาร TOR ตามเงื่อนไขที่กำหนด</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($rows as $row):
                        $isDraft = $row['status'] === 'draft';
                        $rowCls  = $isDraft ? 'tor-row-draft' : 'tor-row-finalized';
                    ?>
                    <tr class="<?php echo $rowCls; ?>">
                        <td class="font-semibold fl-t-strong pm-num">
                            <?php echo $row['doc_no'] !== null ? h($row['doc_no']) : '<span class="fl-t-sub font-normal">— ยังไม่จ่ายเลข —</span>'; ?>
                        </td>
                        <td class="pm-th"><?php echo h($row['title']); ?></td>
                        <td class="pm-num"><?php echo h(thaiDate($row['prepared_date'], false)); ?></td>
                        <td class="text-center">
                            <?php if ($isDraft): ?>
                                <span class="fl-status fl-tone-warn"><i class="fa-solid fa-pen"></i> ร่าง</span>
                            <?php else: ?>
                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-lock"></i> ปิดร่างแล้ว</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo h(publicUrl('pm/procurement/tor?id=' . (int)$row['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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
var torForm = document.getElementById('torForm');
if (torForm) {
    torForm.addEventListener('submit', function () {
        var btn = document.getElementById('torSubmitBtn');
        var label = document.getElementById('torSubmitLabel');
        btn.disabled = true;
        label.textContent = 'กำลังสร้างร่าง...';
    });
}
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: รายละเอียด TOR ฉบับเดียว
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ขอบเขตของงาน (TOR)', 'href' => publicUrl('pm/procurement/tor')],
        ['label' => $tor !== null ? ($tor['doc_no'] ?? ('ร่าง #' . (int)$tor['id'])) : 'รายละเอียด TOR'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียด TOR</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">หัวเอกสารและสเปกทั้งหมดของฉบับนี้</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($tor !== null && $tor['status'] === 'finalized' && can('document.generate')): ?>
            <form method="POST" action="<?php echo h(publicUrl('pm/document/generate')); ?>" class="inline-block">
                <?php echo csrfField(); ?>
                <input type="hidden" name="template_code" value="tor_form">
                <input type="hidden" name="source_type" value="tor_document">
                <input type="hidden" name="source_id" value="<?php echo (int)$tor['id']; ?>">
                <input type="hidden" name="return_url" value="<?php echo h(publicUrl('pm/procurement/tor?id=' . (int)$tor['id'])); ?>">
                <button type="submit" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-print"></i> พิมพ์เอกสาร
                </button>
            </form>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/procurement/tor')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับไปรายการ TOR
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
    <?php elseif ($tor === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบเอกสาร TOR นี้</b>
                <p class="pm-th">ไม่พบเอกสาร TOR นี้ หรือถูกลบไปแล้ว</p>
                <a href="<?php echo h(publicUrl('pm/procurement/tor')); ?>" class="cc-btn cc-btn-ghost mt-2">
                    <i class="fa-solid fa-arrow-left"></i> กลับไปรายการ TOR
                </a>
            </div>
        </section>
    <?php else:
        $isDraft = $tor['status'] === 'draft';
    ?>

    <!-- ============= ข้อมูลหัวเอกสาร ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <span class="text-lg font-bold fl-t-strong pm-num">
                <?php echo $tor['doc_no'] !== null ? h($tor['doc_no']) : '<span class="fl-t-sub font-normal pm-th">— ยังไม่จ่ายเลขที่เอกสาร —</span>'; ?>
            </span>
            <?php if ($isDraft): ?>
                <span class="fl-status fl-tone-warn"><i class="fa-solid fa-pen"></i> ร่าง — ยังเพิ่มสเปกได้</span>
            <?php else: ?>
                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-lock"></i> ปิดร่างแล้ว</span>
            <?php endif; ?>
        </div>
        <div class="fl-box-body space-y-4">
            <div>
                <div class="cc-label">ชื่อเรื่อง TOR</div>
                <div class="text-base font-semibold fl-t-strong pm-th"><?php echo h($tor['title']); ?></div>
            </div>
            <dl class="fl-details">
                <div>
                    <dt>วันที่จัดทำ</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($tor['prepared_date'], false)); ?></dd>
                </div>
                <?php if (!$isDraft): ?>
                <div>
                    <dt>วันที่ปิดร่าง</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($tor['finalized_at'], true)); ?></dd>
                </div>
                <?php endif; ?>
                <div>
                    <dt>รายงานขอซื้อขอจ้างที่ผูกไว้</dt>
                    <dd class="pm-th">
                        <?php if (!empty($tor['procurement_request_id'])): ?>
                            <a href="<?php echo h(publicUrl('pm/procurement/request?id=' . (int)$tor['procurement_request_id'])); ?>" class="fl-t-brand hover:underline">
                                <?php echo h($tor['request_title'] ?? ('#' . (int)$tor['procurement_request_id'])); ?> <i class="fa-solid fa-arrow-up-right-from-square text-xs"></i>
                            </a>
                        <?php else: ?>
                            <?php echo h($tor['request_title'] ?? '-'); ?>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>คณะกรรมการผู้จัดทำ</dt>
                    <dd class="pm-th">
                        <?php if (!empty($tor['committee_id'])): ?>
                            <a href="<?php echo h(publicUrl('pm/procurement/committee?id=' . (int)$tor['committee_id'])); ?>" class="fl-t-brand hover:underline">
                                <?php echo h($tor['committee_type'] ?? ('#' . (int)$tor['committee_id'])); ?> <i class="fa-solid fa-arrow-up-right-from-square text-xs"></i>
                            </a>
                        <?php else: ?>
                            <?php echo h($tor['committee_type'] ?? '— ไม่ผ่านคณะกรรมการ —'); ?>
                        <?php endif; ?>
                    </dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= ตารางสเปก ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-list-ol fl-t-brand"></i> รายการสเปก (<?php echo count($tor['specs']); ?> ข้อ)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[680px]">
                <thead>
                    <tr>
                        <th style="width:4rem;">ข้อที่</th>
                        <th>รายละเอียดสเปก</th>
                        <th class="pm-num-r" style="width:8rem;">จำนวน</th>
                        <th style="width:8rem;">หน่วย</th>
                        <th>หมายเหตุ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($tor['specs'])): ?>
                    <tr><td colspan="5">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <p class="pm-th">ยังไม่มีสเปกในเอกสารนี้</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($tor['specs'] as $spec): ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num"><?php echo (int)$spec['spec_no']; ?></td>
                        <td class="pm-th" style="white-space:pre-wrap;"><?php echo h($spec['description']); ?></td>
                        <td class="pm-num-r"><?php echo $spec['quantity'] !== null ? h(formatQty($spec['quantity'])) : '-'; ?></td>
                        <td class="pm-th"><?php echo h($spec['unit'] ?? '-'); ?></td>
                        <td class="pm-th"><?php echo h($spec['note'] ?? '-'); ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php if ($isDraft && $canManage): ?>
    <!-- ============= ฟอร์มเพิ่มสเปกใหม่ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <h3><i class="fa-solid fa-plus fl-t-brand"></i> เพิ่มสเปกใหม่</h3>
                <p class="text-xs fl-t-sub mt-0.5 pm-th">ลำดับข้อ (spec_no) กำหนดให้อัตโนมัติเรียงจาก 1 — เพิ่มได้ทีละข้อ ทำซ้ำได้เรื่อย ๆ จนกว่าจะปิดร่าง</p>
            </div>
        </div>
        <form method="POST" id="torSpecForm" action="<?php echo h(publicUrl('pm/procurement/tor')); ?>" class="fl-box-body space-y-4">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="add_spec">
            <input type="hidden" name="tor_document_id" value="<?php echo (int)$tor['id']; ?>">
            <?php
                $isAddSpecErr = ($error !== null && ($_POST['action'] ?? '') === 'add_spec');
                $oldDesc = $isAddSpecErr ? (string)($_POST['description'] ?? '') : '';
                $oldQty  = $isAddSpecErr ? (string)($_POST['quantity'] ?? '') : '';
                $oldUnit = $isAddSpecErr ? (string)($_POST['unit'] ?? '') : '';
                $oldNote = $isAddSpecErr ? (string)($_POST['note'] ?? '') : '';
            ?>

            <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
                <div class="fl-field sm:col-span-2">
                    <label for="s_description" class="cc-label">รายละเอียดสเปก <span style="color:var(--danger-bg);">*</span></label>
                    <textarea id="s_description" name="description" rows="2" maxlength="65535" required class="cc-textarea pm-th"
                              placeholder="ระบุคุณลักษณะเฉพาะ/รายละเอียดของสเปกข้อนี้"><?php echo h($oldDesc); ?></textarea>
                </div>
                <div class="fl-field">
                    <label for="s_quantity" class="cc-label">จำนวน</label>
                    <input type="number" id="s_quantity" name="quantity" min="0.001" step="0.001" value="<?php echo h($oldQty); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label for="s_unit" class="cc-label">หน่วย</label>
                    <input type="text" id="s_unit" name="unit" maxlength="50" value="<?php echo h($oldUnit); ?>" class="cc-input pm-th">
                </div>
                <div class="fl-field sm:col-span-4">
                    <label for="s_note" class="cc-label">หมายเหตุ (ถ้ามี)</label>
                    <input type="text" id="s_note" name="note" maxlength="500" value="<?php echo h($oldNote); ?>" class="cc-input pm-th">
                </div>
            </div>

            <div>
                <button type="submit" id="torSpecSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-plus"></i>
                    <span id="torSpecSubmitLabel">เพิ่มสเปกข้อนี้</span>
                </button>
            </div>
        </form>
    </section>

    <!-- ============= ปิดร่าง ============= -->
    <section class="fl-box">
        <div class="fl-box-body flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <p class="text-sm font-bold fl-t-strong">ปิดร่าง</p>
                <p class="text-xs fl-t-sub mt-1 pm-th">
                    ปิดร่างแล้วแก้ไข/เพิ่มสเปกเพิ่มไม่ได้อีก ระบบจะจ่ายเลขที่เอกสารให้ทันที ต้องมีสเปกอย่างน้อยหนึ่งข้อก่อนจึงจะปิดร่างได้
                </p>
            </div>
            <form method="POST" id="torFinalizeForm" action="<?php echo h(publicUrl('pm/procurement/tor')); ?>">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="finalize">
                <input type="hidden" name="tor_document_id" value="<?php echo (int)$tor['id']; ?>">
                <button type="submit" id="torFinalizeBtn" class="cc-btn cc-btn-danger" <?php echo empty($tor['specs']) ? 'disabled' : ''; ?>>
                    <i class="fa-solid fa-lock"></i>
                    <span id="torFinalizeLabel">ปิดร่าง</span>
                </button>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <?php endif; ?>
</div>
<script>
var torSpecForm = document.getElementById('torSpecForm');
if (torSpecForm) {
    torSpecForm.addEventListener('submit', function () {
        var btn = document.getElementById('torSpecSubmitBtn');
        var label = document.getElementById('torSpecSubmitLabel');
        btn.disabled = true;
        label.textContent = 'กำลังเพิ่ม...';
    });
}

var torFinalizeForm = document.getElementById('torFinalizeForm');
if (torFinalizeForm) {
    torFinalizeForm.addEventListener('submit', function (e) {
        e.preventDefault();
        pmConfirm('ยืนยันปิดร่าง TOR ฉบับนี้? ปิดแล้วแก้ไขสเปกเพิ่มไม่ได้', {
            title: 'ยืนยันการปิดร่าง TOR',
            confirmText: 'ปิดร่าง',
            danger: true
        }).then(function (ok) {
            if (!ok) { return; }
            var btn = document.getElementById('torFinalizeBtn');
            var label = document.getElementById('torFinalizeLabel');
            btn.disabled = true;
            label.textContent = 'กำลังปิดร่าง...';
            torFinalizeForm.submit();
        });
    });
}
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
