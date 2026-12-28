<?php
// =============================================================================
// public/my_repairs.php — ติดตามสถานะงานซ่อมของผู้แจ้ง + ตรวจรับเครื่องคืนและประเมิน 1-5 ดาว
// กฎเหล็ก: 0 Unicode Emojis — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Semantic Tokens
// =============================================================================
$pageTitle = 'รายการแจ้งซ่อมของฉัน';
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn()) {
    header('Location: login');
    exit;
}
if (!can('repair.repair.view_own') && !can('repair.repair.create') && !canManageRepairs()) {
    requirePermission('repair.repair.view_own');
}

require_once __DIR__ . '/../src/modules/repairs/repairs.php';

function myrEsc(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId    = (int)$_SESSION['user_id'];
$canRepMgr = canManageRepairs();

// =============================================================================
// AJAX: ดึงไทม์ไลน์และรูปแนบของใบงานซ่อม
// =============================================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'detail') {
    header('Content-Type: application/json; charset=UTF-8');
    $rid = (int)($_GET['id'] ?? 0);
    $row = $rid > 0 ? repairGet($rid) : null;
    if ($row === null || ((int)$row['user_id'] !== $userId && !$canRepMgr)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'ไม่พบรายการหรือไม่มีสิทธิ์เข้าถึง'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['ok' => true, 'repair' => $row], JSON_UNESCAPED_UNICODE);
    exit;
}

// =============================================================================
// POST: ผู้แจ้งตรวจรับงานซ่อมคืน (verifyRepairHandover)
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'verify_handover') {
    if (!verifyCsrfToken()) {
        $_SESSION['error'] = 'Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่';
        header('Location: my_repairs');
        exit;
    }

    $rid      = (int)($_POST['repair_id'] ?? 0);
    $decision = (string)($_POST['decision'] ?? '');
    $scoreRaw = isset($_POST['satisfaction_score']) && $_POST['satisfaction_score'] !== '' ? (int)$_POST['satisfaction_score'] : null;
    $note     = trim((string)($_POST['handover_note'] ?? ''));

    try {
        $cur = $rid > 0 ? repairGet($rid) : null;
        if ($cur === null || ((int)$cur['user_id'] !== $userId && !$canRepMgr)) {
            throw new RuntimeException('คุณไม่มีสิทธิ์ตรวจรับใบงานซ่อมรายการนี้');
        }
        verifyRepairHandover($rid, $decision, $decision === 'accept' ? ($scoreRaw ?: 5) : null, $note, $userId);
        $_SESSION['success'] = $decision === 'accept'
            ? 'ยืนยันตรวจรับงานซ่อมคืนและบันทึกคะแนนความพึงพอใจเรียบร้อยแล้ว ขอบคุณครับ'
            : 'ส่งใบงานกลับให้ทีมช่างแก้ไขเพิ่มเติมเรียบร้อยแล้ว';
    } catch (PDOException $e) {
        error_log('my_repairs verify_handover: ' . $e->getMessage());
        $_SESSION['error'] = 'เกิดข้อผิดพลาดในการบันทึกผลตรวจรับ กรุณาลองใหม่';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['error'] = $e->getMessage();
    }
    header('Location: my_repairs');
    exit;
}

$validStatuses = repairStatuses(true);
$statusFilter  = in_array($_GET['status'] ?? '', $validStatuses, true) ? $_GET['status'] : 'all';
$search        = trim((string)($_GET['q'] ?? ''));

// นับจำนวนต่อสถานะของผู้ใช้คนนี้
$statStmt = $pdo->prepare('SELECT status, COUNT(*) AS c FROM repairs WHERE user_id = ? GROUP BY status');
$statStmt->execute([$userId]);
$statusCounts = $statStmt->fetchAll(PDO::FETCH_KEY_PAIR);
$totalMine    = array_sum(array_map('intval', $statusCounts));
$waitingSign  = (int)($statusCounts['รอตรวจรับงาน'] ?? 0);

$allMatching = repairList([
    'user_id' => $userId,
    'status'  => $statusFilter !== 'all' ? $statusFilter : null,
    'search'  => $search !== '' ? $search : null,
]);

