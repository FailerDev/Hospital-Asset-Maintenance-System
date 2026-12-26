<?php
$pageTitle = "ครุภัณฑ์";
require_once __DIR__ . '/../src/init.php';

requirePermission('asset.asset.view');

$canAssetManage = can('asset.asset.manage');
$canExport      = can('report.dashboard.view');

$success_message = $_SESSION['success'] ?? '';
$error_message = $_SESSION['error'] ?? '';
$warning_message = $_SESSION['warning'] ?? '';
unset($_SESSION['success'], $_SESSION['error'], $_SESSION['warning']);

// POST: delete asset (soft-delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && (($_POST['action'] ?? '') === 'delete')
    && !empty($_POST['id'])) {

    requirePermission('asset.asset.manage');

    if (!verifyCsrfToken()) {
        $_SESSION['error'] = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่";
        header("Location: asset_list"); exit;
    }

    $id = (int)$_POST['id'];
    try {
        $pdo->beginTransaction();

        $assetStmt = $pdo->prepare("SELECT id, name, status FROM assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $assetStmt->execute([$id]);
        $assetRow = $assetStmt->fetch(PDO::FETCH_ASSOC);

        if (!$assetRow) {
            $pdo->rollBack();
            $_SESSION['error'] = "ไม่พบข้อมูลครุภัณฑ์ที่ต้องการลบ";
            header("Location: asset_list"); exit;
        }

        if ($assetRow['status'] === 'จำหน่าย') {
            $pdo->rollBack();
            $_SESSION['warning'] = "ไม่สามารถลบครุภัณฑ์ที่จำหน่ายแล้วได้ (ต้องเก็บไว้เป็นหลักฐานทางบัญชี)";
            header("Location: asset_list"); exit;
        }

        $checkDisp = $pdo->prepare(
            "SELECT COUNT(*) FROM asset_disposal_items adi
             JOIN asset_disposals ad ON ad.id = adi.disposal_id
             WHERE adi.asset_id = ? AND ad.status = 'pending'"
        );
        $checkDisp->execute([$id]);
        if ((int)$checkDisp->fetchColumn() > 0) {
            $pdo->rollBack();
            $_SESSION['warning'] = "ไม่สามารถลบได้ — ครุภัณฑ์นี้มีคำขอจำหน่ายพัสดุที่รออนุมัติอยู่";
            header("Location: asset_list"); exit;
        }

        // นับเฉพาะ repair ที่ยังไม่เสร็จ — ที่ "ซ่อมเสร็จ" ไม่ถือว่าผูกครุภัณฑ์อยู่
        $checkRepair = $pdo->prepare("SELECT COUNT(*) FROM repairs WHERE asset_id = ? AND status != 'ซ่อมเสร็จ'");
        $checkRepair->execute([$id]);
        $activeRepairs = (int)$checkRepair->fetchColumn();

        if ($activeRepairs > 0) {
            // มีงานซ่อมที่ยังไม่เสร็จ — เปลี่ยนสถานะเป็น 'ชำรุด' + แจ้ง user (ไม่ลบจริง)
            $stmt = $pdo->prepare("UPDATE assets SET status = 'ชำรุด' WHERE id = ? AND deleted_at IS NULL");
            $stmt->execute([$id]);
            $pdo->commit();
            $_SESSION['warning'] = "ไม่สามารถลบได้ — มีงานซ่อมที่ยังไม่เสร็จ {$activeRepairs} รายการ · ได้เปลี่ยนสถานะเป็น 'ชำรุด' แทน";
        } else {
            // Soft-delete เพื่อรักษาความสมบูรณ์ของ FK (ค่าเสื่อม/ตรวจนับ/จำหน่าย) และประวัติงานซ่อม
            $stmt = $pdo->prepare("UPDATE assets SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL");
            $stmt->execute([$id]);
            $affected = $stmt->rowCount();
            $pdo->commit();
            if ($affected > 0) logAudit('delete_asset', 'asset', $id, 'ลบครุภัณฑ์ (soft delete): ' . $assetRow['name']);
            $_SESSION[$affected > 0 ? 'success' : 'error'] = $affected > 0 ? "ลบข้อมูลครุภัณฑ์เรียบร้อยแล้ว" : "ไม่พบข้อมูลครุภัณฑ์ที่ต้องการลบ";
        }
        header("Location: asset_list"); exit;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log("Delete asset error: " . $e->getMessage());
        $_SESSION['error'] = "ไม่สามารถลบข้อมูลได้ กรุณาลองใหม่อีกครั้ง";
        header("Location: asset_list"); exit;
    }
}

// Filters (normalize ผ่าน whitelist — ค่าผิดจาก URL → 'all' ทันที)
$validCategories = array_keys(assetCategories());
$validStatuses   = assetStatuses();
$departments     = getActiveDepartments();
// whitelist department IDs ที่ใช้ filter ได้ (รวม 'unassigned' สำหรับ asset ที่ยังไม่ระบุแผนก)
$validDeptIds    = array_map(fn($d) => (string)$d['id'], $departments);

$search          = trim((string)($_GET['search'] ?? ''));
if (mb_strlen($search) > 100) { $search = mb_substr($search, 0, 100); }
$category_filter = in_array($_GET['category'] ?? '', $validCategories, true) ? $_GET['category'] : 'all';
$status_filter   = in_array($_GET['status']   ?? '', $validStatuses,   true) ? $_GET['status']   : 'all';
$dept_raw        = (string)($_GET['dept'] ?? '');
$dept_filter     = ($dept_raw === 'unassigned' || in_array($dept_raw, $validDeptIds, true)) ? $dept_raw : 'all';
$page            = max(1, (int)($_GET['page'] ?? 1));
$per_page        = 20;

$where  = ["a.deleted_at IS NULL"];
$params = [];
if ($search !== '') {
    $where[] = "(a.name LIKE ? OR a.asset_code LIKE ? OR a.location LIKE ? OR a.responsible_person LIKE ?)";
    $term = "%$search%";
    array_push($params, $term, $term, $term, $term);
}
if ($category_filter !== 'all') { $where[] = "a.category = ?"; $params[] = $category_filter; }
if ($status_filter   !== 'all') { $where[] = "a.status = ?";   $params[] = $status_filter;   }
if ($dept_filter === 'unassigned') {
    $where[] = "a.department_id IS NULL";
} elseif ($dept_filter !== 'all') {
    $where[] = "a.department_id = ?"; $params[] = (int)$dept_filter;
}
$where_sql = " WHERE " . implode(" AND ", $where);

// Active filter count (สำหรับ badge)
$active_filters = (int)($category_filter !== 'all')
                + (int)($status_filter !== 'all')
                + (int)($dept_filter !== 'all')
                + (int)($search !== '');

$count_stmt = $pdo->prepare("SELECT COUNT(*) FROM assets a" . $where_sql);
$count_stmt->execute($params);
$total = (int)$count_stmt->fetchColumn();
$total_pages = max(1, (int)ceil($total / $per_page));
if ($page > $total_pages) $page = $total_pages;
$offset = ($page - 1) * $per_page;

$sql = "SELECT a.*, d.name AS department_name,
        (SELECT COUNT(*) FROM repairs r WHERE r.asset_id = a.id AND r.status != 'ซ่อมเสร็จ') AS active_repairs
        FROM assets a
        LEFT JOIN departments d ON d.id = a.department_id" . $where_sql . " ORDER BY a.created_at DESC LIMIT ? OFFSET ?";
$stmt = $pdo->prepare($sql);
$bind = $params; $bind[] = $per_page; $bind[] = $offset;
$stmt->execute($bind);
$assets = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Counts for filter tabs
$cat_counts = $pdo->query("SELECT category, COUNT(*) as count FROM assets WHERE deleted_at IS NULL GROUP BY category")->fetchAll(PDO::FETCH_KEY_PAIR);
$status_counts = $pdo->query("SELECT status, COUNT(*) as count FROM assets WHERE deleted_at IS NULL GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$dept_counts = [];
$unassignedCount = 0;
foreach ($pdo->query("SELECT department_id, COUNT(*) as c FROM assets WHERE deleted_at IS NULL GROUP BY department_id") as $r) {
    if ($r['department_id'] === null) $unassignedCount = (int)$r['c'];
    else $dept_counts[(int)$r['department_id']] = (int)$r['c'];
}
$totalAll = (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL")->fetchColumn();

include __DIR__ . '/../src/header.php';

$assetToneMap = [
    'ใช้งานได้' => 'fl-tone-ok',
    'ส่งซ่อม'   => 'fl-tone-warn',
    'ชำรุด'    => 'fl-tone-bad',
    'จำหน่าย'  => 'fl-tone-neutral',
];
?>

<style>
.fl-tabs.fl-tabs-scroll { flex-wrap: nowrap; }
@media (min-width: 640px) { .fl-tabs.fl-tabs-scroll { flex-wrap: wrap; } }
.fl-tab-count { opacity: 0.8; }
.asset-mob-btn { min-width: 84px; }
</style>

<div class="max-w-7xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ครุภัณฑ์'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ครุภัณฑ์</h2>
            <p class="text-sm fl-t-sub mt-0.5">จัดการครุภัณฑ์ทุกประเภทในโรงพยาบาล</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <?php if ($canAssetManage): ?>
            <a href="asset_form" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-plus text-xs" aria-hidden="true"></i>เพิ่มครุภัณฑ์
            </a>
            <?php endif; ?>
            <?php if (!empty($assets)):
                $idsForQr = implode(',', array_map(fn($x) => (int)$x['id'], $assets));
            ?>
            <a href="asset_qr?ids=<?php echo $idsForQr; ?>" target="_blank" class="cc-btn cc-btn-ghost" title="พิมพ์ QR ของรายการในหน้านี้">
                <i class="fa-solid fa-qrcode text-xs" aria-hidden="true"></i>พิมพ์ QR (<?php echo count($assets); ?>)
            </a>
            <?php endif; ?>
            <?php if ($canExport):
                $exportQs = http_build_query(array_filter([
                    'category' => $category_filter !== 'all' ? $category_filter : '',
                    'status'   => $status_filter   !== 'all' ? $status_filter   : '',
                    'dept'     => $dept_filter     !== 'all' ? $dept_filter     : '',
                    'search'   => $search,
                ], fn($v) => $v !== '' && $v !== null));
            ?>
            <a href="export<?php echo $exportQs !== '' ? '?' . htmlspecialchars($exportQs, ENT_QUOTES, 'UTF-8') : ''; ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-file-arrow-down text-xs" aria-hidden="true"></i>ส่งออก Excel
            </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($success_message)) echo renderFlash('ok', $success_message); ?>
    <?php if (!empty($error_message)) echo renderFlash('bad', $error_message); ?>
    <?php if (!empty($warning_message)) echo renderFlash('warn', $warning_message); ?>

    <?php if ($canAssetManage): ?>
    <form id="delete-form" method="POST" style="display:none">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" id="delete-form-id" value="">
        <?php echo csrfField(); ?>
    </form>
    <?php endif; ?>

    <!-- Category tabs (horizontal scroll on mobile, wrap on desktop) -->
    <div class="fl-tabs fl-tabs-scroll overflow-x-auto pb-1" role="tablist" aria-label="หมวดหมู่ครุภัณฑ์">
        <?php
        $allTab = ['key'=>'all','label'=>'ทั้งหมด','icon'=>'fa-boxes-stacked','count'=>$totalAll];
        $catTabs = [$allTab];
        foreach (assetCategories() as $catKey => $catLabel) {
            $m = assetCategoryMeta($catKey);
            $catTabs[] = ['key'=>$catKey, 'label'=>$m['label'], 'icon'=>$m['icon'], 'count'=>$cat_counts[$catKey] ?? 0];
        }
        foreach ($catTabs as $tab):
            $active = ($category_filter === $tab['key']);
        ?>
        <a href="?<?php echo http_build_query(['search'=>$search,'category'=>$tab['key'],'status'=>$status_filter,'dept'=>$dept_filter]); ?>"
           class="shrink-0 <?php echo $active ? 'fl-on' : ''; ?>"
           <?php echo $active ? 'aria-current="page"' : ''; ?>>
            <i class="fa-solid <?php echo $tab['icon']; ?> text-xs" aria-hidden="true"></i>
            <span><?php echo htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8'); ?></span>
            <span class="pm-num text-xs fl-tab-count">(<?php echo number_format($tab['count']); ?>)</span>
        </a>
        <?php endforeach; ?>
    </div>

    <!-- Search + dept + status filter -->
    <div class="fl-box">
        <div class="fl-box-body">
            <form method="GET" class="flex flex-col md:flex-row gap-3 md:items-end">
                <input type="hidden" name="category" value="<?php echo htmlspecialchars($category_filter, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="flex-1 min-w-0">
                    <label for="asset_search" class="cc-label">ค้นหาครุภัณฑ์</label>
                    <input type="search" name="search" id="asset_search" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>"
                           placeholder="ชื่อ, เลขครุภัณฑ์, สถานที่, ผู้รับผิดชอบ..."
                           class="cc-input">
                </div>
                <div class="md:w-52">
                    <label for="asset_dept" class="cc-label">แผนก</label>
                    <select name="dept" id="asset_dept" class="cc-select">
                        <option value="all" <?php echo $dept_filter === 'all' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <?php if ($unassignedCount > 0): ?>
                        <option value="unassigned" <?php echo $dept_filter === 'unassigned' ? 'selected' : ''; ?>>ยังไม่ระบุแผนก (<?php echo $unassignedCount; ?>)</option>
                        <?php endif; ?>
                        <?php foreach ($departments as $d):
                            $c = $dept_counts[(int)$d['id']] ?? 0; ?>
                        <option value="<?php echo (int)$d['id']; ?>" <?php echo $dept_filter === (string)$d['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo $c; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="md:w-44">
                    <label for="asset_status" class="cc-label">สถานะ</label>
                    <select name="status" id="asset_status" class="cc-select">
                        <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <?php foreach ($validStatuses as $s):
                            $count = $status_counts[$s] ?? 0; ?>
                        <option value="<?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $status_filter === $s ? 'selected' : ''; ?>><?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?> (<?php echo $count; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-magnifying-glass text-xs" aria-hidden="true"></i>ค้นหา
                    </button>
                    <a href="asset_list" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-rotate-left text-xs" aria-hidden="true"></i>ล้าง
                    </a>
                </div>
            </form>
        </div>
    </div>

    <p class="text-sm fl-t-sub">
        พบทั้งหมด <span class="font-semibold fl-t-strong pm-num"><?php echo number_format($total); ?></span> รายการ
        <?php if ($search !== ''): ?> สำหรับ "<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?>
        <?php if ($active_filters > 0): ?>
            <span class="mx-1">·</span>
            <span class="fl-status fl-tone-brand"><?php echo $active_filters; ?> ตัวกรอง</span>
            <a href="asset_list" class="ml-1 fl-t-brand hover:underline">ล้างตัวกรอง</a>
        <?php endif; ?>
    </p>

    <!-- ============= Desktop table view (md+) ============= -->
    <div class="hidden md:block fl-box">
        <div class="fl-table-wrap">
            <table class="fl-table">
                <thead>
                    <tr>
                        <th>ชื่อ/รุ่น</th>
                        <th>ประเภท</th>
                        <th>แผนก</th>
                        <th>สถานที่ / ผู้รับผิดชอบ</th>
                        <th>เลขครุภัณฑ์</th>
                        <th>สถานะ</th>
                        <th class="text-right">การจัดการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($assets)): ?>
                    <tr>
                        <td colspan="7">
                            <div class="fl-empty">
                                <i class="fa-regular fa-folder-open" aria-hidden="true"></i>
                                <?php if ($active_filters > 0): ?>
                                <b>ไม่พบข้อมูลที่ตรงกับการค้นหา</b>
                                <a href="asset_list" class="cc-btn cc-btn-ghost cc-btn-sm mt-2">
                                    <i class="fa-solid fa-rotate-left text-xs" aria-hidden="true"></i>ล้างตัวกรอง
                                </a>
                                <?php else: ?>
                                <b>ยังไม่มีข้อมูลครุภัณฑ์ในระบบ</b>
                                <?php if ($canAssetManage): ?>
                                <a href="asset_form" class="cc-btn cc-btn-primary cc-btn-sm mt-2">
                                    <i class="fa-solid fa-plus text-xs" aria-hidden="true"></i>เพิ่มครุภัณฑ์ตัวแรก
                                </a>
                                <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php else: foreach ($assets as $a):
                        $cm = assetCategoryMeta($a['category']);
                        $sm = assetStatusMeta($a['status']);
                        $stTone = $assetToneMap[$a['status']] ?? 'fl-tone-neutral';
                    ?>
                    <tr>
                        <td>
                            <div class="flex items-start gap-3">
                                <div class="w-9 h-9 rounded-lg fl-bg-sunken flex items-center justify-center flex-shrink-0 fl-t-brand">
                                    <i class="fa-solid <?php echo $cm['icon']; ?> text-sm" aria-hidden="true"></i>
                                </div>
                                <div class="min-w-0">
                                    <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?></p>
                                    <?php if ($a['active_repairs'] > 0):
                                        $repairLookupQ = !empty($a['asset_code']) ? $a['asset_code'] : $a['name'];
                                        $repairListQs = http_build_query([
                                            'q'          => $repairLookupQ,
                                            'start_date' => date('Y-01-01', strtotime('-5 years')),
                                            'end_date'   => date('Y-m-t'),
                                        ]);
                                    ?>
                                    <a href="repair_list?<?php echo htmlspecialchars($repairListQs, ENT_QUOTES, 'UTF-8'); ?>" class="fl-status fl-tone-warn mt-1">
                                        <i class="fa-solid fa-circle-exclamation text-[10px]" aria-hidden="true"></i>มีรายการซ่อม <?php echo (int)$a['active_repairs']; ?>
                                    </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="fl-status fl-tone-neutral">
                                <?php echo htmlspecialchars($cm['label'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </td>
                        <td>
                            <?php if (!empty($a['department_name'])): ?>
                                <span class="fl-status fl-tone-info">
                                    <i class="fa-solid fa-sitemap text-[10px]" aria-hidden="true"></i>
                                    <?php echo htmlspecialchars($a['department_name'], ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                            <?php elseif ($canAssetManage): ?>
                                <a href="asset_form?action=edit&id=<?php echo (int)$a['id']; ?>" class="fl-status fl-tone-warn hover:underline">
                                    <i class="fa-solid fa-triangle-exclamation text-[10px]" aria-hidden="true"></i>
                                    ยังไม่ระบุ
                                </a>
                            <?php else: ?>
                                <span class="fl-status fl-tone-warn">
                                    <i class="fa-solid fa-triangle-exclamation text-[10px]" aria-hidden="true"></i>
                                    ยังไม่ระบุ
                                </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <p class="text-sm fl-t-strong"><?php echo htmlspecialchars($a['location'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></p>
                            <p class="text-xs fl-t-sub mt-0.5"><?php echo htmlspecialchars($a['responsible_person'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></p>
                        </td>
                        <td>
                            <span class="inline-flex font-mono px-2 py-1 rounded-md fl-bg-sunken fl-t-strong text-xs"><?php echo htmlspecialchars($a['asset_code'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span>
                        </td>
                        <td>
                            <span class="fl-status <?php echo $stTone; ?>">
                                <i class="fa-solid <?php echo $sm['icon']; ?> text-[10px]" aria-hidden="true"></i>
                                <?php echo htmlspecialchars($sm['label'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </td>
                        <td class="text-right">
                            <div class="inline-flex justify-end gap-1.5">
                                <a href="<?php echo htmlspecialchars(publicUrl('pm/asset/detail?asset_id=' . (int)$a['id']), ENT_QUOTES, 'UTF-8'); ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="รายละเอียดครุภัณฑ์" aria-label="รายละเอียดครุภัณฑ์ <?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <i class="fa-solid fa-circle-info text-xs" aria-hidden="true"></i>
                                </a>
                                <?php if ($canAssetManage): ?>
                                <a href="asset_form?action=edit&id=<?php echo (int)$a['id']; ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="แก้ไข" aria-label="แก้ไข <?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <i class="fa-solid fa-pen text-xs" aria-hidden="true"></i>
                                </a>
                                <?php endif; ?>
                                <a href="asset_qr?id=<?php echo (int)$a['id']; ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm" title="QR Code" aria-label="พิมพ์ QR Code <?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <i class="fa-solid fa-qrcode text-xs" aria-hidden="true"></i>
                                </a>
                                <?php if ($a['status'] !== 'จำหน่าย' && can('repair.repair.create')): ?>
                                <a href="repair?asset_id=<?php echo (int)$a['id']; ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="ส่งซ่อม" aria-label="ส่งซ่อม <?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <i class="fa-solid fa-screwdriver-wrench text-xs" aria-hidden="true"></i>
                                </a>
                                <?php endif; ?>
                                <?php if ($canAssetManage && $a['status'] !== 'จำหน่าย'): ?>
                                <button type="button" class="delete-btn cc-btn cc-btn-danger cc-btn-sm"
                                        title="ลบ" aria-label="ลบ <?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-asset-id="<?php echo (int)$a['id']; ?>"
                                        data-asset-name="<?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-asset-code="<?php echo htmlspecialchars($a['asset_code'] ?? '-', ENT_QUOTES, 'UTF-8'); ?>">
                                    <i class="fa-solid fa-trash text-xs" aria-hidden="true"></i>
                                </button>
                                <?php endif; ?>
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
        <?php if (empty($assets)): ?>
        <div class="fl-box">
            <div class="fl-empty">
                <i class="fa-regular fa-folder-open" aria-hidden="true"></i>
                <?php if ($active_filters > 0): ?>
                <b>ไม่พบข้อมูลที่ตรงกับการค้นหา</b>
                <a href="asset_list" class="cc-btn cc-btn-ghost cc-btn-sm mt-2">
                    <i class="fa-solid fa-rotate-left text-xs" aria-hidden="true"></i>ล้างตัวกรอง
                </a>
                <?php else: ?>
                <b>ยังไม่มีข้อมูลครุภัณฑ์</b>
                <?php if ($canAssetManage): ?>
                <a href="asset_form" class="cc-btn cc-btn-primary cc-btn-sm mt-2">
                    <i class="fa-solid fa-plus text-xs" aria-hidden="true"></i>เพิ่มครุภัณฑ์ตัวแรก
                </a>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php else: foreach ($assets as $a):
            $cm = assetCategoryMeta($a['category']);
            $sm = assetStatusMeta($a['status']);
            $stTone = $assetToneMap[$a['status']] ?? 'fl-tone-neutral';
        ?>
        <div class="fl-box">
            <div class="fl-box-body">
                <div class="flex items-start gap-3 mb-3">
                    <div class="w-10 h-10 rounded-lg fl-bg-sunken flex items-center justify-center flex-shrink-0 fl-t-brand">
                        <i class="fa-solid <?php echo $cm['icon']; ?> text-sm" aria-hidden="true"></i>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?></p>
                        <p class="text-xs fl-t-sub mt-0.5"><?php echo htmlspecialchars($cm['label'], ENT_QUOTES, 'UTF-8'); ?></p>
                        <p class="text-xs fl-t-sub mt-0.5 font-mono"><?php echo htmlspecialchars($a['asset_code'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                    <span class="fl-status <?php echo $stTone; ?>">
                        <i class="fa-solid <?php echo $sm['icon']; ?> text-[10px]" aria-hidden="true"></i><?php echo htmlspecialchars($sm['label'], ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                </div>

                <div class="space-y-1.5 text-xs mb-3">
                    <div class="flex gap-2 items-start">
                        <i class="fa-solid fa-sitemap fl-t-sub w-4 mt-0.5" aria-hidden="true"></i>
                        <?php if (!empty($a['department_name'])): ?>
                            <p class="fl-t-brand font-medium flex-1"><?php echo htmlspecialchars($a['department_name'], ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php elseif ($canAssetManage): ?>
                            <a href="asset_form?action=edit&id=<?php echo (int)$a['id']; ?>" class="fl-status fl-tone-warn">
                                <i class="fa-solid fa-triangle-exclamation text-[10px]" aria-hidden="true"></i>ยังไม่ระบุแผนก
                            </a>
                        <?php else: ?>
                            <span class="fl-status fl-tone-warn">
                                <i class="fa-solid fa-triangle-exclamation text-[10px]" aria-hidden="true"></i>ยังไม่ระบุแผนก
                            </span>
                        <?php endif; ?>
                    </div>
                    <div class="flex gap-2">
                        <i class="fa-solid fa-location-dot fl-t-sub w-4 mt-0.5" aria-hidden="true"></i>
                        <p class="fl-t flex-1"><?php echo htmlspecialchars($a['location'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                    <div class="flex gap-2">
                        <i class="fa-regular fa-user fl-t-sub w-4 mt-0.5" aria-hidden="true"></i>
                        <p class="fl-t flex-1"><?php echo htmlspecialchars($a['responsible_person'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                    <?php if ($a['active_repairs'] > 0):
                        $repairLookupQ = !empty($a['asset_code']) ? $a['asset_code'] : $a['name'];
                        $repairListQs = http_build_query([
                            'q'          => $repairLookupQ,
                            'start_date' => date('Y-01-01', strtotime('-5 years')),
                            'end_date'   => date('Y-m-t'),
                        ]);
                    ?>
                    <a href="repair_list?<?php echo htmlspecialchars($repairListQs, ENT_QUOTES, 'UTF-8'); ?>" class="fl-status fl-tone-warn">
                        <i class="fa-solid fa-circle-exclamation text-[10px]" aria-hidden="true"></i>มีรายการซ่อม <?php echo (int)$a['active_repairs']; ?>
                    </a>
                    <?php endif; ?>
                </div>

                <div class="flex flex-wrap gap-1.5">
                    <a href="<?php echo htmlspecialchars(publicUrl('pm/asset/detail?asset_id=' . (int)$a['id']), ENT_QUOTES, 'UTF-8'); ?>" class="flex-1 asset-mob-btn cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-circle-info text-xs" aria-hidden="true"></i>รายละเอียด
                    </a>
                    <?php if ($canAssetManage): ?>
                    <a href="asset_form?action=edit&id=<?php echo (int)$a['id']; ?>" class="flex-1 asset-mob-btn cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-pen text-xs" aria-hidden="true"></i>แก้ไข
                    </a>
                    <?php endif; ?>
                    <a href="asset_qr?id=<?php echo (int)$a['id']; ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm" aria-label="พิมพ์ QR Code">
                        <i class="fa-solid fa-qrcode text-xs" aria-hidden="true"></i>QR
                    </a>
                    <?php if ($a['status'] !== 'จำหน่าย' && can('repair.repair.create')): ?>
                    <a href="repair?asset_id=<?php echo (int)$a['id']; ?>" class="flex-1 asset-mob-btn cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-screwdriver-wrench text-xs" aria-hidden="true"></i>ส่งซ่อม
                    </a>
                    <?php endif; ?>
                    <?php if ($canAssetManage && $a['status'] !== 'จำหน่าย'): ?>
                    <button type="button" class="delete-btn cc-btn cc-btn-danger cc-btn-sm"
                            aria-label="ลบ <?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?>"
                            data-asset-id="<?php echo (int)$a['id']; ?>"
                            data-asset-name="<?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?>"
                            data-asset-code="<?php echo htmlspecialchars($a['asset_code'] ?? '-', ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-trash text-xs" aria-hidden="true"></i>
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; endif; ?>
    </div>

    <?php if ($total_pages > 1): ?>
    <div class="flex items-center justify-between gap-3 flex-wrap">
        <p class="text-xs fl-t-sub pm-num">
            หน้า <?php echo $page; ?> จาก <?php echo $total_pages; ?>
            <span class="mx-1">·</span>
            แสดง <?php echo number_format(min($per_page, $total - $offset)); ?> จาก <?php echo number_format($total); ?> รายการ
        </p>
        <div class="inline-flex flex-wrap items-center gap-1">
            <?php
            $pageLink = function($p) use ($search, $category_filter, $status_filter, $dept_filter) {
                $qs = http_build_query(array_filter([
                    'search'   => $search,
                    'category' => $category_filter !== 'all' ? $category_filter : '',
                    'status'   => $status_filter   !== 'all' ? $status_filter   : '',
                    'dept'     => $dept_filter     !== 'all' ? $dept_filter     : '',
                    'page'     => $p > 1 ? $p : '',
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

<script>
document.addEventListener('DOMContentLoaded', function() {
    const deleteBtns = document.querySelectorAll('.delete-btn');
    const form = document.getElementById('delete-form');
    const idInput = document.getElementById('delete-form-id');
    if (!form || !idInput) return;
    deleteBtns.forEach(btn => {
        btn.addEventListener('click', async (e) => {
            e.preventDefault();
            const id = btn.getAttribute('data-asset-id');
            const name = btn.getAttribute('data-asset-name') || '';
            const code = btn.getAttribute('data-asset-code') || '-';
            const ok = await window.pmConfirm(
                `คุณแน่ใจว่าต้องการลบครุภัณฑ์ "${name}" (เลขครุภัณฑ์: ${code})?`,
                { title: 'ยืนยันการลบ', confirmText: 'ลบข้อมูล', cancelText: 'ยกเลิก', danger: true }
            );
            if (ok) {
                idInput.value = id;
                form.submit();
            }
        });
    });
});
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
