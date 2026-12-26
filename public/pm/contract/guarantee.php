<?php
// public/pm/contract/guarantee.php — หลักประกันสัญญา
$pageTitle = 'หลักประกันสัญญา';
require __DIR__ . '/../../../src/init.php';

requirePermission('contract.guarantee.manage');

require_once __DIR__ . '/../../../src/modules/contract/guarantees.php';
require_once __DIR__ . '/../../../src/modules/contract/contracts.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function gtStatusMeta(string $status): array
{
    static $map = [
        'held'      => ['label' => 'ถือครองอยู่', 'class' => 'fl-tone-info', 'icon' => 'fa-shield-halved'],
        'returned'  => ['label' => 'คืนแล้ว',      'class' => 'fl-tone-ok',   'icon' => 'fa-circle-check'],
        'forfeited' => ['label' => 'ริบแล้ว',      'class' => 'fl-tone-bad',  'icon' => 'fa-ban'],
    ];
    return $map[$status] ?? ['label' => $status, 'class' => 'fl-tone-neutral', 'icon' => 'fa-circle-question'];
}

/**
 * ตรวจสอบสถานะวันหมดอายุสำหรับหลักประกันที่ยังถือครองอยู่ (held)
 * คืน null ถ้าไม่ถือครองหรือยังไม่ใกล้หมดอายุ, หรือ ['state' => 'expired'|'soon', 'days' => int]
 */
function gtExpiryAlert(string $status, ?string $expiryDate): ?array
{
    if ($status !== 'held' || empty($expiryDate)) {
        return null;
    }
    $todayTs  = strtotime(date('Y-m-d'));
    $expiryTs = strtotime($expiryDate);
    if ($expiryTs === false) {
        return null;
    }
    $diffDays = (int)floor(($expiryTs - $todayTs) / 86400);
    if ($diffDays < 0) {
        return ['state' => 'expired', 'days' => abs($diffDays)];
    }
    if ($diffDays <= 30) {
        return ['state' => 'soon', 'days' => $diffDays];
    }
    return null;
}

$userId    = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$canManage = can('contract.guarantee.manage');

$guaranteeId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$error = null;