$perPage     = 12;
$totalRows   = count($allMatching);
$totalPages  = max(1, (int)ceil($totalRows / $perPage));
$currentPage = min($totalPages, max(1, (int)($_GET['page'] ?? 1)));
$repairs     = array_slice($allMatching, ($currentPage - 1) * $perPage, $perPage);

$repairToneMap = [
    'รอดำเนินการ'  => 'fl-tone-warn',
    'รับงานแล้ว'   => 'fl-tone-info',
    'กำลังซ่อม'    => 'fl-tone-brand',
    'รออะไหล่'     => 'fl-tone-warn',
    'ส่งต่อภายนอก' => 'fl-tone-info',
    'รอตรวจรับงาน' => 'fl-tone-info',
    'ซ่อมเสร็จ'    => 'fl-tone-ok',
    'ซ่อมไม่ได้'   => 'fl-tone-bad',
    'ยกเลิก'       => 'fl-tone-neutral',
];
$urgencyToneMap = [
    'ปกติ'    => 'fl-tone-ok',
    'ด่วน'    => 'fl-tone-warn',
    'ด่วนมาก' => 'fl-tone-bad',
];

$flashSuccess = $_SESSION['success'] ?? '';
$flashError   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

include __DIR__ . '/../src/header.php';
?>

<style>
.fl-tabs.fl-tabs-scroll { flex-wrap: nowrap; }
@media (min-width: 640px) { .fl-tabs.fl-tabs-scroll { flex-wrap: wrap; } }
.myr-star-btn {
    width: 40px; height: 40px; border-radius: 10px; border: 1px solid var(--border);
    background: var(--surface); color: var(--ink-muted); font-size: 16px; cursor: pointer;
    transition: all .12s ease;
}
.myr-star-btn.is-lit {
    background: var(--warn-soft-bg); border-color: var(--warn-soft-ink); color: var(--warn-soft-ink);
}
.myr-tl-list { padding-left: 18px; padding-top: 4px; padding-bottom: 4px; }
.myr-tl-item { position: relative; padding-left: 16px; padding-bottom: 14px; border-left: 2px solid var(--border); line-height: 1.5; }
.myr-tl-item:last-child { border-left-color: transparent; padding-bottom: 2px; }
.myr-tl-dot {
    position: absolute; left: -6px; top: 4px; width: 10px; height: 10px;
    border-radius: 999px; background: var(--from); box-shadow: 0 0 0 3px var(--surface);
}
#myrDlgSummary { padding: 14px 16px; line-height: 1.65; overflow: visible; word-break: break-word; }
</style>

