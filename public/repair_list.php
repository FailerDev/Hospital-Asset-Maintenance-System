<?php
$pageTitle = "รายการส่งซ่อม";
require_once __DIR__ . '/../src/init.php';

requirePermission('repair.repair.manage');
require_once __DIR__ . '/../src/modules/inventory/requisitions.php';

$canReqParts = can('inventory.requisition.create');

// =============================================================================
// Validate & normalize filters (กันค่าผิด format จาก URL)
// =============================================================================
$validStatuses   = repairStatuses();
$validUrgencies  = ['ปกติ', 'ด่วน', 'ด่วนมาก'];
$validCategories = array_keys(assetCategories());

$_validDate = function (?string $d): ?string {
    if (!$d) return null;
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return ($dt && $dt->format('Y-m-d') === $d) ? $d : null;
};

$start_date = $_validDate($_GET['start_date'] ?? null) ?: date('Y-m-01');
$end_date   = $_validDate($_GET['end_date']   ?? null) ?: date('Y-m-t');
if ($start_date > $end_date) { [$start_date, $end_date] = [$end_date, $start_date]; }

$status_filter   = in_array($_GET['status']   ?? '', $validStatuses,   true) ? $_GET['status']   : 'all';
$urgency_filter  = in_array($_GET['urgency']  ?? '', $validUrgencies,  true) ? $_GET['urgency']  : 'all';
$category_filter = in_array($_GET['category'] ?? '', $validCategories, true) ? $_GET['category'] : 'all';

$search = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($search) > 100) { $search = mb_substr($search, 0, 100); }

$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 20;

// Helper: redirect กลับหน้านี้พร้อม filter เดิม
$redirectBack = function () use ($start_date, $end_date, $status_filter, $urgency_filter, $category_filter, $search, $page) {
    $qs = http_build_query(array_filter([
        'start_date' => $start_date,
        'end_date'   => $end_date,
        'status'     => $status_filter   !== 'all' ? $status_filter   : '',
        'urgency'    => $urgency_filter  !== 'all' ? $urgency_filter  : '',
        'category'   => $category_filter !== 'all' ? $category_filter : '',
        'q'          => $search,
        'page'       => $page > 1 ? $page : '',
    ], fn($v) => $v !== '' && $v !== null));
    header("Location: repair_list" . ($qs ? "?$qs" : ""));
    exit;
};

// =============================================================================
// POST: update status (atomic transaction + ตรวจสถานะ asset ก่อน update)
// =============================================================================
if (isset($_POST['update_status'])) {
    if (!verifyCsrfToken()) {
        $_SESSION['error'] = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่";
        $redirectBack();
    }

    $repair_id       = (int)($_POST['repair_id'] ?? 0);
    $new_status      = $_POST['status'] ?? '';
    $assigned_to     = trim((string)($_POST['assigned_to']     ?? ''));
    $external_vendor = trim((string)($_POST['external_vendor'] ?? ''));
    $repair_notes    = trim((string)($_POST['repair_notes']    ?? ''));
    $costRaw = trim((string)($_POST['estimated_cost'] ?? ''));
    $estimated_cost = null;
    if ($costRaw !== '') {
        if (!is_numeric($costRaw) || (float)$costRaw < 0) {
            $_SESSION['error'] = "ประมาณการค่าใช้จ่ายต้องเป็นตัวเลขที่ไม่ติดลบ";
            $redirectBack();
        }
        $estimated_cost = round((float)$costRaw, 2);
    }

    // Length limits ตาม DB schema (varchar(255), text)
    if (mb_strlen($assigned_to)     > 255)  { $assigned_to     = mb_substr($assigned_to,     0, 255); }
    if (mb_strlen($external_vendor) > 255)  { $external_vendor = mb_substr($external_vendor, 0, 255); }
    if (mb_strlen($repair_notes)    > 5000) { $repair_notes    = mb_substr($repair_notes,    0, 5000); }

    // Empty string → NULL
    $assigned_to     = $assigned_to     !== '' ? $assigned_to     : null;
    $external_vendor = $external_vendor !== '' ? $external_vendor : null;
    $repair_notes    = $repair_notes    !== '' ? $repair_notes    : null;

    if ($repair_id <= 0) {
        $_SESSION['error'] = "ไม่พบเลขที่รายการซ่อม";
        $redirectBack();
    }
    if (!in_array($new_status, $validStatuses, true)) {
        $_SESSION['error'] = "สถานะที่เลือกไม่ถูกต้อง";
        $redirectBack();
    }

    try {
        $pdo->beginTransaction();

        $cur = $pdo->prepare("SELECT * FROM repairs WHERE id = ? FOR UPDATE");
        $cur->execute([$repair_id]);
        $oldRepair = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$oldRepair) {
            $pdo->rollBack();
            $_SESSION['error'] = "ไม่พบเลขที่รายการซ่อม";
            $redirectBack();
        }
        $oldStatus = $oldRepair['status'];

        // completed_at logic:
        //   - ครั้งแรกที่เปลี่ยนเป็น "ซ่อมเสร็จ"  → ตั้ง NOW()
        //   - เปลี่ยน status อื่นที่ไม่ใช่ "ซ่อมเสร็จ" → reset เป็น NULL (เผื่อตั้งใหม่ครั้งหน้า)
        //   - คงสถานะ "ซ่อมเสร็จ" เดิม                → preserve
        $stmt = $pdo->prepare("UPDATE repairs SET
            status = ?, assigned_to = ?, repair_notes = ?,
            estimated_cost = ?, external_vendor = ?,
            completed_at = CASE
                WHEN ? = 'ซ่อมเสร็จ' AND completed_at IS NULL THEN NOW()
                WHEN ? <> 'ซ่อมเสร็จ' THEN NULL
                ELSE completed_at
            END
            WHERE id = ?");
        $stmt->execute([$new_status, $assigned_to, $repair_notes, $estimated_cost, $external_vendor, $new_status, $new_status, $repair_id]);

        // Asset status sync:
        //   - เมื่อเปลี่ยนเป็น "ซ่อมเสร็จ": คืนเป็น "ใช้งานได้" เฉพาะเมื่อไม่มีงานซ่อมค้างอื่นของครุภัณฑ์เดียวกัน
        //   - เมื่อเปิดงานซ่อมกลับจาก "ซ่อมเสร็จ" เป็นสถานะอื่น: ตั้งเป็น "ส่งซ่อม" (ไม่ทับ "จำหน่าย")
        if (!empty($oldRepair['asset_id'])) {
            if ($new_status === 'ซ่อมเสร็จ') {
                $otherAct = $pdo->prepare("SELECT COUNT(*) FROM repairs WHERE asset_id = ? AND id != ? AND status != 'ซ่อมเสร็จ'");
                $otherAct->execute([$oldRepair['asset_id'], $repair_id]);
                if ((int)$otherAct->fetchColumn() === 0) {
                    $cs = $pdo->prepare("UPDATE assets SET status = 'ใช้งานได้' WHERE id = ? AND status = 'ส่งซ่อม'");
                    $cs->execute([$oldRepair['asset_id']]);
                }
            } elseif ($oldStatus === 'ซ่อมเสร็จ') {
                $cs = $pdo->prepare("UPDATE assets SET status = 'ส่งซ่อม' WHERE id = ? AND status IN ('ใช้งานได้', 'ชำรุด')");
                $cs->execute([$oldRepair['asset_id']]);
            }
        }

        $pdo->commit();

        // ส่งแจ้งเตือนเมื่อ status เปลี่ยนเท่านั้น (กันสแปม)
        if ($oldStatus !== $new_status) {
            $updated = array_merge($oldRepair, [
                'status'          => $new_status,
                'assigned_to'     => $assigned_to,
                'repair_notes'    => $repair_notes,
                'external_vendor' => $external_vendor,
            ]);
            try {
                sendRepairStatusUpdate($updated, $oldStatus);
            } catch (Throwable $e) {
                error_log("Status update notification error: " . $e->getMessage());
            }
        }

        if ($oldStatus !== $new_status) {
            logAudit('update_repair_status', 'repair', (int)$repair_id, "เปลี่ยนสถานะจาก '{$oldStatus}' → '{$new_status}'");
        }

        $_SESSION['success'] = "อัปเดตสถานะเรียบร้อยแล้ว";
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log("Update repair status error: " . $e->getMessage());
        $_SESSION['error'] = "เกิดข้อผิดพลาดในการอัปเดตสถานะ กรุณาลองใหม่อีกครั้ง";
    }

    $redirectBack();
}

