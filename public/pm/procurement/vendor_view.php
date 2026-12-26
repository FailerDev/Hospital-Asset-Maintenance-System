<?php
// public/pm/procurement/vendor_view.php — รายละเอียดผู้ขาย + ประวัติการประเมิน + บันทึกผลประเมินใหม่
$pageTitle = 'รายละเอียดผู้ขาย';
require __DIR__ . '/../../../src/init.php';

requirePermission('procurement.vendor.manage');

require_once __DIR__ . '/../../../src/modules/procurement/vendors.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$error  = null;

$vendorId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// ---------------------------------------------------------------------------
// ประมวลผล POST (บันทึกผลประเมินใหม่) — ก่อนโหลดรายละเอียดด้านล่างเสมอ
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        http_response_code(400);
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง';
        $vendorId = (int)($_POST['vendor_id'] ?? $vendorId);
    } elseif ($action === 'evaluate') {
        requirePermission('procurement.vendor.manage');

        $postVendorId = (int)($_POST['vendor_id'] ?? 0);

        try {
            recordVendorEvaluation([
                'vendor_id'      => $postVendorId,
                'score'          => $_POST['score'] ?? null,
                'evaluated_date' => $_POST['evaluated_date'] ?? '',
                'fiscal_year_id' => $_POST['fiscal_year_id'] ?? null,
                'criteria_note'  => $_POST['criteria_note'] ?? null,
            ], $userId);

            $_SESSION['vv_flash'] = 'บันทึกผลประเมินผู้ขายเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/procurement/vendor_view?id=' . $postVendorId));
            exit;
        } catch (PDOException $e) {
            error_log('vendor_view.php (evaluate): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
            $vendorId = $postVendorId;
        } catch (InvalidArgumentException | RuntimeException $e) {
            http_response_code(400);
            $error = $e->getMessage();
            $vendorId = $postVendorId;
        }
    } else {
        http_response_code(400);
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูลแสดงผล + ตั้ง http_response_code() ทั้งหมดก่อน include header.php เสมอ
// =============================================================================
$loadError    = null;
$vendor       = null;
$avgScore     = null;
$evaluations  = [];
$fiscalYears  = [];

try {
    if ($vendorId > 0) {
        $vendor = vendorGet($vendorId);

        if ($vendor === null) {
            http_response_code(404);
        } else {
            $avgScore    = vendorAverageScore($vendorId);
            $evaluations = vendorEvaluationsFor($vendorId);
            $fiscalYears = listFiscalYears();
        }
    } else {
        http_response_code(404);
    }
} catch (PDOException $e) {
    error_log('vendor_view.php (load): ' . $e->getMessage());
    http_response_code(500);
    $loadError = 'ไม่สามารถโหลดข้อมูลผู้ขายได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
}

$canManage = can('procurement.vendor.manage');
$fyMap     = array_column($fiscalYears, 'year_be', 'id');

$flashSuccess = $_SESSION['vv_flash'] ?? null;
unset($_SESSION['vv_flash']);

$oldScore  = $error !== null ? (string)($_POST['score'] ?? '') : '';
$oldEvalDt = $error !== null ? (string)($_POST['evaluated_date'] ?? date('Y-m-d')) : date('Y-m-d');
$oldFyId   = $error !== null ? (string)($_POST['fiscal_year_id'] ?? '') : '';
$oldNote   = $error !== null ? (string)($_POST['criteria_note'] ?? '') : '';

include __DIR__ . '/../../../src/header.php';
?>

<div class="space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรกพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ทะเบียนผู้ขาย', 'href' => publicUrl('pm/procurement/vendor')],
        ['label' => $vendor !== null ? (string)$vendor['vendor_code'] : 'รายละเอียดผู้ขาย'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดผู้ขาย</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">ข้อมูลพื้นฐาน คะแนนประเมินเฉลี่ย และประวัติการประเมินผลงานทั้งหมด</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/procurement/vendor')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับไปทะเบียนผู้ขาย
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
    <?php elseif ($vendor === null): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-file-circle-question"></i>
            <b>ไม่พบผู้ขายรายนี้</b>
            <p class="pm-th">ไม่พบผู้ขายรายนี้ หรือถูกลบไปแล้ว</p>
            <a href="<?php echo h(publicUrl('pm/procurement/vendor')); ?>" class="cc-btn cc-btn-ghost mt-2">
                <i class="fa-solid fa-arrow-left"></i> กลับไปทะเบียนผู้ขาย
            </a>
        </div>
    </section>

    <?php else: ?>
    <!-- ============= 1. ข้อมูลพื้นฐาน ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <span class="text-lg font-bold fl-t-strong pm-th"><?php echo h($vendor['vendor_code'] . ' — ' . $vendor['name']); ?></span>
            <?php if ((int)$vendor['is_active'] === 1): ?>
                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> เปิดใช้งาน</span>
            <?php else: ?>
                <span class="fl-status fl-tone-neutral"><i class="fa-solid fa-ban"></i> ปิดใช้งาน</span>
            <?php endif; ?>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <div>
                    <dt>ประเภทผู้ขาย</dt>
                    <dd class="pm-th"><?php echo h($vendor['vendor_type'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>เลขประจำตัวผู้เสียภาษี</dt>
                    <dd class="pm-num"><?php echo h($vendor['tax_id'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>โทรศัพท์</dt>
                    <dd class="pm-num"><?php echo h($vendor['phone'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>อีเมล</dt>
                    <dd><?php echo h($vendor['email'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>ผู้ติดต่อ</dt>
                    <dd class="pm-th"><?php echo h($vendor['contact_person'] ?? '-'); ?></dd>
                </div>
                <div class="sm:col-span-2">
                    <dt>ที่อยู่</dt>
                    <dd class="pm-th"><?php echo h($vendor['address'] ?? '-'); ?></dd>
                </div>
                <div class="sm:col-span-2">
                    <dt>หมายเหตุ</dt>
                    <dd class="pm-th"><?php echo h($vendor['note'] ?? '-'); ?></dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= 2. คะแนนเฉลี่ย + ประวัติการประเมิน ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <h3><i class="fa-solid fa-star-half-stroke fl-t-brand"></i> ประวัติการประเมินผลงาน</h3>
                <p class="text-xs fl-t-sub mt-0.5 pm-th">ทั้งหมด <?php echo count($evaluations); ?> ครั้ง</p>
            </div>
            <div class="text-left sm:text-right">
                <div class="text-xs font-semibold fl-t-sub">คะแนนเฉลี่ย</div>
                <div class="text-xl font-bold fl-t-strong pm-num">
                    <?php echo $avgScore === null ? '— ยังไม่เคยประเมิน —' : number_format((float)$avgScore, 2) . ' / 100'; ?>
                </div>
            </div>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[680px]">
                <thead>
                    <tr>
                        <th>วันที่ประเมิน</th>
                        <th>ปีงบประมาณ</th>
                        <th class="pm-num-r">คะแนน</th>
                        <th>หมายเหตุ/เกณฑ์ประกอบ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($evaluations)): ?>
                    <tr><td colspan="4">
                        <div class="fl-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <p class="pm-th">ยังไม่เคยมีการประเมินผู้ขายรายนี้</p>
                        </div>
                    </td></tr>
                    <?php else: foreach ($evaluations as $ev):
                        $fyLabel = isset($fyMap[(int)$ev['fiscal_year_id']]) ? ('พ.ศ. ' . (int)$fyMap[(int)$ev['fiscal_year_id']]) : ('#' . (int)$ev['fiscal_year_id']);
                    ?>
                    <tr>
                        <td class="pm-num"><?php echo h(thaiDate($ev['evaluated_date'], false)); ?></td>
                        <td><?php echo h($fyLabel); ?></td>
                        <td class="pm-num-r font-semibold fl-t-strong"><?php echo number_format((float)$ev['score'], 2); ?></td>
                        <td class="pm-th"><?php echo h($ev['criteria_note'] ?? '-'); ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ============= 3. ฟอร์มบันทึกผลประเมินใหม่ ============= -->
    <?php if ($canManage && $vendor['deleted_at'] === null): ?>
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <h3><i class="fa-solid fa-clipboard-check fl-t-brand"></i> บันทึกผลประเมินใหม่</h3>
                <p class="text-xs fl-t-sub mt-0.5 pm-th">คะแนน 0-100 พร้อมหมายเหตุ/เกณฑ์ประกอบเป็นข้อความอิสระ</p>
            </div>
        </div>
        <form method="POST" action="<?php echo h(publicUrl('pm/procurement/vendor_view?id=' . $vendorId)); ?>" id="vvEvalForm" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="evaluate">
            <input type="hidden" name="vendor_id" value="<?php echo (int)$vendorId; ?>">

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="fl-field">
                    <label for="vvScore" class="cc-label">คะแนนประเมิน (0-100)</label>
                    <input type="number" id="vvScore" name="score" min="0" max="100" step="0.01" required
                           value="<?php echo h($oldScore); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label for="vvEvaluatedDate" class="cc-label">วันที่ประเมิน</label>
                    <input type="date" id="vvEvaluatedDate" name="evaluated_date" required
                           value="<?php echo h($oldEvalDt); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label for="vvFiscalYearId" class="cc-label">ปีงบประมาณ</label>
                    <select id="vvFiscalYearId" name="fiscal_year_id" class="cc-select">
                        <option value="">— ปีงบประมาณปัจจุบัน —</option>
                        <?php foreach ($fiscalYears as $fy): ?>
                        <option value="<?php echo (int)$fy['id']; ?>" <?php echo $oldFyId === (string)(int)$fy['id'] ? 'selected' : ''; ?>><?php echo h('พ.ศ. ' . $fy['year_be']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field sm:col-span-2 lg:col-span-4">
                    <label for="vvCriteriaNote" class="cc-label">หมายเหตุ/เกณฑ์ประกอบ</label>
                    <textarea id="vvCriteriaNote" name="criteria_note" rows="2" class="cc-textarea pm-th"><?php echo h($oldNote); ?></textarea>
                </div>
            </div>

            <div>
                <button type="submit" id="vvSaveBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i>
                    <span id="vvSaveLabel">บันทึกผลประเมิน</span>
                </button>
            </div>
        </form>
    </section>
    <?php elseif ($canManage && $vendor['deleted_at'] !== null): ?>
    <?php echo renderFlash('warn', 'ผู้ขายรายนี้ถูกปิดใช้งานถาวรแล้ว ไม่สามารถบันทึกผลประเมินใหม่ได้'); ?>
    <?php endif; ?>

    <?php endif; ?>
</div>
<script>
var vvEvalForm = document.getElementById('vvEvalForm');
if (vvEvalForm) {
    vvEvalForm.addEventListener('submit', function () {
        var btn = document.getElementById('vvSaveBtn');
        var label = document.getElementById('vvSaveLabel');
        btn.disabled = true;
        label.textContent = 'กำลังบันทึก...';
    });
}
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
