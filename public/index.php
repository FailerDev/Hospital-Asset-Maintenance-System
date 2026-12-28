<?php
// =============================================================================
// public/index.php — หน้าหลักศูนย์บัญชาการโรงพยาบาล (Executive Bento Command Hub)
// รวมภาพรวมงานซ่อม ครุภัณฑ์ คลังวัสดุ จัดซื้อจัดจ้าง และสัญญาตามสิทธิ์ผู้ใช้จริง (RBAC)
// กฎเหล็ก: 0 Unicode Emojis / 0 Unicode Arrows — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Tokens
// =============================================================================
$pageTitle = 'หน้าหลัก';
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/init.php';
require_once __DIR__ . '/../src/modules/shared/dashboard_widgets.php';
require_once __DIR__ . '/../src/modules/shared/nav.php';

function homeEsc(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId            = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$dashboardPending  = dashboardPendingWidgets($userId);
$allModuleKpis     = dashboardModuleKpis($userId);

/** วน navTree() แบบ recursive เก็บเฉพาะโหนดที่เป็นลิงก์จริง (มี url) */
function homeFlattenPmLinks(array $nodes): array
{
    $out = [];
    foreach ($nodes as $node) {
        if ($node['url'] !== null) {
            $href = preg_replace('/\.php$/', '', (string)$node['url']);
            $out[] = ['label' => (string)$node['label_th'], 'icon' => (string)$node['icon'], 'href' => publicUrl($href)];
        }
        if (!empty($node['children'])) {
            $out = array_merge($out, homeFlattenPmLinks($node['children']));
        }
    }
    return $out;
}

$canRepMgrHome  = (function_exists('canManageRepairs') && canManageRepairs()) || can('repair.repair.manage');
$canRepCreate   = can('repair.repair.create');
$canRepOwn      = can('repair.repair.view_own') || $canRepCreate;
$canViewAdmin   = canManage();
$canViewUsers   = can('system.user.manage');
$canViewSettings= can('system.settings.manage');
$canAssetView   = can('asset.asset.view');
$canInvView     = can('inventory.material.view');
$canProcView    = can('procurement.plan.view');
$canContractMgr = can('contract.contract.manage');
$canDashReport  = can('report.dashboard.view');
$canScanUse     = can('core.scan.use');

$homeRepairLinks = [];
if ($canRepMgrHome) {
    $homeRepairLinks[] = ['label' => 'โต๊ะปฏิบัติการงานซ่อม', 'icon' => 'fa-solid fa-clipboard-list',        'href' => 'repair_list'];
}
if ($canRepCreate) {
    $homeRepairLinks[] = ['label' => 'แจ้งซ่อมด่วน',          'icon' => 'fa-solid fa-screwdriver-wrench',    'href' => 'repair'];
}
if ($canRepOwn) {
    $homeRepairLinks[] = ['label' => 'รายการแจ้งซ่อมของฉัน',  'icon' => 'fa-solid fa-list-check',            'href' => 'my_repairs'];
}
if ($canRepMgrHome) {
    $homeRepairLinks[] = ['label' => 'PM และสอบเทียบ HA',     'icon' => 'fa-solid fa-stethoscope',           'href' => 'pm_schedule'];
    $homeRepairLinks[] = ['label' => 'จุดติดตั้งและอาคาร QR', 'icon' => 'fa-solid fa-building-circle-check', 'href' => 'repair_locations'];
}
if (can('report.cost.view')) {
    $homeRepairLinks[] = ['label' => 'รายงานค่าใช้จ่าย (TCO)', 'icon' => 'fa-solid fa-coins',                 'href' => 'repair_cost_report'];
}

$homeQuickLinks = array_merge($homeRepairLinks, homeFlattenPmLinks(navTree($userId)));
if ($canViewAdmin) {
    if ($canViewUsers)    $homeQuickLinks[] = ['label' => 'จัดการผู้ใช้', 'icon' => 'fa-solid fa-users',   'href' => 'users'];
    if ($canViewSettings) $homeQuickLinks[] = ['label' => 'ตั้งค่าระบบ', 'icon' => 'fa-solid fa-sliders', 'href' => 'settings'];
}

// -----------------------------------------------------------------------------
// Live Hospital & Personal Operational Metrics (Strict RBAC Scoped)
// -----------------------------------------------------------------------------
$totalAssets = $workingAssets = $repairingAssets = $brokenAssets = $disposedAssets = 0;
$totalRepairs = $pendingRepairs = $inProgressRepairs = $completedRepairs = 0;
$matActiveCount = $matLowStockCount = $warehouseActiveCount = 0;
$procReqYearCount = $activeContractCount = $activeUsersCount = 0;
$myWaitingHandoverCount = 0;

try {
    if ($canAssetView) {
        $astRow = $pdo->query("
            SELECT COUNT(*) AS tot,
                   SUM(CASE WHEN status = 'ใช้งานได้' THEN 1 ELSE 0 END) AS work,
                   SUM(CASE WHEN status = 'ส่งซ่อม'   THEN 1 ELSE 0 END) AS rep,
                   SUM(CASE WHEN status = 'ชำรุด'     THEN 1 ELSE 0 END) AS brok,
                   SUM(CASE WHEN status = 'จำหน่าย'   THEN 1 ELSE 0 END) AS disp
            FROM assets WHERE deleted_at IS NULL
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $totalAssets     = (int)($astRow['tot'] ?? 0);
        $workingAssets   = (int)($astRow['work'] ?? 0);
        $repairingAssets = (int)($astRow['rep'] ?? 0);
        $brokenAssets    = (int)($astRow['brok'] ?? 0);
        $disposedAssets  = (int)($astRow['disp'] ?? 0);
    }

    if ($canRepMgrHome) {
        $repRow = $pdo->query("
            SELECT COUNT(*) AS tot,
                   SUM(CASE WHEN status = 'รอดำเนินการ' THEN 1 ELSE 0 END) AS pend,
                   SUM(CASE WHEN status IN ('รับงานแล้ว','กำลังซ่อม','รออะไหล่','ส่งต่อภายนอก','รอตรวจรับงาน') THEN 1 ELSE 0 END) AS prog,
                   SUM(CASE WHEN status = 'ซ่อมเสร็จ' THEN 1 ELSE 0 END) AS comp
            FROM repairs WHERE status != 'ยกเลิก'
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $totalRepairs      = (int)($repRow['tot'] ?? 0);
        $pendingRepairs    = (int)($repRow['pend'] ?? 0);
        $inProgressRepairs = (int)($repRow['prog'] ?? 0);
        $completedRepairs  = (int)($repRow['comp'] ?? 0);
    } elseif ($userId && $canRepOwn) {
        $repStmt = $pdo->prepare("
            SELECT COUNT(*) AS tot,
                   SUM(CASE WHEN status = 'รอดำเนินการ' THEN 1 ELSE 0 END) AS pend,
                   SUM(CASE WHEN status IN ('รับงานแล้ว','กำลังซ่อม','รออะไหล่','ส่งต่อภายนอก','รอตรวจรับงาน') THEN 1 ELSE 0 END) AS prog,
                   SUM(CASE WHEN status = 'ซ่อมเสร็จ' THEN 1 ELSE 0 END) AS comp
            FROM repairs WHERE user_id = ? AND status != 'ยกเลิก'
        ");
        $repStmt->execute([$userId]);
        $repRow = $repStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $totalRepairs      = (int)($repRow['tot'] ?? 0);
        $pendingRepairs    = (int)($repRow['pend'] ?? 0);
        $inProgressRepairs = (int)($repRow['prog'] ?? 0);
        $completedRepairs  = (int)($repRow['comp'] ?? 0);
    }

    if ($userId && $canRepOwn) {
        $whStmt = $pdo->prepare("SELECT COUNT(*) FROM repairs WHERE user_id = ? AND status = 'รอตรวจรับงาน'");
        $whStmt->execute([$userId]);
        $myWaitingHandoverCount = (int)$whStmt->fetchColumn();
    }

    if ($canInvView) {
        $mRow = $pdo->query("
            SELECT COUNT(*) AS tot,
                   SUM(CASE WHEN is_low_stock = 1 THEN 1 ELSE 0 END) AS low_cnt
            FROM materials WHERE deleted_at IS NULL AND is_active = 1
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $matActiveCount   = (int)($mRow['tot'] ?? 0);
        $matLowStockCount = (int)($mRow['low_cnt'] ?? 0);
        $warehouseActiveCount = (int)$pdo->query("SELECT COUNT(*) FROM warehouses WHERE is_active = 1")->fetchColumn();
    }

    if ($canProcView) {
        $fyId = function_exists('viewingFiscalYearId') ? viewingFiscalYearId() : 0;
        $pStmt = $pdo->prepare("SELECT COUNT(*) FROM procurement_requests WHERE fiscal_year_id = ?");
        $pStmt->execute([$fyId]);
        $procReqYearCount = (int)$pStmt->fetchColumn();
    }

    if ($canContractMgr) {
        $activeContractCount = (int)$pdo->query("SELECT COUNT(*) FROM contracts WHERE status = 'active'")->fetchColumn();
    }

    if ($canViewUsers) {
        $activeUsersCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn();
    }
} catch (Throwable $e) {
    error_log('Home index metrics error: ' . $e->getMessage());
}

// -----------------------------------------------------------------------------
// Chart Datasets: 1) 6-Month Repair Volume Trend, 2) Repair Status Breakdown
// -----------------------------------------------------------------------------
$thaiMonthsShort = [1 => 'ม.ค.', 2 => 'ก.พ.', 3 => 'มี.ค.', 4 => 'เม.ย.', 5 => 'พ.ค.', 6 => 'มิ.ย.', 7 => 'ก.ค.', 8 => 'ส.ค.', 9 => 'ก.ย.', 10 => 'ต.ค.', 11 => 'พ.ย.', 12 => 'ธ.ค.'];
$monthBuckets = [];
for ($i = 5; $i >= 0; $i--) {
    $ts = strtotime("first day of -{$i} months");
    $ym = date('Y-m', $ts);
    $mo = (int)date('n', $ts);
    $be2 = substr((string)((int)date('Y', $ts) + 543), -2);
    $monthBuckets[$ym] = [
        'ym'    => $ym,
        'label' => $thaiMonthsShort[$mo] . ' ' . $be2,
        'total' => 0,
        'done'  => 0,
        'open'  => 0,
    ];
}

$statusBuckets = [
    'รอดำเนินการ'  => ['short' => 'รอรับงาน', 'full' => 'รอดำเนินการ',  'count' => 0],
    'รับงานแล้ว'   => ['short' => 'รับงาน',   'full' => 'รับงานแล้ว',   'count' => 0],
    'กำลังซ่อม'    => ['short' => 'กำลังซ่อม', 'full' => 'กำลังซ่อม',    'count' => 0],
    'รออะไหล่'     => ['short' => 'รออะไหล่', 'full' => 'รออะไหล่',     'count' => 0],
    'ส่งต่อภายนอก' => ['short' => 'ส่งนอก',   'full' => 'ส่งต่อภายนอก', 'count' => 0],
    'รอตรวจรับงาน' => ['short' => 'รอรับคืน', 'full' => 'รอตรวจรับงาน', 'count' => 0],
    'ซ่อมเสร็จ'    => ['short' => 'ซ่อมเสร็จ', 'full' => 'ซ่อมเสร็จ',    'count' => 0],
];

$recentRepairsList = [];
try {
    $sixMonthsStart = date('Y-m-01 00:00:00', strtotime('first day of -5 months'));
    if ($canRepMgrHome) {
        $mStmt = $pdo->prepare("
            SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym,
                   COUNT(*) AS tot,
                   SUM(CASE WHEN status = 'ซ่อมเสร็จ' THEN 1 ELSE 0 END) AS done_cnt
            FROM repairs
            WHERE created_at >= ? AND status != 'ยกเลิก'
            GROUP BY ym
        ");
        $mStmt->execute([$sixMonthsStart]);
        foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
            $k = (string)$mr['ym'];
            if (isset($monthBuckets[$k])) {
                $monthBuckets[$k]['total'] = (int)$mr['tot'];
                $monthBuckets[$k]['done']  = (int)$mr['done_cnt'];
                $monthBuckets[$k]['open']  = max(0, (int)$mr['tot'] - (int)$mr['done_cnt']);
            }
        }

        foreach ($pdo->query("SELECT status, COUNT(*) AS cnt FROM repairs WHERE status != 'ยกเลิก' GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            $st = (string)$sr['status'];
            if (isset($statusBuckets[$st])) {
                $statusBuckets[$st]['count'] = (int)$sr['cnt'];
            }
        }

        $recentRepairsList = $pdo->query("
            SELECT r.id, r.doc_no, r.model, r.status, r.urgency, r.created_at,
                   COALESCE(d.name, r.department, 'ไม่ระบุแผนก') AS dept_name,
                   a.name AS asset_name
            FROM repairs r
            LEFT JOIN assets a ON a.id = r.asset_id
            LEFT JOIN departments d ON d.id = r.department_id
            ORDER BY r.created_at DESC, r.id DESC
            LIMIT 6
        ")->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($userId && $canRepOwn) {
        $mStmt = $pdo->prepare("
            SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym,
                   COUNT(*) AS tot,
                   SUM(CASE WHEN status = 'ซ่อมเสร็จ' THEN 1 ELSE 0 END) AS done_cnt
            FROM repairs
            WHERE user_id = ? AND created_at >= ? AND status != 'ยกเลิก'
            GROUP BY ym
        ");
        $mStmt->execute([$userId, $sixMonthsStart]);
        foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
            $k = (string)$mr['ym'];
            if (isset($monthBuckets[$k])) {
                $monthBuckets[$k]['total'] = (int)$mr['tot'];
                $monthBuckets[$k]['done']  = (int)$mr['done_cnt'];
                $monthBuckets[$k]['open']  = max(0, (int)$mr['tot'] - (int)$mr['done_cnt']);
            }
        }

        $sStmt = $pdo->prepare("SELECT status, COUNT(*) AS cnt FROM repairs WHERE user_id = ? AND status != 'ยกเลิก' GROUP BY status");
        $sStmt->execute([$userId]);
        foreach ($sStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            $st = (string)$sr['status'];
            if (isset($statusBuckets[$st])) {
                $statusBuckets[$st]['count'] = (int)$sr['cnt'];
            }
        }

        $rStmt = $pdo->prepare("
            SELECT r.id, r.doc_no, r.model, r.status, r.urgency, r.created_at,
                   COALESCE(d.name, r.department, 'ไม่ระบุแผนก') AS dept_name,
                   a.name AS asset_name
            FROM repairs r
            LEFT JOIN assets a ON a.id = r.asset_id
            LEFT JOIN departments d ON d.id = r.department_id
            WHERE r.user_id = ?
            ORDER BY r.created_at DESC, r.id DESC
            LIMIT 6
        ");
        $rStmt->execute([$userId]);
        $recentRepairsList = $rStmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    error_log('Home index chart data error: ' . $e->getMessage());
}

// -----------------------------------------------------------------------------
// Build Left-Column Unified Interactive Directory Rows (Pending / Modules / Recent)
// -----------------------------------------------------------------------------
$directoryRows = [];
$pendingTotalSum = 0;
foreach ($dashboardPending as $pw) {
    $pendingTotalSum += (int)$pw['count'];
}
if ($myWaitingHandoverCount > 0) {
    $pendingTotalSum += $myWaitingHandoverCount;
}

if ($myWaitingHandoverCount > 0) {
    $directoryRows[] = [
        'group'    => 'pending',
        'icon'     => 'fa-solid fa-clipboard-check',
        'title'    => 'งานซ่อมรอคุณตรวจรับเครื่องคืน',
        'sub'      => 'ยืนยันรับคืนและประเมินความพึงพอใจ',
        'bar_pct'  => 100,
        'bar_lbl'  => 'พร้อมรับคืน',
        'count'    => $myWaitingHandoverCount,
        'pill_txt' => 'รอตรวจรับ',
        'pill_cls' => 'is-soft',
        'href'     => 'my_repairs?status=' . urlencode('รอตรวจรับงาน'),
    ];
}

foreach ($dashboardPending as $pw) {
    $cnt = (int)$pw['count'];
    $pct = $pendingTotalSum > 0 ? (int)round(($cnt * 100) / max(1, $pendingTotalSum)) : 0;
    $directoryRows[] = [
        'group'    => 'pending',
        'icon'     => (string)$pw['icon'],
        'title'    => (string)$pw['label'],
        'sub'      => $cnt > 0 ? 'มีรายการรอพิจารณาอนุมัติ / ดำเนินการ' : 'ไม่มีงานค้างในคิวนี้',
        'bar_pct'  => $cnt > 0 ? max(8, $pct) : 4,
        'bar_lbl'  => $cnt > 0 ? ($pct . '% ของคิว') : 'ปกติ',
        'count'    => $cnt,
        'pill_txt' => $cnt > 0 ? 'รอดำเนินการ' : 'เคลียร์แล้ว',
        'pill_cls' => $cnt > 0 ? 'is-soft' : 'is-quiet',
        'href'     => (string)$pw['href'],
    ];
}

foreach ($allModuleKpis as $mk) {
    $val  = (int)$mk['value'];
    $warn = $mk['warn'] ?? null;
    $lbl  = (string)$mk['label'];
    $bPct = 80;
    $bTxt = 'พร้อมใช้';
    if ($lbl === 'ครุภัณฑ์ทั้งหมด' && $totalAssets > 0) {
        $actBase = max(1, $workingAssets + $repairingAssets + $brokenAssets);
        $bPct    = (int)round(($workingAssets * 100) / $actBase);
        $bTxt    = 'พร้อมใช้ ' . $bPct . '%';
    } elseif ($lbl === 'รายการวัสดุทั้งหมด' && $matActiveCount > 0) {
        $okMat = max(0, $matActiveCount - $matLowStockCount);
        $bPct  = (int)round(($okMat * 100) / max(1, $matActiveCount));
        $bTxt  = 'ปกติ ' . $bPct . '%';
    }
    $directoryRows[] = [
        'group'    => 'modules',
        'icon'     => (string)$mk['icon'],
        'title'    => $lbl,
        'sub'      => $warn !== null ? (string)$warn : 'ระบบพร้อมปฏิบัติงานตามปกติ',
        'bar_pct'  => max(6, min(100, $bPct)),
        'bar_lbl'  => $bTxt,
        'count'    => $val,
        'pill_txt' => $warn !== null ? 'ต้องติดตาม' : 'ปกติ',
        'pill_cls' => $warn !== null ? 'is-quiet' : 'is-soft',
        'href'     => (string)$mk['href'],
    ];
}

if ($canRepMgrHome || $canRepOwn) {
    $donePct = $totalRepairs > 0 ? (int)round(($completedRepairs * 100) / $totalRepairs) : 100;
    $directoryRows[] = [
        'group'    => 'modules',
        'icon'     => 'fa-solid fa-screwdriver-wrench',
        'title'    => $canRepMgrHome ? 'ระบบงานซ่อมบำรุงทั้งโรงพยาบาล' : 'ประวัติงานแจ้งซ่อมของฉัน',
        'sub'      => 'ค้างรับเรื่อง ' . number_format($pendingRepairs) . ' · กำลังดำเนินการ ' . number_format($inProgressRepairs),
        'bar_pct'  => max(6, min(100, $donePct)),
        'bar_lbl'  => 'ปิดงาน ' . $donePct . '%',
        'count'    => $totalRepairs,
        'pill_txt' => $pendingRepairs > 0 ? ('รอรับ ' . number_format($pendingRepairs)) : 'ตามเกณฑ์',
        'pill_cls' => $pendingRepairs > 0 ? 'is-quiet' : 'is-soft',
        'href'     => $canRepMgrHome ? 'repair_list' : 'my_repairs',
    ];
}

foreach ($recentRepairsList as $rr) {
    $docLbl = !empty($rr['doc_no']) ? (string)$rr['doc_no'] : ('#R' . str_pad((string)$rr['id'], 4, '0', STR_PAD_LEFT));
    $title  = trim((string)($rr['model'] ?: ($rr['asset_name'] ?? 'ใบงานซ่อม')));
    $st     = (string)($rr['status'] ?? 'รอดำเนินการ');
    $isDone = ($st === 'ซ่อมเสร็จ');
    $directoryRows[] = [
        'group'    => 'recent',
        'icon'     => 'fa-solid fa-wrench',
        'title'    => $title,
        'sub'      => $docLbl . ' · ' . (string)$rr['dept_name'] . ' · ' . thaiDate($rr['created_at'], false),
        'bar_pct'  => $isDone ? 100 : ($st === 'รอดำเนินการ' ? 20 : 60),
        'bar_lbl'  => (string)($rr['urgency'] ?? 'ปกติ'),
        'count'    => 1,
        'pill_txt' => $st,
        'pill_cls' => $isDone ? 'is-soft' : 'is-quiet',
        'href'     => $canRepMgrHome ? ('repair_list?' . http_build_query(['q' => !empty($rr['doc_no']) ? $rr['doc_no'] : $title])) : 'my_repairs',
    ];
}

$cntAll     = count($directoryRows);
$cntPending = count(array_filter($directoryRows, static fn($x) => $x['group'] === 'pending'));
$cntModules = count(array_filter($directoryRows, static fn($x) => $x['group'] === 'modules'));
$cntRecent  = count(array_filter($directoryRows, static fn($x) => $x['group'] === 'recent'));

// -----------------------------------------------------------------------------
// Top 4 Executive Bento KPI Cards (RBAC Adaptive)
// -----------------------------------------------------------------------------
$activeAssetBase = max(1, $workingAssets + $repairingAssets + $brokenAssets);
$assetReadyPct   = ($workingAssets + $repairingAssets + $brokenAssets) > 0
    ? (int)round(($workingAssets * 100) / $activeAssetBase)
    : 0;

if ($canViewAdmin || $canAssetView || $canInvView || $canProcView) {
    $firstPendingHref = !empty($dashboardPending) ? (string)$dashboardPending[0]['href'] : ($canRepMgrHome ? 'repair_list' : 'my_repairs');
    $topHeroKpis = [
        [
            'hero'  => true,
            'title' => 'งานรอดำเนินการข้ามระบบ',
            'value' => number_format($pendingTotalSum),
            'sub'   => $canRepMgrHome
                ? ('ซ่อมรอรับ ' . number_format($pendingRepairs) . ' · คิวอนุมัติ ' . number_format(max(0, $pendingTotalSum - $pendingRepairs)))
                : ('รอคุณตรวจสอบ ' . number_format($pendingTotalSum) . ' รายการ'),
            'href'  => $firstPendingHref,
        ],
        [
            'hero'  => false,
            'title' => $canAssetView ? 'ครุภัณฑ์ทั้งหมดในทะเบียน' : 'ใบงานซ่อมทั้งหมด',
            'value' => $canAssetView ? number_format($totalAssets) : number_format($totalRepairs),
            'sub'   => $canAssetView
                ? ('พร้อมใช้ ' . $assetReadyPct . '% (' . number_format($workingAssets) . ' เครื่อง)')
                : ('ซ่อมเสร็จ ' . number_format($completedRepairs) . ' งาน'),
            'href'  => $canAssetView ? 'asset_list' : ($canRepMgrHome ? 'repair_list' : 'my_repairs'),
        ],
        [
            'hero'  => false,
            'title' => $canInvView ? 'รายการวัสดุและคลังพัสดุ' : 'งานซ่อมกำลังดำเนินการ',
            'value' => $canInvView ? number_format($matActiveCount) : number_format($inProgressRepairs),
            'sub'   => $canInvView
                ? ($warehouseActiveCount . ' คลัง · ต่ำกว่าเกณฑ์ ' . number_format($matLowStockCount))
                : ('รอรับเรื่อง ' . number_format($pendingRepairs) . ' งาน'),
            'href'  => $canInvView ? publicUrl('pm/inventory/index') : ($canRepMgrHome ? 'repair_list' : 'my_repairs'),
        ],
        [
            'hero'  => false,
            'title' => ($canProcView || $canContractMgr) ? 'คำขอซื้อและสัญญาปีนี้' : ($canViewUsers ? 'บุคลากรในระบบ' : 'ซ่อมเสร็จสะสม'),
            'value' => ($canProcView || $canContractMgr)
                ? number_format($procReqYearCount + $activeContractCount)
                : ($canViewUsers ? number_format($activeUsersCount) : number_format($completedRepairs)),
            'sub'   => ($canProcView || $canContractMgr)
                ? ('ขอซื้อ ' . number_format($procReqYearCount) . ' · สัญญา ' . number_format($activeContractCount))
                : ($canViewUsers ? 'บัญชีที่เปิดใช้งานปกติ' : 'ปิดงานซ่อมเรียบร้อย'),
            'href'  => ($canProcView || $canContractMgr) ? publicUrl('pm/index') : ($canViewUsers ? 'users' : 'my_repairs'),
        ],
    ];
} else {
    $topHeroKpis = [
        [
            'hero'  => true,
            'title' => 'รายการแจ้งซ่อมของฉัน',
            'value' => number_format($totalRepairs),
            'sub'   => 'กำลังซ่อม ' . number_format($inProgressRepairs) . ' · เสร็จ ' . number_format($completedRepairs),
            'href'  => $canRepOwn ? 'my_repairs' : null,
        ],
        [
            'hero'  => false,
            'title' => 'รอช่างรับเรื่อง',
            'value' => number_format($pendingRepairs),
            'sub'   => 'สถานะรอดำเนินการ',
            'href'  => $canRepOwn ? ('my_repairs?status=' . urlencode('รอดำเนินการ')) : null,
        ],
        [
            'hero'  => false,
            'title' => 'รอตรวจรับเครื่องคืน',
            'value' => number_format($myWaitingHandoverCount),
            'sub'   => 'กดรับคืนและให้คะแนนบริการ',
            'href'  => $canRepOwn ? ('my_repairs?status=' . urlencode('รอตรวจรับงาน')) : null,
        ],
        [
            'hero'  => false,
            'title' => 'ซ่อมเสร็จสมบูรณ์',
            'value' => number_format($completedRepairs),
            'sub'   => 'ปิดใบงานเรียบร้อยแล้ว',
            'href'  => $canRepOwn ? ('my_repairs?status=' . urlencode('ซ่อมเสร็จ')) : null,
        ],
    ];
}

// -----------------------------------------------------------------------------
// Right-Bottom 2x2 Minimalist Quick-Actions Tiles (RBAC Filtered)
// -----------------------------------------------------------------------------
$featuredOps = [];
if ($canRepCreate) {
    $featuredOps[] = [
        'icon'  => 'fa-solid fa-screwdriver-wrench',
        'title' => 'เปิดใบแจ้งซ่อมด่วน',
        'sub'   => 'แจ้งซ่อมครุภัณฑ์ อาคาร หรือบริการ IT',
        'href'  => 'repair',
    ];
}
if ($canScanUse) {
    $featuredOps[] = [
        'icon'  => 'fa-solid fa-qrcode',
        'title' => 'ค้นหาและสแกน QR ครุภัณฑ์',
        'sub'   => 'ตรวจสอบประวัติและแจ้งซ่อมหน้างาน',
        'href'  => 'scan',
    ];
}
if ($canRepMgrHome) {
    $featuredOps[] = [
        'icon'  => 'fa-solid fa-clipboard-list',
        'title' => 'โต๊ะปฏิบัติการงานซ่อม & SLA',
        'sub'   => 'ค้างรับเรื่อง ' . number_format($pendingRepairs) . ' · กำลังซ่อม ' . number_format($inProgressRepairs),
        'href'  => 'repair_list',
    ];
} elseif ($canRepOwn) {
    $featuredOps[] = [
        'icon'  => 'fa-solid fa-list-check',
        'title' => 'ติดตามงานซ่อมของฉัน',
        'sub'   => 'ดูไทม์ไลน์และตรวจรับงานซ่อมคืน',
        'href'  => 'my_repairs',
    ];
}
if ($canInvView) {
    $featuredOps[] = [
        'icon'  => 'fa-solid fa-warehouse',
        'title' => 'ศูนย์คลังวัสดุหลายคลัง',
        'sub'   => number_format($warehouseActiveCount) . ' คลัง · ' . number_format($matActiveCount) . ' รายการวัสดุ',
        'href'  => publicUrl('pm/inventory/index'),
    ];
} elseif ($canAssetView) {
    $featuredOps[] = [
        'icon'  => 'fa-solid fa-boxes-stacked',
        'title' => 'ทะเบียนครุภัณฑ์โรงพยาบาล',
        'sub'   => number_format($totalAssets) . ' รายการ · พร้อมใช้ ' . $assetReadyPct . '%',
        'href'  => 'asset_list',
    ];
}
if (count($featuredOps) < 4 && $canDashReport) {
    $featuredOps[] = [
        'icon'  => 'fa-solid fa-chart-pie',
        'title' => 'Dashboard วิเคราะห์เชิงลึก',
        'sub'   => 'ความพร้อมครุภัณฑ์ SLA และสอบเทียบ HA',
        'href'  => 'dashboard',
    ];
}
if (count($featuredOps) < 4) {
    $featuredOps[] = [
        'icon'  => 'fa-solid fa-user-gear',
        'title' => 'ข้อมูลผู้ใช้งานและรหัสผ่าน',
        'sub'   => 'ตั้งค่าบัญชีและการยืนยันตัวตน 2FA',
        'href'  => 'profile',
    ];
}
$featuredOps = array_slice($featuredOps, 0, 4);

$chartModesJs = [
    'monthly' => [
        'caption' => ($canRepMgrHome ? 'ปริมาณใบแจ้งซ่อมทั้ง รพ. 6 เดือนล่าสุด' : 'ปริมาณใบแจ้งซ่อมของคุณ 6 เดือนล่าสุด')
            . ' · รวม ' . number_format(array_sum(array_column($monthBuckets, 'total'))) . ' งาน',
        'unit'    => 'งาน',
        'labels'  => array_values(array_map(static fn($m) => $m['label'], $monthBuckets)),
        'values'  => array_values(array_map(static fn($m) => (int)$m['total'], $monthBuckets)),
        'details' => array_values(array_map(static fn($m) => 'ซ่อมเสร็จ ' . number_format($m['done']) . ' · ค้าง/กำลังซ่อม ' . number_format($m['open']), $monthBuckets)),
        'hrefs'   => array_values(array_map(static fn($m) => $canRepMgrHome ? ('repair_list?scope=daterange&date_from=' . $m['ym'] . '-01') : 'my_repairs', $monthBuckets)),
    ],
    'status' => [
        'caption' => ($canRepMgrHome ? 'สัดส่วนใบงานซ่อมตามสถานะปัจจุบัน' : 'สัดส่วนใบงานซ่อมของคุณตามสถานะ')
            . ' · รวม ' . number_format(array_sum(array_column($statusBuckets, 'count'))) . ' งาน',
        'unit'    => 'งาน',
        'labels'  => array_values(array_map(static fn($s) => $s['short'], $statusBuckets)),
        'values'  => array_values(array_map(static fn($s) => (int)$s['count'], $statusBuckets)),
        'details' => array_values(array_map(static fn($s) => 'สถานะ: ' . $s['full'], $statusBuckets)),
        'hrefs'   => array_values(array_map(static fn($s) => ($canRepMgrHome ? 'repair_list' : 'my_repairs') . '?status=' . rawurlencode($s['full']), $statusBuckets)),
    ],
];
if ($canAssetView) {
    $chartModesJs['assets'] = [
        'caption' => 'สัดส่วนสถานะครุภัณฑ์ทั้งโรงพยาบาล · รวม ' . number_format($totalAssets) . ' รายการ',
        'unit'    => 'รายการ',
        'labels'  => ['ใช้งานได้', 'ส่งซ่อม', 'ชำรุด', 'จำหน่าย'],
        'values'  => [$workingAssets, $repairingAssets, $brokenAssets, $disposedAssets],
        'details' => [
            'ครุภัณฑ์พร้อมปฏิบัติงาน',
            'อยู่ระหว่างดำเนินการซ่อม',
            'ชำรุดรอซ่อมหรือพิจารณาจำหน่าย',
            'ตัดจำหน่ายออกจากทะเบียนใช้งาน',
        ],
        'hrefs'   => [
            'asset_list?status=' . rawurlencode('ใช้งานได้'),
            'asset_list?status=' . rawurlencode('ส่งซ่อม'),
            'asset_list?status=' . rawurlencode('ชำรุด'),
            'asset_list?status=' . rawurlencode('จำหน่าย'),
        ],
    ];
}

$homeSuccess = $_SESSION['success'] ?? null;
$homeError   = $_SESSION['error'] ?? null;
unset($_SESSION['success'], $_SESSION['error']);

$greetingWord = (int)date('H') < 12 ? 'สวัสดีตอนเช้า' : ((int)date('H') < 17 ? 'สวัสดีตอนบ่าย' : 'สวัสดีตอนเย็น');
$userFullname = trim((string)($_SESSION['fullname'] ?? 'ผู้ใช้งาน'));
$userPosition = trim((string)($_SESSION['position'] ?? ''));
$userDept     = trim((string)($_SESSION['department'] ?? ''));
$roleMetaParts = array_values(array_filter([$userPosition !== '-' ? $userPosition : '', $userDept !== '' && $userDept !== '-' ? ('แผนก' . $userDept) : '']));

include __DIR__ . '/../src/header.php';
?>

<style>
.home-exec-bento {
    --fl-accent: var(--from);
    --fl-accent-2: var(--to);
    --fl-surface: var(--surface);
    --fl-sunken: var(--sunken);
    --fl-border: var(--border);
    --fl-text: var(--ink-strong);
    --fl-text-body: var(--ink);
    --fl-text-sub: var(--ink-subtle);

    border-radius: 22px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    box-shadow: var(--shadow-card);
    overflow: hidden;
}

.home-ne-arrow {
    display: inline-block;
    transform: rotate(-45deg);
    font-size: 11px;
    transition: transform 0.18s ease;
}

.home-top-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 34px;
    padding: 0 13px;
    border-radius: 999px;
    border: 1px solid var(--border);
    background: var(--surface);
    color: var(--ink-strong);
    font-size: 12px;
    font-weight: 600;
    text-decoration: none;
    white-space: nowrap;
    transition: border-color 0.15s ease, background-color 0.15s ease;
}
.home-top-pill:hover {
    border-color: color-mix(in srgb, var(--from) 45%, var(--border));
    background: color-mix(in srgb, var(--sunken) 60%, var(--surface));
}
.home-top-pill.is-primary {
    border-color: transparent;
    background: linear-gradient(130deg, var(--from), var(--to));
    color: var(--on-grad, #FFFFFF);
    box-shadow: var(--brand-shadow);
}

/* 1) Top 4-Card Executive KPI Strip */
.home-kpi-strip {
    display: grid;
    grid-template-columns: 1fr;
    border-bottom: 1px solid var(--fl-border);
}
@media (min-width: 600px) {
    .home-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (min-width: 1120px) {
    .home-kpi-strip { grid-template-columns: repeat(4, minmax(0, 1fr)); }
}

.home-kpi-cell {
    position: relative;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 26px;
    min-height: 146px;
    padding: 22px 24px;
    background: var(--fl-surface);
    color: var(--fl-text);
    text-decoration: none;
    border-bottom: 1px solid var(--fl-border);
    transition: background-color 0.18s ease;
}
.home-kpi-cell:last-child { border-bottom: 0; }
@media (min-width: 600px) and (max-width: 1119px) {
    .home-kpi-cell:nth-child(odd) { border-right: 1px solid var(--fl-border); }
    .home-kpi-cell:nth-child(n+3) { border-bottom: 0; }
}
@media (min-width: 1120px) {
    .home-kpi-cell {
        border-bottom: 0;
        border-right: 1px solid var(--fl-border);
    }
    .home-kpi-cell:last-child { border-right: 0; }
}
a.home-kpi-cell:hover:not(.is-hero) {
    background: color-mix(in srgb, var(--fl-sunken) 46%, var(--fl-surface));
}
a.home-kpi-cell:hover .home-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}

.home-kpi-cell.is-hero {
    background:
        radial-gradient(125% 115% at 96% 100%, color-mix(in srgb, var(--fl-accent) 26%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 12%, transparent) 48%, transparent 80%),
        linear-gradient(145deg, var(--fl-surface) 14%, color-mix(in srgb, var(--t-brand) 78%, var(--fl-surface)) 100%);
}
.dark .home-kpi-cell.is-hero {
    background:
        radial-gradient(130% 120% at 96% 100%, color-mix(in srgb, var(--fl-accent) 46%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 22%, transparent) 50%, transparent 82%),
        linear-gradient(148deg, var(--fl-surface) 10%, color-mix(in srgb, var(--fl-accent) 25%, var(--fl-surface)) 100%);
}

.home-kpi-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.home-kpi-title {
    font-size: 13px;
    font-weight: 500;
    color: var(--fl-text-body);
}
.home-kpi-cell.is-hero .home-kpi-title {
    color: var(--fl-text);
    font-weight: 600;
}
.home-arrow-circle {
    width: 34px;
    height: 34px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    border: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 52%, var(--fl-surface));
    color: var(--fl-text);
    transition: background-color 0.16s ease, border-color 0.16s ease;
}
a.home-kpi-cell:hover .home-arrow-circle:not(.is-solid) {
    border-color: color-mix(in srgb, var(--fl-accent) 45%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-accent) 12%, var(--fl-surface));
}
.home-arrow-circle.is-solid {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
    box-shadow: 0 6px 16px -6px rgba(0, 0, 0, 0.28);
}

.home-kpi-metric {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 8px 10px;
}
.home-kpi-num {
    font-size: 42px;
    font-weight: 600;
    line-height: 1;
    letter-spacing: -0.035em;
    color: var(--fl-text);
}
.home-kpi-sub {
    font-size: 12px;
    font-weight: 500;
    color: var(--fl-text-sub);
    line-height: 1.3;
}
.home-kpi-cell.is-hero .home-kpi-sub {
    color: var(--fl-text-body);
}

/* 2) Lower 2-Column Executive Workspace */
.home-main-workspace {
    display: grid;
    grid-template-columns: 1fr;
}
@media (min-width: 1024px) {
    .home-main-workspace {
        grid-template-columns: repeat(12, minmax(0, 1fr));
    }
    .home-left-col {
        grid-column: span 6 / span 6;
        border-right: 1px solid var(--fl-border);
    }
    .home-right-col {
        grid-column: span 6 / span 6;
    }
}
@media (max-width: 1023px) {
    .home-left-col {
        border-bottom: 1px solid var(--fl-border);
    }
}

.home-panel-pad {
    padding: 22px 24px;
}
@media (max-width: 480px) {
    .home-kpi-cell,
    .home-panel-pad,
    .home-chart-surface,
    .home-ops-surface {
        padding-left: 16px !important;
        padding-right: 16px !important;
    }
}

.home-panel-hdr {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}
.home-panel-title {
    margin: 0;
    font-size: 17px;
    font-weight: 600;
    color: var(--fl-text);
    letter-spacing: -0.01em;
}

.home-pill-select,
.home-pill-link {
    height: 34px;
    border-radius: 999px;
    border: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 52%, var(--fl-surface));
    color: var(--fl-text);
    font-size: 12px;
    font-weight: 500;
    font-family: inherit;
    transition: border-color 0.15s ease, background-color 0.15s ease;
}
.home-pill-select {
    padding: 0 28px 0 13px;
    cursor: pointer;
    outline: none;
    max-width: 100%;
}
.home-pill-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0 13px;
    text-decoration: none;
    white-space: nowrap;
}
.home-pill-select:hover,
.home-pill-select:focus,
.home-pill-link:hover {
    border-color: color-mix(in srgb, var(--fl-accent) 48%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-accent) 10%, var(--fl-surface));
}

.home-filter-pills {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 7px;
    margin-top: 16px;
}
.home-filter-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    height: 34px;
    padding: 0 5px 0 13px;
    border-radius: 999px;
    border: 1px solid var(--fl-border);
    background: transparent;
    color: var(--fl-text-body);
    font-size: 12.5px;
    font-weight: 500;
    font-family: inherit;
    cursor: pointer;
    transition: all 0.16s ease;
    user-select: none;
}
.home-filter-pill:hover:not(.is-active) {
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-sunken) 60%, transparent);
    color: var(--fl-text);
}
.home-filter-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 24px;
    height: 24px;
    padding: 0 6px;
    border-radius: 999px;
    background: color-mix(in srgb, var(--fl-accent) 14%, var(--fl-sunken));
    color: var(--fl-text);
    font-size: 11px;
    font-weight: 700;
    line-height: 1;
}
.dark .home-filter-badge {
    background: var(--fl-text);
    color: var(--page);
}
.home-filter-pill.is-active {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
    font-weight: 600;
    box-shadow: 0 6px 16px -8px rgba(0, 0, 0, 0.32);
}
.home-filter-pill.is-active .home-filter-badge {
    background: var(--fl-surface);
    color: var(--fl-text);
}
.dark .home-filter-pill.is-active .home-filter-badge {
    background: var(--page);
    color: var(--fl-text);
}

