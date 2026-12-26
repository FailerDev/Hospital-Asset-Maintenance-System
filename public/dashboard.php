<?php
$pageTitle = "Dashboard";
require_once __DIR__ . '/../src/init.php';

// Defense-in-depth: ตรวจตามสิทธิ์ report.dashboard.view ให้ตรงกับ page_permissions
if (!isLoggedIn() || !can('report.dashboard.view')) {
    http_response_code(403);
    exit('Forbidden');
}

// =============================================================================
// Time range — กระทบเฉพาะ "งานซ่อม" section
// =============================================================================
$ranges = [
    'today' => ['label' => 'วันนี้',  'start' => date('Y-m-d'),                       'end' => date('Y-m-d')],
    '7d'    => ['label' => '7 วัน',   'start' => date('Y-m-d', strtotime('-6 days')), 'end' => date('Y-m-d')],
    '30d'   => ['label' => '30 วัน',  'start' => date('Y-m-d', strtotime('-29 days')),'end' => date('Y-m-d')],
    '90d'   => ['label' => '90 วัน',  'start' => date('Y-m-d', strtotime('-89 days')),'end' => date('Y-m-d')],
    'year'  => ['label' => 'ปีนี้',   'start' => date('Y-01-01'),                     'end' => date('Y-12-31')],
    'all'   => ['label' => 'ทั้งหมด','start' => null,                                 'end' => null],
];
$range = array_key_exists($_GET['range'] ?? '', $ranges) ? $_GET['range'] : '30d';
$rangeMeta = $ranges[$range];

$repairWhereDate  = '';
$repairDateParams = [];
if ($rangeMeta['start'] !== null) {
    $repairWhereDate = "WHERE created_at BETWEEN ? AND ?";
    $repairDateParams = [$rangeMeta['start'] . ' 00:00:00', $rangeMeta['end'] . ' 23:59:59'];
}

// =============================================================================
// Data fetch
// =============================================================================
$assetStatsByCategory = [];
$osStats              = [];
$repairStats          = [];
$urgencyStats         = [];
$recentAssets         = [];
$recentRepairs        = [];
$topRepairAssets      = [];
$totalAssets = $workingAssets = $repairAssets = $brokenAssets = $disposedAssets = 0;
$totalRepairsInRange = $pendingRepairs = $completedRepairs = 0;
$avgRepairHours = null;
$error = '';

