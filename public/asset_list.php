<?php
// public/asset_list.php — ทะเบียนครุภัณฑ์หลักทั้งโรงพยาบาล (FL-CLAIM Unified Layout + Smart Exception Pills + Batch QR/Transfer)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'ทะเบียนครุภัณฑ์';
require_once __DIR__ . '/../src/init.php';

requirePermission('asset.asset.view');

require_once __DIR__ . '/../src/modules/assets/registry.php';
require_once __DIR__ . '/../src/modules/assets/disposals.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$canAssetManage = can('asset.asset.manage');
$canExport      = can('report.dashboard.view');

$success_message = $_SESSION['success'] ?? '';
$error_message   = $_SESSION['error'] ?? '';
$warning_message = $_SESSION['warning'] ?? '';
unset($_SESSION['success'], $_SESSION['error'], $_SESSION['warning']);

// POST: delete asset (soft-delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && (($_POST['action'] ?? '') === 'delete')
    && !empty($_POST['id'])) {

    requirePermission('asset.asset.manage');

    if (!verifyCsrfToken()) {
        $_SESSION['error'] = 'Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่';
        header('Location: asset_list');
        exit;
    }

    $id = (int)$_POST['id'];
    try {
        $pdo->beginTransaction();

        $assetStmt = $pdo->prepare("SELECT id, name, status, loan_status FROM assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $assetStmt->execute([$id]);
        $assetRow = $assetStmt->fetch(PDO::FETCH_ASSOC);

        if (!$assetRow) {
            $pdo->rollBack();
            $_SESSION['error'] = 'ไม่พบข้อมูลครุภัณฑ์ที่ต้องการลบ';
            header('Location: asset_list');
            exit;
        }

        if ($assetRow['status'] === 'จำหน่าย') {
            $pdo->rollBack();
            $_SESSION['warning'] = 'ไม่สามารถลบครุภัณฑ์ที่จำหน่ายแล้วได้ (ต้องเก็บไว้เป็นหลักฐานทางบัญชี)';
            header('Location: asset_list');
            exit;
        }

        if (($assetRow['loan_status'] ?? 'none') !== 'none') {
            $pdo->rollBack();
            $_SESSION['warning'] = 'ไม่สามารถลบครุภัณฑ์ที่กำลังอยู่ระหว่างให้ยืมได้ กรุณารับคืนครุภัณฑ์ก่อน';
            header('Location: asset_list');
            exit;
        }

        $checkDisp = $pdo->prepare(
            "SELECT COUNT(*) FROM asset_disposal_items adi
             JOIN asset_disposals ad ON ad.id = adi.disposal_id
             WHERE adi.asset_id = ? AND ad.status = 'pending'"
        );
        $checkDisp->execute([$id]);
        if ((int)$checkDisp->fetchColumn() > 0) {
            $pdo->rollBack();
            $_SESSION['warning'] = 'ไม่สามารถลบได้ — ครุภัณฑ์นี้มีคำขอจำหน่ายพัสดุที่รออนุมัติอยู่';
            header('Location: asset_list');
            exit;
        }

        $checkRepair = $pdo->prepare("SELECT COUNT(*) FROM repairs WHERE asset_id = ? AND status NOT IN ('ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก')");
        $checkRepair->execute([$id]);
        $activeRepairs = (int)$checkRepair->fetchColumn();

        if ($activeRepairs > 0) {
            $stmt = $pdo->prepare("UPDATE assets SET status = 'ชำรุด' WHERE id = ? AND deleted_at IS NULL");
            $stmt->execute([$id]);
            $pdo->commit();
            $_SESSION['warning'] = "ไม่สามารถลบได้ — มีงานซ่อมที่ยังไม่เสร็จ {$activeRepairs} รายการ · ได้เปลี่ยนสถานะเป็น 'ชำรุด' แทน";
        } else {
            $stmt = $pdo->prepare("UPDATE assets SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL");
            $stmt->execute([$id]);
            $affected = $stmt->rowCount();
            $pdo->commit();
            if ($affected > 0) {
                logAudit('delete_asset', 'asset', $id, 'ลบครุภัณฑ์ (soft delete): ' . $assetRow['name']);
            }
            $_SESSION[$affected > 0 ? 'success' : 'error'] = $affected > 0 ? 'ลบข้อมูลครุภัณฑ์เรียบร้อยแล้ว' : 'ไม่พบข้อมูลครุภัณฑ์ที่ต้องการลบ';
        }
        header('Location: asset_list');
        exit;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Delete asset error: ' . $e->getMessage());
        $_SESSION['error'] = 'ไม่สามารถลบข้อมูลได้ กรุณาลองใหม่อีกครั้ง';
        header('Location: asset_list');
        exit;
    }
}

// Filters — รองรับทั้ง $_GET['search'] และ $_GET['q'] (ให้ลิงก์จาก Dashboard ทำงานตรงกัน 100%)
$validCategories = array_keys(assetCategories());
$validStatuses   = assetStatuses();
$departments     = getActiveDepartments();
$validDeptIds    = array_map(fn($d) => (string)$d['id'], $departments);

$rawSearch = isset($_GET['search']) && $_GET['search'] !== ''
    ? (string)$_GET['search']
    : (string)($_GET['q'] ?? '');
$search = trim($rawSearch);
if (mb_strlen($search) > 100) {
    $search = mb_substr($search, 0, 100);
}

$category_filter = in_array($_GET['category'] ?? '', $validCategories, true) ? (string)$_GET['category'] : 'all';
$status_filter   = in_array($_GET['status']   ?? '', $validStatuses,   true) ? (string)$_GET['status']   : 'all';
$dept_raw        = (string)($_GET['dept'] ?? '');
$dept_filter     = ($dept_raw === 'unassigned' || in_array($dept_raw, $validDeptIds, true)) ? $dept_raw : 'all';

$validExceptions = ['all', 'warranty_expiring', 'ber_high', 'pm_cal_due', 'low_value', 'loaned', 'grouped_only'];
$exception_filter = in_array($_GET['exc'] ?? '', $validExceptions, true) ? (string)$_GET['exc'] : 'all';

$page     = max(1, (int)($_GET['page'] ?? 1));
$per_page = 20;

// คำนวณชุด ID ของ BER >= 50% / ซ่อมบ่อย จาก lemonAssetCandidates()
$berCandidateMap = [];
try {
    foreach (lemonAssetCandidates(50.0, 5) as $lc) {
        $berCandidateMap[(int)$lc['id']] = $lc;
    }
} catch (Throwable $e) {
    error_log('asset_list.php (lemonAssetCandidates): ' . $e->getMessage());
}

// ดึงรายการครุภัณฑ์ผ่าน assetListEnhanced() แล้วกรองเงื่อนไขพิเศษ + แบ่งหน้าอย่างแม่นยำ
$enhancedFilters = [];
if ($category_filter !== 'all') {
    $enhancedFilters['category'] = $category_filter;
}
if ($status_filter !== 'all') {
    $enhancedFilters['status'] = $status_filter;
}
if ($dept_filter !== 'all' && $dept_filter !== 'unassigned') {
    $enhancedFilters['department_id'] = (int)$dept_filter;
}
if ($search !== '') {
    $enhancedFilters['search'] = $search;
}
if ($exception_filter === 'warranty_expiring') {
    $enhancedFilters['warranty_expiring_days'] = 60;
} elseif ($exception_filter === 'low_value') {
    $enhancedFilters['asset_class'] = 'low_value';
} elseif ($exception_filter === 'grouped_only') {
    $enhancedFilters['grouped_only'] = true;
}

$allMatched = assetListEnhanced($enhancedFilters);

// กรองเงื่อนไขเพิ่มเติมระดับแอปพลิเคชัน (unassigned, ber_high, pm_cal_due, loaned)
$todayStr = date('Y-m-d');
$in30dStr = date('Y-m-d', strtotime('+30 days'));
$in60dStr = date('Y-m-d', strtotime('+60 days'));

$filteredRows = [];
foreach ($allMatched as $row) {
    $aid = (int)$row['id'];
    if ($dept_filter === 'unassigned' && $row['department_id'] !== null) {
        continue;
    }
    if ($exception_filter === 'ber_high' && !isset($berCandidateMap[$aid])) {
        continue;
    }
    if ($exception_filter === 'loaned' && (($row['loan_status'] ?? 'none') === 'none')) {
        continue;
    }
    if ($exception_filter === 'pm_cal_due') {
        $nextCal = $row['next_calibration'] ?? null;
        if (empty($nextCal) || $nextCal > $in30dStr || $row['status'] === 'จำหน่าย') {
            continue;
        }
    }
    $filteredRows[] = $row;
}

$total       = count($filteredRows);
$total_pages = max(1, (int)ceil($total / $per_page));
if ($page > $total_pages) {
    $page = $total_pages;
}
$offset = ($page - 1) * $per_page;
$assets = array_slice($filteredRows, $offset, $per_page);

// Batch query นับงานซ่อมที่ยังไม่เสร็จเฉพาะของแถวที่แสดงในหน้านี้ (Zero N+1)
$activeRepairsByAsset = [];
if (!empty($assets)) {
    $pageIds = array_map(fn($x) => (int)$x['id'], $assets);
    $ph      = implode(',', array_fill(0, count($pageIds), '?'));
    $rStmt   = $pdo->prepare(
        "SELECT asset_id, COUNT(*) AS cnt
         FROM `repairs`
         WHERE asset_id IN ($ph) AND status NOT IN ('ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก')
         GROUP BY asset_id"
    );
    $rStmt->execute($pageIds);
    foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $rr) {
        $activeRepairsByAsset[(int)$rr['asset_id']] = (int)$rr['cnt'];
    }
}