/* Left Interactive Directory Table */
.home-dir-head {
    display: grid;
    grid-template-columns: minmax(0, 1.9fr) 94px 56px 96px;
    align-items: center;
    gap: 10px;
    padding: 16px 12px 10px;
    border-bottom: 1px solid color-mix(in srgb, var(--fl-border) 75%, transparent);
    font-size: 11.5px;
    font-weight: 500;
    color: var(--fl-text-sub);
}
.home-dir-rows {
    max-height: 452px;
    overflow-y: auto;
    padding-top: 4px;
}
.home-dir-row {
    display: grid;
    grid-template-columns: minmax(0, 1.9fr) 94px 56px 96px;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    margin: 2px 0;
    border-radius: 13px;
    border: 1px solid transparent;
    border-bottom-color: color-mix(in srgb, var(--fl-border) 52%, transparent);
    color: var(--fl-text);
    text-decoration: none;
    transition: background 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;
}
.home-dir-row:last-child { border-bottom-color: transparent; }
.home-dir-row:hover,
.home-dir-row.is-active {
    background: linear-gradient(90deg,
        color-mix(in srgb, var(--fl-accent) 7%, var(--fl-surface)) 0%,
        color-mix(in srgb, var(--fl-accent) 20%, var(--fl-surface)) 54%,
        color-mix(in srgb, var(--fl-accent) 11%, var(--fl-surface)) 100%);
    border-color: color-mix(in srgb, var(--fl-accent) 30%, transparent);
    box-shadow: 0 8px 20px -12px color-mix(in srgb, var(--fl-accent) 42%, transparent);
}
.dark .home-dir-row:hover,
.dark .home-dir-row.is-active {
    background: linear-gradient(90deg,
        color-mix(in srgb, var(--fl-accent) 10%, var(--fl-surface)) 0%,
        color-mix(in srgb, var(--fl-accent) 28%, var(--fl-surface)) 55%,
        color-mix(in srgb, var(--fl-accent) 16%, var(--fl-surface)) 100%);
    border-color: color-mix(in srgb, var(--fl-accent) 36%, transparent);
}
.home-dir-icon {
    width: 32px;
    height: 32px;
    border-radius: 9px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    font-size: 12px;
    background: color-mix(in srgb, var(--fl-accent) 11%, var(--fl-sunken));
    color: var(--heading, var(--fl-accent));
    border: 1px solid color-mix(in srgb, var(--fl-accent) 18%, transparent);
}
.home-slim-track {
    width: 36px;
    height: 4px;
    border-radius: 999px;
    background: color-mix(in srgb, var(--fl-border) 88%, transparent);
    overflow: hidden;
    flex-shrink: 0;
}
.home-slim-fill {
    display: block;
    height: 100%;
    border-radius: 999px;
    background: var(--fl-accent);
}
.home-state-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    height: 26px;
    padding: 0 10px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
}
.home-state-pill.is-soft {
    background: color-mix(in srgb, var(--fl-accent) 20%, var(--fl-surface));
    color: var(--fl-text);
    border: 1px solid color-mix(in srgb, var(--fl-accent) 34%, transparent);
}
.dark .home-state-pill.is-soft {
    background: color-mix(in srgb, var(--fl-accent) 34%, var(--fl-surface));
    color: var(--fl-text);
    border-color: color-mix(in srgb, var(--fl-accent) 48%, transparent);
}
.home-state-pill.is-quiet {
    background: color-mix(in srgb, var(--fl-sunken) 78%, var(--fl-surface));
    color: var(--fl-text-body);
    border: 1px solid var(--fl-border);
}