// =============================================================================
// Build WHERE clause (filter + search)
// =============================================================================
$where  = ["r.created_at BETWEEN ? AND ?"];
$params = [$start_date . ' 00:00:00', $end_date . ' 23:59:59'];

if ($status_filter !== 'all')  { $where[] = "r.status = ?";  $params[] = $status_filter; }
if ($urgency_filter !== 'all') { $where[] = "r.urgency = ?"; $params[] = $urgency_filter; }
if ($category_filter !== 'all') {
    // จับคู่ทั้ง 2 ทาง: (1) asset ที่ JOIN ได้ใช้ category slug, (2) repair ที่กรอกเอง (no asset_id) ใช้ snapshot label
    $where[] = "(a.category = ? OR r.asset_category_label = ?)";
    $params[] = $category_filter;
    $params[] = assetCategoryMeta($category_filter)['label'];
}
if ($search !== '') {
    $idSearchStr = preg_replace('/^#?r/i', '', $search);
    $idSearchVal = (is_string($idSearchStr) && $idSearchStr !== '' && ctype_digit($idSearchStr)) ? (int)$idSearchStr : -1;
    $where[] = "(r.id = ? OR r.model LIKE ? OR r.staff_name LIKE ? OR r.problem_description LIKE ? OR r.serial_number LIKE ?)";
    $like = "%{$search}%";
    array_push($params, $idSearchVal, $like, $like, $like, $like);
}
$where_sql = implode(" AND ", $where);

// Count for pagination (LEFT JOIN เพื่อรองรับ category filter ผ่าน a.category)
$cstmt = $pdo->prepare("SELECT COUNT(*) FROM repairs r LEFT JOIN assets a ON r.asset_id = a.id WHERE $where_sql");
$cstmt->execute($params);
$total_filtered = (int)$cstmt->fetchColumn();
$total_pages = max(1, (int)ceil($total_filtered / $per_page));
if ($page > $total_pages) { $page = $total_pages; }
$offset = ($page - 1) * $per_page;

// List query (with LIMIT/OFFSET)
$sql = "SELECT r.*, a.name AS computer_model, a.location AS computer_location
        FROM repairs r LEFT JOIN assets a ON r.asset_id = a.id
        WHERE $where_sql
        ORDER BY CASE r.urgency WHEN 'ด่วนมาก' THEN 1 WHEN 'ด่วน' THEN 2 ELSE 3 END, r.created_at DESC
        LIMIT ? OFFSET ?";