// ตัวเลขสรุปสำหรับ Filter Tabs และ Smart Exception Pills
$cat_counts      = $pdo->query("SELECT category, COUNT(*) AS count FROM assets WHERE deleted_at IS NULL GROUP BY category")->fetchAll(PDO::FETCH_KEY_PAIR);
$status_counts   = $pdo->query("SELECT status, COUNT(*) AS count FROM assets WHERE deleted_at IS NULL GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$dept_counts     = [];
$unassignedCount = 0;
foreach ($pdo->query("SELECT department_id, COUNT(*) AS c FROM assets WHERE deleted_at IS NULL GROUP BY department_id") as $r) {
    if ($r['department_id'] === null) {
        $unassignedCount = (int)$r['c'];
    } else {
        $dept_counts[(int)$r['department_id']] = (int)$r['c'];
    }
}

$pillStats = $pdo->query(
    "SELECT
        COUNT(*) AS total_all,
        SUM(CASE WHEN status != 'จำหน่าย' AND warranty_expiry IS NOT NULL AND warranty_expiry BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 60 DAY) THEN 1 ELSE 0 END) AS warranty_60d,
        SUM(CASE WHEN asset_class = 'low_value' THEN 1 ELSE 0 END) AS low_value_cnt,
        SUM(CASE WHEN loan_status != 'none' THEN 1 ELSE 0 END) AS loaned_cnt,
        SUM(CASE WHEN quantity > 1 AND status != 'จำหน่าย' THEN 1 ELSE 0 END) AS grouped_cnt
     FROM `assets` WHERE deleted_at IS NULL"
)->fetch(PDO::FETCH_ASSOC);

