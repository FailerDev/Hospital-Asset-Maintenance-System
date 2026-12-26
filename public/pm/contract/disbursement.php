<?php
// public/pm/contract/disbursement.php — ตั้งเบิกจ่ายเงิน
$pageTitle = 'ตั้งเบิกจ่ายเงิน';
require __DIR__ . '/../../../src/init.php';

requirePermission('contract.disbursement.submit');

require_once __DIR__ . '/../../../src/modules/contract/disbursements.php';
require_once __DIR__ . '/../../../src/modules/contract/contracts.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

$disbursementId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$error = null;

// ---------------------------------------------------------------------------
// รับ POST (สร้างใบตั้งเบิกใหม่เท่านั้น — single-action)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } elseif ($action === 'create') {
        try {
            $data = [
                'contract_milestone_id' => (int)($_POST['contract_milestone_id'] ?? 0),
                'disbursement_date'     => $_POST['disbursement_date'] ?? '',
                'note'                  => $_POST['note'] ?? null,
            ];

            $newId = createDisbursement($data, $userId);

            $_SESSION['dis_flash'] = 'บันทึกใบตั้งเบิกจ่ายเงินเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/contract/disbursement?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            error_log('disbursement.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('disbursement.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$disbursement      = null;
$loadError         = null;
$rows              = [];
$milestoneOptions  = [];
$contractDocNoById = [];
$milestoneNoById   = [];

if ($disbursementId <= 0) {
    try {
        $rows = disbursementList();

        $msStmt = $pdo->query(
            "SELECT cm.id, cm.milestone_no, cm.amount, c.doc_no AS contract_doc_no
             FROM `contract_milestones` cm
             JOIN `contracts` c ON c.id = cm.contract_id
             LEFT JOIN `disbursements` d ON d.contract_milestone_id = cm.id
             WHERE c.status = 'active' AND cm.status = 'delivered' AND d.id IS NULL
             ORDER BY c.doc_no ASC, cm.milestone_no ASC"
        );
        $milestoneOptions = $msStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach (contractList() as $c) {
            $contractDocNoById[(int)$c['id']] = (string)$c['doc_no'];
        }

        if (!empty($rows)) {
            $cmStmt = $pdo->query('SELECT id, milestone_no FROM `contract_milestones`');
            foreach ($cmStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $milestoneNoById[(int)$m['id']] = (int)$m['milestone_no'];
            }
        }
    } catch (PDOException $e) {
        error_log('disbursement.php (load list): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} else {
    try {
        $disbursement = disbursementGet($disbursementId);
    } catch (PDOException $e) {
        error_log('disbursement.php (load detail): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลใบตั้งเบิกนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $disbursement === null) {
        http_response_code(404);
    }
}

$flashSuccess = $_SESSION['dis_flash'] ?? null;
unset($_SESSION['dis_flash']);

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .pm-details-summary { cursor: pointer; list-style: none; }
    .pm-details-summary::-webkit-details-marker { display: none; }
    .pm-details-summary::marker { content: ""; }
    .pm-details-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .pm-details-summary .pm-details-chevron { transform: rotate(180deg); }
</style>

<?php if ($disbursementId <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: รายการใบตั้งเบิกทั้งหมด + ฟอร์มสร้างใบตั้งเบิกใหม่
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ตั้งเบิกจ่ายเงิน'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ตั้งเบิกจ่ายเงิน</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">ตั้งเบิกตามงวดงานที่ส่งมอบแล้ว — บันทึกแล้วออกเลขที่เอกสารทันที เป็นการยื่นขอเบิกเท่านั้น การอนุมัติเบิกจ่ายจริงดำเนินการในระบบการเงิน/GFMIS</p>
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

    <!-- ============= ฟอร์มสร้างใบตั้งเบิกใหม่ ============= -->
    <details id="disFormDetails" class="fl-box" <?php echo $error !== null ? 'open' : ''; ?>>
        <summary class="fl-box-head pm-details-summary">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-plus fl-t-brand"></i>
                <div>
                    <h3 class="text-base font-bold fl-t-strong">ตั้งเบิกใหม่</h3>
                    <p class="text-xs fl-t-sub pm-th">เลือกงวดงานที่ส่งมอบแล้ว — บันทึกแล้วออกเลขที่เอกสารทันที แก้ไขไม่ได้ภายหลัง</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down pm-details-chevron" aria-hidden="true"></i>
        </summary>

        <?php if (empty($milestoneOptions)): ?>
        <div class="fl-empty">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <p class="pm-th">ยังไม่มีงวดงานที่ส่งมอบแล้วและพร้อมตั้งเบิก — ต้องบันทึกวันที่ส่งมอบงวดงาน (สถานะ "ส่งมอบแล้ว") ที่หน้าสัญญาก่อน จึงจะตั้งเบิกงวดนั้นได้</p>
        </div>
        <?php else: ?>
        <?php
            $oldMsId  = $error !== null ? (string)($_POST['contract_milestone_id'] ?? '') : '';
            $oldDisDt = $error !== null ? (string)($_POST['disbursement_date'] ?? date('Y-m-d')) : date('Y-m-d');
            $oldNote  = $error !== null ? (string)($_POST['note'] ?? '') : '';
        ?>
        <form method="POST" id="disForm" action="<?php echo h(publicUrl('pm/contract/disbursement')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="fl-field sm:col-span-2">
                    <label for="f_contract_milestone_id" class="cc-label">งวดงาน</label>
                    <select id="f_contract_milestone_id" name="contract_milestone_id" required class="cc-select">
                        <option value="">— เลือกงวดงานที่ส่งมอบแล้ว —</option>
                        <?php foreach ($milestoneOptions as $m): ?>
                        <option value="<?php echo (int)$m['id']; ?>" <?php echo $oldMsId === (string)(int)$m['id'] ? 'selected' : ''; ?>>
                            <?php echo h('สัญญา ' . $m['contract_doc_no'] . ' — งวดที่ ' . (int)$m['milestone_no']
                                . ' (' . number_format((float)$m['amount'], 2) . ' บาท)'); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_disbursement_date" class="cc-label">วันที่ตั้งเบิก</label>
                    <input type="date" id="f_disbursement_date" name="disbursement_date" required class="cc-input pm-num"
                           value="<?php echo h($oldDisDt); ?>">
                </div>
                <div class="fl-field sm:col-span-2">
                    <label for="f_note" class="cc-label">หมายเหตุ</label>
                    <textarea id="f_note" name="note" rows="2" maxlength="500" placeholder="ไม่บังคับ" class="cc-textarea pm-th"><?php echo h($oldNote); ?></textarea>
                </div>
            </div>

            <div class="fl-flash fl-flash-info" style="margin-bottom: 0;">
                <i class="fa-solid fa-circle-info"></i>
                <span class="pm-th">ยอดเบิกสุทธิคำนวณอัตโนมัติจากยอดงวดงาน หักภาษี ณ ที่จ่ายตามอัตราของสัญญา และหักค่าปรับ (ถ้ามี) — บันทึกแล้วออกเลขที่เอกสารทันที แก้ไขข้อมูลนี้ภายหลังไม่ได้</span>
            </div>

            <div>
                <button type="submit" id="disSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-money-check-dollar"></i>
                    <span id="disSubmitLabel">ตั้งเบิก</span>
                </button>
            </div>
        </form>
        <?php endif; ?>
    </details>

    <!-- ============= ตารางรายการใบตั้งเบิก ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-money-check-dollar fl-t-brand"></i> รายการใบตั้งเบิก (<?php echo count($rows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[960px]">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร</th>
                        <th>สัญญา</th>
                        <th>งวดที่</th>
                        <th class="pm-num-r">จำนวนเงิน</th>
                        <th class="pm-num-r">หัก ณ ที่จ่าย</th>
                        <th class="pm-num-r">ค่าปรับ</th>
                        <th class="pm-num-r">ยอดเบิกสุทธิ</th>
                        <th>วันที่ตั้งเบิก</th>
                        <th class="text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="9">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ยังไม่มีใบตั้งเบิก</b>
                            <p class="pm-th">เมื่อมีงวดงานที่ส่งมอบแล้ว สามารถสร้างใบตั้งเบิกได้จากฟอร์มด้านบน</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($rows as $row):
                        $docNo       = $contractDocNoById[(int)$row['contract_id']] ?? ('#' . (int)$row['contract_id']);
                        $milestoneNo = $milestoneNoById[(int)$row['contract_milestone_id']] ?? null;
                    ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num"><?php echo h($row['doc_no']); ?></td>
                        <td class="pm-num">
                            <a href="<?php echo h(publicUrl('pm/contract/contract?id=' . (int)$row['contract_id'])); ?>" class="fl-t-brand hover:underline">
                                <?php echo h($docNo); ?>
                            </a>
                        </td>
                        <td class="pm-num"><?php echo $milestoneNo !== null ? h('งวดที่ ' . $milestoneNo) : '-'; ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['amount'], 2); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['wht_amount'], 2); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['fine_amount'], 2); ?></td>
                        <td class="pm-num-r font-semibold fl-t-strong"><?php echo number_format((float)$row['net_amount'], 2); ?></td>
                        <td class="pm-num"><?php echo h(thaiDate($row['disbursement_date'], false)); ?></td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo h(publicUrl('pm/contract/disbursement?id=' . (int)$row['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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
var disForm = document.getElementById('disForm');
if (disForm) {
    disForm.addEventListener('submit', function (e) {
        e.preventDefault();
        pmConfirm('ยืนยันบันทึกใบตั้งเบิกจ่ายเงินฉบับนี้? บันทึกแล้วออกเลขที่เอกสารทันทีและแก้ไขไม่ได้ภายหลัง', {
            title: 'ยืนยันการตั้งเบิกจ่ายเงิน',
            confirmText: 'ยืนยันตั้งเบิก',
            danger: false
        }).then(function (ok) {
            if (!ok) { return; }
            var btn = document.getElementById('disSubmitBtn');
            var label = document.getElementById('disSubmitLabel');
            btn.disabled = true;
            label.textContent = 'กำลังบันทึก...';
            disForm.submit();
        });
    });
}
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: รายละเอียดใบตั้งเบิกฉบับเดียว
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ตั้งเบิกจ่ายเงิน', 'href' => publicUrl('pm/contract/disbursement')],
        ['label' => $disbursement !== null ? (string)$disbursement['doc_no'] : 'รายละเอียดใบตั้งเบิก'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดใบตั้งเบิก</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">ข้อมูลใบตั้งเบิกฉบับนี้ — เป็นการยื่นขอเบิกเท่านั้น ไม่มีการกระทำเพิ่มเติมในระบบนี้</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/contract/disbursement')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับไปรายการใบตั้งเบิก
        </a>
    </div>

    <?php if ($flashSuccess !== null): ?>
        <?php echo renderFlash('ok', $flashSuccess); ?>
    <?php endif; ?>

    <?php if ($loadError !== null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-circle-exclamation"></i>
                <p><?php echo h($loadError); ?></p>
            </div>
        </section>
    <?php elseif ($disbursement === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบใบตั้งเบิกนี้</b>
                <p class="pm-th">ไม่พบใบตั้งเบิกนี้ หรือถูกลบไปแล้ว</p>
                <a href="<?php echo h(publicUrl('pm/contract/disbursement')); ?>" class="cc-btn cc-btn-ghost mt-2">
                    <i class="fa-solid fa-arrow-left"></i> กลับไปรายการใบตั้งเบิก
                </a>
            </div>
        </section>
    <?php else: ?>

    <!-- ============= ข้อมูลใบตั้งเบิก ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <span class="text-lg font-bold fl-t-strong pm-num"><?php echo h($disbursement['doc_no']); ?></span>
            <span class="fl-status fl-tone-ok">
                <i class="fa-solid fa-circle-check"></i> บันทึกแล้ว
            </span>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <div>
                    <dt>สัญญา</dt>
                    <dd class="pm-num">
                        <?php if (!empty($disbursement['contract_id'])): ?>
                            <a href="<?php echo h(publicUrl('pm/contract/contract?id=' . (int)$disbursement['contract_id'])); ?>" class="fl-t-brand hover:underline">
                                <?php echo h($disbursement['contract_doc_no'] ?? ('#' . (int)$disbursement['contract_id'])); ?> <i class="fa-solid fa-arrow-up-right-from-square text-xs"></i>
                            </a>
                        <?php else: ?>
                            <?php echo h($disbursement['contract_doc_no'] ?? '-'); ?>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>คู่สัญญา</dt>
                    <dd class="pm-th"><?php echo h($disbursement['vendor_name'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>งวดที่</dt>
                    <dd class="pm-num"><?php echo $disbursement['milestone_no'] !== null ? h('งวดที่ ' . (int)$disbursement['milestone_no'] . ' (' . number_format((float)$disbursement['milestone_percent'], 2) . '%)') : '-'; ?></dd>
                </div>
                <div>
                    <dt>วันครบกำหนดส่งมอบ</dt>
                    <dd class="pm-num"><?php echo !empty($disbursement['milestone_due_date']) ? h(thaiDate($disbursement['milestone_due_date'], false)) : '-'; ?></dd>
                </div>
                <div>
                    <dt>วันที่ส่งมอบจริง</dt>
                    <dd class="pm-num"><?php echo !empty($disbursement['milestone_delivered_date']) ? h(thaiDate($disbursement['milestone_delivered_date'], false)) : '-'; ?></dd>
                </div>
                <div>
                    <dt>วันที่ตั้งเบิก</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($disbursement['disbursement_date'], false)); ?></dd>
                </div>
                <div>
                    <dt>จำนวนเงินตามงวดงาน</dt>
                    <dd class="pm-num"><?php echo number_format((float)$disbursement['amount'], 2); ?> บาท</dd>
                </div>
                <div>
                    <dt>หัก ณ ที่จ่าย</dt>
                    <dd class="pm-num"><?php echo number_format((float)$disbursement['wht_amount'], 2); ?> บาท</dd>
                </div>
                <div>
                    <dt>ค่าปรับ</dt>
                    <dd class="pm-num"><?php echo number_format((float)$disbursement['fine_amount'], 2); ?> บาท</dd>
                </div>
                <div>
                    <dt>ยอดเบิกสุทธิ</dt>
                    <dd class="pm-num text-base font-bold fl-t-brand"><?php echo number_format((float)$disbursement['net_amount'], 2); ?> บาท</dd>
                </div>
                <?php if (!empty($disbursement['note'])): ?>
                <div class="sm:col-span-2">
                    <dt>หมายเหตุ</dt>
                    <dd class="pm-th"><?php echo h($disbursement['note']); ?></dd>
                </div>
                <?php endif; ?>
            </dl>
        </div>
    </section>

    <?php endif; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