@media (max-width: 639px) {
    .home-dir-head,
    .home-dir-row {
        grid-template-columns: minmax(0, 1fr) 48px 86px;
        gap: 6px;
        padding-left: 8px;
        padding-right: 8px;
    }
    .home-col-ratio { display: none; }
}

/* Right Top Chart & Empty Overlay */
.home-chart-surface {
    padding: 22px 24px 18px;
    border-bottom: 1px solid var(--fl-border);
    background:
        radial-gradient(95% 92% at 68% 100%, color-mix(in srgb, var(--fl-accent) 22%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 10%, transparent) 54%, transparent 84%),
        linear-gradient(180deg, var(--fl-surface) 0%, color-mix(in srgb, var(--t-brand) 52%, var(--fl-surface)) 100%);
}
.dark .home-chart-surface {
    background:
        radial-gradient(96% 94% at 68% 100%, color-mix(in srgb, var(--fl-accent) 40%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 18%, transparent) 55%, transparent 85%),
        linear-gradient(180deg, var(--fl-surface) 0%, color-mix(in srgb, var(--fl-accent) 19%, var(--fl-surface)) 100%);
}
.home-chart-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    height: 264px;
    padding: 20px;
    border-radius: 16px;
    border: 1px dashed color-mix(in srgb, var(--fl-accent) 32%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-sunken) 38%, var(--fl-surface));
}