$calDueCnt = (int)$pdo->query(
    "SELECT COUNT(*) FROM `assets` a
     JOIN `medical_specs` ms ON ms.asset_id = a.id
     WHERE a.deleted_at IS NULL AND a.status != 'จำหน่าย'
       AND ms.next_calibration IS NOT NULL AND ms.next_calibration <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)"
)->fetchColumn();

$totalAll = (int)($pillStats['total_all'] ?? 0);

$active_filters = (int)($category_filter !== 'all')
                + (int)($status_filter !== 'all')
                + (int)($dept_filter !== 'all')
                + (int)($exception_filter !== 'all')
                + (int)($search !== '');

$assetToneMap = [
    'ใช้งานได้' => 'fl-tone-ok',
    'ส่งซ่อม'   => 'fl-tone-warn',
    'ชำรุด'    => 'fl-tone-bad',
    'จำหน่าย'  => 'fl-tone-neutral',
];

$riskBadgeMap = [
    'high'   => ['label' => 'ความเสี่ยงสูง (High)', 'tone' => 'fl-tone-bad'],
    'medium' => ['label' => 'ความเสี่ยงกลาง',      'tone' => 'fl-tone-warn'],
    'low'    => ['label' => 'ความเสี่ยงต่ำ',       'tone' => 'fl-tone-info'],
];

$loanBadgeMap = [
    'loaned_ward'    => ['label' => 'ยืมข้ามแผนก',      'tone' => 'fl-tone-info'],
    'backup_in_use'  => ['label' => 'เครื่องสำรองซ่อม',  'tone' => 'fl-tone-warn'],
    'loaned_patient' => ['label' => 'ผู้ป่วย Home-Ward', 'tone' => 'fl-tone-ok'],
];

$buildFilterUrl = function (array $overrides = []) use ($search, $category_filter, $status_filter, $dept_filter, $exception_filter): string {
    $merged = array_merge([
        'search'   => $search,
        'category' => $category_filter !== 'all' ? $category_filter : '',
        'status'   => $status_filter !== 'all' ? $status_filter : '',
        'dept'     => $dept_filter !== 'all' ? $dept_filter : '',
        'exc'      => $exception_filter !== 'all' ? $exception_filter : '',
    ], $overrides);
    $clean = array_filter($merged, fn($v) => $v !== '' && $v !== null && $v !== 'all');
    return 'asset_list' . ($clean ? '?' . http_build_query($clean) : '');
};

include __DIR__ . '/../src/header.php';
?>
<style>
    .fl-tabs.fl-tabs-scroll { flex-wrap: nowrap; }
    @media (min-width: 640px) { .fl-tabs.fl-tabs-scroll { flex-wrap: wrap; } }
    .fl-tab-count { opacity: 0.8; }
    .asset-mob-btn { min-width: 84px; }
    .ast-batch-bar {
        position: sticky; bottom: 16px; z-index: 40;
        background: var(--surface); border: 2px solid var(--from);
        border-radius: var(--radius-card); box-shadow: var(--shadow-hover);
    }
</style>