$stmt = $pdo->prepare($sql);
$bindI = 1;
foreach ($params as $p) {
    $stmt->bindValue($bindI++, $p, is_int($p) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$stmt->bindValue($bindI++, $per_page, PDO::PARAM_INT);
$stmt->bindValue($bindI++, $offset,   PDO::PARAM_INT);
$stmt->execute();
$repairs = $stmt->fetchAll(PDO::FETCH_ASSOC);

// โหลดข้อมูลใบเบิกอะไหล่และต้นทุนอะไหล่ที่ตัดจ่ายจริงจากคลังช่างต่อรายการซ่อม
foreach ($repairs as &$rpRow) {
    $rpId = (int)$rpRow['id'];
    $rpReqs = repairRequisitionsList($rpId);
    $rpPartsCost = repairActualPartsCost($rpId);
    $rpRow['actual_parts_cost'] = $rpPartsCost;
    $rpRow['parts_req_summary'] = array_map(function (array $rq): array {
        return [
            'id'     => (int)$rq['id'],
            'doc_no' => (string)$rq['doc_no'],
            'status' => (string)$rq['status'],
            'wh'     => (string)($rq['warehouse_name'] ?? 'คลังช่าง'),
        ];
    }, $rpReqs);
}
unset($rpRow);

// Status counts (ตาม date range เท่านั้น — ไม่ผูกกับ status/urgency/search เพื่อให้ tab counts สม่ำเสมอ)
$sc_stmt = $pdo->prepare("SELECT status, COUNT(*) as count FROM repairs WHERE created_at BETWEEN ? AND ? GROUP BY status");
$sc_stmt->execute([$start_date . ' 00:00:00', $end_date . ' 23:59:59']);
$status_counts  = $sc_stmt->fetchAll(PDO::FETCH_KEY_PAIR);
$total_in_range = array_sum($status_counts);

// Active filter count (สำหรับ badge บนปุ่มตัวกรอง)
$active_filters = (int)($status_filter   !== 'all')
                + (int)($urgency_filter  !== 'all')
                + (int)($category_filter !== 'all')
                + (int)($search !== '')
                + (int)($start_date !== date('Y-m-01') || $end_date !== date('Y-m-t'));

$flashSuccess = $_SESSION['success'] ?? '';
$flashError   = $_SESSION['error']   ?? '';
unset($_SESSION['success'], $_SESSION['error']);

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

include __DIR__ . '/../src/header.php';
?>

<style>
.fl-tabs.fl-tabs-scroll { flex-wrap: nowrap; }
@media (min-width: 640px) { .fl-tabs.fl-tabs-scroll { flex-wrap: wrap; } }
.fl-tab-count { opacity: 0.8; }
.cc-input.rl-search-input { width: 12rem; }
@media (min-width: 640px) { .cc-input.rl-search-input { width: 16rem; } }
.rl-mob-btn { min-width: 100px; }
.rl-modal-form { min-height: 0; }
</style>

<div class="max-w-7xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม'],
        ['label' => 'รายการส่งซ่อม'],
    ]); ?>

    <!-- Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายการส่งซ่อม</h2>
            <p class="text-sm fl-t-sub mt-0.5">
                จัดการและอัปเดตสถานะรายการซ่อม
                <span class="mx-1">·</span>
                <span class="font-semibold fl-t-strong pm-num"><?php echo number_format($total_filtered); ?></span> รายการ
                <span class="mx-1">·</span>
                <span>ช่วง <?php echo htmlspecialchars(thaiDate($start_date, false) . ' – ' . thaiDate($end_date, false), ENT_QUOTES, 'UTF-8'); ?></span>
                <?php if ($active_filters > 0): ?>
                    <span class="mx-1">·</span>
                    <a href="repair_list" class="fl-t-brand hover:underline">ล้างตัวกรอง</a>
                <?php endif; ?>
            </p>
        </div>

        <div class="flex flex-wrap gap-2">
            <!-- Search -->
            <form method="GET" class="flex items-center gap-1.5">
                <input type="hidden" name="start_date" value="<?php echo htmlspecialchars($start_date, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="end_date"   value="<?php echo htmlspecialchars($end_date, ENT_QUOTES, 'UTF-8'); ?>">
                <?php if ($status_filter   !== 'all'): ?><input type="hidden" name="status"   value="<?php echo htmlspecialchars($status_filter, ENT_QUOTES, 'UTF-8'); ?>"><?php endif; ?>
                <?php if ($urgency_filter  !== 'all'): ?><input type="hidden" name="urgency"  value="<?php echo htmlspecialchars($urgency_filter, ENT_QUOTES, 'UTF-8'); ?>"><?php endif; ?>
                <?php if ($category_filter !== 'all'): ?><input type="hidden" name="category" value="<?php echo htmlspecialchars($category_filter, ENT_QUOTES, 'UTF-8'); ?>"><?php endif; ?>
                <input type="search" name="q" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="ค้นหา ID / ครุภัณฑ์ / ผู้แจ้ง..." maxlength="100"
                       aria-label="ค้นหารายการส่งซ่อม"
                       class="cc-input rl-search-input">
                <button type="submit" class="cc-btn cc-btn-primary" aria-label="ค้นหา">
                    <i class="fa-solid fa-magnifying-glass text-xs" aria-hidden="true"></i>
                </button>
            </form>

            <a href="?<?php echo http_build_query(['start_date' => date('Y-01-01', strtotime('-5 years')), 'end_date' => date('Y-m-t'), 'status' => 'รอดำเนินการ']); ?>"
               class="cc-btn cc-btn-ghost" title="แสดงงานรอดำเนินการทั้งหมดทุกช่วงเวลา (รวมงานค้างข้ามเดือน)">
                <i class="fa-solid fa-clock text-xs" aria-hidden="true"></i>งานค้างทั้งหมด
            </a>

            <button type="button" onclick="openFilterModal()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-filter text-xs" aria-hidden="true"></i>ตัวกรอง
                <?php if ($active_filters > 0): ?>
                <span class="fl-status fl-tone-brand pm-num"><?php echo $active_filters; ?></span>
                <?php endif; ?>
            </button>

            <a href="repair_export?<?php echo http_build_query(['start_date'=>$start_date,'end_date'=>$end_date,'status'=>$status_filter,'urgency'=>$urgency_filter,'category'=>$category_filter,'q'=>$search]); ?>"
               class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-file-arrow-down text-xs" aria-hidden="true"></i>ส่งออก Excel
            </a>
        </div>
    </div>

    <!-- Alerts -->
    <?php if ($flashSuccess !== '') echo renderFlash('ok', $flashSuccess); ?>
    <?php if ($flashError !== '') echo renderFlash('bad', $flashError); ?>

    <!-- Status tabs -->
    <div class="fl-tabs fl-tabs-scroll overflow-x-auto pb-1" role="tablist" aria-label="กรองตามสถานะซ่อม">
        <?php
        $allTabQs = http_build_query(array_filter([
            'start_date' => $start_date,
            'end_date'   => $end_date,
            'urgency'    => $urgency_filter  !== 'all' ? $urgency_filter  : '',
            'category'   => $category_filter !== 'all' ? $category_filter : '',
            'q'          => $search,
        ], fn($v) => $v !== '' && $v !== null));
        ?>
        <a href="?<?php echo $allTabQs; ?>" class="shrink-0 <?php echo $status_filter === 'all' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-layer-group text-xs" aria-hidden="true"></i>
            <span>ทั้งหมด</span>
            <span class="pm-num text-xs fl-tab-count">(<?php echo number_format($total_in_range); ?>)</span>
        </a>
        <?php foreach ($validStatuses as $stKey):
            $stMeta = repairStatusMeta($stKey);
            $active = ($status_filter === $stKey);
            $count  = (int)($status_counts[$stKey] ?? 0);
            $tabQs  = http_build_query(array_filter([
                'start_date' => $start_date,
                'end_date'   => $end_date,
                'status'     => $stKey,
                'urgency'    => $urgency_filter  !== 'all' ? $urgency_filter  : '',
                'category'   => $category_filter !== 'all' ? $category_filter : '',
                'q'          => $search,
            ], fn($v) => $v !== '' && $v !== null));
        ?>
        <a href="?<?php echo $tabQs; ?>" class="shrink-0 <?php echo $active ? 'fl-on' : ''; ?>">
            <i class="fa-solid <?php echo $stMeta['icon']; ?> text-xs" aria-hidden="true"></i>
            <span><?php echo htmlspecialchars($stMeta['label'], ENT_QUOTES, 'UTF-8'); ?></span>
            <span class="pm-num text-xs fl-tab-count">(<?php echo number_format($count); ?>)</span>
        </a>
        <?php endforeach; ?>
    </div>

    <!-- ============= Desktop table view (md+) ============= -->
    <div class="hidden md:block fl-box">
        <div class="fl-table-wrap">
            <table class="fl-table">
                <thead>
                    <tr>
                        <th>วันที่</th>
                        <th>ครุภัณฑ์ / เลขครุภัณฑ์</th>
                        <th>เจ้าหน้าที่</th>
                        <th>ปัญหา</th>
                        <th>ความเร่งด่วน</th>
                        <th>สถานะ</th>
                        <th class="text-right">การจัดการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($repairs)): ?>
                    <tr>
                        <td colspan="7">
                            <div class="fl-empty">
                                <i class="fa-regular fa-folder-open" aria-hidden="true"></i>
                                <b>ไม่พบรายการส่งซ่อมตามเงื่อนไขที่เลือก</b>
                                <?php if ($active_filters > 0): ?>
                                <a href="repair_list" class="cc-btn cc-btn-ghost cc-btn-sm mt-2">
                                    <i class="fa-solid fa-rotate-left text-xs" aria-hidden="true"></i>ล้างตัวกรอง
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php else: foreach ($repairs as $r):
                        $sm = repairStatusMeta($r['status'] ?? '');
                        $um = repairUrgencyMeta($r['urgency'] ?? '');
                        $sTone = $repairToneMap[$r['status'] ?? ''] ?? 'fl-tone-neutral';
                        $uTone = $urgencyToneMap[$r['urgency'] ?? ''] ?? 'fl-tone-neutral';
                    ?>
                    <tr>
                        <td class="whitespace-nowrap">
                            <p class="text-xs fl-t-sub font-mono">#R<?php echo str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT); ?></p>
                            <p class="text-xs fl-t-strong mt-0.5"><?php echo htmlspecialchars(thaiDate($r['created_at'], true), ENT_QUOTES, 'UTF-8'); ?></p>
                        </td>
                        <td>
                            <p class="text-sm font-semibold fl-t-strong"><?php echo htmlspecialchars($r['model'], ENT_QUOTES, 'UTF-8'); ?></p>
                            <p class="text-xs fl-t-sub mt-0.5">
                                <span class="font-mono"><?php echo htmlspecialchars($r['serial_number'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php if (!empty($r['asset_category_label'])): ?>
                                <span class="mx-1">·</span>
                                <?php echo htmlspecialchars($r['asset_category_label'], ENT_QUOTES, 'UTF-8'); ?>
                                <?php endif; ?>
                            </p>
                        </td>
                        <td>
                            <p class="text-sm fl-t-strong"><?php echo htmlspecialchars($r['staff_name'], ENT_QUOTES, 'UTF-8'); ?></p>
                            <p class="text-xs fl-t-sub mt-0.5"><?php echo htmlspecialchars($r['repair_location'], ENT_QUOTES, 'UTF-8'); ?></p>
                        </td>
                        <td class="max-w-xs">
                            <p class="text-sm fl-t truncate" title="<?php echo htmlspecialchars((string)($r['problem_description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string)($r['problem_description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></p>
                            <?php if (!empty($r['repair_notes'])): ?>
                            <p class="text-xs fl-t-sub mt-1 truncate" title="<?php echo htmlspecialchars((string)$r['repair_notes'], ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-regular fa-note-sticky mr-1" aria-hidden="true"></i><?php echo htmlspecialchars((string)$r['repair_notes'], ENT_QUOTES, 'UTF-8'); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($r['parts_req_summary'])): ?>
                            <div class="flex flex-wrap items-center gap-1.5 mt-1.5">
                                <?php foreach ($r['parts_req_summary'] as $prq):
                                    $prTone = ($prq['status'] === 'issued') ? 'fl-tone-ok' : (($prq['status'] === 'rejected') ? 'fl-tone-bad' : 'fl-tone-info');
                                ?>
                                <a href="<?php echo htmlspecialchars(publicUrl('pm/inventory/requisition_view?id=' . (int)$prq['id']), ENT_QUOTES, 'UTF-8'); ?>"
                                   class="fl-status <?php echo $prTone; ?> text-[11px] hover:underline" title="ดูใบเบิกอะไหล่">
                                    <i class="fa-solid fa-boxes-packing text-[10px]" aria-hidden="true"></i>
                                    <span class="pm-num"><?php echo htmlspecialchars($prq['doc_no'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </a>
                                <?php endforeach; ?>
                                <?php if ((float)($r['actual_parts_cost'] ?? 0) > 0): ?>
                                <span class="text-xs font-semibold fl-t-brand pm-num">อะไหล่ <?php echo number_format((float)$r['actual_parts_cost'], 2); ?> บ.</span>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="fl-status <?php echo $uTone; ?>">
                                <i class="fa-solid <?php echo $um['icon']; ?> text-[10px]" aria-hidden="true"></i>
                                <?php echo htmlspecialchars($um['label'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </td>
                        <td>
                            <span class="fl-status <?php echo $sTone; ?>">
                                <i class="fa-solid <?php echo $sm['icon']; ?> text-[10px]" aria-hidden="true"></i>
                                <?php echo htmlspecialchars($sm['label'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <?php if ($canReqParts): ?>
                                <a href="<?php echo htmlspecialchars(publicUrl('pm/inventory/requisition?warehouse_id=7&repair_id=' . (int)$r['id']), ENT_QUOTES, 'UTF-8'); ?>"
                                   class="cc-btn cc-btn-ghost cc-btn-sm" title="เบิกอะไหล่ซ่อมจากคลังช่าง">
                                    <i class="fa-solid fa-screwdriver-wrench text-xs" aria-hidden="true"></i>เบิกอะไหล่คลังช่าง
                                </a>
                                <?php endif; ?>
                                <a href="repair_print?id=<?php echo (int)$r['id']; ?>" target="_blank"
                                   class="cc-btn cc-btn-ghost cc-btn-sm" title="พิมพ์ใบงานขอซ่อม">
                                    <i class="fa-solid fa-print text-xs" aria-hidden="true"></i>พิมพ์ใบงาน
                                </a>
                                <a href="repair_print_external?id=<?php echo (int)$r['id']; ?>" target="_blank"
                                   class="cc-btn cc-btn-ghost cc-btn-sm" title="พิมพ์ใบส่งต่อภายนอก">
                                    <i class="fa-solid fa-file-export text-xs" aria-hidden="true"></i>ส่งต่อภายนอก
                                </a>
                                <button type="button" onclick='openStatusModal(<?php echo htmlspecialchars(json_encode($r), ENT_QUOTES, "UTF-8"); ?>)'
                                        class="cc-btn cc-btn-primary cc-btn-sm">
                                    <i class="fa-solid fa-pen text-xs" aria-hidden="true"></i>อัปเดตสถานะ
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ============= Mobile card view (< md) ============= -->
    <div class="md:hidden space-y-3">
        <?php if (empty($repairs)): ?>
        <div class="fl-box">
            <div class="fl-empty">
                <i class="fa-regular fa-folder-open" aria-hidden="true"></i>
                <b>ไม่พบรายการส่งซ่อมตามเงื่อนไขที่เลือก</b>
                <?php if ($active_filters > 0): ?>
                <a href="repair_list" class="cc-btn cc-btn-ghost cc-btn-sm mt-2">
                    <i class="fa-solid fa-rotate-left text-xs" aria-hidden="true"></i>ล้างตัวกรอง
                </a>
                <?php endif; ?>
            </div>
        </div>
        <?php else: foreach ($repairs as $r):
            $sm = repairStatusMeta($r['status'] ?? '');
            $um = repairUrgencyMeta($r['urgency'] ?? '');
            $sTone = $repairToneMap[$r['status'] ?? ''] ?? 'fl-tone-neutral';
            $uTone = $urgencyToneMap[$r['urgency'] ?? ''] ?? 'fl-tone-neutral';
        ?>
        <div class="fl-box">
            <div class="fl-box-body">
                <div class="flex items-start justify-between gap-3 mb-3">
                    <div class="min-w-0 flex-1">
                        <p class="text-xs fl-t-sub font-mono">#R<?php echo str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT); ?> · <?php echo htmlspecialchars(thaiDate($r['created_at'], true), ENT_QUOTES, 'UTF-8'); ?></p>
                        <p class="text-sm font-semibold fl-t-strong mt-1"><?php echo htmlspecialchars($r['model'], ENT_QUOTES, 'UTF-8'); ?></p>
                        <p class="text-xs fl-t-sub mt-0.5 font-mono"><?php echo htmlspecialchars($r['serial_number'], ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                    <div class="flex flex-col items-end gap-1">
                        <span class="fl-status <?php echo $sTone; ?>">
                            <i class="fa-solid <?php echo $sm['icon']; ?> text-[10px]" aria-hidden="true"></i><?php echo htmlspecialchars($sm['label'], ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                        <span class="fl-status <?php echo $uTone; ?>">
                            <i class="fa-solid <?php echo $um['icon']; ?> text-[10px]" aria-hidden="true"></i><?php echo htmlspecialchars($um['label'], ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                    </div>
                </div>

                <div class="space-y-2 text-xs">
                    <div class="flex gap-2">
                        <i class="fa-regular fa-user fl-t-sub w-4 mt-0.5" aria-hidden="true"></i>
                        <div class="flex-1 min-w-0">
                            <p class="fl-t-strong"><?php echo htmlspecialchars($r['staff_name'], ENT_QUOTES, 'UTF-8'); ?></p>
                            <p class="fl-t-sub"><?php echo htmlspecialchars($r['repair_location'], ENT_QUOTES, 'UTF-8'); ?></p>
                        </div>
                    </div>
                    <div class="flex gap-2">
                        <i class="fa-regular fa-circle-question fl-t-sub w-4 mt-0.5" aria-hidden="true"></i>
                        <p class="fl-t flex-1"><?php echo htmlspecialchars((string)($r['problem_description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                    <?php if (!empty($r['repair_notes'])): ?>
                    <div class="flex gap-2">
                        <i class="fa-regular fa-note-sticky fl-t-sub w-4 mt-0.5" aria-hidden="true"></i>
                        <p class="fl-t-sub flex-1"><?php echo htmlspecialchars($r['repair_notes'], ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($r['parts_req_summary'])): ?>
                    <div class="flex flex-wrap items-center gap-1.5 pt-1">
                        <?php foreach ($r['parts_req_summary'] as $prq): ?>
                        <a href="<?php echo htmlspecialchars(publicUrl('pm/inventory/requisition_view?id=' . (int)$prq['id']), ENT_QUOTES, 'UTF-8'); ?>"
                           class="fl-status fl-tone-info text-[11px] pm-num">
                            <i class="fa-solid fa-boxes-packing text-[10px]" aria-hidden="true"></i> <?php echo htmlspecialchars($prq['doc_no'], ENT_QUOTES, 'UTF-8'); ?>
                        </a>
                        <?php endforeach; ?>
                        <?php if ((float)($r['actual_parts_cost'] ?? 0) > 0): ?>
                        <span class="font-semibold fl-t-brand pm-num">ต้นทุนอะไหล่ <?php echo number_format((float)$r['actual_parts_cost'], 2); ?> บาท</span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="mt-3 flex flex-wrap gap-2">
                    <?php if ($canReqParts): ?>
                    <a href="<?php echo htmlspecialchars(publicUrl('pm/inventory/requisition?warehouse_id=7&repair_id=' . (int)$r['id']), ENT_QUOTES, 'UTF-8'); ?>"
                       class="flex-1 rl-mob-btn cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-screwdriver-wrench text-xs" aria-hidden="true"></i>เบิกอะไหล่คลังช่าง
                    </a>
                    <?php endif; ?>
                    <a href="repair_print?id=<?php echo (int)$r['id']; ?>" target="_blank" class="flex-1 rl-mob-btn cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-print text-xs" aria-hidden="true"></i>พิมพ์ใบงาน
                    </a>
                    <a href="repair_print_external?id=<?php echo (int)$r['id']; ?>" target="_blank" class="flex-1 rl-mob-btn cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-file-export text-xs" aria-hidden="true"></i>ส่งต่อภายนอก
                    </a>
                    <button type="button" onclick='openStatusModal(<?php echo htmlspecialchars(json_encode($r), ENT_QUOTES, "UTF-8"); ?>)'
                            class="flex-1 rl-mob-btn cc-btn cc-btn-primary cc-btn-sm">
                        <i class="fa-solid fa-pen text-xs" aria-hidden="true"></i>อัปเดตสถานะ
                    </button>
                </div>
            </div>
        </div>
        <?php endforeach; endif; ?>
    </div>

    <!-- Pagination -->
    <?php if ($total_pages > 1): ?>
    <div class="flex items-center justify-between gap-3 flex-wrap">
        <p class="text-xs fl-t-sub pm-num">
            หน้า <?php echo $page; ?> จาก <?php echo $total_pages; ?>
            <span class="mx-1">·</span>
            แสดง <?php echo number_format(min($per_page, $total_filtered - $offset)); ?> จาก <?php echo number_format($total_filtered); ?> รายการ
        </p>
        <div class="inline-flex flex-wrap items-center gap-1">
            <?php
            $pageLink = function($p) use ($start_date, $end_date, $status_filter, $urgency_filter, $category_filter, $search) {
                $qs = http_build_query(array_filter([
                    'start_date' => $start_date,
                    'end_date'   => $end_date,
                    'status'     => $status_filter   !== 'all' ? $status_filter   : '',
                    'urgency'    => $urgency_filter  !== 'all' ? $urgency_filter  : '',
                    'category'   => $category_filter !== 'all' ? $category_filter : '',
                    'q'          => $search,
                    'page'       => $p > 1 ? $p : '',
                ], fn($v) => $v !== '' && $v !== null));
                return "?$qs";
            };
            ?>
            <a href="<?php echo $page > 1 ? $pageLink($page - 1) : '#'; ?>"
               class="cc-btn cc-btn-ghost cc-btn-sm <?php echo $page > 1 ? '' : 'opacity-40 pointer-events-none'; ?>" aria-label="หน้าก่อนหน้า">
                <i class="fa-solid fa-chevron-left text-xs" aria-hidden="true"></i>
            </a>
            <?php
            $startP = max(1, $page - 2);
            $endP   = min($total_pages, $page + 2);
            if ($startP > 1) { echo '<a href="'.$pageLink(1).'" class="cc-btn cc-btn-ghost cc-btn-sm pm-num">1</a>'; if ($startP > 2) echo '<span class="px-1 fl-t-sub">…</span>'; }
            for ($p = $startP; $p <= $endP; $p++):
                $active = ($p === $page);
            ?>
            <a href="<?php echo $pageLink($p); ?>"
               class="cc-btn cc-btn-sm pm-num <?php echo $active ? 'cc-btn-primary' : 'cc-btn-ghost'; ?>"><?php echo $p; ?></a>
            <?php endfor; ?>
            <?php if ($endP < $total_pages) { if ($endP < $total_pages - 1) echo '<span class="px-1 fl-t-sub">…</span>'; echo '<a href="'.$pageLink($total_pages).'" class="cc-btn cc-btn-ghost cc-btn-sm pm-num">'.$total_pages.'</a>'; } ?>
            <a href="<?php echo $page < $total_pages ? $pageLink($page + 1) : '#'; ?>"
               class="cc-btn cc-btn-ghost cc-btn-sm <?php echo $page < $total_pages ? '' : 'opacity-40 pointer-events-none'; ?>" aria-label="หน้าถัดไป">
                <i class="fa-solid fa-chevron-right text-xs" aria-hidden="true"></i>
            </a>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- ============= Filter Modal ============= -->
<div id="filterModal" data-modal role="dialog" aria-modal="true" aria-labelledby="filterModalTitle" aria-hidden="true" class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm z-50 hidden flex items-center justify-center p-4">
    <div class="fl-box w-full max-w-md" tabindex="-1">
        <div class="fl-modal-head">
            <span id="filterModalTitle">ตัวกรองรายการซ่อม</span>
            <button type="button" onclick="closeFilterModal()" aria-label="ปิด" class="fl-iconbtn"><i class="fa-solid fa-xmark text-sm" aria-hidden="true"></i></button>
        </div>
        <form method="GET" id="filterForm">
            <div class="fl-modal-body space-y-4">
                <?php if ($search !== ''): ?><input type="hidden" name="q" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>"><?php endif; ?>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="filter_start_date" class="cc-label">วันที่เริ่มต้น</label>
                        <input type="date" name="start_date" id="filter_start_date" value="<?php echo htmlspecialchars($start_date, ENT_QUOTES, 'UTF-8'); ?>" class="cc-input">
                    </div>
                    <div>
                        <label for="filter_end_date" class="cc-label">วันที่สิ้นสุด</label>
                        <input type="date" name="end_date" id="filter_end_date" value="<?php echo htmlspecialchars($end_date, ENT_QUOTES, 'UTF-8'); ?>" class="cc-input">
                    </div>
                </div>
                <div>
                    <label for="filter_status" class="cc-label">สถานะ</label>
                    <select name="status" id="filter_status" class="cc-select">
                        <option value="" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <?php foreach ($validStatuses as $s): ?>
                        <option value="<?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $status_filter === $s ? 'selected' : ''; ?>><?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="filter_urgency" class="cc-label">ความเร่งด่วน</label>
                    <select name="urgency" id="filter_urgency" class="cc-select">
                        <option value="" <?php echo $urgency_filter === 'all' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <?php foreach ($validUrgencies as $u): ?>
                        <option value="<?php echo htmlspecialchars($u, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $urgency_filter === $u ? 'selected' : ''; ?>><?php echo htmlspecialchars($u, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="filter_category" class="cc-label">ประเภทครุภัณฑ์</label>
                    <select name="category" id="filter_category" class="cc-select">
                        <option value="" <?php echo $category_filter === 'all' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <?php foreach (assetCategories() as $catSlug => $catLabel): ?>
                        <option value="<?php echo htmlspecialchars($catSlug, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $category_filter === $catSlug ? 'selected' : ''; ?>><?php echo htmlspecialchars($catLabel, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="fl-modal-foot justify-between">
                <a href="repair_list" class="cc-btn cc-btn-ghost cc-btn-sm">ล้างทั้งหมด</a>
                <div class="flex gap-2">
                    <button type="button" onclick="closeFilterModal()" class="cc-btn cc-btn-ghost cc-btn-sm">ยกเลิก</button>
                    <button type="submit" class="cc-btn cc-btn-primary cc-btn-sm">ใช้ตัวกรอง</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- ============= Status Modal ============= -->
<div id="statusModal" data-modal role="dialog" aria-modal="true" aria-labelledby="statusModalTitle" aria-hidden="true" class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm z-50 hidden flex items-center justify-center p-4">
    <div class="fl-box w-full max-w-lg max-h-[90vh] flex flex-col" tabindex="-1">
        <div class="fl-modal-head">
            <span id="statusModalTitle">อัปเดตสถานะการซ่อม</span>
            <button type="button" onclick="closeStatusModal()" aria-label="ปิด" class="fl-iconbtn"><i class="fa-solid fa-xmark text-sm" aria-hidden="true"></i></button>
        </div>

        <!-- Summary card ของ repair -->
        <div class="px-5 py-3.5 fl-bg-sunken border-b fl-bd space-y-2">
            <div>
                <p class="text-xs fl-t-sub font-mono" id="sumRepairId"></p>
                <p class="text-sm font-semibold fl-t-strong mt-1" id="sumModel"></p>
                <p class="text-xs fl-t-sub mt-0.5" id="sumStaffLocation"></p>
                <p class="text-xs fl-t mt-2 italic" id="sumProblem"></p>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t fl-bd">
                <div class="text-xs fl-t-sub" id="sumPartsInfo">ยังไม่มีใบเบิกอะไหล่จากคลัง</div>
                <?php if ($canReqParts): ?>
                <a href="#" id="modalReqPartsLink" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-screwdriver-wrench text-xs" aria-hidden="true"></i>เบิกอะไหล่คลังช่าง
                </a>
                <?php endif; ?>
            </div>
        </div>

        <form method="POST" id="statusForm" class="flex-1 flex flex-col rl-modal-form">
            <?php echo csrfField(); ?>
            <input type="hidden" name="repair_id" id="repair_id">

            <div class="fl-modal-body space-y-4">
                <div>
                    <label for="status" class="cc-label">สถานะ <span class="text-rose-500">*</span></label>
                    <select name="status" id="status" required onchange="toggleFields()" class="cc-select">
                        <?php foreach ($validStatuses as $s): ?>
                        <option value="<?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="assignedToField" class="hidden">
                    <label for="assigned_to" class="cc-label">ผู้รับงาน</label>
                    <input type="text" name="assigned_to" id="assigned_to" maxlength="255" class="cc-input">
                </div>

                <div id="externalVendorField" class="hidden">
                    <label for="external_vendor" class="cc-label">ผู้ให้บริการภายนอก</label>
                    <input type="text" name="external_vendor" id="external_vendor" maxlength="255" class="cc-input">
                </div>

                <div id="costField" class="hidden">
                    <label for="estimated_cost" class="cc-label">ประมาณการค่าใช้จ่าย (บาท)</label>
                    <input type="number" step="0.01" min="0" name="estimated_cost" id="estimated_cost" placeholder="0.00" class="cc-input pm-num">
                </div>

                <div>
                    <label for="repair_notes" class="cc-label">บันทึกเพิ่มเติม</label>
                    <textarea name="repair_notes" id="repair_notes" rows="3" maxlength="5000" placeholder="บันทึกความคืบหน้า..." class="cc-textarea"></textarea>
                </div>
            </div>

            <div class="fl-modal-foot">
                <button type="button" onclick="closeStatusModal()" class="cc-btn cc-btn-ghost cc-btn-sm">ยกเลิก</button>
                <button type="submit" name="update_status" id="statusSubmitBtn" class="cc-btn cc-btn-primary cc-btn-sm">
                    <i class="fa-solid fa-check text-xs" id="statusSubmitIcon" aria-hidden="true"></i>
                    <span id="statusSubmitText">บันทึก</span>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
// ===== Modal helpers (a11y: focus trap + restore + scroll lock via ModalA11y) =====
function openFilterModal() { window.ModalA11y.open('filterModal'); }
function closeFilterModal() { window.ModalA11y.close('filterModal'); }

function openStatusModal(r) {
    // Summary
    document.getElementById('sumRepairId').textContent = '#R' + String(r.id).padStart(4, '0') + ' · แจ้งเมื่อ ' + r.created_at.slice(0, 16);
    document.getElementById('sumModel').textContent = r.model + (r.serial_number ? ' · ' + r.serial_number : '');
    document.getElementById('sumStaffLocation').textContent = r.staff_name + ' · ' + r.repair_location;
    document.getElementById('sumProblem').textContent = '"' + (r.problem_description || '-') + '"';

    const partsLink = document.getElementById('modalReqPartsLink');
    if (partsLink) {
        partsLink.href = <?php echo json_encode(publicUrl('pm/inventory/requisition?warehouse_id=7&repair_id=')); ?> + encodeURIComponent(r.id);
    }
    const partsInfo = document.getElementById('sumPartsInfo');
    if (partsInfo) {
        const reqs = Array.isArray(r.parts_req_summary) ? r.parts_req_summary : [];
        const pCost = parseFloat(r.actual_parts_cost || '0') || 0;
        if (reqs.length > 0) {
            partsInfo.textContent = 'ใบเบิกอะไหล่: ' + reqs.map(x => x.doc_no).join(', ') + ' · ต้นทุนอะไหล่จ่ายจริง: ' + pCost.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' บาท';
        } else {
            partsInfo.textContent = 'ยังไม่มีใบเบิกอะไหล่จากคลังช่าง';
        }
    }

    // Form fields
    document.getElementById('repair_id').value      = r.id;
    document.getElementById('status').value         = r.status;
    document.getElementById('assigned_to').value    = r.assigned_to || '';
    document.getElementById('external_vendor').value= r.external_vendor || '';
    document.getElementById('estimated_cost').value = r.estimated_cost || '';
    document.getElementById('repair_notes').value   = r.repair_notes || '';

    // Reset submit button
    const btn = document.getElementById('statusSubmitBtn');
    btn.disabled = false;
    document.getElementById('statusSubmitIcon').className = 'fa-solid fa-check text-xs';
    document.getElementById('statusSubmitText').textContent = 'บันทึก';

    toggleFields();
    window.ModalA11y.open('statusModal', document.getElementById('status'));
}
function closeStatusModal() { window.ModalA11y.close('statusModal'); }

function toggleFields() {
    const s = document.getElementById('status').value;
    document.getElementById('assignedToField').classList.add('hidden');
    document.getElementById('externalVendorField').classList.add('hidden');
    document.getElementById('costField').classList.add('hidden');
    if (['รับงานแล้ว','กำลังซ่อม','รออะไหล่'].includes(s)) {
        document.getElementById('assignedToField').classList.remove('hidden');
        document.getElementById('costField').classList.remove('hidden');
    }
    if (s === 'ส่งต่อภายนอก') {
        document.getElementById('externalVendorField').classList.remove('hidden');
        document.getElementById('costField').classList.remove('hidden');
    }
    if (s === 'ซ่อมเสร็จ') {
        document.getElementById('assignedToField').classList.remove('hidden');
        document.getElementById('externalVendorField').classList.remove('hidden');
        document.getElementById('costField').classList.remove('hidden');
    }
}

// ===== Loading state on submit =====
// เปลี่ยน visual ทันที แต่ disable ปุ่มหลัง submit ออก (กันค่า name="update_status" หาย)
document.getElementById('statusForm')?.addEventListener('submit', () => {
    const btn  = document.getElementById('statusSubmitBtn');
    const icon = document.getElementById('statusSubmitIcon');
    const text = document.getElementById('statusSubmitText');
    icon.className = 'fa-solid fa-spinner fa-spin text-xs';
    text.textContent = 'กำลังบันทึก...';
    btn.classList.add('opacity-60', 'cursor-not-allowed');
    setTimeout(() => { btn.disabled = true; }, 0);
});

// ===== Click outside to close =====
window.addEventListener('click', (e) => {
    const fm = document.getElementById('filterModal');
    const sm = document.getElementById('statusModal');
    if (e.target === fm) closeFilterModal();
    if (e.target === sm) closeStatusModal();
});

// ===== Esc key to close any open modal =====
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        closeFilterModal();
        closeStatusModal();
    }
});
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