/* Right Bottom 2x2 Quick Actions */
.home-ops-surface {
    padding: 20px 24px 22px;
    background: var(--fl-surface);
}
.home-ops-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 4px 24px;
    margin-top: 12px;
}
@media (min-width: 600px) {
    .home-ops-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
.home-ops-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 6px;
    border-bottom: 1px solid color-mix(in srgb, var(--fl-border) 68%, transparent);
    color: var(--fl-text);
    text-decoration: none;
    border-radius: 10px 10px 0 0;
    transition: background-color 0.15s ease;
    min-width: 0;
}
.home-ops-item:hover {
    background: color-mix(in srgb, var(--fl-sunken) 48%, transparent);
}
.home-ops-item:hover .home-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}
.home-ops-avatar {
    width: 38px;
    height: 38px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    background: color-mix(in srgb, var(--fl-accent) 13%, var(--fl-sunken));
    border: 1px solid color-mix(in srgb, var(--fl-accent) 22%, var(--fl-border));
    color: var(--heading, var(--fl-accent));
    font-size: 13px;
}

/* Secondary All-Modules Quick Strip */
.home-all-links-card {
    border-radius: 18px;
    border: 1px solid var(--border);
    background: var(--surface);
    box-shadow: var(--shadow-card);
    overflow: hidden;
}
.home-all-links-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
    padding: 14px 18px 18px;
}
@media (min-width: 640px) {
    .home-all-links-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (min-width: 1024px) {
    .home-all-links-grid { grid-template-columns: repeat(5, minmax(0, 1fr)); }
}
.home-menu-tile {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 9px 12px;
    border-radius: 12px;
    border: 1px solid var(--border);
    background: color-mix(in srgb, var(--sunken) 30%, var(--surface));
    color: var(--ink-strong);
    font-size: 12.5px;
    font-weight: 600;
    text-decoration: none;
    min-width: 0;
    transition: border-color 0.15s ease, background-color 0.15s ease, transform 0.15s ease;
}
.home-menu-tile:hover {
    border-color: color-mix(in srgb, var(--from) 45%, var(--border));
    background: color-mix(in srgb, var(--from) 8%, var(--surface));
    transform: translateY(-1px);
}
</style>

<div class="pm-th space-y-5 max-w-7xl mx-auto">
    <!-- Top Header: Breadcrumb + Personal Context + Timestamp & Quick Pills -->
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0">
            <?php echo renderBreadcrumb([
                ['label' => 'หน้าหลัก'],
                ['label' => $greetingWord . ' · ' . $userFullname],
            ]); ?>
            <?php if (!empty($roleMetaParts)): ?>
            <p class="text-xs fl-t-sub mt-0.5 truncate"><?php echo homeEsc(implode(' · ', $roleMetaParts)); ?></p>
            <?php endif; ?>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <span class="text-xs fl-t-sub pm-num">ข้อมูล ณ <?php echo homeEsc(thaiDate(date('Y-m-d H:i:s'), true)); ?></span>
            <?php if ($canScanUse): ?>
            <a href="scan" class="home-top-pill">
                <i class="fa-solid fa-qrcode text-xs" aria-hidden="true"></i>
                <span>ค้นหา QR</span>
            </a>
            <?php endif; ?>
            <?php if ($canDashReport): ?>
            <a href="dashboard" class="home-top-pill is-primary">
                <i class="fa-solid fa-chart-pie text-xs" aria-hidden="true"></i>
                <span>Dashboard เชิงลึก</span>
            </a>
            <?php elseif ($canRepCreate): ?>
            <a href="repair" class="home-top-pill is-primary">
                <i class="fa-solid fa-plus text-xs" aria-hidden="true"></i>
                <span>แจ้งซ่อมใหม่</span>
            </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($homeSuccess): ?>
        <?php echo renderFlash('ok', (string)$homeSuccess); ?>
    <?php endif; ?>
    <?php if ($homeError): ?>
        <?php echo renderFlash('bad', (string)$homeError); ?>
    <?php endif; ?>

    <?php if ($myWaitingHandoverCount > 0): ?>
    <div class="fl-flash fl-flash-info flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3" role="status">
        <div class="flex items-center gap-2.5 min-w-0">
            <i class="fa-solid fa-clipboard-check" aria-hidden="true"></i>
            <span>คุณมีงานซ่อมที่ช่างดำเนินการเสร็จแล้ว <strong class="pm-num"><?php echo number_format($myWaitingHandoverCount); ?></strong> รายการ รอตรวจรับเครื่องคืนและประเมินความพึงพอใจ</span>
        </div>
        <a href="my_repairs?status=<?php echo urlencode('รอตรวจรับงาน'); ?>" class="cc-btn cc-btn-primary cc-btn-sm whitespace-nowrap shrink-0">
            <i class="fa-solid fa-star text-xs" aria-hidden="true"></i> ตรวจรับงานซ่อม
        </a>
    </div>
    <?php endif; ?>

    <!-- Main Executive Bento Workspace -->
    <section class="home-exec-bento" aria-label="ศูนย์บัญชาการภาพรวมโรงพยาบาล">
        <!-- 1) Top 4-Card Executive KPI Bento Strip -->
        <div class="home-kpi-strip">
            <?php foreach ($topHeroKpis as $kpi):
                $kTag  = $kpi['href'] !== null ? 'a' : 'div';
                $kAttr = $kpi['href'] !== null ? (' href="' . homeEsc($kpi['href']) . '"') : '';
                $kCls  = 'home-kpi-cell' . ($kpi['hero'] ? ' is-hero' : '');
            ?>
            <<?php echo $kTag . $kAttr; ?> class="<?php echo $kCls; ?>">
                <div class="home-kpi-top">
                    <span class="home-kpi-title"><?php echo homeEsc($kpi['title']); ?></span>
                    <span class="home-arrow-circle<?php echo $kpi['hero'] ? ' is-solid' : ''; ?>" aria-hidden="true">
                        <i class="fa-solid fa-arrow-right home-ne-arrow"></i>
                    </span>
                </div>
                <div class="home-kpi-metric">
                    <strong class="home-kpi-num pm-num"><?php echo homeEsc($kpi['value']); ?></strong>
                    <span class="home-kpi-sub pm-num"><?php echo homeEsc($kpi['sub']); ?></span>
                </div>
            </<?php echo $kTag; ?>>
            <?php endforeach; ?>
        </div>

        <!-- 2) Main 2-Column Executive Workspace (Left 6 Cols / Right 6 Cols) -->
        <div class="home-main-workspace">
            <!-- Left Panel: Cross-Module Pending Queue, System Health & Recent Tickets -->
            <div class="home-left-col home-panel-pad">
                <div class="home-panel-hdr">
                    <h1 class="home-panel-title">ศูนย์ติดตามงานและระบบปฏิบัติการ</h1>
                    <?php if (can('core.index.view')): ?>
                    <a href="<?php echo homeEsc(publicUrl('pm/index')); ?>" class="home-pill-link">
                        <span>หน้าแรกพัสดุ</span>
                        <i class="fa-solid fa-arrow-right home-ne-arrow" aria-hidden="true"></i>
                    </a>
                    <?php endif; ?>
                </div>

                <div class="home-filter-pills" id="homeGroupPills" role="tablist" aria-label="กรองหมวดรายการหน้าหลัก">
                    <button type="button" class="home-filter-pill is-active" data-group="all" role="tab" aria-selected="true">
                        <span>ทั้งหมด</span>
                        <span class="home-filter-badge pm-num"><?php echo number_format($cntAll); ?></span>
                    </button>
                    <?php if ($cntPending > 0): ?>
                    <button type="button" class="home-filter-pill" data-group="pending" role="tab" aria-selected="false">
                        <span>ต้องดำเนินการ</span>
                        <span class="home-filter-badge pm-num"><?php echo number_format($cntPending); ?></span>
                    </button>
                    <?php endif; ?>
                    <?php if ($cntModules > 0): ?>
                    <button type="button" class="home-filter-pill" data-group="modules" role="tab" aria-selected="false">
                        <span>ภาพรวมโมดูล</span>
                        <span class="home-filter-badge pm-num"><?php echo number_format($cntModules); ?></span>
                    </button>
                    <?php endif; ?>
                    <?php if ($cntRecent > 0): ?>
                    <button type="button" class="home-filter-pill" data-group="recent" role="tab" aria-selected="false">
                        <span>งานซ่อมล่าสุด</span>
                        <span class="home-filter-badge pm-num"><?php echo number_format($cntRecent); ?></span>
                    </button>
                    <?php endif; ?>
                </div>

                <div class="home-dir-head">
                    <span>รายการ / โมดูล</span>
                    <span class="home-col-ratio">เกณฑ์ / สัดส่วน</span>
                    <span class="text-right">จำนวน</span>
                    <span class="text-right">สถานะ</span>
                </div>
                <div id="homeDirRows" class="home-dir-rows scroll-clean"></div>
            </div>

            <!-- Right Column: Single-Accent Vertical Column Chart + 2x2 Quick-Actions Grid -->
            <div class="home-right-col flex flex-col justify-between">
                <!-- Right Top: Single-Accent Vertical Bar Chart -->
                <div class="home-chart-surface">
                    <div class="home-panel-hdr mb-2">
                        <div class="min-w-0">
                            <h2 class="home-panel-title">ความเคลื่อนไหวและปริมาณงาน</h2>
                            <p class="text-xs fl-t-sub mt-0.5 pm-num truncate" id="homeChartCaption"></p>
                        </div>
                        <div>
                            <label for="homeChartMode" class="sr-only">เลือกชุดข้อมูลกราฟ</label>
                            <select id="homeChartMode" class="home-pill-select">
                                <option value="monthly">แจ้งซ่อม 6 เดือนล่าสุด</option>
                                <option value="status">แยกตามสถานะงานซ่อม</option>
                                <?php if ($canAssetView): ?>
                                <option value="assets">สัดส่วนสถานะครุภัณฑ์</option>
                                <?php endif; ?>
                            </select>
                        </div>
                    </div>

                    <div id="homeChartStage" style="position: relative; width: 100%; height: 264px;">
                        <canvas id="homeMainChart" aria-label="กราฟแท่งแสดงความเคลื่อนไหวของงานในระบบ" role="img"></canvas>
                    </div>
                    <div id="homeChartEmpty" class="home-chart-empty hidden" hidden>
                        <span class="home-ops-avatar mb-2" aria-hidden="true"><i class="fa-solid fa-chart-column"></i></span>
                        <p class="text-sm font-bold fl-t-strong">ยังไม่มีข้อมูลในมุมมองนี้</p>
                        <p class="text-xs fl-t-sub mt-1">เมื่อมีการแจ้งซ่อมหรือบันทึกข้อมูล กราฟจะแสดงแนวโน้มโดยอัตโนมัติ</p>
                        <?php if ($canRepCreate): ?>
                        <a href="repair" class="cc-btn cc-btn-primary cc-btn-sm mt-3">
                            <i class="fa-solid fa-plus text-xs" aria-hidden="true"></i> เปิดใบแจ้งซ่อมใหม่
                        </a>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Right Bottom: 2x2 Minimalist Quick-Actions Grid -->
                <div class="home-ops-surface">
                    <div class="home-panel-hdr">
                        <h2 class="home-panel-title">ทางลัดปฏิบัติการด่วน</h2>
                        <?php if ($canDashReport): ?>
                        <a href="dashboard" class="home-pill-link">
                            <span>รายงาน SLA &amp; HA</span>
                            <i class="fa-solid fa-arrow-right home-ne-arrow" aria-hidden="true"></i>
                        </a>
                        <?php endif; ?>
                    </div>

                    <div class="home-ops-grid">
                        <?php foreach ($featuredOps as $op): ?>
                        <a href="<?php echo homeEsc($op['href']); ?>" class="home-ops-item">
                            <span class="home-ops-avatar" aria-hidden="true">
                                <i class="<?php echo homeEsc($op['icon']); ?>"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <p class="text-xs font-semibold fl-t-strong truncate"><?php echo homeEsc($op['title']); ?></p>
                                <p class="text-xs fl-t-sub truncate pm-num mt-0.5"><?php echo homeEsc($op['sub']); ?></p>
                            </div>
                            <i class="fa-solid fa-arrow-right home-ne-arrow fl-t-sub shrink-0" aria-hidden="true"></i>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- All Permitted System Menus (Compact Directory) -->
    <?php if (!empty($homeQuickLinks)): ?>
    <section class="home-all-links-card" aria-label="เมนูระบบงานที่ได้รับสิทธิ์ทั้งหมด">
        <div class="flex items-center justify-between gap-2 px-5 pt-4 pb-1">
            <h2 class="text-sm font-bold fl-t-strong flex items-center gap-2" style="margin:0;">
                <i class="fa-solid fa-compass fl-t-brand text-xs" aria-hidden="true"></i>
                <span>เมนูระบบงานตามสิทธิ์ของคุณ (<?php echo count($homeQuickLinks); ?> เมนู)</span>
            </h2>
            <span class="text-xs fl-t-sub hidden sm:inline">คลิกเพื่อเข้าสู่หน้าปฏิบัติงานทันที</span>
        </div>
        <div class="home-all-links-grid">
            <?php foreach ($homeQuickLinks as $ql): ?>
            <a href="<?php echo homeEsc($ql['href']); ?>" class="home-menu-tile">
                <span class="flex items-center gap-2 min-w-0">
                    <i class="<?php echo homeEsc($ql['icon']); ?> fl-t-brand text-xs shrink-0" aria-hidden="true"></i>
                    <span class="truncate"><?php echo homeEsc($ql['label']); ?></span>
                </span>
                <i class="fa-solid fa-arrow-right home-ne-arrow fl-t-sub shrink-0" aria-hidden="true"></i>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