<div class="pm-th space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ทะเบียนครุภัณฑ์'],
    ]); ?>

    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ทะเบียนครุภัณฑ์ทั้งโรงพยาบาล</h2>
            <p class="text-sm fl-t-sub mt-0.5">บริหารครุภัณฑ์ตามเกณฑ์บัญชีภาครัฐ มาตรฐานวิศวกรรมการแพทย์ (HA) โอนย้ายแผนก ยืม-คืน และพิมพ์สติกเกอร์ QR</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <?php if ($canAssetManage): ?>
            <a href="asset_form" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-plus text-xs"></i> เพิ่มครุภัณฑ์
            </a>
            <a href="<?php echo h(publicUrl('pm/asset/transfer')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-people-carry-box text-xs"></i> โอนย้าย (อค.)
            </a>
            <a href="<?php echo h(publicUrl('pm/asset/loan')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-hand-holding-medical text-xs"></i> ยืม-คืน / Home-Ward
            </a>
            <?php endif; ?>
            <?php if (!empty($assets)):
                $idsForQr = implode(',', array_map(fn($x) => (int)$x['id'], $assets));
            ?>
            <a href="asset_qr?ids=<?php echo h($idsForQr); ?>" target="_blank" class="cc-btn cc-btn-ghost" title="พิมพ์ QR ของรายการในหน้านี้">
                <i class="fa-solid fa-qrcode text-xs"></i> พิมพ์ QR หน้านี้ (<?php echo count($assets); ?>)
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
            <a href="export<?php echo $exportQs !== '' ? '?' . h($exportQs) : ''; ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-file-arrow-down text-xs"></i> ส่งออก Excel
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

    <!-- Smart Exception Filter Pills -->
    <div class="flex flex-wrap items-center gap-2">
        <?php
        $excPills = [
            ['key' => 'all',               'icon' => 'fa-layer-group',          'label' => 'ครุภัณฑ์ทั้งหมด',          'cnt' => $totalAll],
            ['key' => 'warranty_expiring', 'icon' => 'fa-shield-halved',        'label' => 'ใกล้หมดประกัน 60 วัน',      'cnt' => (int)($pillStats['warranty_60d'] ?? 0)],
            ['key' => 'ber_high',          'icon' => 'fa-chart-pie',            'label' => 'ไม่คุ้มซ่อม / BER >= 50%',   'cnt' => count($berCandidateMap)],
            ['key' => 'pm_cal_due',        'icon' => 'fa-compass-drafting',     'label' => 'ครบกำหนดสอบเทียบ 30 วัน',   'cnt' => $calDueCnt],
            ['key' => 'low_value',         'icon' => 'fa-tags',                 'label' => 'ต่ำกว่าเกณฑ์ (< 10,000 บ.)', 'cnt' => (int)($pillStats['low_value_cnt'] ?? 0)],
            ['key' => 'loaned',            'icon' => 'fa-hand-holding-medical', 'label' => 'กำลังถูกยืมใช้งาน',          'cnt' => (int)($pillStats['loaned_cnt'] ?? 0)],
        ];
        if ((int)($pillStats['grouped_cnt'] ?? 0) > 0) {
            $excPills[] = ['key' => 'grouped_only', 'icon' => 'fa-object-ungroup', 'label' => 'แถวรวมหลายชิ้น (รอแตก /001..N)', 'cnt' => (int)$pillStats['grouped_cnt']];
        }
        foreach ($excPills as $ep):
            $isExcOn = ($exception_filter === $ep['key']);
        ?>
        <a href="<?php echo h($buildFilterUrl(['exc' => $ep['key'], 'page' => ''])); ?>"
           class="cc-btn cc-btn-sm <?php echo $isExcOn ? 'cc-btn-primary' : 'cc-btn-ghost'; ?>">
            <i class="fa-solid <?php echo h($ep['icon']); ?> text-xs"></i>
            <span><?php echo h($ep['label']); ?></span>
            <span class="pm-num text-xs opacity-80">(<?php echo number_format($ep['cnt']); ?>)</span>
        </a>
        <?php endforeach; ?>
    </div>

    <!-- Category tabs -->
    <div class="fl-tabs fl-tabs-scroll overflow-x-auto pb-1" role="tablist" aria-label="หมวดหมู่ครุภัณฑ์">
        <?php
        $catTabs = [['key' => 'all', 'label' => 'ทุกหมวด', 'icon' => 'fa-boxes-stacked', 'count' => $totalAll]];
        foreach (assetCategories() as $catKey => $catLabel) {
            $m = assetCategoryMeta($catKey);
            $catTabs[] = ['key' => $catKey, 'label' => $m['label'], 'icon' => $m['icon'], 'count' => $cat_counts[$catKey] ?? 0];
        }
        foreach ($catTabs as $tab):
            $active = ($category_filter === $tab['key']);
        ?>
        <a href="<?php echo h($buildFilterUrl(['category' => $tab['key'], 'page' => ''])); ?>"
           class="shrink-0 <?php echo $active ? 'fl-on' : ''; ?>"
           <?php echo $active ? 'aria-current="page"' : ''; ?>>
            <i class="fa-solid <?php echo h($tab['icon']); ?> text-xs"></i>
            <span><?php echo h($tab['label']); ?></span>
            <span class="pm-num text-xs fl-tab-count">(<?php echo number_format((int)$tab['count']); ?>)</span>
        </a>
        <?php endforeach; ?>
    </div>

    <!-- Search + dept + status filter -->
    <div class="fl-box">
        <div class="fl-box-body">
            <form method="GET" action="asset_list" class="flex flex-col md:flex-row gap-3 md:items-end">
                <?php if ($category_filter !== 'all'): ?><input type="hidden" name="category" value="<?php echo h($category_filter); ?>"><?php endif; ?>
                <?php if ($exception_filter !== 'all'): ?><input type="hidden" name="exc" value="<?php echo h($exception_filter); ?>"><?php endif; ?>
                <div class="flex-1 min-w-0">
                    <label for="asset_search" class="cc-label">ค้นหาครุภัณฑ์</label>
                    <input type="search" name="search" id="asset_search" value="<?php echo h($search); ?>"
                           placeholder="ชื่อ, เลขครุภัณฑ์, S/N, ยี่ห้อ, สถานที่, ผู้รับผิดชอบ..."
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
                        <option value="<?php echo (int)$d['id']; ?>" <?php echo $dept_filter === (string)$d['id'] ? 'selected' : ''; ?>><?php echo h($d['name']); ?> (<?php echo $c; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="md:w-44">
                    <label for="asset_status" class="cc-label">สถานะ</label>
                    <select name="status" id="asset_status" class="cc-select">
                        <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>ทั้งหมด</option>
                        <?php foreach ($validStatuses as $s):
                            $count = $status_counts[$s] ?? 0; ?>
                        <option value="<?php echo h($s); ?>" <?php echo $status_filter === $s ? 'selected' : ''; ?>><?php echo h($s); ?> (<?php echo $count; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-magnifying-glass text-xs"></i> ค้นหา
                    </button>
                    <a href="asset_list" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-rotate-left text-xs"></i> ล้าง
                    </a>
                </div>
            </form>
        </div>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2 text-sm fl-t-sub">
        <p>
            พบทั้งหมด <span class="font-semibold fl-t-strong pm-num"><?php echo number_format($total); ?></span> รายการ
            <?php if ($search !== ''): ?> สำหรับ "<?php echo h($search); ?>"<?php endif; ?>
            <?php if ($active_filters > 0): ?>
                <span class="mx-1">·</span>
                <span class="fl-status fl-tone-brand"><?php echo $active_filters; ?> ตัวกรอง</span>
                <a href="asset_list" class="ml-1 fl-t-brand hover:underline">ล้างตัวกรอง</a>
            <?php endif; ?>
        </p>
        <span class="text-xs fl-t-sub"><i class="fa-solid fa-square-check"></i> ติ๊กช่องหน้ารายการเพื่อพิมพ์สติกเกอร์ QR หรือโอนย้ายข้ามแผนกเป็นกลุ่ม</span>
    </div>

    <!-- ============= Desktop table view (md+) ============= -->
    <div class="hidden md:block fl-box">
        <div class="fl-table-wrap">
            <table class="fl-table">
                <thead>
                    <tr>
                        <th style="width:2.5rem;"><input type="checkbox" id="astCheckAllPage" title="เลือกทั้งหน้านี้"></th>
                        <th>ชื่อครุภัณฑ์ / ความเสี่ยง / ประกัน</th>
                        <th>เลขครุภัณฑ์</th>
                        <th>แผนก / ที่ตั้ง / ผู้ดูแล</th>
                        <th class="fl-num">ราคาทุน / มูลค่าบัญชี</th>
                        <th>สถานะ</th>
                        <th class="text-right">การจัดการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($assets)): ?>
                    <tr>
                        <td colspan="7">
                            <div class="fl-empty">
                                <i class="fa-regular fa-folder-open"></i>
                                <?php if ($active_filters > 0): ?>
                                <b>ไม่พบครุภัณฑ์ที่ตรงกับตัวกรอง</b>
                                <a href="asset_list" class="cc-btn cc-btn-ghost cc-btn-sm mt-2">
                                    <i class="fa-solid fa-rotate-left text-xs"></i> ล้างตัวกรอง
                                </a>
                                <?php else: ?>
                                <b>ยังไม่มีข้อมูลครุภัณฑ์ในระบบ</b>
                                <?php if ($canAssetManage): ?>
                                <a href="asset_form" class="cc-btn cc-btn-primary cc-btn-sm mt-2">
                                    <i class="fa-solid fa-plus text-xs"></i> เพิ่มครุภัณฑ์ตัวแรก
                                </a>
                                <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php else: foreach ($assets as $a):
                        $aid     = (int)$a['id'];
                        $cm      = assetCategoryMeta($a['category']);
                        $sm      = assetStatusMeta($a['status']);
                        $stTone  = $assetToneMap[$a['status']] ?? 'fl-tone-neutral';
                        $actReps = $activeRepairsByAsset[$aid] ?? 0;
                        $riskKey = (string)($a['risk_level'] ?? 'non_medical');
                        $loanKey = (string)($a['loan_status'] ?? 'none');
                        $wExp    = $a['warranty_expiry'] ?? null;
                        $inWarr  = (!empty($wExp) && $wExp >= $todayStr);
                        $wSoon   = ($inWarr && $wExp <= $in60dStr);
                        $berInfo = $berCandidateMap[$aid] ?? null;
                    ?>
                    <tr>
                        <td>
                            <input type="checkbox" class="ast-row-cb" value="<?php echo $aid; ?>" data-status="<?php echo h($a['status']); ?>">
                        </td>
                        <td>
                            <div class="flex items-start gap-3">
                                <div class="w-9 h-9 rounded-lg fl-bg-sunken flex items-center justify-center flex-shrink-0 fl-t-brand">
                                    <i class="fa-solid <?php echo h($cm['icon']); ?> text-sm"></i>
                                </div>
                                <div class="min-w-0">
                                    <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $aid)); ?>" class="text-sm font-semibold fl-t-strong hover:underline block truncate">
                                        <?php echo h($a['name']); ?>
                                    </a>
                                    <div class="text-xs fl-t-sub">
                                        <?php echo h($a['category_name'] ?? $cm['label']); ?>
                                        <?php if (!empty($a['serial_number'])): ?> · <span class="font-mono">S/N: <?php echo h($a['serial_number']); ?></span><?php endif; ?>
                                        <?php if ((int)($a['quantity'] ?? 1) > 1): ?>
                                            · <span class="fl-status fl-tone-warn pm-num">รวม <?php echo (int)$a['quantity']; ?> ชิ้น</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-1 mt-1">
                                        <?php if (isset($riskBadgeMap[$riskKey])): ?>
                                            <span class="fl-status <?php echo h($riskBadgeMap[$riskKey]['tone']); ?> text-[11px]">
                                                <i class="fa-solid fa-heart-pulse"></i> <?php echo h($riskBadgeMap[$riskKey]['label']); ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if (($a['asset_class'] ?? '') === 'low_value'): ?>
                                            <span class="fl-status fl-tone-neutral text-[11px]">ต่ำกว่าเกณฑ์</span>
                                        <?php endif; ?>
                                        <?php if ($inWarr): ?>
                                            <span class="fl-status <?php echo $wSoon ? 'fl-tone-warn' : 'fl-tone-ok'; ?> text-[11px]">
                                                <i class="fa-solid fa-shield-halved"></i> ประกันถึง <?php echo h(thaiDate($wExp, false)); ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($berInfo !== null && (float)$berInfo['ber_percent'] >= 50.0): ?>
                                            <span class="fl-status fl-tone-bad text-[11px]">
                                                <i class="fa-solid fa-triangle-exclamation"></i> BER <?php echo h($berInfo['ber_percent']); ?>%
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($actReps > 0):
                                            $repairLookupQ = !empty($a['asset_code']) ? $a['asset_code'] : $a['name'];
                                        ?>
                                            <a href="repair_list?<?php echo h(http_build_query(['q' => $repairLookupQ])); ?>" class="fl-status fl-tone-warn text-[11px]">
                                                <i class="fa-solid fa-screwdriver-wrench"></i> กำลังซ่อม <?php echo $actReps; ?>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="inline-flex font-mono px-2 py-1 rounded-md fl-bg-sunken fl-t-strong text-xs pm-num">
                                <?php echo h($a['asset_code'] ?? '-'); ?>
                            </span>
                        </td>
                        <td>
                            <?php if (!empty($a['department_name'])): ?>
                                <span class="fl-status fl-tone-info">
                                    <i class="fa-solid fa-sitemap text-[10px]"></i> <?php echo h($a['department_name']); ?>
                                </span>
                            <?php else: ?>
                                <span class="fl-status fl-tone-warn">ยังไม่ระบุแผนก</span>
                            <?php endif; ?>
                            <p class="text-xs fl-t-strong mt-1"><?php echo h($a['location'] ?? '-'); ?></p>
                            <p class="text-xs fl-t-sub"><?php echo h($a['responsible_person'] ?: '—'); ?></p>
                        </td>
                        <td class="pm-num-r text-xs">
                            <?php if ($a['price'] !== null && (float)$a['price'] > 0): ?>
                                <div class="font-semibold fl-t-strong"><?php echo number_format((float)$a['price'], 2); ?></div>
                                <div class="fl-t-sub">BV: <?php echo number_format((float)$a['current_book_value'], 2); ?></div>
                            <?php else: ?>
                                <span class="fl-t-sub">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="fl-status <?php echo h($stTone); ?>">
                                <i class="fa-solid <?php echo h($sm['icon']); ?> text-[10px]"></i> <?php echo h($sm['label']); ?>
                            </span>
                            <?php if (isset($loanBadgeMap[$loanKey])): ?>
                                <div class="mt-1">
                                    <span class="fl-status <?php echo h($loanBadgeMap[$loanKey]['tone']); ?> text-[11px]">
                                        <i class="fa-solid fa-hand-holding-medical"></i> <?php echo h($loanBadgeMap[$loanKey]['label']); ?>
                                    </span>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="text-right">
                            <div class="inline-flex justify-end gap-1.5">
                                <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $aid)); ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="สมุดพกครุภัณฑ์ 360 องศา">
                                    <i class="fa-solid fa-book-medical text-xs"></i>
                                </a>
                                <?php if ($canAssetManage): ?>
                                <a href="asset_form?action=edit&id=<?php echo $aid; ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="แก้ไขข้อมูลครุภัณฑ์">
                                    <i class="fa-solid fa-pen text-xs"></i>
                                </a>
                                <?php endif; ?>
                                <a href="asset_qr?id=<?php echo $aid; ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm" title="พิมพ์สติกเกอร์ QR Code">
                                    <i class="fa-solid fa-qrcode text-xs"></i>
                                </a>
                                <?php if ($a['status'] !== 'จำหน่าย' && can('repair.repair.create')): ?>
                                <a href="repair?asset_id=<?php echo $aid; ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="แจ้งซ่อมครุภัณฑ์">
                                    <i class="fa-solid fa-screwdriver-wrench text-xs"></i>
                                </a>
                                <?php endif; ?>
                                <?php if ($canAssetManage && $a['status'] !== 'จำหน่าย'): ?>
                                <button type="button" class="delete-btn cc-btn cc-btn-danger cc-btn-sm"
                                        title="ลบครุภัณฑ์"
                                        data-asset-id="<?php echo $aid; ?>"
                                        data-asset-name="<?php echo h($a['name']); ?>"
                                        data-asset-code="<?php echo h($a['asset_code'] ?? '-'); ?>">
                                    <i class="fa-solid fa-trash text-xs"></i>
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
                <i class="fa-regular fa-folder-open"></i>
                <b>ไม่พบข้อมูลครุภัณฑ์</b>
            </div>
        </div>
        <?php else: foreach ($assets as $a):
            $aid     = (int)$a['id'];
            $cm      = assetCategoryMeta($a['category']);
            $sm      = assetStatusMeta($a['status']);
            $stTone  = $assetToneMap[$a['status']] ?? 'fl-tone-neutral';
            $loanKey = (string)($a['loan_status'] ?? 'none');
        ?>
        <div class="fl-box">
            <div class="fl-box-body space-y-2.5">
                <div class="flex items-start gap-3">
                    <input type="checkbox" class="ast-row-cb mt-1" value="<?php echo $aid; ?>">
                    <div class="flex-1 min-w-0">
                        <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $aid)); ?>" class="text-sm font-semibold fl-t-strong block truncate"><?php echo h($a['name']); ?></a>
                        <p class="text-xs fl-t-sub font-mono pm-num"><?php echo h($a['asset_code'] ?? '-'); ?></p>
                    </div>
                    <span class="fl-status <?php echo h($stTone); ?>">
                        <i class="fa-solid <?php echo h($sm['icon']); ?> text-[10px]"></i> <?php echo h($sm['label']); ?>
                    </span>
                </div>
                <div class="text-xs fl-t-sub space-y-1">
                    <div><i class="fa-solid fa-sitemap w-4"></i> <?php echo h($a['department_name'] ?? 'ยังไม่ระบุแผนก'); ?> · <?php echo h($a['location'] ?? '-'); ?></div>
                    <div><i class="fa-regular fa-user w-4"></i> <?php echo h($a['responsible_person'] ?: '—'); ?></div>
                    <?php if (isset($loanBadgeMap[$loanKey])): ?>
                        <span class="fl-status <?php echo h($loanBadgeMap[$loanKey]['tone']); ?>"><?php echo h($loanBadgeMap[$loanKey]['label']); ?></span>
                    <?php endif; ?>
                </div>
                <div class="flex flex-wrap gap-1.5 pt-1">
                    <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $aid)); ?>" class="flex-1 asset-mob-btn cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-book-medical text-xs"></i> สมุดพก
                    </a>
                    <?php if ($canAssetManage): ?>
                    <a href="asset_form?action=edit&id=<?php echo $aid; ?>" class="flex-1 asset-mob-btn cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-pen text-xs"></i> แก้ไข
                    </a>
                    <?php endif; ?>
                    <a href="asset_qr?id=<?php echo $aid; ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-qrcode text-xs"></i> QR
                    </a>
                </div>
            </div>
        </div>
        <?php endforeach; endif; ?>
    </div>

    <!-- Sticky Batch Action Bar -->
    <div id="astBatchBar" class="ast-batch-bar p-3.5 hidden flex flex-wrap items-center justify-between gap-3 no-print">
        <div class="flex items-center gap-2 text-sm font-bold fl-t-strong">
            <span class="fl-tile fl-tone-brand" style="width:32px;height:32px;font-size:13px;"><i class="fa-solid fa-check-double"></i></span>
            <span>เลือกไว้ <span id="astBatchCount" class="pm-num fl-t-brand">0</span> รายการ</span>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" id="astBatchQrBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                <i class="fa-solid fa-qrcode"></i> พิมพ์สติกเกอร์ QR ที่เลือก
            </button>
            <?php if ($canAssetManage): ?>
            <button type="button" id="astBatchTransferBtn" class="cc-btn cc-btn-primary cc-btn-sm">
                <i class="fa-solid fa-people-carry-box"></i> โอนย้ายแผนกที่เลือก (อค.)
            </button>
            <?php endif; ?>
            <button type="button" id="astBatchClearBtn" class="cc-btn cc-btn-ghost cc-btn-sm">ยกเลิกการเลือก</button>
        </div>
    </div>

    <?php if ($total_pages > 1): ?>
    <div class="flex items-center justify-between gap-3 flex-wrap">
        <p class="text-xs fl-t-sub pm-num">
            หน้า <?php echo $page; ?> จาก <?php echo $total_pages; ?>
            <span class="mx-1">·</span>
            แสดง <?php echo number_format(count($assets)); ?> จาก <?php echo number_format($total); ?> รายการ
        </p>
        <div class="inline-flex flex-wrap items-center gap-1">
            <?php $pageLink = fn(int $p): string => $buildFilterUrl(['page' => $p > 1 ? $p : '']); ?>
            <a href="<?php echo $page > 1 ? h($pageLink($page - 1)) : '#'; ?>"
               class="cc-btn cc-btn-ghost cc-btn-sm <?php echo $page > 1 ? '' : 'opacity-40 pointer-events-none'; ?>" aria-label="หน้าก่อนหน้า">
                <i class="fa-solid fa-chevron-left text-xs"></i>
            </a>
            <?php
            $startP = max(1, $page - 2);
            $endP   = min($total_pages, $page + 2);
            if ($startP > 1) {
                echo '<a href="' . h($pageLink(1)) . '" class="cc-btn cc-btn-ghost cc-btn-sm pm-num">1</a>';
                if ($startP > 2) { echo '<span class="px-1 fl-t-sub">...</span>'; }
            }
            for ($p = $startP; $p <= $endP; $p++):
                $active = ($p === $page);
            ?>
            <a href="<?php echo h($pageLink($p)); ?>"
               class="cc-btn cc-btn-sm pm-num <?php echo $active ? 'cc-btn-primary' : 'cc-btn-ghost'; ?>"><?php echo $p; ?></a>
            <?php endfor; ?>
            <?php if ($endP < $total_pages) {
                if ($endP < $total_pages - 1) { echo '<span class="px-1 fl-t-sub">...</span>'; }
                echo '<a href="' . h($pageLink($total_pages)) . '" class="cc-btn cc-btn-ghost cc-btn-sm pm-num">' . $total_pages . '</a>';
            } ?>
            <a href="<?php echo $page < $total_pages ? h($pageLink($page + 1)) : '#'; ?>"
               class="cc-btn cc-btn-ghost cc-btn-sm <?php echo $page < $total_pages ? '' : 'opacity-40 pointer-events-none'; ?>" aria-label="หน้าถัดไป">
                <i class="fa-solid fa-chevron-right text-xs"></i>
            </a>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var deleteBtns = document.querySelectorAll('.delete-btn');
    var form = document.getElementById('delete-form');
    var idInput = document.getElementById('delete-form-id');
    if (form && idInput) {
        deleteBtns.forEach(function (btn) {
            btn.addEventListener('click', async function (e) {
                e.preventDefault();
                var id = btn.getAttribute('data-asset-id');
                var name = btn.getAttribute('data-asset-name') || '';
                var code = btn.getAttribute('data-asset-code') || '-';
                var ok = await window.pmConfirm(
                    'คุณแน่ใจว่าต้องการลบครุภัณฑ์ "' + name + '" (เลขครุภัณฑ์: ' + code + ')?',
                    { title: 'ยืนยันการลบ', confirmText: 'ลบข้อมูล', cancelText: 'ยกเลิก', danger: true }
                );
                if (ok) {
                    idInput.value = id;
                    form.submit();
                }
            });
        });
    }

    var checkAll = document.getElementById('astCheckAllPage');
    var batchBar = document.getElementById('astBatchBar');
    var batchCnt = document.getElementById('astBatchCount');
    var qrBtn    = document.getElementById('astBatchQrBtn');
    var trnBtn   = document.getElementById('astBatchTransferBtn');
    var clrBtn   = document.getElementById('astBatchClearBtn');

    function selectedIds() {
        var set = {};
        document.querySelectorAll('.ast-row-cb:checked').forEach(function (cb) { set[cb.value] = true; });
        return Object.keys(set);
    }

    function syncBatchUi() {
        var ids = selectedIds();
        if (!batchBar || !batchCnt) { return; }
        batchCnt.textContent = String(ids.length);
        batchBar.classList.toggle('hidden', ids.length === 0);
    }

    document.querySelectorAll('.ast-row-cb').forEach(function (cb) {
        cb.addEventListener('change', function () {
            document.querySelectorAll('.ast-row-cb[value="' + cb.value + '"]').forEach(function (peer) {
                peer.checked = cb.checked;
            });
            syncBatchUi();
        });
    });

    if (checkAll) {
        checkAll.addEventListener('change', function () {
            document.querySelectorAll('.ast-row-cb').forEach(function (cb) { cb.checked = checkAll.checked; });
            syncBatchUi();
        });
    }

    if (clrBtn) {
        clrBtn.addEventListener('click', function () {
            if (checkAll) { checkAll.checked = false; }
            document.querySelectorAll('.ast-row-cb').forEach(function (cb) { cb.checked = false; });
            syncBatchUi();
        });
    }

    if (qrBtn) {
        qrBtn.addEventListener('click', function () {
            var ids = selectedIds();
            if (ids.length === 0) { return; }
            window.open('asset_qr?ids=' + encodeURIComponent(ids.join(',')), '_blank');
        });
    }

    if (trnBtn) {
        trnBtn.addEventListener('click', function () {
            var ids = selectedIds();
            if (ids.length === 0) { return; }
            window.location.href = '<?php echo h(publicUrl('pm/asset/transfer')); ?>?ids=' + encodeURIComponent(ids.join(','));
        });
    }
});
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