<div class="pm-th max-w-7xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม'],
        ['label' => 'รายการแจ้งซ่อมของฉัน'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายการแจ้งซ่อมของฉัน</h2>
            <p class="text-sm fl-t-sub mt-0.5">ติดตามไทม์ไลน์การซ่อมแบบเรียลไทม์ และกดตรวจรับเครื่องคืนเมื่อช่างซ่อมเสร็จ</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <form method="GET" class="flex items-center gap-1.5 min-w-0" style="max-width: 100%;">
                <?php if ($statusFilter !== 'all'): ?><input type="hidden" name="status" value="<?php echo myrEsc($statusFilter); ?>"><?php endif; ?>
                <input type="search" name="q" value="<?php echo myrEsc($search); ?>" placeholder="ค้นหาเลขที่ ซบ. / ชื่อเครื่อง..." class="cc-input min-w-0" style="width: 14rem; max-width: 100%;">
                <button type="submit" class="cc-btn cc-btn-ghost shrink-0" aria-label="ค้นหา"><i class="fa-solid fa-magnifying-glass text-xs"></i></button>
            </form>
            <a href="repair" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-plus text-xs"></i> แจ้งซ่อมใหม่
            </a>
        </div>
    </div>

    <?php if ($flashSuccess !== '') echo renderFlash('ok', $flashSuccess); ?>
    <?php if ($flashError !== '') echo renderFlash('bad', $flashError); ?>

    <?php if ($waitingSign > 0): ?>
    <div class="fl-flash fl-flash-info flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3" role="status">
        <div class="flex items-center gap-2.5">
            <i class="fa-solid fa-clipboard-check"></i>
            <span>ช่างดำเนินการซ่อมเสร็จและส่งมอบคืนแล้ว <strong class="pm-num"><?php echo number_format($waitingSign); ?></strong> รายการ กรุณาตรวจสอบการใช้งานและกดยืนยันรับคืน</span>
        </div>
        <a href="my_repairs?status=<?php echo urlencode('รอตรวจรับงาน'); ?>" class="cc-btn cc-btn-primary cc-btn-sm whitespace-nowrap">
            ดูรายการรอตรวจรับ (<?php echo number_format($waitingSign); ?>)
        </a>
    </div>
    <?php endif; ?>

    <!-- Status Tabs -->
    <div class="fl-tabs fl-tabs-scroll overflow-x-auto pb-1" role="tablist" aria-label="กรองตามสถานะซ่อม">
        <a href="my_repairs<?php echo $search !== '' ? ('?q=' . urlencode($search)) : ''; ?>" class="shrink-0 <?php echo $statusFilter === 'all' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-layer-group text-xs"></i>
            <span>ทั้งหมด</span>
            <span class="pm-num text-xs opacity-80">(<?php echo number_format($totalMine); ?>)</span>
        </a>
        <?php foreach ($validStatuses as $stKey):
            $stMeta = repairStatusMeta($stKey);
            $cnt    = (int)($statusCounts[$stKey] ?? 0);
            if ($cnt === 0 && !in_array($stKey, ['รอดำเนินการ', 'กำลังซ่อม', 'รอตรวจรับงาน', 'ซ่อมเสร็จ'], true) && $statusFilter !== $stKey) {
                continue;
            }
            $qs = http_build_query(array_filter(['status' => $stKey, 'q' => $search]));
        ?>
        <a href="?<?php echo myrEsc($qs); ?>" class="shrink-0 <?php echo $statusFilter === $stKey ? 'fl-on' : ''; ?>">
            <i class="fa-solid <?php echo $stMeta['icon']; ?> text-xs"></i>
            <span><?php echo myrEsc($stMeta['label']); ?></span>
            <span class="pm-num text-xs opacity-80">(<?php echo number_format($cnt); ?>)</span>
        </a>
        <?php endforeach; ?>
    </div>

    <?php if (empty($repairs)): ?>
    <div class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-inbox"></i>
            <b><?php echo ($statusFilter !== 'all' || $search !== '') ? 'ไม่พบรายการซ่อมตามตัวกรองที่เลือก' : 'ยังไม่มีรายการแจ้งซ่อมของคุณ'; ?></b>
            <div class="flex flex-wrap gap-2 mt-2">
                <?php if ($statusFilter !== 'all' || $search !== ''): ?>
                <a href="my_repairs" class="cc-btn cc-btn-ghost cc-btn-sm"><i class="fa-solid fa-rotate-left text-xs"></i> ล้างตัวกรอง</a>
                <?php endif; ?>
                <a href="repair" class="cc-btn cc-btn-primary cc-btn-sm"><i class="fa-solid fa-plus text-xs"></i> แจ้งซ่อมใหม่</a>
            </div>
        </div>
    </div>
    <?php else: ?>
    <div class="fl-box">
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[820px]">
                <thead>
                    <tr>
                        <th>เลขที่ใบงาน / วันที่แจ้ง</th>
                        <th>รายการ / สถานที่</th>
                        <th>อาการ &amp; ความคืบหน้าช่าง</th>
                        <th>ความเร่งด่วน</th>
                        <th>สถานะ</th>
                        <th class="text-right">ไทม์ไลน์ / ตรวจรับ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($repairs as $rp):
                        $sm     = repairStatusMeta($rp['status']);
                        $um     = repairUrgencyMeta($rp['urgency']);
                        $sTone  = $repairToneMap[$rp['status']] ?? 'fl-tone-neutral';
                        $uTone  = $urgencyToneMap[$rp['urgency']] ?? 'fl-tone-neutral';
                        $docNo  = !empty($rp['doc_no']) ? $rp['doc_no'] : ('#R' . str_pad((string)$rp['id'], 4, '0', STR_PAD_LEFT));
                        $canSignOff = ($rp['status'] === 'รอตรวจรับงาน') || ($rp['status'] === 'ซ่อมเสร็จ' && empty($rp['verified_at']));
                    ?>
                    <tr>
                        <td class="whitespace-nowrap">
                            <p class="text-xs font-mono font-semibold fl-t-strong"><?php echo myrEsc($docNo); ?></p>
                            <p class="text-xs fl-t-sub mt-0.5"><?php echo myrEsc(thaiDate($rp['created_at'], true)); ?></p>
                        </td>
                        <td>
                            <p class="text-sm font-semibold fl-t-strong"><?php echo myrEsc($rp['model']); ?></p>
                            <p class="text-xs fl-t-sub mt-0.5">
                                <?php if (!empty($rp['serial_number'])): ?><span class="font-mono"><?php echo myrEsc($rp['serial_number']); ?></span> · <?php endif; ?>
                                <?php echo myrEsc($rp['repair_location']); ?>
                            </p>
                        </td>
                        <td class="max-w-xs">
                            <p class="text-sm fl-t truncate" title="<?php echo myrEsc($rp['problem_description']); ?>"><?php echo myrEsc($rp['problem_description']); ?></p>
                            <?php if (!empty($rp['effective_assigned_to'])): ?>
                            <p class="text-xs fl-t-sub mt-0.5"><i class="fa-solid fa-user-gear mr-1"></i>ช่างผู้ดูแล: <?php echo myrEsc($rp['effective_assigned_to']); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($rp['repair_notes'])): ?>
                            <p class="text-xs fl-t-brand mt-0.5 truncate"><i class="fa-regular fa-comment-dots mr-1"></i><?php echo myrEsc($rp['repair_notes']); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($rp['satisfaction_score'])): ?>
                            <p class="text-xs mt-1" style="color: var(--warn-soft-ink);">
                                <?php for ($s = 1; $s <= (int)$rp['satisfaction_score']; $s++): ?><i class="fa-solid fa-star text-[10px]"></i><?php endfor; ?>
                                <span class="fl-t-sub ml-1">(ตรวจรับแล้ว)</span>
                            </p>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="fl-status <?php echo $uTone; ?>">
                                <i class="fa-solid <?php echo $um['icon']; ?> text-[10px]"></i> <?php echo myrEsc($um['label']); ?>
                            </span>
                        </td>
                        <td>
                            <span class="fl-status <?php echo $sTone; ?>">
                                <i class="fa-solid <?php echo $sm['icon']; ?> text-[10px]"></i> <?php echo myrEsc($sm['label']); ?>
                            </span>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <?php if ($canSignOff): ?>
                                <button type="button" onclick="openMyRepairModal(<?php echo (int)$rp['id']; ?>, true)" class="cc-btn cc-btn-primary cc-btn-sm">
                                    <i class="fa-solid fa-clipboard-check text-xs"></i> ตรวจรับเครื่องคืน
                                </button>
                                <?php else: ?>
                                <button type="button" onclick="openMyRepairModal(<?php echo (int)$rp['id']; ?>, false)" class="cc-btn cc-btn-ghost cc-btn-sm">
                                    <i class="fa-solid fa-timeline text-xs"></i> ดูไทม์ไลน์
                                </button>
                                <?php endif; ?>
                                <a href="repair_print?id=<?php echo (int)$rp['id']; ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm" title="พิมพ์ใบงานขอซ่อม">
                                    <i class="fa-solid fa-print text-xs"></i>
                                </a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($totalPages > 1):
        $myrPageHref = static function (int $p) use ($statusFilter, $search): string {
            $pQs = http_build_query(array_filter([
                'status' => $statusFilter !== 'all' ? $statusFilter : '',
                'q'      => $search,
                'page'   => $p > 1 ? $p : '',
            ]));
            return $pQs !== '' ? ('?' . $pQs) : 'my_repairs';
        };
    ?>
    <div class="flex items-center justify-between gap-3 flex-wrap">
        <p class="text-xs fl-t-sub pm-num">หน้า <?php echo $currentPage; ?> จาก <?php echo $totalPages; ?> (ทั้งหมด <?php echo number_format($totalRows); ?> รายการ)</p>
        <nav class="inline-flex flex-wrap items-center gap-1" aria-label="เปลี่ยนหน้ารายการแจ้งซ่อมของฉัน">
            <a href="<?php echo $currentPage > 1 ? myrEsc($myrPageHref($currentPage - 1)) : '#'; ?>"
               class="cc-btn cc-btn-ghost cc-btn-sm <?php echo $currentPage > 1 ? '' : 'opacity-40 pointer-events-none'; ?>" aria-label="หน้าก่อนหน้า">
                <i class="fa-solid fa-chevron-left text-xs"></i>
            </a>
            <?php
            $startP = max(1, $currentPage - 2);
            $endP   = min($totalPages, $currentPage + 2);
            if ($startP > 1) {
                echo '<a href="' . myrEsc($myrPageHref(1)) . '" class="cc-btn cc-btn-ghost cc-btn-sm pm-num">1</a>';
                if ($startP > 2) {
                    echo '<span class="px-1 text-xs fl-t-sub">...</span>';
                }
            }
            for ($p = $startP; $p <= $endP; $p++):
            ?>
            <a href="<?php echo myrEsc($myrPageHref($p)); ?>"
               class="cc-btn cc-btn-sm pm-num <?php echo $p === $currentPage ? 'cc-btn-primary' : 'cc-btn-ghost'; ?>"
               <?php echo $p === $currentPage ? 'aria-current="page"' : ''; ?>><?php echo $p; ?></a>
            <?php endfor; ?>
            <?php if ($endP < $totalPages) {
                if ($endP < $totalPages - 1) {
                    echo '<span class="px-1 text-xs fl-t-sub">...</span>';
                }
                echo '<a href="' . myrEsc($myrPageHref($totalPages)) . '" class="cc-btn cc-btn-ghost cc-btn-sm pm-num">' . $totalPages . '</a>';
            } ?>
            <a href="<?php echo $currentPage < $totalPages ? myrEsc($myrPageHref($currentPage + 1)) : '#'; ?>"
               class="cc-btn cc-btn-ghost cc-btn-sm <?php echo $currentPage < $totalPages ? '' : 'opacity-40 pointer-events-none'; ?>" aria-label="หน้าถัดไป">
                <i class="fa-solid fa-chevron-right text-xs"></i>
            </a>
        </nav>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<!-- Modal ไทม์ไลน์ & ตรวจรับงานซ่อมคืน -->