</div>

<script src="assets/js/chart.umd.min.js?v=<?php echo file_exists(__DIR__ . '/assets/js/chart.umd.min.js') ? filemtime(__DIR__ . '/assets/js/chart.umd.min.js') : '1'; ?>"></script>
<script>
(function() {
    var dirRows    = <?php echo json_encode($directoryRows, JSON_UNESCAPED_UNICODE); ?>;
    var chartModes = <?php echo json_encode($chartModesJs, JSON_UNESCAPED_UNICODE); ?>;

    var activeGroup   = 'all';
    var activeModeKey = 'monthly';
    var activeBarIdx  = 0;
    var mainChart     = null;

    function escHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function setHidden(el, hide) {
        if (!el) return;
        el.hidden = !!hide;
        el.classList.toggle('hidden', !!hide);
    }

    function parseRgbTuple(colorStr) {
        var s = String(colorStr || '').trim();
        var h6 = s.match(/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i);
        if (h6) return [parseInt(h6[1], 16), parseInt(h6[2], 16), parseInt(h6[3], 16)];
        var h3 = s.match(/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i);
        if (h3) return [parseInt(h3[1] + h3[1], 16), parseInt(h3[2] + h3[2], 16), parseInt(h3[3] + h3[3], 16)];
        var rm = s.match(/rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)/i);
        if (rm) return [parseInt(rm[1], 10), parseInt(rm[2], 10), parseInt(rm[3], 10)];
        return [20, 98, 107];
    }

    function toRgba(rgb, alpha) {
        return 'rgba(' + rgb[0] + ', ' + rgb[1] + ', ' + rgb[2] + ', ' + alpha + ')';
    }

    function readThemeTokens() {
        var isDark = document.documentElement.classList.contains('dark');
        var cs = getComputedStyle(document.documentElement);
        var accent  = (cs.getPropertyValue('--from')       || (isDark ? '#7EC4C8' : '#14626B')).trim();
        var accent2 = (cs.getPropertyValue('--to')         || (isDark ? '#88BBAE' : '#2B6E63')).trim();
        var strong  = (cs.getPropertyValue('--ink-strong') || (isDark ? '#F2FAFA' : '#08292E')).trim();
        var subtle  = (cs.getPropertyValue('--ink-subtle') || (isDark ? '#82A7AB' : '#5D7B82')).trim();
        var border  = (cs.getPropertyValue('--border')     || (isDark ? '#21464F' : '#D5E6E8')).trim();
        return {
            isDark:     isDark,
            accent:     accent,
            accentRgb:  parseRgbTuple(accent),
            accent2Rgb: parseRgbTuple(accent2),
            borderRgb:  parseRgbTuple(border),
            inkStrong:  strong,
            inkSubtle:  subtle
        };
    }

    function renderDirectoryRows() {
        var wrap = document.getElementById('homeDirRows');
        if (!wrap) return;
        var list = dirRows.filter(function(r) {
            return activeGroup === 'all' || r.group === activeGroup;
        });

        if (!list.length) {
            wrap.innerHTML = '<div class="py-10 text-center text-xs fl-t-sub">ไม่มีรายการในหมวดนี้</div>';
            return;
        }

        wrap.innerHTML = list.map(function(r, idx) {
            var pct = Math.max(4, Math.min(100, Number(r.bar_pct || 0)));
            return '<a href="' + escHtml(r.href) + '" class="home-dir-row' + (idx === 0 ? ' is-active' : '') + '">'
                + '<div class="flex items-center gap-2.5 min-w-0">'
                +   '<span class="home-dir-icon" aria-hidden="true"><i class="' + escHtml(r.icon) + '"></i></span>'
                +   '<div class="min-w-0">'
                +     '<div class="text-xs font-semibold fl-t-strong truncate" title="' + escHtml(r.title) + '">' + escHtml(r.title) + '</div>'
                +     '<div class="text-[11px] fl-t-sub truncate">' + escHtml(r.sub) + '</div>'
                +   '</div>'
                + '</div>'
                + '<div class="home-col-ratio flex items-center gap-2 pm-num">'
                +   '<span class="home-slim-track" aria-hidden="true"><span class="home-slim-fill" style="width:' + pct + '%"></span></span>'
                +   '<span class="text-[11px] fl-t-sub truncate">' + escHtml(r.bar_lbl) + '</span>'
                + '</div>'
                + '<div class="text-right text-xs font-bold fl-t-strong pm-num">' + Number(r.count || 0).toLocaleString() + '</div>'
                + '<div class="text-right"><span class="home-state-pill ' + escHtml(r.pill_cls) + '">' + escHtml(r.pill_txt) + '</span></div>'
                + '</a>';
        }).join('');

        wrap.querySelectorAll('.home-dir-row').forEach(function(row) {
            row.addEventListener('mouseenter', function() {
                wrap.querySelectorAll('.home-dir-row').forEach(function(peer) {
                    peer.classList.toggle('is-active', peer === row);
                });
            });
        });
    }

    function pickPeakIndex(vals) {
        var bestIdx = 0;
        var bestVal = -1;
        for (var i = 0; i < vals.length; i++) {
            var v = Number(vals[i] || 0);
            if (v >= bestVal) {
                bestVal = v;
                bestIdx = i;
            }
        }
        return bestIdx;
    }

    var floatingCalloutPlugin = {
        id: 'homeFloatingCallout',
        afterDatasetsDraw: function(chart) {
            var mode = chartModes[activeModeKey];
            if (!mode || !mode.values || !mode.values.length) return;
            var meta = chart.getDatasetMeta(0);
            if (!meta || !meta.data || !meta.data[activeBarIdx]) return;

            var bar = meta.data[activeBarIdx];
            var val = Number(mode.values[activeBarIdx] || 0);
            var text = val.toLocaleString() + ' ' + mode.unit;

            var tk   = readThemeTokens();
            var ctx  = chart.ctx;
            var area = chart.chartArea;
            ctx.save();

            ctx.font = '600 11.5px "IBM Plex Sans Thai", "Inter", system-ui, sans-serif';
            var textW = ctx.measureText(text).width;
            var pillW = Math.ceil(textW + 24);
            var pillH = 26;
            var rad   = 13;
            var triH  = 5;

            var tipX       = bar.x;
            var pillBottom = Math.max(area.top + pillH + 2, bar.y - 9);
            var pillTop    = pillBottom - pillH;
            var halfW      = pillW / 2;
            var centerX    = Math.max(area.left + halfW + 2, Math.min(area.right - halfW - 2, tipX));
            var leftX      = centerX - halfW;

            ctx.shadowColor   = tk.isDark ? 'rgba(0, 0, 0, 0.36)' : 'rgba(8, 41, 46, 0.22)';
            ctx.shadowBlur    = 12;
            ctx.shadowOffsetY = 4;
            ctx.fillStyle     = tk.isDark ? '#FFFFFF' : tk.inkStrong;

            ctx.beginPath();
            ctx.moveTo(leftX + rad, pillTop);
            ctx.lineTo(leftX + pillW - rad, pillTop);
            ctx.quadraticCurveTo(leftX + pillW, pillTop, leftX + pillW, pillTop + rad);
            ctx.lineTo(leftX + pillW, pillBottom - rad);
            ctx.quadraticCurveTo(leftX + pillW, pillBottom, leftX + pillW - rad, pillBottom);

            var triCenter = Math.max(leftX + rad + 5, Math.min(leftX + pillW - rad - 5, tipX));
            ctx.lineTo(triCenter + 5, pillBottom);
            ctx.lineTo(tipX, pillBottom + triH);
            ctx.lineTo(triCenter - 5, pillBottom);

            ctx.lineTo(leftX + rad, pillBottom);
            ctx.quadraticCurveTo(leftX, pillBottom, leftX, pillBottom - rad);
            ctx.lineTo(leftX, pillTop + rad);
            ctx.quadraticCurveTo(leftX, pillTop, leftX + rad, pillTop);
            ctx.closePath();
            ctx.fill();

            ctx.shadowColor   = 'transparent';
            ctx.shadowBlur    = 0;
            ctx.shadowOffsetY = 0;
            ctx.fillStyle     = tk.isDark ? '#071417' : '#FFFFFF';
            ctx.textAlign     = 'center';
            ctx.textBaseline  = 'middle';
            ctx.fillText(text, centerX, pillTop + (pillH / 2) + 0.5);
            ctx.restore();
        }
    };

    function makeBarFill(context) {
        var chart = context.chart;
        var area  = chart.chartArea;
        var tk    = readThemeTokens();
        var isAct = (context.dataIndex === activeBarIdx);
        if (!area) {
            return isAct ? (tk.isDark ? '#FFFFFF' : tk.accent) : toRgba(tk.accentRgb, 0.38);
        }
        var grad = chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
        if (isAct) {
            if (tk.isDark) {
                grad.addColorStop(0, '#FFFFFF');
                grad.addColorStop(1, 'rgba(255, 255, 255, 0.90)');
            } else {
                grad.addColorStop(0, tk.accent);
                grad.addColorStop(1, toRgba(tk.accent2Rgb, 0.88));
            }
            return grad;
        }
        grad.addColorStop(0, toRgba(tk.accentRgb, tk.isDark ? 0.54 : 0.42));
        grad.addColorStop(1, toRgba(tk.accentRgb, tk.isDark ? 0.16 : 0.13));
        return grad;
    }

    function buildOrUpdateChart(resetPeak) {
        var mode = chartModes[activeModeKey] || chartModes.monthly;
        var cap  = document.getElementById('homeChartCaption');
        if (cap && mode) cap.textContent = mode.caption;

        var stageEl = document.getElementById('homeChartStage');
        var emptyEl = document.getElementById('homeChartEmpty');
        var canvas  = document.getElementById('homeMainChart');
        if (!mode || !canvas || typeof Chart === 'undefined') return;

        var sum = mode.values.reduce(function(s, v) { return s + Number(v || 0); }, 0);
        if (sum <= 0) {
            setHidden(stageEl, true);
            setHidden(emptyEl, false);
            return;
        }

        setHidden(emptyEl, true);
        setHidden(stageEl, false);

        if (resetPeak) {
            activeBarIdx = pickPeakIndex(mode.values);
        }
        var tk = readThemeTokens();

        if (mainChart) {
            mainChart.data.labels = mode.labels;
            mainChart.data.datasets[0].data = mode.values;
            mainChart.data.datasets[0].backgroundColor = makeBarFill;
            mainChart.options.scales.x.ticks.color = tk.inkSubtle;
            mainChart.options.scales.y.ticks.color = tk.inkSubtle;
            mainChart.options.scales.y.grid.color  = toRgba(tk.borderRgb, tk.isDark ? 0.36 : 0.55);
            mainChart.options.plugins.tooltip.backgroundColor = tk.isDark ? 'rgba(7, 20, 23, 0.95)' : 'rgba(8, 41, 46, 0.95)';
            mainChart.update();
            return;
        }

        mainChart = new Chart(canvas, {
            type: 'bar',
            plugins: [floatingCalloutPlugin],
            data: {
                labels: mode.labels,
                datasets: [{
                    data: mode.values,
                    backgroundColor: makeBarFill,
                    borderRadius: { topLeft: 8, topRight: 8, bottomLeft: 2, bottomRight: 2 },
                    borderSkipped: false,
                    barPercentage: 0.64,
                    categoryPercentage: 0.78,
                    maxBarThickness: 38
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                layout: { padding: { top: 40, right: 6, left: 2, bottom: 0 } },
                interaction: { mode: 'index', intersect: false },
                onHover: function(evt, els) {
                    if (evt && evt.native && evt.native.target) {
                        evt.native.target.style.cursor = els.length ? 'pointer' : 'default';
                    }
                    if (els.length && els[0].index !== activeBarIdx) {
                        activeBarIdx = els[0].index;
                        mainChart.update('none');
                    }
                },
                onClick: function(evt, els) {
                    if (!els.length) return;
                    var m = chartModes[activeModeKey];
                    var href = m && m.hrefs ? m.hrefs[els[0].index] : '';
                    if (href) window.location.href = href;
                },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: tk.isDark ? 'rgba(7, 20, 23, 0.95)' : 'rgba(8, 41, 46, 0.95)',
                        titleColor: '#F8FAFC',
                        bodyColor: '#E2E8F0',
                        padding: 11,
                        cornerRadius: 11,
                        displayColors: false,
                        callbacks: {
                            label: function(ctx) {
                                var m = chartModes[activeModeKey];
                                if (!m) return '';
                                var lines = ['จำนวน: ' + Number(ctx.raw || 0).toLocaleString() + ' ' + m.unit];
                                if (m.details && m.details[ctx.dataIndex]) {
                                    lines.push(m.details[ctx.dataIndex]);
                                }
                                return lines;
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        border: { display: false },
                        ticks: {
                            color: tk.inkSubtle,
                            autoSkip: false,
                            maxRotation: 0,
                            minRotation: 0,
                            font: { size: 11, weight: '500' }
                        }
                    },
                    y: {
                        beginAtZero: true,
                        border: { display: false },
                        ticks: {
                            color: tk.inkSubtle,
                            precision: 0,
                            maxTicksLimit: 6,
                            font: { size: 11 }
                        },
                        grid: {
                            color: toRgba(tk.borderRgb, tk.isDark ? 0.36 : 0.55),
                            drawTicks: false
                        }
                    }
                }
            }
        });
    }

    renderDirectoryRows();
    buildOrUpdateChart(true);

    document.querySelectorAll('#homeGroupPills .home-filter-pill').forEach(function(pill) {
        pill.addEventListener('click', function() {
            activeGroup = pill.getAttribute('data-group') || 'all';
            document.querySelectorAll('#homeGroupPills .home-filter-pill').forEach(function(p) {
                var on = (p === pill);
                p.classList.toggle('is-active', on);
                p.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            renderDirectoryRows();
        });
    });

    var modeSel = document.getElementById('homeChartMode');
    if (modeSel) {
        modeSel.addEventListener('change', function() {
            activeModeKey = modeSel.value || 'monthly';
            buildOrUpdateChart(true);
        });
    }

    if (typeof MutationObserver !== 'undefined') {
        var obs = new MutationObserver(function() {
            buildOrUpdateChart(false);
        });
        obs.observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-palette'] });
    }
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