// ---------------------------------------------------------------------------
// รับ POST ทั้งสามชนิด (สร้างหลักประกันใหม่ / คืนหลักประกัน / ริบหลักประกัน)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if ($action !== 'create') {
            $guaranteeId = (int)($_POST['guarantee_id'] ?? 0);
        }
    } elseif ($action === 'create') {
        try {
            $data = [
                'contract_id'    => (int)($_POST['contract_id'] ?? 0),
                'guarantee_kind' => $_POST['guarantee_kind'] ?? '',
                'amount'         => $_POST['amount'] ?? null,
                'issuer'         => $_POST['issuer'] ?? null,
                'reference_no'   => $_POST['reference_no'] ?? null,
                'received_date'  => $_POST['received_date'] ?? '',
                'expiry_date'    => $_POST['expiry_date'] ?? '',
            ];

            $newId = createGuarantee($data, $userId);

            $_SESSION['gt_flash'] = 'บันทึกหลักประกันสัญญาเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/contract/guarantee?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            error_log('guarantee.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('guarantee.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'return') {
        requirePermission('contract.guarantee.manage');
        $guaranteeId = (int)($_POST['guarantee_id'] ?? 0);
        try {
            returnGuarantee($guaranteeId, (string)($_POST['return_date'] ?? ''), $userId);

            $_SESSION['gt_flash'] = 'บันทึกการคืนหลักประกันเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/contract/guarantee?id=' . $guaranteeId));
            exit;
        } catch (PDOException $e) {
            error_log('guarantee.php (return): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('guarantee.php (return): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'forfeit') {
        requirePermission('contract.guarantee.manage');
        $guaranteeId = (int)($_POST['guarantee_id'] ?? 0);
        try {
            forfeitGuarantee($guaranteeId, (string)($_POST['reason'] ?? ''), $userId);

            $_SESSION['gt_flash'] = 'บันทึกการริบหลักประกันเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/contract/guarantee?id=' . $guaranteeId));
            exit;
        } catch (PDOException $e) {
            error_log('guarantee.php (forfeit): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('guarantee.php (forfeit): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$guarantee         = null;
$loadError         = null;
$rows              = [];
$activeContracts   = [];
$contractDocNoById = [];
$statusFilter      = (string)($_GET['status'] ?? '');

if ($guaranteeId <= 0) {
    try {
        $listFilter = [];
        if (in_array($statusFilter, ['held', 'returned', 'forfeited'], true)) {
            $listFilter['status'] = $statusFilter;
        }
        $rows = guaranteeList($listFilter);

        $activeContracts = contractList(['status' => 'active']);

        foreach (contractList() as $c) {
            $contractDocNoById[(int)$c['id']] = (string)$c['doc_no'];
        }
    } catch (PDOException $e) {
        error_log('guarantee.php (load list): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} else {
    try {
        $guarantee = guaranteeGet($guaranteeId);
    } catch (PDOException $e) {
        error_log('guarantee.php (load detail): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดข้อมูลหลักประกันนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $guarantee === null) {
        http_response_code(404);
    }
}

$flashSuccess = $_SESSION['gt_flash'] ?? null;
unset($_SESSION['gt_flash']);

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .pm-details-summary { cursor: pointer; list-style: none; }
    .pm-details-summary::-webkit-details-marker { display: none; }
    .pm-details-summary::marker { content: ""; }
    .pm-details-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .pm-details-summary .pm-details-chevron { transform: rotate(180deg); }
    .gt-row-held td:first-child      { border-left: 3px solid var(--status-info); }
    .gt-row-returned td:first-child  { border-left: 3px solid var(--status-ok); }
    .gt-row-forfeited td:first-child { border-left: 3px solid var(--danger-bg); }
    .gt-row-expired td:first-child   { border-left: 3px solid var(--danger-bg); }
    .gt-row-soon td:first-child      { border-left: 3px solid var(--status-warn); }
</style>

<?php if ($guaranteeId <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: รายการหลักประกันทั้งหมด + ฟอร์มบันทึกหลักประกันใหม่
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'หลักประกันสัญญา'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">หลักประกันสัญญา</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">หลักประกันซอง/สัญญา/ผลงานทุกฉบับ — บันทึกแล้วออกเลขที่เอกสารทันที เปลี่ยนสถานะภายหลังได้เมื่อคืนหรือริบ</p>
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
            <form method="GET" action="<?php echo h(publicUrl('pm/contract/guarantee')); ?>"
                  class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                <div class="fl-field">
                    <label for="fltStatus" class="cc-label">สถานะ</label>
                    <select id="fltStatus" name="status" class="cc-select">
                        <option value="" <?php echo $statusFilter === '' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <option value="held" <?php echo $statusFilter === 'held' ? 'selected' : ''; ?>>ถือครองอยู่</option>
                        <option value="returned" <?php echo $statusFilter === 'returned' ? 'selected' : ''; ?>>คืนแล้ว</option>
                        <option value="forfeited" <?php echo $statusFilter === 'forfeited' ? 'selected' : ''; ?>>ริบแล้ว</option>
                    </select>
                </div>
                <div class="flex items-center gap-2 sm:col-span-2">
                    <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-magnifying-glass"></i> ค้นหา</button>
                    <a href="<?php echo h(publicUrl('pm/contract/guarantee')); ?>" class="cc-btn cc-btn-ghost"><i class="fa-solid fa-rotate-left"></i> ล้างตัวกรอง</a>
                </div>
            </form>
        </div>
    </section>

    <?php if ($canManage): ?>
    <!-- ============= ฟอร์มบันทึกหลักประกันใหม่ ============= -->
    <details id="gtFormDetails" class="fl-box" <?php echo $error !== null ? 'open' : ''; ?>>
        <summary class="fl-box-head pm-details-summary">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-plus fl-t-brand"></i>
                <div>
                    <h3 class="text-base font-bold fl-t-strong">บันทึกหลักประกันใหม่</h3>
                    <p class="text-xs fl-t-sub pm-th">เลือกสัญญา ระบุประเภทและมูลค่าหลักประกัน — บันทึกแล้วออกเลขที่เอกสารทันที</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down pm-details-chevron" aria-hidden="true"></i>
        </summary>
        <form method="POST" id="gtForm" action="<?php echo h(publicUrl('pm/contract/guarantee')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">
            <?php
                $oldContractId = (string)($_POST['contract_id'] ?? '');
                $oldKind       = (string)($_POST['guarantee_kind'] ?? '');
                $oldAmount     = (string)($_POST['amount'] ?? '');
                $oldIssuer     = (string)($_POST['issuer'] ?? '');
                $oldRefNo      = (string)($_POST['reference_no'] ?? '');
                $oldRecvDt     = (string)($_POST['received_date'] ?? date('Y-m-d'));
                $oldExpDt      = (string)($_POST['expiry_date'] ?? '');
            ?>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="fl-field lg:col-span-2">
                    <label for="f_contract_id" class="cc-label">สัญญา</label>
                    <select id="f_contract_id" name="contract_id" required class="cc-select">
                        <option value="">— เลือกสัญญา —</option>
                        <?php foreach ($activeContracts as $c): ?>
                        <option value="<?php echo (int)$c['id']; ?>" <?php echo $oldContractId === (string)(int)$c['id'] ? 'selected' : ''; ?>>
                            <?php echo h($c['doc_no'] . ' — ' . mb_strimwidth((string)$c['title'], 0, 50, '…')); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (empty($activeContracts)): ?>
                    <p class="text-xs mt-1 pm-th" style="color:var(--warn-soft-ink);">ไม่พบสัญญาที่ยังดำเนินการอยู่ — ต้องมีสัญญาสถานะ "ดำเนินการอยู่" ก่อนจึงบันทึกหลักประกันได้</p>
                    <?php endif; ?>
                </div>
                <div class="fl-field">
                    <label for="f_guarantee_kind" class="cc-label">ประเภทหลักประกัน</label>
                    <select id="f_guarantee_kind" name="guarantee_kind" required class="cc-select">
                        <option value="">— เลือกประเภท —</option>
                        <option value="ซอง" <?php echo $oldKind === 'ซอง' ? 'selected' : ''; ?>>หลักประกันซอง</option>
                        <option value="สัญญา" <?php echo $oldKind === 'สัญญา' ? 'selected' : ''; ?>>หลักประกันสัญญา</option>
                        <option value="ผลงาน" <?php echo $oldKind === 'ผลงาน' ? 'selected' : ''; ?>>หลักประกันผลงาน</option>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="f_amount" class="cc-label">มูลค่าหลักประกัน (บาท)</label>
                    <input type="number" id="f_amount" name="amount" step="0.01" min="0.01" required
                           value="<?php echo h($oldAmount); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label for="f_issuer" class="cc-label">ผู้ออกหลักประกัน</label>
                    <input type="text" id="f_issuer" name="issuer" maxlength="255"
                           value="<?php echo h($oldIssuer); ?>" placeholder="เช่น ชื่อธนาคาร (ไม่บังคับ)" class="cc-input pm-th">
                </div>
                <div class="fl-field">
                    <label for="f_reference_no" class="cc-label">เลขที่หนังสือค้ำประกัน/เช็ค</label>
                    <input type="text" id="f_reference_no" name="reference_no" maxlength="100"
                           value="<?php echo h($oldRefNo); ?>" placeholder="ไม่บังคับ" class="cc-input pm-th">
                </div>
                <div class="fl-field">
                    <label for="f_received_date" class="cc-label">วันที่รับหลักประกัน</label>
                    <input type="date" id="f_received_date" name="received_date" required class="cc-input pm-num"
                           value="<?php echo h($oldRecvDt); ?>">
                </div>
                <div class="fl-field">
                    <label for="f_expiry_date" class="cc-label">วันหมดอายุหลักประกัน</label>
                    <input type="date" id="f_expiry_date" name="expiry_date" required class="cc-input pm-num"
                           value="<?php echo h($oldExpDt); ?>">
                </div>
            </div>

            <div class="fl-flash fl-flash-info" style="margin-bottom: 0;">
                <i class="fa-solid fa-circle-info"></i>
                <span class="pm-th">วันหมดอายุต้องไม่ก่อนวันที่รับหลักประกัน — บันทึกแล้วออกเลขที่เอกสารทันที แก้ไขข้อมูลนี้ภายหลังไม่ได้ ทำได้เพียงคืนหรือริบเท่านั้น</span>
            </div>

            <div>
                <button type="submit" id="gtSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-shield-halved"></i>
                    <span id="gtSubmitLabel">บันทึกหลักประกัน</span>
                </button>
            </div>
        </form>
    </details>
    <?php endif; ?>

    <!-- ============= ตารางรายการหลักประกัน ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-shield-halved fl-t-brand"></i> รายการหลักประกัน (<?php echo count($rows); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table" style="min-width: 880px;">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร</th>
                        <th>สัญญา</th>
                        <th>ประเภท</th>
                        <th class="pm-num-r">มูลค่า</th>
                        <th>วันหมดอายุ</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-right">การกระทำ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="7">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <b>ไม่พบหลักประกัน</b>
                            <p class="pm-th">ไม่พบหลักประกันตามเงื่อนไขที่กำหนด</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($rows as $row):
                        $meta    = gtStatusMeta((string)$row['status']);
                        $expInfo = gtExpiryAlert((string)$row['status'], $row['expiry_date'] ?? null);
                        $rowCls  = $expInfo !== null
                            ? ($expInfo['state'] === 'expired' ? 'gt-row-expired' : 'gt-row-soon')
                            : ('gt-row-' . $row['status']);
                        $docNo   = $contractDocNoById[(int)$row['contract_id']] ?? ('#' . (int)$row['contract_id']);
                    ?>
                    <tr class="<?php echo h($rowCls); ?>">
                        <td class="font-semibold fl-t-strong pm-num"><?php echo h($row['doc_no']); ?></td>
                        <td class="pm-num">
                            <a href="<?php echo h(publicUrl('pm/contract/contract?id=' . (int)$row['contract_id'])); ?>" class="fl-t-brand hover:underline">
                                <?php echo h($docNo); ?>
                            </a>
                        </td>
                        <td class="pm-th"><?php echo h('หลักประกัน' . $row['guarantee_kind']); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['amount'], 2); ?></td>
                        <td class="pm-num">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span><?php echo h(thaiDate($row['expiry_date'], false)); ?></span>
                                <?php if ($expInfo !== null && $expInfo['state'] === 'expired'): ?>
                                    <span class="fl-status fl-tone-bad"><i class="fa-solid fa-triangle-exclamation"></i> หมดอายุแล้ว (<?php echo (int)$expInfo['days']; ?> วัน)</span>
                                <?php elseif ($expInfo !== null && $expInfo['state'] === 'soon'): ?>
                                    <span class="fl-status fl-tone-warn"><i class="fa-solid fa-clock"></i> ใกล้หมดอายุ (<?php echo (int)$expInfo['days']; ?> วัน)</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="text-center">
                            <span class="fl-status <?php echo h($meta['class']); ?>">
                                <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
                            </span>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo h(publicUrl('pm/contract/guarantee?id=' . (int)$row['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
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
var gtForm = document.getElementById('gtForm');
if (gtForm) {
    gtForm.addEventListener('submit', function () {
        var btn = document.getElementById('gtSubmitBtn');
        var label = document.getElementById('gtSubmitLabel');
        btn.disabled = true;
        label.textContent = 'กำลังบันทึก...';
    });
}
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: รายละเอียดหลักประกันฉบับเดียว
     ===================================================================== -->
<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'หลักประกันสัญญา', 'href' => publicUrl('pm/contract/guarantee')],
        ['label' => $guarantee !== null ? (string)$guarantee['doc_no'] : 'รายละเอียดหลักประกัน'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดหลักประกัน</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">ข้อมูลหลักประกันฉบับนี้และการเปลี่ยนสถานะ</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/contract/guarantee')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับไปรายการหลักประกัน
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
    <?php elseif ($guarantee === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบหลักประกันนี้</b>
                <p class="pm-th">ไม่พบหลักประกันนี้ หรือถูกลบไปแล้ว</p>
                <a href="<?php echo h(publicUrl('pm/contract/guarantee')); ?>" class="cc-btn cc-btn-ghost mt-2">
                    <i class="fa-solid fa-arrow-left"></i> กลับไปรายการหลักประกัน
                </a>
            </div>
        </section>
    <?php else:
        $meta    = gtStatusMeta((string)$guarantee['status']);
        $isHeld  = $guarantee['status'] === 'held';
        $expInfo = gtExpiryAlert((string)$guarantee['status'], $guarantee['expiry_date'] ?? null);
    ?>

    <?php if ($expInfo !== null && $expInfo['state'] === 'expired'): ?>
        <?php echo renderFlash('bad', 'หลักประกันฉบับนี้หมดอายุแล้วเกินกำหนด ' . (int)$expInfo['days'] . ' วัน กรุณาดำเนินการต่ออายุ คืน หรือริบหลักประกัน'); ?>
    <?php elseif ($expInfo !== null && $expInfo['state'] === 'soon'): ?>
        <?php echo renderFlash('warn', 'หลักประกันฉบับนี้ใกล้หมดอายุในอีก ' . (int)$expInfo['days'] . ' วัน กรุณาตรวจสอบและดำเนินการก่อนวันหมดอายุ'); ?>
    <?php endif; ?>

    <!-- ============= ข้อมูลหลักประกัน ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <span class="text-lg font-bold fl-t-strong pm-num"><?php echo h($guarantee['doc_no']); ?></span>
            <span class="fl-status <?php echo h($meta['class']); ?>">
                <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
            </span>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <div>
                    <dt>สัญญา</dt>
                    <dd class="pm-num">
                        <?php if (!empty($guarantee['contract_id'])): ?>
                            <a href="<?php echo h(publicUrl('pm/contract/contract?id=' . (int)$guarantee['contract_id'])); ?>" class="fl-t-brand hover:underline">
                                <?php echo h($guarantee['contract_doc_no'] ?? ('#' . (int)$guarantee['contract_id'])); ?> <i class="fa-solid fa-arrow-up-right-from-square text-xs"></i>
                            </a>
                        <?php else: ?>
                            <?php echo h($guarantee['contract_doc_no'] ?? '-'); ?>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>คู่สัญญา</dt>
                    <dd class="pm-th"><?php echo h($guarantee['vendor_name'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>ประเภทหลักประกัน</dt>
                    <dd class="pm-th"><?php echo h('หลักประกัน' . $guarantee['guarantee_kind']); ?></dd>
                </div>
                <div>
                    <dt>มูลค่าหลักประกัน</dt>
                    <dd class="pm-num"><?php echo number_format((float)$guarantee['amount'], 2); ?> บาท</dd>
                </div>
                <div>
                    <dt>ผู้ออกหลักประกัน</dt>
                    <dd class="pm-th"><?php echo h($guarantee['issuer'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>เลขที่หนังสือค้ำประกัน/เช็ค</dt>
                    <dd class="pm-th"><?php echo h($guarantee['reference_no'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>วันที่รับหลักประกัน</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($guarantee['received_date'], false)); ?></dd>
                </div>
                <div>
                    <dt>วันหมดอายุหลักประกัน</dt>
                    <dd class="pm-num">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span><?php echo h(thaiDate($guarantee['expiry_date'], false)); ?></span>
                            <?php if ($expInfo !== null && $expInfo['state'] === 'expired'): ?>
                                <span class="fl-status fl-tone-bad"><i class="fa-solid fa-triangle-exclamation"></i> หมดอายุแล้ว</span>
                            <?php elseif ($expInfo !== null && $expInfo['state'] === 'soon'): ?>
                                <span class="fl-status fl-tone-warn"><i class="fa-solid fa-clock"></i> ใกล้หมดอายุ</span>
                            <?php endif; ?>
                        </div>
                    </dd>
                </div>
                <?php if ($guarantee['status'] === 'returned'): ?>
                <div>
                    <dt>วันที่คืนหลักประกัน</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($guarantee['return_date'], false)); ?></dd>
                </div>
                <?php elseif ($guarantee['status'] === 'forfeited'): ?>
                <div class="sm:col-span-2">
                    <dt>เหตุผลการริบหลักประกัน</dt>
                    <dd class="pm-th"><?php echo h($guarantee['forfeit_reason']); ?></dd>
                </div>
                <?php endif; ?>
            </dl>
        </div>
    </section>

    <?php if ($isHeld && $canManage): ?>
    <!-- ============= คืน/ริบหลักประกัน ============= -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <section class="fl-box" style="margin-top: 0;">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-hand-holding-dollar fl-t-brand"></i> คืนหลักประกัน</h3>
                    <p class="text-xs fl-t-sub mt-0.5 pm-th">บันทึกวันที่คืนหลักประกันให้คู่สัญญา</p>
                </div>
            </div>
            <form method="POST" id="gtReturnForm" action="<?php echo h(publicUrl('pm/contract/guarantee')); ?>" class="fl-box-body space-y-4">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="return">
                <input type="hidden" name="guarantee_id" value="<?php echo (int)$guarantee['id']; ?>">
                <div class="fl-field">
                    <label for="f_return_date" class="cc-label">วันที่คืนหลักประกัน</label>
                    <input type="date" id="f_return_date" name="return_date" required class="cc-input pm-num"
                           value="<?php echo h(date('Y-m-d')); ?>">
                </div>
                <button type="submit" id="gtReturnBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-hand-holding-dollar"></i>
                    <span id="gtReturnLabel">คืนหลักประกัน</span>
                </button>
            </form>
        </section>

        <section class="fl-box" style="margin-top: 0;">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-ban" style="color:var(--danger-bg);"></i> ริบหลักประกัน</h3>
                    <p class="text-xs fl-t-sub mt-0.5 pm-th">ใช้เมื่อคู่สัญญาผิดสัญญาตามระเบียบพัสดุ — ทำกลับคืนไม่ได้</p>
                </div>
            </div>
            <form method="POST" id="gtForfeitForm" action="<?php echo h(publicUrl('pm/contract/guarantee')); ?>" class="fl-box-body space-y-4">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="forfeit">
                <input type="hidden" name="guarantee_id" value="<?php echo (int)$guarantee['id']; ?>">
                <div class="fl-field">
                    <label for="f_reason" class="cc-label">เหตุผลการริบหลักประกัน</label>
                    <textarea id="f_reason" name="reason" rows="2" maxlength="500" required class="cc-textarea pm-th"
                              placeholder="เช่น คู่สัญญาผิดสัญญา ไม่ส่งมอบพัสดุตามกำหนด"></textarea>
                </div>
                <button type="submit" id="gtForfeitBtn" class="cc-btn cc-btn-danger">
                    <i class="fa-solid fa-ban"></i>
                    <span id="gtForfeitLabel">ริบหลักประกัน</span>
                </button>
            </form>
        </section>
    </div>
    <?php endif; ?>

    <?php endif; ?>
</div>
<script>
var gtReturnForm = document.getElementById('gtReturnForm');
if (gtReturnForm) {
    gtReturnForm.addEventListener('submit', function (e) {
        e.preventDefault();
        pmConfirm('ยืนยันบันทึกการคืนหลักประกันฉบับนี้? ทำกลับคืนไม่ได้', {
            title: 'ยืนยันการคืนหลักประกัน',
            confirmText: 'คืนหลักประกัน',
            danger: false
        }).then(function (ok) {
            if (!ok) { return; }
            var btn = document.getElementById('gtReturnBtn');
            var label = document.getElementById('gtReturnLabel');
            btn.disabled = true;
            label.textContent = 'กำลังบันทึก...';
            gtReturnForm.submit();
        });
    });
}

var gtForfeitForm = document.getElementById('gtForfeitForm');
if (gtForfeitForm) {
    gtForfeitForm.addEventListener('submit', function (e) {
        e.preventDefault();
        pmConfirm('ยืนยันริบหลักประกันฉบับนี้? ทำกลับคืนไม่ได้', {
            title: 'ยืนยันการริบหลักประกัน',
            confirmText: 'ริบหลักประกัน',
            danger: true
        }).then(function (ok) {
            if (!ok) { return; }
            var btn = document.getElementById('gtForfeitBtn');
            var label = document.getElementById('gtForfeitLabel');
            btn.disabled = true;
            label.textContent = 'กำลังริบ...';
            gtForfeitForm.submit();
        });
    });
}
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