<dialog id="myRepairDialog" class="fl-modal fl-modal-lg">
    <div class="fl-modal-shell">
        <div class="fl-modal-head">
            <div>
                <h3 id="myrDlgTitle" class="text-base font-bold fl-t-strong">รายละเอียดและไทม์ไลน์การซ่อม</h3>
                <p id="myrDlgSub" class="text-xs fl-t-sub mt-0.5"></p>
            </div>
            <button type="button" onclick="document.getElementById('myRepairDialog').close()" class="fl-iconbtn" aria-label="ปิด">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="fl-modal-body space-y-4">
            <div id="myrDlgSummary" class="rounded-xl fl-bg-sunken border fl-bd text-xs space-y-2"></div>

            <div id="myrAttachmentsWrap" class="hidden space-y-1.5" hidden>
                <p class="text-xs font-bold fl-t-strong"><i class="fa-solid fa-paperclip fl-t-brand mr-1"></i>รูปถ่ายและไฟล์แนบ</p>
                <div id="myrAttachmentsList" class="flex flex-wrap gap-2"></div>
            </div>

            <div>
                <p class="text-xs font-bold fl-t-strong mb-2.5"><i class="fa-solid fa-clock-rotate-left fl-t-brand mr-1"></i>ไทม์ไลน์ความคืบหน้าทุกขั้นตอน</p>
                <div id="myrTimelineBox" class="myr-tl-list"></div>
            </div>

            <!-- ฟอร์มตรวจรับงานซ่อมคืน (แสดงเมื่อสถานะ รอตรวจรับงาน หรือ ซ่อมเสร็จแต่ยังไม่เคยตรวจรับ) -->
            <form method="POST" id="myrHandoverForm" class="hidden p-4 rounded-xl border-2 fl-bd space-y-3" style="background: var(--sunken);">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="verify_handover">
                <input type="hidden" name="repair_id" id="myr_repair_id" value="">
                <input type="hidden" name="decision" id="myr_decision" value="accept">
                <input type="hidden" name="satisfaction_score" id="myr_score" value="5">

                <div class="flex items-center justify-between flex-wrap gap-2">
                    <h4 class="text-sm font-bold fl-t-strong"><i class="fa-solid fa-clipboard-check fl-t-brand mr-1"></i>ตรวจรับเครื่องคืนและประเมินความพึงพอใจ</h4>
                    <div class="inline-flex gap-1.5" id="myrStarGroup" role="radiogroup" aria-label="คะแนนความพึงพอใจ 1 ถึง 5 ดาว">
                        <?php for ($st = 1; $st <= 5; $st++): ?>
                        <button type="button" class="myr-star-btn is-lit" data-star="<?php echo $st; ?>" title="<?php echo $st; ?> ดาว">
                            <i class="fa-solid fa-star"></i>
                        </button>
                        <?php endfor; ?>
                    </div>
                </div>

                <div>
                    <label for="myr_note" class="cc-label">ข้อเสนอแนะ หรือระบุอาการที่ยังไม่หาย (บังคับระบุเมื่อส่งกลับให้ช่างแก้ใหม่)</label>
                    <textarea name="handover_note" id="myr_note" rows="2" maxlength="500" placeholder="เช่น ทดสอบใช้งานเรียบร้อยดีมาก หรือ อาการเดิมยังเป็นอยู่เมื่อเปิดต่อเนื่อง..." class="cc-textarea"></textarea>
                </div>

                <div class="flex flex-wrap gap-2 pt-1">
                    <button type="button" onclick="submitHandover('accept')" class="cc-btn cc-btn-primary flex-1">
                        <i class="fa-solid fa-circle-check text-xs"></i> ยืนยันรับเครื่องคืน (ใช้งานได้ปกติ)
                    </button>
                    <button type="button" onclick="submitHandover('reject')" class="cc-btn cc-btn-danger">
                        <i class="fa-solid fa-rotate-left text-xs"></i> อาการยังไม่หาย — ส่งกลับช่าง
                    </button>
                </div>
            </form>
        </div>
        <div class="fl-modal-foot">
            <button type="button" onclick="document.getElementById('myRepairDialog').close()" class="cc-btn cc-btn-ghost">ปิดหน้าต่าง</button>
        </div>
    </div>
