<?php
$pageTitle = "รายการแจ้งซ่อมของฉัน";
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn()) {
    header('Location: login');
    exit();
}
requirePermission('repair.repair.view_own');

// กรองตามสถานะ (ถ้ามี)
$validStatuses = repairStatuses();
$status_filter = in_array($_GET['status'] ?? '', $validStatuses, true) ? $_GET['status'] : 'all';

$where  = ["r.user_id = ?"];
$params = [(int)$_SESSION['user_id']];
if ($status_filter !== 'all') {
    $where[]  = "r.status = ?";
    $params[] = $status_filter;
}
$whereSql = implode(' AND ', $where);

// จำนวนรายการต่อหน้า + นับจำนวนทั้งหมดก่อน clamp หน้า
$items_per_page = 10;
$count_stmt = $pdo->prepare("SELECT COUNT(*) FROM repairs r WHERE $whereSql");
$count_stmt->execute($params);
$total_repairs = (int)$count_stmt->fetchColumn();
$total_pages   = max(1, (int)ceil($total_repairs / $items_per_page));
$current_page  = min($total_pages, max(1, (int)($_GET['page'] ?? 1)));
$offset        = ($current_page - 1) * $items_per_page;

// ดึงข้อมูลรายการซ่อมของผู้ใช้ (ใช้เฉพาะฟิลด์ที่มีอยู่จริง)
$stmt = $pdo->prepare("
    SELECT r.*,
           COALESCE(a.name, r.model) AS asset_name,
           COALESCE(a.asset_code, r.serial_number) AS asset_code,
           r.asset_category_label,
           u.department as user_department
    FROM repairs r
    LEFT JOIN assets a ON r.asset_id = a.id
    LEFT JOIN users u ON r.user_id = u.id
    WHERE $whereSql
    ORDER BY r.created_at DESC
    LIMIT ? OFFSET ?
");
$bindIdx = 1;
foreach ($params as $p) {
    $stmt->bindValue($bindIdx++, $p, is_int($p) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$stmt->bindValue($bindIdx++, $items_per_page, PDO::PARAM_INT);
$stmt->bindValue($bindIdx++, $offset, PDO::PARAM_INT);
$stmt->execute();
$repairs = $stmt->fetchAll(PDO::FETCH_ASSOC);

// สถิติ (COALESCE กัน NULL ใน PHP 8.2 เมื่อยังไม่มีรายการ)
$stats_stmt = $pdo->prepare("
    SELECT
        COUNT(*) as total,
        COALESCE(SUM(CASE WHEN status = 'รอดำเนินการ' THEN 1 ELSE 0 END), 0) as pending,
        COALESCE(SUM(CASE WHEN status = 'รับงานแล้ว' THEN 1 ELSE 0 END), 0) as in_progress,
        COALESCE(SUM(CASE WHEN status = 'กำลังซ่อม' THEN 1 ELSE 0 END), 0) as repairing,
        COALESCE(SUM(CASE WHEN status = 'รออะไหล่' THEN 1 ELSE 0 END), 0) as waiting_parts,
        COALESCE(SUM(CASE WHEN status = 'ส่งต่อภายนอก' THEN 1 ELSE 0 END), 0) as external,
        COALESCE(SUM(CASE WHEN status = 'ซ่อมเสร็จ' THEN 1 ELSE 0 END), 0) as completed
    FROM repairs
    WHERE user_id = ?
");
$stats_stmt->execute([(int)$_SESSION['user_id']]);
$stats = $stats_stmt->fetch(PDO::FETCH_ASSOC) ?: [
    'total' => 0, 'pending' => 0, 'in_progress' => 0,
    'repairing' => 0, 'waiting_parts' => 0, 'external' => 0, 'completed' => 0,
];

$repairToneMap = [
    'รอดำเนินการ'  => 'fl-tone-warn',
    'รับงานแล้ว'   => 'fl-tone-info',
    'กำลังซ่อม'    => 'fl-tone-brand',
    'รออะไหล่'     => 'fl-tone-warn',
    'ส่งต่อภายนอก' => 'fl-tone-info',
    'ซ่อมเสร็จ'    => 'fl-tone-ok',
];
$urgencyToneMap = [
    'ปกติ'    => 'fl-tone-ok',
    'ด่วน'    => 'fl-tone-warn',
    'ด่วนมาก' => 'fl-tone-bad',
];

$statusCountByKey = [
    'รอดำเนินการ'  => (int)($stats['pending'] ?? 0),
    'รับงานแล้ว'   => (int)($stats['in_progress'] ?? 0),
    'กำลังซ่อม'    => (int)($stats['repairing'] ?? 0),
    'รออะไหล่'     => (int)($stats['waiting_parts'] ?? 0),
    'ส่งต่อภายนอก' => (int)($stats['external'] ?? 0),
    'ซ่อมเสร็จ'    => (int)($stats['completed'] ?? 0),
];

$flashSuccess = $_SESSION['success'] ?? '';
$flashError   = $_SESSION['error']   ?? '';
unset($_SESSION['success'], $_SESSION['error']);

include __DIR__ . '/../src/header.php';
?>

<style>
.fl-tabs.fl-tabs-scroll { flex-wrap: nowrap; }
@media (min-width: 640px) { .fl-tabs.fl-tabs-scroll { flex-wrap: wrap; } }
.fl-tab-count { opacity: 0.8; }
</style>

<div class="max-w-7xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม'],
        ['label' => 'รายการแจ้งซ่อมของฉัน'],
    ]); ?>

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายการแจ้งซ่อมของฉัน</h2>
            <p class="text-sm fl-t-sub mt-0.5">จัดการและติดตามสถานะการซ่อมครุภัณฑ์ของคุณ</p>
        </div>
        <a href="repair" class="cc-btn cc-btn-primary">
            <i class="fa-solid fa-plus text-xs" aria-hidden="true"></i>แจ้งซ่อมใหม่
        </a>
    </div>

    <?php if ($flashSuccess !== '') echo renderFlash('ok', $flashSuccess); ?>
    <?php if ($flashError !== '') echo renderFlash('bad', $flashError); ?>

    <!-- Clickable Status Filter Tabs -->
    <div class="fl-tabs fl-tabs-scroll overflow-x-auto pb-1" role="tablist" aria-label="กรองตามสถานะซ่อม">
        <a href="my_repairs" class="shrink-0 <?php echo $status_filter === 'all' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-layer-group text-xs" aria-hidden="true"></i>
            <span>ทั้งหมด</span>
            <span class="pm-num text-xs fl-tab-count">(<?php echo number_format((int)($stats['total'] ?? 0)); ?>)</span>
        </a>
        <?php foreach ($validStatuses as $stKey):
            $stMeta = repairStatusMeta($stKey);
            $active = ($status_filter === $stKey);
        ?>
        <a href="?<?php echo http_build_query(['status' => $stKey]); ?>" class="shrink-0 <?php echo $active ? 'fl-on' : ''; ?>">
            <i class="fa-solid <?php echo $stMeta['icon']; ?> text-xs" aria-hidden="true"></i>
            <span><?php echo htmlspecialchars($stMeta['label'], ENT_QUOTES, 'UTF-8'); ?></span>
            <span class="pm-num text-xs fl-tab-count">(<?php echo number_format($statusCountByKey[$stKey] ?? 0); ?>)</span>
        </a>
        <?php endforeach; ?>
    </div>

    <?php if (empty($repairs)): ?>
    <div class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-inbox" aria-hidden="true"></i>
            <b><?php echo $status_filter !== 'all' ? 'ไม่พบรายการในสถานะที่เลือก' : 'ยังไม่มีรายการซ่อม'; ?></b>
            <p><?php echo $status_filter !== 'all' ? 'ลองเลือกดูสถานะทั้งหมดหรือแจ้งซ่อมรายการใหม่' : 'เริ่มต้นโดยการแจ้งซ่อมครุภัณฑ์ของคุณ'; ?></p>
            <div class="flex flex-wrap gap-2 mt-2">
                <?php if ($status_filter !== 'all'): ?>
                <a href="my_repairs" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-rotate-left text-xs" aria-hidden="true"></i>ดูทั้งหมด
                </a>
                <?php endif; ?>
                <a href="repair" class="cc-btn cc-btn-primary cc-btn-sm">
                    <i class="fa-solid fa-plus text-xs" aria-hidden="true"></i>แจ้งซ่อมใหม่
                </a>
            </div>
        </div>
    </div>
    <?php else: ?>
    <!-- Desktop Table (md+) -->
    <div class="hidden md:block fl-box">
        <div class="fl-table-wrap">
            <table class="fl-table">
                <thead>
                    <tr>
                        <th>เลขที่ / วันที่แจ้ง</th>
                        <th>ครุภัณฑ์ / เลขครุภัณฑ์</th>
                        <th>ปัญหา</th>
                        <th>ความเร่งด่วน</th>
                        <th>สถานะ</th>
                        <th>แผนก</th>
                        <th class="text-right">พิมพ์</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($repairs as $repair):
                        $urgencyMeta = repairUrgencyMeta($repair['urgency']);
                        $statusMeta  = repairStatusMeta($repair['status']);
                        $uTone = $urgencyToneMap[$repair['urgency']] ?? 'fl-tone-neutral';
                        $sTone = $repairToneMap[$repair['status']] ?? 'fl-tone-neutral';
                    ?>
                    <tr>
                        <td class="whitespace-nowrap">
                            <p class="text-xs fl-t-sub font-mono">#R<?php echo str_pad((string)$repair['id'], 4, '0', STR_PAD_LEFT); ?></p>
                            <p class="text-xs fl-t-strong mt-0.5"><?php echo htmlspecialchars(thaiDate($repair['created_at'], true), ENT_QUOTES, 'UTF-8'); ?></p>
                        </td>
                        <td>
                            <div class="font-semibold fl-t-strong"><?php echo htmlspecialchars($repair['asset_name'] ?: $repair['model'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="text-xs fl-t-sub mt-0.5">
                                <span class="font-mono"><?php echo htmlspecialchars($repair['asset_code'] ?: $repair['serial_number'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php if (!empty($repair['asset_category_label'])): ?>
                                <span class="mx-1">·</span><?php echo htmlspecialchars($repair['asset_category_label'], ENT_QUOTES, 'UTF-8'); ?>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="max-w-xs">
                            <div class="text-sm fl-t"><?php echo nl2br(htmlspecialchars((string)($repair['problem_description'] ?? ''), ENT_QUOTES, 'UTF-8')); ?></div>
                            <?php if (!empty($repair['assigned_to'])): ?>
                            <div class="text-xs fl-t-sub mt-1"><i class="fa-solid fa-user-gear mr-1" aria-hidden="true"></i>ผู้รับงาน: <?php echo htmlspecialchars((string)$repair['assigned_to'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <?php endif; ?>
                            <?php if (!empty($repair['repair_notes'])): ?>
                            <div class="text-xs fl-t-sub mt-0.5"><i class="fa-regular fa-note-sticky mr-1" aria-hidden="true"></i><?php echo htmlspecialchars((string)$repair['repair_notes'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="whitespace-nowrap">
                            <span class="fl-status <?php echo $uTone; ?>">
                                <i class="fa-solid <?php echo $urgencyMeta['icon']; ?> text-[10px]" aria-hidden="true"></i>
                                <?php echo htmlspecialchars($urgencyMeta['label'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </td>
                        <td class="whitespace-nowrap">
                            <span class="fl-status <?php echo $sTone; ?>">
                                <i class="fa-solid <?php echo $statusMeta['icon']; ?> text-[10px]" aria-hidden="true"></i>
                                <?php echo htmlspecialchars($statusMeta['label'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </td>
                        <td class="whitespace-nowrap text-sm fl-t-sub">
                            <?php echo htmlspecialchars($repair['user_department'] ?: $repair['department'] ?: '-', ENT_QUOTES, 'UTF-8'); ?>
                        </td>
                        <td class="whitespace-nowrap text-right">
                            <a href="repair_print?id=<?php echo (int)$repair['id']; ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm" title="พิมพ์ใบงานขอซ่อม">
                                <i class="fa-solid fa-print text-xs" aria-hidden="true"></i>พิมพ์ใบงาน
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Mobile Card View (< md) -->
    <div class="md:hidden space-y-3">
        <?php foreach ($repairs as $repair):
            $urgencyMeta = repairUrgencyMeta($repair['urgency']);
            $statusMeta  = repairStatusMeta($repair['status']);
            $uTone = $urgencyToneMap[$repair['urgency']] ?? 'fl-tone-neutral';
            $sTone = $repairToneMap[$repair['status']] ?? 'fl-tone-neutral';
        ?>
        <div class="fl-box">
            <div class="fl-box-body">
                <div class="flex items-start justify-between gap-3 mb-3">
                    <div class="min-w-0 flex-1">
                        <p class="text-xs fl-t-sub font-mono">#R<?php echo str_pad((string)$repair['id'], 4, '0', STR_PAD_LEFT); ?> · <?php echo htmlspecialchars(thaiDate($repair['created_at'], true), ENT_QUOTES, 'UTF-8'); ?></p>
                        <p class="text-sm font-semibold fl-t-strong mt-1"><?php echo htmlspecialchars($repair['asset_name'] ?: $repair['model'], ENT_QUOTES, 'UTF-8'); ?></p>
                        <p class="text-xs fl-t-sub font-mono mt-0.5"><?php echo htmlspecialchars($repair['asset_code'] ?: $repair['serial_number'], ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                    <div class="flex flex-col items-end gap-1">
                        <span class="fl-status <?php echo $sTone; ?>">
                            <i class="fa-solid <?php echo $statusMeta['icon']; ?> text-[10px]" aria-hidden="true"></i><?php echo htmlspecialchars($statusMeta['label'], ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                        <span class="fl-status <?php echo $uTone; ?>">
                            <i class="fa-solid <?php echo $urgencyMeta['icon']; ?> text-[10px]" aria-hidden="true"></i><?php echo htmlspecialchars($urgencyMeta['label'], ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                    </div>
                </div>

                <div class="space-y-1.5 text-xs mb-3">
                    <p class="fl-t"><?php echo nl2br(htmlspecialchars((string)($repair['problem_description'] ?? ''), ENT_QUOTES, 'UTF-8')); ?></p>
                    <?php if (!empty($repair['assigned_to'])): ?>
                    <p class="fl-t-sub"><i class="fa-solid fa-user-gear mr-1" aria-hidden="true"></i>ผู้รับงาน: <?php echo htmlspecialchars((string)$repair['assigned_to'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <?php endif; ?>
                    <?php if (!empty($repair['repair_notes'])): ?>
                    <p class="fl-t-sub"><i class="fa-regular fa-note-sticky mr-1" aria-hidden="true"></i><?php echo htmlspecialchars((string)$repair['repair_notes'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <?php endif; ?>
                </div>

                <a href="repair_print?id=<?php echo (int)$repair['id']; ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm w-full">
                    <i class="fa-solid fa-print text-xs" aria-hidden="true"></i>พิมพ์ใบงานขอซ่อม
                </a>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Pagination -->
    <?php if ($total_pages > 1):
        $pageLink = function($p) use ($status_filter) {
            $qs = http_build_query(array_filter([
                'status' => $status_filter !== 'all' ? $status_filter : '',
                'page'   => $p > 1 ? $p : '',
            ], fn($v) => $v !== '' && $v !== null));
            return $qs !== '' ? "?$qs" : 'my_repairs';
        };
    ?>
    <div class="flex items-center justify-between gap-3 flex-wrap">
        <p class="text-xs fl-t-sub pm-num">
            หน้า <?php echo $current_page; ?> จาก <?php echo $total_pages; ?>
            <span class="mx-1">·</span>
            แสดง <?php echo (($current_page - 1) * $items_per_page) + 1; ?>–<?php echo min($current_page * $items_per_page, $total_repairs); ?> จาก <?php echo number_format($total_repairs); ?> รายการ
        </p>
        <div class="inline-flex flex-wrap items-center gap-1">
            <a href="<?php echo $current_page > 1 ? $pageLink($current_page - 1) : '#'; ?>"
               class="cc-btn cc-btn-ghost cc-btn-sm <?php echo $current_page > 1 ? '' : 'opacity-40 pointer-events-none'; ?>" aria-label="หน้าก่อนหน้า">
                <i class="fa-solid fa-chevron-left text-xs" aria-hidden="true"></i>
            </a>
            <?php
            $startP = max(1, $current_page - 2);
            $endP   = min($total_pages, $current_page + 2);
            if ($startP > 1) {
                echo '<a href="' . $pageLink(1) . '" class="cc-btn cc-btn-ghost cc-btn-sm pm-num">1</a>';
                if ($startP > 2) echo '<span class="px-1 fl-t-sub">…</span>';
            }
            for ($i = $startP; $i <= $endP; $i++): ?>
                <a href="<?php echo $pageLink($i); ?>" class="cc-btn cc-btn-sm pm-num <?php echo $i === $current_page ? 'cc-btn-primary' : 'cc-btn-ghost'; ?>">
                    <?php echo $i; ?>
                </a>
            <?php endfor;
            if ($endP < $total_pages) {
                if ($endP < $total_pages - 1) echo '<span class="px-1 fl-t-sub">…</span>';
                echo '<a href="' . $pageLink($total_pages) . '" class="cc-btn cc-btn-ghost cc-btn-sm pm-num">' . $total_pages . '</a>';
            } ?>
            <a href="<?php echo $current_page < $total_pages ? $pageLink($current_page + 1) : '#'; ?>"
               class="cc-btn cc-btn-ghost cc-btn-sm <?php echo $current_page < $total_pages ? '' : 'opacity-40 pointer-events-none'; ?>" aria-label="หน้าถัดไป">
                <i class="fa-solid fa-chevron-right text-xs" aria-hidden="true"></i>
            </a>
        </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php
include __DIR__ . '/../src/footer.php';