try {
    if (!$pdo) { throw new Exception("ไม่สามารถเชื่อมต่อฐานข้อมูลได้"); }

    // ===== Assets section =====
    $assetStatsByCategory = $pdo->query("
        SELECT category,
               SUM(CASE WHEN status = 'ใช้งานได้' THEN 1 ELSE 0 END) AS working,
               SUM(CASE WHEN status = 'ส่งซ่อม'   THEN 1 ELSE 0 END) AS repairing,
               SUM(CASE WHEN status = 'ชำรุด'     THEN 1 ELSE 0 END) AS broken,
               SUM(CASE WHEN status = 'จำหน่าย'   THEN 1 ELSE 0 END) AS disposed,
               COUNT(*) AS total
        FROM assets WHERE deleted_at IS NULL GROUP BY category ORDER BY total DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($assetStatsByCategory as $r) {
        $totalAssets    += (int)$r['total'];
        $workingAssets  += (int)$r['working'];
        $repairAssets   += (int)$r['repairing'];
        $brokenAssets   += (int)$r['broken'];
        $disposedAssets += (int)$r['disposed'];
    }

    $osStats = $pdo->query("
        SELECT cs.os, COUNT(*) AS count
        FROM assets a INNER JOIN computer_specs cs ON cs.asset_id = a.id
        WHERE a.deleted_at IS NULL
          AND cs.os IS NOT NULL AND TRIM(cs.os) NOT IN ('', '-', '—', 'N/A', 'n/a', 'NA')
        GROUP BY cs.os ORDER BY count DESC LIMIT 6
    ")->fetchAll(PDO::FETCH_ASSOC);

    // ===== Repair section (filtered by time range) =====
    $sql = "SELECT status, COUNT(*) AS count FROM repairs $repairWhereDate GROUP BY status";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($repairDateParams);
    $repairStats = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($repairStats as $r) {
        $totalRepairsInRange += (int)$r['count'];
        if ($r['status'] === 'ซ่อมเสร็จ') { $completedRepairs = (int)$r['count']; }
        if (in_array($r['status'], ['รอดำเนินการ','รับงานแล้ว','กำลังซ่อม','รออะไหล่','ส่งต่อภายนอก'], true)) {
            $pendingRepairs += (int)$r['count'];
        }
    }

    $sql = "SELECT urgency, COUNT(*) AS count FROM repairs $repairWhereDate
            GROUP BY urgency
            ORDER BY CASE urgency WHEN 'ด่วนมาก' THEN 1 WHEN 'ด่วน' THEN 2 ELSE 3 END";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($repairDateParams);
    $urgencyStats = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // เวลาเฉลี่ยซ่อมเสร็จ (ชั่วโมง) — เฉพาะ status='ซ่อมเสร็จ' ในช่วงเวลา
    $avgWhere = $rangeMeta['start'] !== null ? "AND created_at BETWEEN ? AND ?" : '';
    $stmt = $pdo->prepare("SELECT AVG(TIMESTAMPDIFF(HOUR, created_at, completed_at)) FROM repairs
                           WHERE status = 'ซ่อมเสร็จ' AND completed_at IS NOT NULL $avgWhere");
    $stmt->execute($repairDateParams);
    $avgRepairHours = $stmt->fetchColumn();

    // Top 5 ครุภัณฑ์ที่ซ่อมบ่อย (ในช่วงเวลา)
    $assetTopWhere = $rangeMeta['start'] !== null ? "AND r.created_at BETWEEN ? AND ?" : '';
    $stmt = $pdo->prepare("
        SELECT a.id, a.name, a.asset_code, a.category, COUNT(r.id) AS repair_count
        FROM repairs r INNER JOIN assets a ON r.asset_id = a.id
        WHERE a.deleted_at IS NULL $assetTopWhere
        GROUP BY a.id, a.name, a.asset_code, a.category
        ORDER BY repair_count DESC LIMIT 5
    ");
    $stmt->execute($repairDateParams);
    $topRepairAssets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ===== PM Schedule (เครื่องมือแพทย์ที่ใกล้/เกินครบ calibrate) =====
    $pmStmt = $pdo->query("
        SELECT a.id, a.name, a.asset_code, ms.brand, ms.next_calibration,
               DATEDIFF(ms.next_calibration, CURDATE()) AS days_until
        FROM assets a
        INNER JOIN medical_specs ms ON ms.asset_id = a.id
        WHERE a.deleted_at IS NULL AND ms.next_calibration IS NOT NULL
          AND DATEDIFF(ms.next_calibration, CURDATE()) <= 90
        ORDER BY ms.next_calibration
        LIMIT 6
    ");
    $pmUpcoming = $pmStmt->fetchAll(PDO::FETCH_ASSOC);
    $pmOverdueCount = (int)$pdo->query("
        SELECT COUNT(*) FROM medical_specs ms
        INNER JOIN assets a ON a.id = ms.asset_id
        WHERE a.deleted_at IS NULL AND ms.next_calibration IS NOT NULL
          AND DATEDIFF(ms.next_calibration, CURDATE()) < 0
    ")->fetchColumn();

    // ===== Recent activity =====
    $recentAssets = $pdo->query("
        SELECT id, name, asset_code, category, status, created_at
        FROM assets WHERE deleted_at IS NULL
        ORDER BY created_at DESC LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);

    $recentRepairs = $pdo->query("
        SELECT id, model, staff_name, status, urgency, created_at
        FROM repairs ORDER BY created_at DESC LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {
    error_log("Dashboard load error: " . $e->getMessage());
    $error = "เกิดข้อผิดพลาดในการโหลดข้อมูล กรุณาลองใหม่อีกครั้ง";
}

// Derived metrics
$activeAssetCount = $workingAssets + $repairAssets + $brokenAssets; // ไม่นับ 'จำหน่าย'
$activeAssetBase  = max(1, $activeAssetCount);
$healthScore      = $activeAssetCount > 0 ? round(($workingAssets / $activeAssetBase) * 100) : 0;
$completionRate   = $totalRepairsInRange > 0 ? round(($completedRepairs / $totalRepairsInRange) * 100) : 0;
$avgRepairDays    = $avgRepairHours !== null ? round($avgRepairHours / 24, 1) : null;

$canRepairManage = can('repair.repair.manage');
$canAssetManage  = can('asset.asset.manage');
$canAssetView    = can('asset.asset.view');
$repairDateQuery = $rangeMeta['start'] !== null ? ['start_date' => $rangeMeta['start'], 'end_date' => $rangeMeta['end']] : [];
$buildRepairUrl  = function (array $extra = []) use ($repairDateQuery): string {
    $q = array_merge($extra, $repairDateQuery);
    return 'repair_list' . ($q ? '?' . http_build_query($q) : '');
};

include __DIR__ . '/../src/header.php';

function osIcon($os) {
    $os = strtolower($os);
    if (strpos($os, 'windows') !== false) return 'fa-brands fa-windows';
    if (strpos($os, 'mac') !== false || strpos($os, 'os x') !== false) return 'fa-brands fa-apple';
    if (strpos($os, 'linux') !== false) return 'fa-brands fa-linux';
    return 'fa-solid fa-display';
}

$dashTone = static function (string $c): string {
    return match ($c) {
        'emerald', 'green' => 'fl-tone-ok',
        'amber', 'orange'  => 'fl-tone-warn',
        'rose', 'red'      => 'fl-tone-bad',
        'sky', 'blue'      => 'fl-tone-info',
        'indigo', 'violet' => 'fl-tone-brand',
        default            => 'fl-tone-neutral',
    };
};
?>

<style>
.dash-grid > .fl-box { margin-top: 0; }
.dash-tile-xs { width: 32px; height: 32px; font-size: 12px; border-radius: 9px; }
.dash-tile-sm { width: 36px; height: 36px; font-size: 13px; border-radius: 10px; }
.dash-row-link { transition: background-color 0.15s ease; }
.dash-row-link:hover { background-color: var(--sunken); }
.dash-inset-x { margin-left: -0.5rem; margin-right: -0.5rem; }
.dash-inset-y { margin-top: -0.5rem; margin-bottom: -0.5rem; }
.dash-op-80 { opacity: 0.8; }
.dash-op-75 { opacity: 0.75; }
.dash-seg-scroll { max-width: 100%; }
@media (min-width: 768px) {
    .dash-hero-health {
        border-right: 1px solid var(--banner-glass-border);
        padding-right: 1.5rem;
    }
}
</style>

<div class="space-y-6 max-w-7xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'Dashboard แจ้งซ่อม'],
    ]); ?>

    <?php if (!empty($error)): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <!-- ======================================================================
         Hero KPI banner
    ======================================================================= -->
    <div class="fl-banner block">
        <div class="w-full grid grid-cols-1 md:grid-cols-3 gap-6 items-center">
            <!-- Health Score -->
            <div class="md:col-span-1 dash-hero-health">
                <span class="fl-eyebrow"><i class="fa-solid fa-heart-pulse text-xs"></i> สุขภาพระบบครุภัณฑ์</span>
                <div class="flex items-baseline gap-1.5 mt-2">
                    <span class="text-5xl font-bold tracking-tight pm-num"><?php echo $healthScore; ?></span>
                    <span class="text-xl dash-op-80">%</span>
                </div>
                <p class="text-xs mt-1.5 opacity-90">
                    พร้อมใช้งาน <strong class="pm-num"><?php echo number_format($workingAssets); ?></strong> จาก <span class="pm-num"><?php echo number_format($activeAssetCount); ?></span> รายการ
                </p>
                <div class="mt-3 h-2 rounded-full overflow-hidden" style="background: var(--banner-glass);" role="progressbar" aria-valuenow="<?php echo $healthScore; ?>" aria-valuemin="0" aria-valuemax="100">
                    <div class="h-full" style="width: <?php echo $healthScore; ?>%; background: var(--banner-dot);"></div>
                </div>
            </div>

            <!-- Quick metrics -->
            <div class="md:col-span-2">
                <div class="flex items-center justify-between gap-2 mb-3 flex-wrap">
                    <h1 style="margin: 0; font-size: 18px;">รายงานภาพรวมระบบ</h1>
                    <span class="text-xs dash-op-80">ข้อมูล ณ <?php echo htmlspecialchars(thaiDate(date('Y-m-d H:i:s'), true), ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                    <div class="rounded-xl p-3" style="background: var(--banner-glass); border: 1px solid var(--banner-glass-border);">
                        <p class="text-xs dash-op-80">ครุภัณฑ์ทั้งหมด</p>
                        <p class="text-2xl font-bold mt-1 pm-num"><?php echo number_format($totalAssets); ?></p>
                        <p class="text-[11px] dash-op-75">ทุกประเภท</p>
                    </div>
                    <div class="rounded-xl p-3" style="background: var(--banner-glass); border: 1px solid var(--banner-glass-border);">
                        <p class="text-xs dash-op-80 inline-flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-amber-500"></span>กำลังซ่อม</p>
                        <p class="text-2xl font-bold mt-1 pm-num"><?php echo number_format($repairAssets); ?></p>
                        <p class="text-[11px] dash-op-75">สถานะส่งซ่อม</p>
                    </div>
                    <div class="rounded-xl p-3" style="background: var(--banner-glass); border: 1px solid var(--banner-glass-border);">
                        <p class="text-xs dash-op-80 inline-flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-rose-500"></span>ชำรุด</p>
                        <p class="text-2xl font-bold mt-1 pm-num"><?php echo number_format($brokenAssets); ?></p>
                        <p class="text-[11px] dash-op-75">รอจัดการ</p>
                    </div>
                    <div class="rounded-xl p-3" style="background: var(--banner-glass); border: 1px solid var(--banner-glass-border);">
                        <p class="text-xs dash-op-80">จำหน่ายแล้ว</p>
                        <p class="text-2xl font-bold mt-1 opacity-90 pm-num"><?php echo number_format($disposedAssets); ?></p>
                        <p class="text-[11px] dash-op-75">ออกจากระบบ</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ======================================================================
         SECTION 1 — ภาพรวมครุภัณฑ์
    ======================================================================= -->
    <section>
        <div class="flex items-end justify-between mb-3">
            <div>
                <h2 class="text-base font-bold fl-t-strong flex items-center gap-2">
                    <i class="fa-solid fa-boxes-stacked fl-t-brand text-sm"></i>
                    ภาพรวมครุภัณฑ์
                </h2>
                <p class="text-xs fl-t-sub mt-0.5">การกระจายตามประเภทและสถานะปัจจุบัน</p>
            </div>
            <a href="asset_list" class="cc-btn cc-btn-ghost cc-btn-sm">ดูทั้งหมด <i class="fa-solid fa-arrow-right text-[10px]"></i></a>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 dash-grid">
            <!-- ครุภัณฑ์ตามประเภท -->
            <div class="lg:col-span-2 fl-box">
                <div class="fl-box-head">
                    <h3>แยกตามประเภท</h3>
                    <span class="fl-status fl-tone-neutral"><?php echo count($assetStatsByCategory); ?> ประเภท</span>
                </div>
                <div class="fl-box-body">
                    <?php if (empty($assetStatsByCategory)): ?>
                    <div class="fl-empty py-10 text-center">
                        <i class="fa-regular fa-folder-open text-2xl fl-t-sub mb-2 block"></i>
                        <p class="text-sm fl-t-sub">ยังไม่มีข้อมูลครุภัณฑ์</p>
                    </div>
                    <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($assetStatsByCategory as $t):
                            $tot = max(1, (int)$t['total']);
                            $w = round(($t['working']  /$tot)*100);
                            $r = round(($t['repairing']/$tot)*100);
                            $b = round(($t['broken']   /$tot)*100);
                            $d = round(($t['disposed'] /$tot)*100);
                            $cm = assetCategoryMeta($t['category']);
                            $cTone = $dashTone((string)$cm['color']);
                        ?>
                        <a href="asset_list?category=<?php echo urlencode($t['category']); ?>" class="block dash-row-link dash-inset-x px-2 py-2 rounded-xl">
                            <div class="flex items-center justify-between mb-1.5">
                                <div class="flex items-center gap-2.5 min-w-0">
                                    <div class="fl-tile <?php echo $cTone; ?> dash-tile-xs flex-shrink-0">
                                        <i class="fa-solid <?php echo $cm['icon']; ?>"></i>
                                    </div>
                                    <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($cm['label'], ENT_QUOTES, 'UTF-8'); ?></p>
                                </div>
                                <span class="text-sm font-bold fl-t-strong ml-2 pm-num"><?php echo number_format($t['total']); ?></span>
                            </div>
                            <div class="flex h-2 rounded-full overflow-hidden fl-bg-sunken">
                                <div class="bg-emerald-500" style="width: <?php echo $w; ?>%" title="ใช้งาน <?php echo (int)$t['working']; ?>"></div>
                                <div class="bg-amber-500"   style="width: <?php echo $r; ?>%" title="ส่งซ่อม <?php echo (int)$t['repairing']; ?>"></div>
                                <div class="bg-rose-500"    style="width: <?php echo $b; ?>%" title="ชำรุด <?php echo (int)$t['broken']; ?>"></div>
                                <div class="bg-slate-400"   style="width: <?php echo $d; ?>%" title="จำหน่าย <?php echo (int)$t['disposed']; ?>"></div>
                            </div>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <div class="mt-4 pt-3 border-t fl-bd flex flex-wrap gap-x-4 gap-y-1.5 text-xs fl-t-sub">
                        <span class="inline-flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-emerald-500"></span>ใช้งานได้</span>
                        <span class="inline-flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-amber-500"></span>ส่งซ่อม</span>
                        <span class="inline-flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-rose-500"></span>ชำรุด</span>
                        <span class="inline-flex items-center gap-1.5"><span class="w-2 h-2 rounded-full bg-slate-400"></span>จำหน่าย</span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ระบบปฏิบัติการ -->
            <div class="fl-box">
                <div class="fl-box-head">
                    <h3>ระบบปฏิบัติการ</h3>
                    <span class="fl-status fl-tone-neutral">คอมพิวเตอร์</span>
                </div>
                <div class="fl-box-body">
                    <?php if (empty($osStats)): ?>
                    <div class="fl-empty py-10 text-center">
                        <i class="fa-solid fa-laptop-code text-2xl fl-t-sub mb-2 block"></i>
                        <p class="text-sm fl-t-sub">ไม่มีข้อมูล</p>
                    </div>
                    <?php else: ?>
                    <ul class="space-y-3">
                        <?php
                        $totalOS = max(1, array_sum(array_column($osStats, 'count')));
                        foreach ($osStats as $os):
                            $pct = round(($os['count']/$totalOS)*100);
                        ?>
                        <li>
                            <div class="flex items-center justify-between mb-1.5">
                                <div class="flex items-center gap-2 min-w-0">
                                    <i class="<?php echo osIcon($os['os']); ?> fl-t-sub text-xs w-4 flex-shrink-0"></i>
                                    <span class="text-sm fl-t-strong truncate"><?php echo htmlspecialchars($os['os'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                                <span class="text-xs fl-t-sub ml-2 whitespace-nowrap pm-num"><?php echo number_format($os['count']); ?> · <?php echo $pct; ?>%</span>
                            </div>
                            <div class="h-1.5 rounded-full fl-bg-sunken overflow-hidden">
                                <div class="h-full fl-grad" style="width: <?php echo $pct; ?>%"></div>
                            </div>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- ======================================================================
         SECTION 2 — งานซ่อมและบำรุงรักษา (มี time range)
    ======================================================================= -->
    <section>
        <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3 mb-3">
            <div>
                <h2 class="text-base font-bold fl-t-strong flex items-center gap-2">
                    <i class="fa-solid fa-screwdriver-wrench fl-t-brand text-sm"></i>
                    งานซ่อมและบำรุงรักษา
                </h2>
                <p class="text-xs fl-t-sub mt-0.5">สรุปผลการดำเนินงาน · ช่วง <?php echo htmlspecialchars($rangeMeta['label'], ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
            <!-- Time range selector -->
            <div class="fl-segmented overflow-x-auto dash-seg-scroll self-start sm:self-auto" role="tablist" aria-label="เลือกช่วงเวลา">
                <?php foreach ($ranges as $key => $r):
                    $active = ($range === $key);
                ?>
                <a href="?range=<?php echo urlencode($key); ?>" class="<?php echo $active ? 'fl-on' : ''; ?> whitespace-nowrap">
                    <?php echo htmlspecialchars($r['label'], ENT_QUOTES, 'UTF-8'); ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Repair KPIs -->
        <div class="fl-kpis">
            <?php
            $repairKPIs = [
                ['รายการซ่อม',    $totalRepairsInRange, 'fa-clipboard-list', 'fl-tone-info',  'ในช่วงที่เลือก',                  $canRepairManage ? $buildRepairUrl() : null],
                ['ค้างดำเนินการ', $pendingRepairs,      'fa-hourglass-half', 'fl-tone-warn',  'ยังไม่ปิดงาน',                    $canRepairManage ? $buildRepairUrl(['status' => 'รอดำเนินการ']) : null],
                ['ซ่อมเสร็จ',     $completedRepairs,    'fa-circle-check',   'fl-tone-ok',    $completionRate . '% ของทั้งหมด', $canRepairManage ? $buildRepairUrl(['status' => 'ซ่อมเสร็จ']) : null],
                ['เวลาเฉลี่ย',    $avgRepairDays !== null ? $avgRepairDays . ' วัน' : '-', 'fa-stopwatch', 'fl-tone-brand', 'นับจากแจ้งซ่อมถึงเสร็จ', null],
            ];
            foreach ($repairKPIs as [$label, $value, $icon, $tone, $sub, $href]):
                $isLink = $href !== null;
                $tag = $isLink ? 'a' : 'div';
                $linkAttr = $isLink ? 'href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"' : '';
            ?>
            <<?php echo $tag; ?> <?php echo $linkAttr; ?> class="fl-kpi <?php echo $tone; ?>">
                <div class="fl-tile"><i class="fa-solid <?php echo $icon; ?>"></i></div>
                <div class="fl-kpi-body">
                    <small><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></small>
                    <b class="pm-num"><?php echo is_numeric($value) ? number_format($value) : htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); ?></b>
                    <em><?php echo htmlspecialchars($sub, ENT_QUOTES, 'UTF-8'); ?></em>
                </div>
            </<?php echo $tag; ?>>
            <?php endforeach; ?>
        </div>

        <!-- Status + Urgency -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 dash-grid">
            <div class="fl-box">
                <div class="fl-box-head">
                    <h3>สถานะการซ่อม</h3>
                </div>
                <div class="fl-box-body">
                    <?php if (empty($repairStats)): ?>
                    <div class="fl-empty py-8 text-center">
                        <i class="fa-solid fa-screwdriver-wrench text-2xl fl-t-sub mb-2 block"></i>
                        <p class="text-sm fl-t-sub">ไม่มีข้อมูลการซ่อมในช่วงเวลานี้</p>
                    </div>
                    <?php else: ?>
                    <ul class="divide-y fl-bd dash-inset-y">
                        <?php
                        $totRepairs = max(1, $totalRepairsInRange);
                        foreach ($repairStats as $rs):
                            $pct = round(($rs['count']/$totRepairs)*100);
                            $m = repairStatusMeta($rs['status']);
                            $mTone = $dashTone((string)$m['color']);
                            $statusHref = $canRepairManage ? $buildRepairUrl(['status' => $rs['status']]) : null;
                            $rsTag = $statusHref ? 'a' : 'div';
                        ?>
                        <li class="py-2">
                            <<?php echo $rsTag; ?><?php echo $statusHref ? ' href="' . htmlspecialchars($statusHref, ENT_QUOTES, 'UTF-8') . '"' : ''; ?> class="flex items-center gap-3 <?php echo $statusHref ? 'dash-row-link ' : ''; ?>dash-inset-x px-2 py-1.5 rounded-xl">
                                <div class="fl-tile <?php echo $mTone; ?> dash-tile-sm flex-shrink-0">
                                    <i class="fa-solid <?php echo $m['icon']; ?>"></i>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <div class="flex items-center justify-between mb-1">
                                        <span class="text-sm font-semibold fl-t-strong"><?php echo htmlspecialchars($m['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <span class="text-xs fl-t-sub pm-num"><?php echo number_format($rs['count']); ?> · <?php echo $pct; ?>%</span>
                                    </div>
                                    <div class="h-1.5 rounded-full fl-bg-sunken overflow-hidden">
                                        <div class="h-full <?php echo $mTone; ?>" style="width: <?php echo $pct; ?>%; background: var(--tone);"></div>
                                    </div>
                                </div>
                            </<?php echo $rsTag; ?>>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </div>
            </div>

            <div class="fl-box">
                <div class="fl-box-head">
                    <h3>ระดับความเร่งด่วน</h3>
                </div>
                <div class="fl-box-body">
                    <?php if (empty($urgencyStats)): ?>
                    <div class="fl-empty py-8 text-center">
                        <i class="fa-regular fa-clock text-2xl fl-t-sub mb-2 block"></i>
                        <p class="text-sm fl-t-sub">ไม่มีข้อมูลในช่วงเวลานี้</p>
                    </div>
                    <?php else: ?>
                    <div class="space-y-3">
                        <?php
                        $totU = max(1, array_sum(array_column($urgencyStats, 'count')));
                        foreach ($urgencyStats as $u):
                            $pct = round(($u['count']/$totU)*100);
                            $m = repairUrgencyMeta($u['urgency']);
                            $mTone = $dashTone((string)$m['color']);
                            $uHref = $canRepairManage ? $buildRepairUrl(['urgency' => $u['urgency']]) : null;
                            $uTag = $uHref ? 'a' : 'div';
                        ?>
                        <<?php echo $uTag; ?><?php echo $uHref ? ' href="' . htmlspecialchars($uHref, ENT_QUOTES, 'UTF-8') . '"' : ''; ?> class="block <?php echo $uHref ? 'dash-row-link ' : ''; ?>dash-inset-x px-2 py-1.5 rounded-xl">
                            <div class="flex items-center justify-between mb-1.5">
                                <div class="flex items-center gap-2.5">
                                    <div class="fl-tile <?php echo $mTone; ?> dash-tile-xs">
                                        <i class="fa-solid <?php echo $m['icon']; ?>"></i>
                                    </div>
                                    <span class="text-sm font-semibold fl-t-strong"><?php echo htmlspecialchars($m['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                                <span class="text-xs fl-t-sub pm-num"><?php echo number_format($u['count']); ?> · <?php echo $pct; ?>%</span>
                            </div>
                            <div class="h-1.5 rounded-full fl-bg-sunken overflow-hidden">
                                <div class="h-full <?php echo $mTone; ?>" style="width: <?php echo $pct; ?>%; background: var(--tone);"></div>
                            </div>
                        </<?php echo $uTag; ?>>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- PM Schedule widget -->
        <?php if (!empty($pmUpcoming) || $pmOverdueCount > 0): ?>
        <div class="fl-box mt-4">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-stethoscope fl-t-brand text-sm"></i> PM Schedule — เครื่องมือแพทย์ใกล้ครบ Calibrate</h3>
                    <p class="text-xs fl-t-sub mt-0.5">
                        <?php if ($pmOverdueCount > 0): ?>
                            <span style="color: var(--danger-soft-ink);" class="font-semibold">เกินกำหนด <?php echo $pmOverdueCount; ?> รายการ</span> ·
                        <?php endif; ?>
                        ภายใน 90 วัน
                    </p>
                </div>
                <?php if ($canRepairManage): ?>
                <a href="pm_schedule" class="cc-btn cc-btn-ghost cc-btn-sm">
                    ดูทั้งหมด <i class="fa-solid fa-arrow-right text-[10px]"></i>
                </a>
                <?php endif; ?>
            </div>
            <div class="p-2">
                <ol class="space-y-1">
                    <?php foreach ($pmUpcoming as $pm):
                        $d = (int)$pm['days_until'];
                        if ($d < 0)       { $pmTone = 'fl-tone-bad';  $label = 'เกินมา ' . abs($d) . ' วัน'; }
                        elseif ($d <= 30) { $pmTone = 'fl-tone-warn'; $label = 'อีก ' . $d . ' วัน'; }
                        else              { $pmTone = 'fl-tone-info'; $label = 'อีก ' . $d . ' วัน'; }
                        $pmHref = $canAssetManage ? 'asset_form?action=edit&id=' . (int)$pm['id'] : ($canAssetView ? 'asset_list?' . http_build_query(['q' => $pm['asset_code'] ?: $pm['name']]) : null);
                        $pmTag = $pmHref ? 'a' : 'div';
                    ?>
                    <li>
                        <<?php echo $pmTag; ?><?php echo $pmHref ? ' href="' . htmlspecialchars($pmHref, ENT_QUOTES, 'UTF-8') . '"' : ''; ?> class="flex items-center gap-3 px-3.5 py-2.5 <?php echo $pmHref ? 'dash-row-link ' : ''; ?>rounded-xl">
                            <div class="fl-tile <?php echo $pmTone; ?> dash-tile-sm flex-shrink-0">
                                <i class="fa-solid fa-stethoscope"></i>
                            </div>
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($pm['name'], ENT_QUOTES, 'UTF-8'); ?></p>
                                <p class="text-xs fl-t-sub mt-0.5 truncate">
                                    <span class="font-mono"><?php echo htmlspecialchars($pm['asset_code'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php if (!empty($pm['brand'])): ?> · <?php echo htmlspecialchars($pm['brand'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?>
                                </p>
                            </div>
                            <div class="text-right flex-shrink-0">
                                <span class="fl-status <?php echo $pmTone; ?>"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></span>
                                <p class="text-[11px] fl-t-sub mt-0.5 pm-num"><?php echo htmlspecialchars(thaiDate($pm['next_calibration'], false), ENT_QUOTES, 'UTF-8'); ?></p>
                            </div>
                        </<?php echo $pmTag; ?>>
                    </li>
                    <?php endforeach; ?>
                </ol>
            </div>
        </div>
        <?php endif; ?>

        <!-- Top 5 ครุภัณฑ์ซ่อมบ่อย -->
        <?php if (!empty($topRepairAssets)): ?>
        <div class="fl-box mt-4">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-fire text-amber-500 text-sm"></i> ครุภัณฑ์ที่ต้องดูแล (ซ่อมบ่อย)</h3>
                    <p class="text-xs fl-t-sub mt-0.5">5 อันดับที่ถูกแจ้งซ่อมมากที่สุด · <?php echo htmlspecialchars($rangeMeta['label'], ENT_QUOTES, 'UTF-8'); ?></p>
                </div>
            </div>
            <div class="p-2">
                <ol class="space-y-1">
                    <?php foreach ($topRepairAssets as $idx => $a):
                        $cm = assetCategoryMeta($a['category']);
                        $cTone = $dashTone((string)$cm['color']);
                        $topHref = $canRepairManage ? 'repair_list?' . http_build_query(['q' => $a['asset_code'] ?? $a['name']]) : null;
                        $topTag = $topHref ? 'a' : 'div';
                    ?>
                    <li>
                        <<?php echo $topTag; ?><?php echo $topHref ? ' href="' . htmlspecialchars($topHref, ENT_QUOTES, 'UTF-8') . '"' : ''; ?> class="flex items-center gap-3 px-3.5 py-2.5 <?php echo $topHref ? 'dash-row-link ' : ''; ?>rounded-xl">
                            <div class="w-7 h-7 rounded-lg fl-bg-sunken flex items-center justify-center text-xs font-bold fl-t-strong flex-shrink-0 pm-num">
                                <?php echo $idx + 1; ?>
                            </div>
                            <div class="fl-tile <?php echo $cTone; ?> dash-tile-sm flex-shrink-0">
                                <i class="fa-solid <?php echo $cm['icon']; ?>"></i>
                            </div>
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?></p>
                                <p class="text-xs fl-t-sub truncate">
                                    <span class="font-mono"><?php echo htmlspecialchars($a['asset_code'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span>
                                    · <?php echo htmlspecialchars($cm['label'], ENT_QUOTES, 'UTF-8'); ?>
                                </p>
                            </div>
                            <span class="fl-status fl-tone-bad pm-num"><?php echo number_format($a['repair_count']); ?> ครั้ง</span>
                        </<?php echo $topTag; ?>>
                    </li>
                    <?php endforeach; ?>
                </ol>
            </div>
        </div>
        <?php endif; ?>
    </section>

    <!-- ======================================================================
         SECTION 3 — กิจกรรมล่าสุด
    ======================================================================= -->
    <section>
        <div class="mb-3">
            <h2 class="text-base font-bold fl-t-strong flex items-center gap-2">
                <i class="fa-solid fa-clock-rotate-left fl-t-brand text-sm"></i>
                กิจกรรมล่าสุด
            </h2>
            <p class="text-xs fl-t-sub mt-0.5">การเคลื่อนไหวล่าสุดในระบบ</p>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 dash-grid">
            <div class="fl-box">
                <div class="fl-box-head">
                    <h3>ครุภัณฑ์ที่เพิ่งเพิ่ม</h3>
                    <a href="asset_list" class="cc-btn cc-btn-ghost cc-btn-sm">ดูทั้งหมด <i class="fa-solid fa-arrow-right text-[10px]"></i></a>
                </div>
                <div class="p-2">
                    <?php if (empty($recentAssets)): ?>
                    <div class="fl-empty py-8 text-center">
                        <i class="fa-solid fa-boxes-stacked text-2xl fl-t-sub mb-2 block"></i>
                        <p class="text-sm fl-t-sub">ยังไม่มีข้อมูล</p>
                    </div>
                    <?php else: ?>
                    <ul>
                        <?php foreach ($recentAssets as $a):
                            $cm = assetCategoryMeta($a['category']);
                            $sm = assetStatusMeta($a['status']);
                            $cTone = $dashTone((string)$cm['color']);
                            $sTone = $dashTone((string)$sm['color']);
                            $raHref = $canAssetManage ? 'asset_form?action=edit&id=' . (int)$a['id'] : ($canAssetView ? 'asset_list?' . http_build_query(['q' => $a['asset_code'] ?: $a['name']]) : null);
                            $raTag = $raHref ? 'a' : 'div';
                        ?>
                        <li>
                            <<?php echo $raTag; ?><?php echo $raHref ? ' href="' . htmlspecialchars($raHref, ENT_QUOTES, 'UTF-8') . '"' : ''; ?> class="flex items-center gap-3 px-3.5 py-2.5 <?php echo $raHref ? 'dash-row-link ' : ''; ?>rounded-xl">
                                <div class="fl-tile <?php echo $cTone; ?> dash-tile-sm flex-shrink-0">
                                    <i class="fa-solid <?php echo $cm['icon']; ?>"></i>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?></p>
                                    <p class="text-xs fl-t-sub truncate">
                                        <span class="font-mono"><?php echo htmlspecialchars($a['asset_code'] ?: '-', ENT_QUOTES, 'UTF-8'); ?></span>
                                        · <?php echo htmlspecialchars(thaiDate($a['created_at'], true), ENT_QUOTES, 'UTF-8'); ?>
                                    </p>
                                </div>
                                <span class="fl-status <?php echo $sTone; ?>"><?php echo htmlspecialchars($sm['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                            </<?php echo $raTag; ?>>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </div>
            </div>

            <div class="fl-box">
                <div class="fl-box-head">
                    <h3>รายการแจ้งซ่อมล่าสุด</h3>
                    <?php if ($canRepairManage): ?>
                    <a href="repair_list" class="cc-btn cc-btn-ghost cc-btn-sm">ดูทั้งหมด <i class="fa-solid fa-arrow-right text-[10px]"></i></a>
                    <?php endif; ?>
                </div>
                <div class="p-2">
                    <?php if (empty($recentRepairs)): ?>
                    <div class="fl-empty py-8 text-center">
                        <i class="fa-solid fa-screwdriver-wrench text-2xl fl-t-sub mb-2 block"></i>
                        <p class="text-sm fl-t-sub">ยังไม่มีข้อมูล</p>
                    </div>
                    <?php else: ?>
                    <ul>
                        <?php foreach ($recentRepairs as $rp):
                            $sm = repairStatusMeta($rp['status']);
                            $um = repairUrgencyMeta($rp['urgency']);
                            $sTone = $dashTone((string)$sm['color']);
                            $uTone = $dashTone((string)$um['color']);
                            $rrHref = $canRepairManage ? 'repair_list?' . http_build_query(['q' => $rp['model']]) : null;
                            $rrTag = $rrHref ? 'a' : 'div';
                        ?>
                        <li>
                            <<?php echo $rrTag; ?><?php echo $rrHref ? ' href="' . htmlspecialchars($rrHref, ENT_QUOTES, 'UTF-8') . '"' : ''; ?> class="flex items-center gap-3 px-3.5 py-2.5 <?php echo $rrHref ? 'dash-row-link ' : ''; ?>rounded-xl">
                                <div class="fl-tile <?php echo $sTone; ?> dash-tile-sm flex-shrink-0">
                                    <i class="fa-solid <?php echo $sm['icon']; ?>"></i>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <p class="text-[11px] fl-t-sub font-mono">#R<?php echo str_pad((string)$rp['id'], 4, '0', STR_PAD_LEFT); ?></p>
                                    <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($rp['model'], ENT_QUOTES, 'UTF-8'); ?></p>
                                    <p class="text-xs fl-t-sub truncate">
                                        <?php echo htmlspecialchars($rp['staff_name'], ENT_QUOTES, 'UTF-8'); ?>
                                        · <?php echo htmlspecialchars(thaiDate($rp['created_at'], true), ENT_QUOTES, 'UTF-8'); ?>
                                    </p>
                                </div>
                                <span class="fl-status <?php echo $uTone; ?>">
                                    <i class="fa-solid <?php echo $um['icon']; ?> text-[10px]"></i><?php echo htmlspecialchars($um['label'], ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                            </<?php echo $rrTag; ?>>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <p class="text-xs fl-t-sub text-center pt-4 border-t fl-bd">
        ออกรายงาน · <?php echo htmlspecialchars($_SESSION['fullname'] ?? '-', ENT_QUOTES, 'UTF-8'); ?>
        · <?php echo htmlspecialchars(thaiDate(date('Y-m-d H:i:s'), true), ENT_QUOTES, 'UTF-8'); ?>
    </p>
</div>

<?php include __DIR__ . '/../src/footer.php'; ?>