</dialog>

<script>
var MYR_THAI_MONTHS_SHORT = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];

function myrFormatThaiDateTime(isoStr) {
    var s = String(isoStr == null ? '' : isoStr).trim();
    if (!s) return '-';
    var m = s.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::\d{2})?)?/);
    if (!m) return s;
    var y = parseInt(m[1], 10);
    var mo = parseInt(m[2], 10);
    var d = parseInt(m[3], 10);
    var be = y < 2400 ? (y + 543) : y;
    var mLabel = MYR_THAI_MONTHS_SHORT[mo] || m[2];
    if (m[4] !== undefined && m[5] !== undefined) {
        return d + ' ' + mLabel + ' ' + be + ' ' + m[4] + ':' + m[5] + ' น.';
    }
    return d + ' ' + mLabel + ' ' + be;
}

function myrEscHtml(s) {
    return String(s == null ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function setStarRating(score) {
    document.getElementById('myr_score').value = String(score);
    document.querySelectorAll('#myrStarGroup .myr-star-btn').forEach(function(b) {
        var v = parseInt(b.getAttribute('data-star'), 10);
        b.classList.toggle('is-lit', v <= score);
    });
}

document.querySelectorAll('#myrStarGroup .myr-star-btn').forEach(function(b) {
    b.addEventListener('click', function() {
        setStarRating(parseInt(b.getAttribute('data-star'), 10));
    });
});

function openMyRepairModal(id, focusSignOff) {
    var dlg = document.getElementById('myRepairDialog');
    document.getElementById('myrDlgTitle').textContent = 'กำลังโหลดข้อมูลใบงาน...';
    document.getElementById('myrTimelineBox').innerHTML = '';
    document.getElementById('myrHandoverForm').classList.add('hidden');
    dlg.showModal();

    fetch('my_repairs?ajax=detail&id=' + encodeURIComponent(id), { credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if (!res.ok || !res.repair) return;
            var r = res.repair;
            var docNo = r.doc_no || ('#R' + String(r.id).padStart(4, '0'));
            document.getElementById('myrDlgTitle').textContent = r.model || 'ใบแจ้งซ่อม';
            document.getElementById('myrDlgSub').textContent = docNo + ' · แจ้งเมื่อ ' + myrFormatThaiDateTime(r.created_at) + ' · สถานะปัจจุบัน: ' + r.status;

            document.getElementById('myrDlgSummary').innerHTML =
                '<div><strong>สถานที่:</strong> ' + myrEscHtml(r.repair_location || '-') + '</div>'
                + '<div class="pt-0.5"><strong>อาการที่แจ้ง:</strong> ' + myrEscHtml(r.problem_description || '-') + '</div>'
                + (r.assigned_user_fullname || r.assigned_to ? ('<div><strong>ช่างผู้รับผิดชอบ:</strong> ' + myrEscHtml(r.assigned_user_fullname || r.assigned_to) + '</div>') : '')
                + (r.repair_notes ? ('<div><strong>บันทึกการซ่อมจากช่าง:</strong> ' + myrEscHtml(r.repair_notes) + '</div>') : '')
                + (r.root_cause ? ('<div><strong>สาเหตุที่ตรวจพบ:</strong> ' + myrEscHtml(r.root_cause) + '</div>') : '');

            var attWrap = document.getElementById('myrAttachmentsWrap');
            var attList = document.getElementById('myrAttachmentsList');
            if (Array.isArray(r.attachments) && r.attachments.length > 0) {
                attList.innerHTML = r.attachments.map(function(a) {
                    var url = 'pm/attachment?id=' + encodeURIComponent(a.id);
                    return '<a href="' + myrEscHtml(url) + '" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm"><i class="fa-solid fa-file-image text-xs"></i> ' + myrEscHtml(a.original_name) + '</a>';
                }).join('');
                attWrap.hidden = false;
                attWrap.classList.remove('hidden');
            } else {
                attWrap.hidden = true;
                attWrap.classList.add('hidden');
            }

            var tl = Array.isArray(r.timeline) ? r.timeline : [];
            if (!tl.length) {
                document.getElementById('myrTimelineBox').innerHTML = '<p class="text-xs fl-t-sub">ยังไม่มีประวัติไทม์ไลน์</p>';
            } else {
                document.getElementById('myrTimelineBox').innerHTML = tl.map(function(t) {
                    return '<div class="myr-tl-item">'
                        + '<span class="myr-tl-dot"></span>'
                        + '<div class="text-xs font-bold fl-t-strong">' + myrEscHtml(t.to_status) + ' <span class="font-normal fl-t-sub pm-num">· ' + myrEscHtml(myrFormatThaiDateTime(t.created_at)) + '</span></div>'
                        + (t.actor_name ? ('<div class="text-[11px] fl-t-sub">โดย ' + myrEscHtml(t.actor_name) + '</div>') : '')
                        + (t.note ? ('<div class="text-xs fl-t mt-0.5">' + myrEscHtml(t.note) + '</div>') : '')
                        + '</div>';
                }).join('');
            }

            var canSign = (r.status === 'รอตรวจรับงาน') || (r.status === 'ซ่อมเสร็จ' && !r.verified_at);
            var hForm = document.getElementById('myrHandoverForm');
            if (canSign) {
                document.getElementById('myr_repair_id').value = r.id;
                document.getElementById('myr_note').value = '';
                setStarRating(5);
                hForm.classList.remove('hidden');
                if (focusSignOff) document.getElementById('myr_note').focus();
            } else {
                hForm.classList.add('hidden');
            }
        });
}

function submitHandover(decision) {
    document.getElementById('myr_decision').value = decision;
    var note = document.getElementById('myr_note').value.trim();
    if (decision === 'reject' && !note) {
        window.pmAlert('กรุณาระบุอาการที่ยังไม่เรียบร้อยในช่องข้อเสนอแนะ เพื่อให้ทีมช่างแก้ไขได้อย่างตรงจุด', 'warning');
        document.getElementById('myr_note').focus();
        return;
    }
    document.getElementById('myrHandoverForm').submit();
}
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
