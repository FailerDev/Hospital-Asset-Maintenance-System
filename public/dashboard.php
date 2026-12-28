<?php
// =============================================================================
// public/dashboard.php — ศูนย์บัญชาการภาพรวมครุภัณฑ์ งานซ่อม SLA/MTTR และสอบเทียบ HA
// กฎเหล็ก: 0 Unicode Emojis — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Semantic Tokens
// =============================================================================
$pageTitle = 'Dashboard แจ้งซ่อมและครุภัณฑ์';
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn() || !can('report.dashboard.view')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../src/modules/repairs/repairs.php';
require_once __DIR__ . '/../src/modules/repairs/pm_calibrations.php';

$ranges = [
    'today' => ['label' => 'วันนี้',   'start' => date('Y-m-d'),                        'end' => date('Y-m-d')],
    '7d'    => ['label' => '7 วัน',    'start' => date('Y-m-d', strtotime('-6 days')),  'end' => date('Y-m-d')],
    '30d'   => ['label' => '30 วัน',   'start' => date('Y-m-d', strtotime('-29 days')), 'end' => date('Y-m-d')],
    '90d'   => ['label' => '90 วัน',   'start' => date('Y-m-d', strtotime('-89 days')), 'end' => date('Y-m-d')],
    'year'  => ['label' => 'ปีนี้',    'start' => date('Y-01-01'),                      'end' => date('Y-12-31')],
    'all'   => ['label' => 'ทั้งหมด',  'start' => null,                                 'end' => null],
];
$range     = array_key_exists($_GET['range'] ?? '', $ranges) ? $_GET['range'] : '30d';
$rangeMeta = $ranges[$range];

$repairWhereDate  = '';
$repairDateParams = [];
if ($rangeMeta['start'] !== null) {
    $repairWhereDate  = 'WHERE created_at BETWEEN ? AND ?';
    $repairDateParams = [$rangeMeta['start'] . ' 00:00:00', $rangeMeta['end'] . ' 23:59:59'];
}

$assetStatsByCategory = [];
$osStats              = [];
$repairStats          = [];
$urgencyStats         = [];
$recentAssets         = [];
$recentRepairs        = [];
$topRepairAssets      = [];
$pmUpcoming           = [];
$pmOverdueCount       = 0;
$slaMetrics           = [
    'total_tickets'           => 0,
    'pending_new_count'       => 0,
    'in_progress_count'       => 0,
    'waiting_handover_count'  => 0,
    'completed_count'         => 0,
    'unrepairable_count'      => 0,
    'open_critical_count'     => 0,
    'open_sla_breached_count' => 0,
    'avg_mtta_hours'          => 0.0,
    'avg_mttr_hours'          => 0.0,
    'avg_satisfaction_score'  => 0.0,
    'sla_pass_percent'        => 100.0,
];
$pmHubMetrics = [
    'active_pm_schedules'       => 0,
    'overdue_pm_count'          => 0,
    'due_30d_pm_count'          => 0,
    'tracked_medical_assets'    => 0,
    'overdue_calibration_count' => 0,
    'due_30d_calibration_count' => 0,
    'failed_calibration_count'  => 0,
    'ha_calibration_compliance' => 100.0,
];

$totalAssets = $workingAssets = $repairAssets = $brokenAssets = $disposedAssets = 0;
$totalRepairsInRange = $pendingRepairs = $completedRepairs = 0;
$error = '';

try {
    if (!$pdo) {
        throw new Exception('ไม่สามารถเชื่อมต่อฐานข้อมูลได้');
    }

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

    $stmt = $pdo->prepare("SELECT status, COUNT(*) AS count FROM repairs $repairWhereDate GROUP BY status");
    $stmt->execute($repairDateParams);
    $repairStats = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($repairStats as $r) {
        $totalRepairsInRange += (int)$r['count'];
        if ($r['status'] === 'ซ่อมเสร็จ') {
            $completedRepairs = (int)$r['count'];
        }
        if (!in_array($r['status'], ['ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก'], true)) {
            $pendingRepairs += (int)$r['count'];
        }
    }

    $stmt = $pdo->prepare("
        SELECT urgency, COUNT(*) AS count FROM repairs $repairWhereDate
        GROUP BY urgency
        ORDER BY CASE urgency WHEN 'ด่วนมาก' THEN 1 WHEN 'ด่วน' THEN 2 ELSE 3 END
    ");
    $stmt->execute($repairDateParams);
    $urgencyStats = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $slaFilters = [];
    if ($rangeMeta['start'] !== null) {
        $slaFilters['date_from'] = $rangeMeta['start'];
        $slaFilters['date_to']   = $rangeMeta['end'];
    }
    $slaMetrics   = repairSlaAndMttrMetrics($slaFilters);
    $pmHubMetrics = pmAndCalibrationHubMetrics();

    $assetTopWhere = $rangeMeta['start'] !== null ? 'AND r.created_at BETWEEN ? AND ?' : '';
    $stmt = $pdo->prepare("
        SELECT a.id, a.name, a.asset_code, a.category, COUNT(r.id) AS repair_count
        FROM repairs r INNER JOIN assets a ON r.asset_id = a.id
        WHERE a.deleted_at IS NULL $assetTopWhere
        GROUP BY a.id, a.name, a.asset_code, a.category
        ORDER BY repair_count DESC LIMIT 5
    ");
    $stmt->execute($repairDateParams);
    $topRepairAssets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $pmStmt = $pdo->query("
        SELECT a.id, a.name, a.asset_code, ms.brand, ms.next_calibration,
               DATEDIFF(ms.next_calibration, CURDATE()) AS days_until
        FROM assets a
        INNER JOIN medical_specs ms ON ms.asset_id = a.id
        WHERE a.deleted_at IS NULL AND a.status != 'จำหน่าย' AND ms.next_calibration IS NOT NULL
          AND DATEDIFF(ms.next_calibration, CURDATE()) <= 90
        ORDER BY ms.next_calibration
        LIMIT 6
    ");
    $pmUpcoming     = $pmStmt->fetchAll(PDO::FETCH_ASSOC);
    $pmOverdueCount = (int)$pmHubMetrics['overdue_calibration_count'];

    $recentAssets = $pdo->query("
        SELECT id, name, asset_code, category, status, created_at
        FROM assets WHERE deleted_at IS NULL
        ORDER BY created_at DESC LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);

    $recentRepairs = $pdo->query("
        SELECT id, doc_no, model, staff_name, status, urgency, created_at
        FROM repairs ORDER BY created_at DESC LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Dashboard load error: ' . $e->getMessage());
    $error = 'เกิดข้อผิดพลาดในการโหลดข้อมูล กรุณาลองใหม่อีกครั้ง';
}

$activeAssetCount = $workingAssets + $repairAssets + $brokenAssets;
$activeAssetBase  = max(1, $activeAssetCount);
$healthScore      = $activeAssetCount > 0 ? round(($workingAssets / $activeAssetBase) * 100) : 0;

$canRepairManage = canManageRepairs();
$canAssetManage  = canManageAssets();
$canAssetView    = can('asset.asset.view');
$repairDateQuery = $rangeMeta['start'] !== null ? ['date_from' => $rangeMeta['start'], 'date_to' => $rangeMeta['end']] : [];
$buildRepairUrl  = function (array $extra = []) use ($repairDateQuery): string {
    $q = array_merge($extra, $repairDateQuery);
    return 'repair_list' . ($q ? '?' . http_build_query($q) : '');
};

include __DIR__ . '/../src/header.php';

function osIcon($os): string
{
    $os = strtolower((string)$os);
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
:root {
    --dash-c-ok: #10b981;
    --dash-c-warn: #f59e0b;
    --dash-c-bad: #f43f5e;
    --dash-c-muted: #94a3b8;
}
.dark {
    --dash-c-ok: #34d399;
    --dash-c-warn: #fbbf24;
    --dash-c-bad: #fb7185;
    --dash-c-muted: #64748b;
}
.dash-dot { width: 8px; height: 8px; border-radius: 999px; display: inline-block; flex-shrink: 0; }
.dash-dot-ok { background: var(--dash-c-ok); }
.dash-dot-warn { background: var(--dash-c-warn); }
.dash-dot-bad { background: var(--dash-c-bad); }
.dash-dot-muted { background: var(--dash-c-muted); }
.dash-bar-ok { background: var(--dash-c-ok); }
.dash-bar-warn { background: var(--dash-c-warn); }
.dash-bar-bad { background: var(--dash-c-bad); }
.dash-bar-muted { background: var(--dash-c-muted); }
.dash-legend-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 11px;
    border-radius: 999px;
    border: 1px solid var(--border);
    background: var(--sunken);
    color: var(--ink-strong);
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.15s ease;
    user-select: none;
}
.dash-legend-pill:hover {
    border-color: var(--card-border);
    background: var(--surface);
}
.dash-legend-pill.is-muted {
    opacity: 0.42;
    text-decoration: line-through;
}
.dash-cat-card {
    display: block;
    padding: 11px 13px;
    border-radius: 13px;
    border: 1px solid var(--border);
    background: var(--sunken);
    transition: background-color 0.15s ease, border-color 0.15s ease, transform 0.15s ease;
}
.dash-cat-card:hover {
    background: var(--surface);
    border-color: var(--from);
    transform: translateY(-1px);
}
.dash-donut-wrap {
    position: relative;
    height: 184px;
    display: flex;
    align-items: center;
    justify-content: center;
}
.dash-donut-center {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    pointer-events: none;
    text-align: center;
}
@media (min-width: 768px) {
    .dash-hero-health {
        border-right: 1px solid var(--banner-glass-border);
        padding-right: 1.5rem;
    }
}
</style>

<div class="pm-th space-y-6 max-w-7xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'Dashboard แจ้งซ่อมและครุภัณฑ์'],
    ]); ?>

    <?php if ($error !== ''): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <!-- Hero KPI Banner -->
    <div class="fl-banner block">
        <div class="w-full grid grid-cols-1 md:grid-cols-3 gap-6 items-center">
            <div class="md:col-span-1 dash-hero-health">
                <span class="fl-eyebrow"><i class="fa-solid fa-heart-pulse text-xs"></i> ความพร้อมใช้งานครุภัณฑ์</span>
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

            <div class="md:col-span-2">
                <div class="flex items-center justify-between gap-2 mb-3 flex-wrap">
                    <h1 style="margin: 0; font-size: 18px;">ศูนย์บัญชาการครุภัณฑ์ งานซ่อม SLA และสอบเทียบ HA</h1>
                    <span class="text-xs dash-op-80">ข้อมูล ณ <?php echo htmlspecialchars(thaiDate(date('Y-m-d H:i:s'), true), ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                    <div class="rounded-xl p-3" style="background: var(--banner-glass); border: 1px solid var(--banner-glass-border);">
                        <p class="text-xs dash-op-80">ครุภัณฑ์ทั้งหมด</p>
                        <p class="text-2xl font-bold mt-1 pm-num"><?php echo number_format($totalAssets); ?></p>
                        <p class="text-[11px] dash-op-75">ทุกหมวดในทะเบียน</p>
                    </div>
                    <div class="rounded-xl p-3" style="background: var(--banner-glass); border: 1px solid var(--banner-glass-border);">
                        <p class="text-xs dash-op-80 inline-flex items-center gap-1.5"><span class="dash-dot dash-dot-warn"></span>กำลังซ่อม</p>
                        <p class="text-2xl font-bold mt-1 pm-num"><?php echo number_format($repairAssets); ?></p>
                        <p class="text-[11px] dash-op-75">สถานะส่งซ่อม</p>
                    </div>
                    <div class="rounded-xl p-3" style="background: var(--banner-glass); border: 1px solid var(--banner-glass-border);">
                        <p class="text-xs dash-op-80 inline-flex items-center gap-1.5"><span class="dash-dot dash-dot-bad"></span>ชำรุด</p>
                        <p class="text-2xl font-bold mt-1 pm-num"><?php echo number_format($brokenAssets); ?></p>
                        <p class="text-[11px] dash-op-75">รอซ่อม/พิจารณาจำหน่าย</p>
                    </div>
                    <div class="rounded-xl p-3" style="background: var(--banner-glass); border: 1px solid var(--banner-glass-border);">
                        <p class="text-xs dash-op-80">HA Calibration</p>
                        <p class="text-2xl font-bold mt-1 pm-num"><?php echo number_format((float)$pmHubMetrics['ha_calibration_compliance'], 1); ?>%</p>
                        <p class="text-[11px] dash-op-75">เกินกำหนด <?php echo number_format((int)$pmHubMetrics['overdue_calibration_count']); ?> เครื่อง</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- SECTION 1 — ภาพรวมครุภัณฑ์ -->
    <?php
    $dashCatJs = [];
    foreach ($assetStatsByCategory as $t) {
        $tot   = (int)$t['total'];
        $work  = (int)$t['working'];
        $rep   = (int)$t['repairing'];
        $brok  = (int)$t['broken'];
        $disp  = (int)$t['disposed'];
        $actBase = max(1, $work + $rep + $brok);
        $readyPct = ($work + $rep + $brok) > 0 ? round(($work / $actBase) * 100, 1) : 0.0;
        $cm    = assetCategoryMeta($t['category']);
        $cTone = $dashTone((string)$cm['color']);
        $dashCatJs[] = [
            'slug'      => (string)$t['category'],
            'label'     => (string)$cm['label'],
            'icon'      => (string)$cm['icon'],
            'tone'      => $cTone,
            'total'     => $tot,
            'working'   => $work,
            'repairing' => $rep,
            'broken'    => $brok,
            'disposed'  => $disp,
            'issues'    => $rep + $brok,
            'ready_pct' => $readyPct,
        ];
    }
    ?>
    <section>
        <div class="flex items-end justify-between mb-3">
            <div>
                <h2 class="text-base font-bold fl-t-strong flex items-center gap-2">
                    <i class="fa-solid fa-boxes-stacked fl-t-brand text-sm"></i>
                    ภาพรวมครุภัณฑ์
                </h2>
                <p class="text-xs fl-t-sub mt-0.5">เปรียบเทียบสัดส่วนความพร้อมใช้งานรายหมวดหมู่แบบโต้ตอบ (คลิกกราฟเพื่อเจาะลึกทะเบียน)</p>
            </div>
            <a href="asset_list" class="cc-btn cc-btn-ghost cc-btn-sm">ดูทะเบียนทั้งหมด <i class="fa-solid fa-arrow-right text-[10px]"></i></a>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 dash-grid">
            <!-- Left: Interactive Category Stacked Bar Chart + 2-Column Card Matrix -->
            <div class="lg:col-span-2 fl-box">
                <div class="fl-box-head flex-wrap gap-2.5">
                    <div class="flex items-center gap-2">
                        <h3>แยกตามประเภทครุภัณฑ์</h3>
                        <span class="fl-status fl-tone-neutral pm-num"><?php echo count($assetStatsByCategory); ?> ประเภท</span>
                    </div>
                    <?php if (!empty($assetStatsByCategory)): ?>
                    <div class="flex flex-wrap items-center gap-2">
                        <label for="dashCatSort" class="sr-only">เรียงลำดับหมวดครุภัณฑ์</label>
                        <select id="dashCatSort" class="cc-select" style="width: auto; height: 32px; font-size: 12px; padding-top: 0; padding-bottom: 0;">
                            <option value="total_desc">เรียงตามจำนวนมากสุด</option>
                            <option value="issue_desc">เรียงตามส่งซ่อม+ชำรุดสูงสุด</option>
                            <option value="ready_asc">เรียงตาม % พร้อมใช้ต่ำสุด</option>
                        </select>
                        <div class="fl-segmented" id="dashCatViewToggle" role="tablist" aria-label="สลับมุมมองกราฟและการ์ด">
                            <button type="button" data-view="chart" class="fl-on text-xs">
                                <i class="fa-solid fa-chart-bar text-[11px]"></i> กราฟแท่ง
                            </button>
                            <button type="button" data-view="cards" class="text-xs">
                                <i class="fa-solid fa-grip text-[11px]"></i> การ์ด 2 คอลัมน์
                            </button>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="fl-box-body">
                    <?php if (empty($assetStatsByCategory)): ?>
                    <div class="fl-empty py-10 text-center">
                        <i class="fa-regular fa-folder-open text-2xl fl-t-sub mb-2 block"></i>
                        <p class="text-sm fl-t-sub">ยังไม่มีข้อมูลครุภัณฑ์</p>
                    </div>
                    <?php else: ?>
                    <!-- Interactive Clickable Legend Pills -->
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-3 mb-3 border-b fl-bd">
                        <div class="flex flex-wrap items-center gap-1.5" id="dashCatLegend" aria-label="ตัวกรองชุดข้อมูลสถานะ">
                            <button type="button" class="dash-legend-pill" data-ds="0">
                                <span class="dash-dot dash-dot-ok"></span>
                                <span>ใช้งานได้</span>
                                <span class="pm-num fl-t-sub">(<?php echo number_format($workingAssets); ?>)</span>
                            </button>
                            <button type="button" class="dash-legend-pill" data-ds="1">
                                <span class="dash-dot dash-dot-warn"></span>
                                <span>ส่งซ่อม</span>
                                <span class="pm-num fl-t-sub">(<?php echo number_format($repairAssets); ?>)</span>
                            </button>
                            <button type="button" class="dash-legend-pill" data-ds="2">
                                <span class="dash-dot dash-dot-bad"></span>
                                <span>ชำรุด</span>
                                <span class="pm-num fl-t-sub">(<?php echo number_format($brokenAssets); ?>)</span>
                            </button>
                            <button type="button" class="dash-legend-pill" data-ds="3">
                                <span class="dash-dot dash-dot-muted"></span>
                                <span>จำหน่าย</span>
                                <span class="pm-num fl-t-sub">(<?php echo number_format($disposedAssets); ?>)</span>
                            </button>
                        </div>
                        <span class="text-[11px] fl-t-sub" id="dashCatHint">คลิกป้ายเพื่อซ่อน/แสดง · คลิกแท่งกราฟเพื่อดูรายการ</span>
                    </div>

                    <!-- View 1: Chart.js Horizontal Stacked Bar -->
                    <div id="dashCatChartView">
                        <div id="dashCatChartWrap" style="position: relative; width: 100%; height: <?php echo max(280, count($dashCatJs) * 34 + 32); ?>px;">
                            <canvas id="dashCategoryChart" aria-label="กราฟแท่งแนวนอนแสดงจำนวนครุภัณฑ์แยกตามประเภทและสถานะ" role="img"></canvas>
                        </div>
                    </div>

                    <!-- View 2: Compact 2-Column Category Card Matrix -->
                    <div id="dashCatCardsView" class="hidden" hidden>
                        <div id="dashCatCardsGrid" class="grid grid-cols-1 sm:grid-cols-2 gap-2.5"></div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Right: Status Doughnut Chart + PM/Calibration Summary + OS Breakdown -->
            <div class="fl-box">
                <div class="fl-box-head">
                    <h3>สัดส่วนสถานะรวม &amp; แผน PM</h3>
                    <span class="fl-status fl-tone-brand pm-num">พร้อมใช้ <?php echo $healthScore; ?>%</span>
                </div>
                <div class="fl-box-body space-y-4">
                    <?php if ($totalAssets > 0): ?>
                    <div>
                        <div class="dash-donut-wrap">
                            <canvas id="dashStatusDonutChart" aria-label="กราฟโดนัทสัดส่วนสถานะครุภัณฑ์รวม" role="img"></canvas>
                            <div class="dash-donut-center">
                                <span class="text-2xl font-bold fl-t-strong pm-num leading-none"><?php echo number_format($totalAssets); ?></span>
                                <span class="text-[11px] fl-t-sub mt-1">รายการทั้งหมด</span>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-1.5 mt-3 text-xs">
                            <a href="asset_list?status=<?php echo urlencode('ใช้งานได้'); ?>" class="flex items-center justify-between px-2.5 py-1.5 rounded-lg fl-bg-sunken dash-row-link">
                                <span class="inline-flex items-center gap-1.5 fl-t-strong"><span class="dash-dot dash-dot-ok"></span>ใช้งานได้</span>
                                <strong class="pm-num fl-t-strong"><?php echo number_format($workingAssets); ?></strong>
                            </a>
                            <a href="asset_list?status=<?php echo urlencode('ส่งซ่อม'); ?>" class="flex items-center justify-between px-2.5 py-1.5 rounded-lg fl-bg-sunken dash-row-link">
                                <span class="inline-flex items-center gap-1.5 fl-t-strong"><span class="dash-dot dash-dot-warn"></span>ส่งซ่อม</span>
                                <strong class="pm-num fl-t-strong"><?php echo number_format($repairAssets); ?></strong>
                            </a>
                            <a href="asset_list?status=<?php echo urlencode('ชำรุด'); ?>" class="flex items-center justify-between px-2.5 py-1.5 rounded-lg fl-bg-sunken dash-row-link">
                                <span class="inline-flex items-center gap-1.5 fl-t-strong"><span class="dash-dot dash-dot-bad"></span>ชำรุด</span>
                                <strong class="pm-num fl-t-strong"><?php echo number_format($brokenAssets); ?></strong>
                            </a>
                            <a href="asset_list?status=<?php echo urlencode('จำหน่าย'); ?>" class="flex items-center justify-between px-2.5 py-1.5 rounded-lg fl-bg-sunken dash-row-link">
                                <span class="inline-flex items-center gap-1.5 fl-t-strong"><span class="dash-dot dash-dot-muted"></span>จำหน่าย</span>
                                <strong class="pm-num fl-t-strong"><?php echo number_format($disposedAssets); ?></strong>
                            </a>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="p-3 rounded-xl fl-bg-sunken border fl-bd space-y-2">
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-semibold fl-t-strong"><i class="fa-solid fa-calendar-check fl-t-brand mr-1"></i>แผน PM ที่เปิดใช้งาน</span>
                            <span class="pm-num font-bold fl-t-strong"><?php echo number_format((int)$pmHubMetrics['active_pm_schedules']); ?> แผน</span>
                        </div>
                        <div class="flex items-center justify-between text-xs">
                            <span class="fl-t-sub">PM เกินกำหนด / ใกล้ครบ 30 วัน</span>
                            <span class="pm-num">
                                <strong style="color: var(--danger-soft-ink);"><?php echo number_format((int)$pmHubMetrics['overdue_pm_count']); ?></strong>
                                / <strong style="color: var(--warn-soft-ink);"><?php echo number_format((int)$pmHubMetrics['due_30d_pm_count']); ?></strong>
                            </span>
                        </div>
                        <div class="flex items-center justify-between text-xs">
                            <span class="fl-t-sub">สอบเทียบใกล้ครบ 30 วัน</span>
                            <span class="pm-num font-semibold fl-t-strong"><?php echo number_format((int)$pmHubMetrics['due_30d_calibration_count']); ?> เครื่อง</span>
                        </div>
                        <?php if ($canRepairManage): ?>
                        <div class="pt-1">
                            <a href="pm_schedule" class="cc-btn cc-btn-ghost cc-btn-sm w-full">
                                <i class="fa-solid fa-stethoscope text-xs"></i> เปิดศูนย์ PM และสอบเทียบ HA
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!empty($osStats)): ?>
                    <div class="pt-1 border-t fl-bd">
                        <p class="text-xs font-bold fl-t-strong mb-2"><i class="fa-solid fa-desktop fl-t-sub mr-1"></i>ระบบปฏิบัติการคอมพิวเตอร์</p>
                        <ul class="space-y-2">
                            <?php
                            $totalOS = max(1, array_sum(array_column($osStats, 'count')));
                            foreach ($osStats as $os):
                                $pct = round(($os['count'] / $totalOS) * 100);
                            ?>
                            <li>
                                <div class="flex items-center justify-between mb-1">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <i class="<?php echo osIcon($os['os']); ?> fl-t-sub text-xs w-4 flex-shrink-0"></i>
                                        <span class="text-xs font-medium fl-t-strong truncate"><?php echo htmlspecialchars($os['os'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    </div>
                                    <span class="text-xs fl-t-sub ml-2 whitespace-nowrap pm-num"><?php echo number_format((int)$os['count']); ?> · <?php echo $pct; ?>%</span>
                                </div>
                                <div class="h-1.5 rounded-full fl-bg-sunken overflow-hidden">
                                    <div class="h-full fl-grad" style="width: <?php echo $pct; ?>%"></div>
                                </div>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- SECTION 2 — งานซ่อม SLA / MTTA / MTTR -->
    <section>
        <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3 mb-3">
            <div>
                <h2 class="text-base font-bold fl-t-strong flex items-center gap-2">
                    <i class="fa-solid fa-screwdriver-wrench fl-t-brand text-sm"></i>
                    ประสิทธิภาพงานซ่อม SLA / MTTA / MTTR
                </h2>
                <p class="text-xs fl-t-sub mt-0.5">สรุปผลการดำเนินงาน · ช่วง <?php echo htmlspecialchars($rangeMeta['label'], ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
            <div class="fl-segmented overflow-x-auto dash-seg-scroll self-start sm:self-auto" role="tablist" aria-label="เลือกช่วงเวลา">
                <?php foreach ($ranges as $key => $r): ?>
                <a href="?range=<?php echo urlencode($key); ?>" class="<?php echo $range === $key ? 'fl-on' : ''; ?> whitespace-nowrap">
                    <?php echo htmlspecialchars($r['label'], ENT_QUOTES, 'UTF-8'); ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="fl-kpis">
            <?php
            $mttaDisplay = $slaMetrics['avg_mtta_hours'] > 0 ? number_format($slaMetrics['avg_mtta_hours'], 1) . ' ชม.' : '-';
            $mttrDisplay = $slaMetrics['avg_mttr_hours'] > 0 ? number_format($slaMetrics['avg_mttr_hours'], 1) . ' ชม.' : '-';
            $satDisplay  = $slaMetrics['avg_satisfaction_score'] > 0 ? number_format($slaMetrics['avg_satisfaction_score'], 2) . ' / 5' : 'รอผลประเมิน';
            $slaTone     = $slaMetrics['open_sla_breached_count'] > 0 ? 'fl-tone-bad' : 'fl-tone-ok';
            $repairKPIs  = [
                [
                    'ใบงานทั้งหมด / ค้างซ่อม',
                    number_format((int)$slaMetrics['total_tickets']) . ' / ' . number_format($pendingRepairs),
                    'fa-clipboard-list',
                    'fl-tone-info',
                    'รอตรวจรับคืน ' . number_format((int)$slaMetrics['waiting_handover_count']) . ' งาน',
                    $canRepairManage ? $buildRepairUrl() : null,
                ],
                [
                    'ผ่านเกณฑ์ SLA',
                    number_format((float)$slaMetrics['sla_pass_percent'], 1) . '%',
                    'fa-bolt',
                    $slaTone,
                    'ค้างเกิน SLA ' . number_format((int)$slaMetrics['open_sla_breached_count']) . ' · วิกฤตผู้ป่วย ' . number_format((int)$slaMetrics['open_critical_count']),
                    $canRepairManage ? $buildRepairUrl(['status' => 'open']) : null,
                ],
                [
                    'เวลารับงาน / ซ่อมเสร็จเฉลี่ย',
                    $mttrDisplay,
                    'fa-stopwatch',
                    'fl-tone-brand',
                    'MTTA รับงาน: ' . $mttaDisplay,
                    null,
                ],
                [
                    'ความพึงพอใจผู้รับบริการ',
                    $satDisplay,
                    'fa-star',
                    'fl-tone-ok',
                    'ซ่อมเสร็จ ' . number_format((int)$slaMetrics['completed_count']) . ' รายการ',
                    $canRepairManage ? $buildRepairUrl(['status' => 'ซ่อมเสร็จ']) : null,
                ],
            ];
            foreach ($repairKPIs as [$label, $value, $icon, $tone, $sub, $href]):
                $isLink   = $href !== null;
                $tag      = $isLink ? 'a' : 'div';
                $linkAttr = $isLink ? 'href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"' : '';
            ?>
            <<?php echo $tag; ?> <?php echo $linkAttr; ?> class="fl-kpi <?php echo $tone; ?>">
                <div class="fl-tile"><i class="fa-solid <?php echo $icon; ?>"></i></div>
                <div class="fl-kpi-body">
                    <small><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></small>
                    <b class="pm-num"><?php echo htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); ?></b>
                    <em><?php echo htmlspecialchars($sub, ENT_QUOTES, 'UTF-8'); ?></em>
                </div>
            </<?php echo $tag; ?>>
            <?php endforeach; ?>
        </div>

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
                            $pct        = round(($rs['count'] / $totRepairs) * 100);
                            $m          = repairStatusMeta($rs['status']);
                            $mTone      = $dashTone((string)$m['color']);
                            $statusHref = $canRepairManage ? $buildRepairUrl(['status' => $rs['status']]) : null;
                            $rsTag      = $statusHref ? 'a' : 'div';
                        ?>
                        <li class="py-2">
                            <<?php echo $rsTag; ?><?php echo $statusHref ? ' href="' . htmlspecialchars($statusHref, ENT_QUOTES, 'UTF-8') . '"' : ''; ?> class="flex items-center gap-3 <?php echo $statusHref ? 'dash-row-link ' : ''; ?>dash-inset-x px-2 py-1.5 rounded-xl">
                                <div class="fl-tile <?php echo $mTone; ?> dash-tile-sm flex-shrink-0">
                                    <i class="fa-solid <?php echo $m['icon']; ?>"></i>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <div class="flex items-center justify-between mb-1">
                                        <span class="text-sm font-semibold fl-t-strong"><?php echo htmlspecialchars($m['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <span class="text-xs fl-t-sub pm-num"><?php echo number_format((int)$rs['count']); ?> · <?php echo $pct; ?>%</span>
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
                            $pct   = round(($u['count'] / $totU) * 100);
                            $m     = repairUrgencyMeta($u['urgency']);
                            $mTone = $dashTone((string)$m['color']);
                            $uHref = $canRepairManage ? $buildRepairUrl(['urgency' => $u['urgency']]) : null;
                            $uTag  = $uHref ? 'a' : 'div';
                        ?>
                        <<?php echo $uTag; ?><?php echo $uHref ? ' href="' . htmlspecialchars($uHref, ENT_QUOTES, 'UTF-8') . '"' : ''; ?> class="block <?php echo $uHref ? 'dash-row-link ' : ''; ?>dash-inset-x px-2 py-1.5 rounded-xl">
                            <div class="flex items-center justify-between mb-1.5">
                                <div class="flex items-center gap-2.5">
                                    <div class="fl-tile <?php echo $mTone; ?> dash-tile-xs">
                                        <i class="fa-solid <?php echo $m['icon']; ?>"></i>
                                    </div>
                                    <span class="text-sm font-semibold fl-t-strong"><?php echo htmlspecialchars($m['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                                <span class="text-xs fl-t-sub pm-num"><?php echo number_format((int)$u['count']); ?> · <?php echo $pct; ?>%</span>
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

        <!-- PM & Calibration Widget -->
        <?php if (!empty($pmUpcoming) || $pmOverdueCount > 0): ?>
        <div class="fl-box mt-4">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-stethoscope fl-t-brand text-sm"></i> สอบเทียบเครื่องมือแพทย์ HA — ใกล้ครบกำหนดภายใน 90 วัน</h3>
                    <p class="text-xs fl-t-sub mt-0.5">
                        <?php if ($pmOverdueCount > 0): ?>
                            <span style="color: var(--danger-soft-ink);" class="font-semibold">เกินกำหนด <?php echo number_format($pmOverdueCount); ?> รายการ</span> ·
                        <?php endif; ?>
                        อัตราความสอดคล้อง HA <?php echo number_format((float)$pmHubMetrics['ha_calibration_compliance'], 1); ?>%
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
                        $pmHref = $canRepairManage
                            ? 'pm_schedule?tab=calibration&asset_id=' . (int)$pm['id']
                            : ($canAssetView ? 'asset_list?' . http_build_query(['search' => $pm['asset_code'] ?: $pm['name']]) : null);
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
                    <h3><i class="fa-solid fa-fire text-sm" style="color: var(--warn-soft-ink);"></i> ครุภัณฑ์ที่ต้องดูแลเป็นพิเศษ (ซ่อมบ่อย)</h3>
                    <p class="text-xs fl-t-sub mt-0.5">5 อันดับที่ถูกแจ้งซ่อมมากที่สุด · <?php echo htmlspecialchars($rangeMeta['label'], ENT_QUOTES, 'UTF-8'); ?></p>
                </div>
            </div>
            <div class="p-2">
                <ol class="space-y-1">
                    <?php foreach ($topRepairAssets as $idx => $a):
                        $cm = assetCategoryMeta($a['category']);
                        $cTone = $dashTone((string)$cm['color']);
                        $topHref = $canAssetView
                            ? publicUrl('pm/asset/detail?asset_id=' . (int)$a['id'])
                            : ($canRepairManage ? 'repair_list?' . http_build_query(['q' => $a['asset_code'] ?? $a['name']]) : null);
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
                            <span class="fl-status fl-tone-bad pm-num"><?php echo number_format((int)$a['repair_count']); ?> ครั้ง</span>
                        </<?php echo $topTag; ?>>
                    </li>
                    <?php endforeach; ?>
                </ol>
            </div>
        </div>
        <?php endif; ?>
    </section>

    <!-- SECTION 3 — กิจกรรมล่าสุด -->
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
                            $raHref = $canAssetView
                                ? publicUrl('pm/asset/detail?asset_id=' . (int)$a['id'])
                                : ($canAssetManage ? 'asset_form?action=edit&id=' . (int)$a['id'] : ('asset_list?' . http_build_query(['search' => $a['asset_code'] ?: $a['name']])));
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
                            $docLabel = !empty($rp['doc_no']) ? $rp['doc_no'] : ('#R' . str_pad((string)$rp['id'], 4, '0', STR_PAD_LEFT));
                            $rrHref = $canRepairManage ? 'repair_list?' . http_build_query(['q' => !empty($rp['doc_no']) ? $rp['doc_no'] : $rp['model']]) : null;
                            $rrTag = $rrHref ? 'a' : 'div';
                        ?>
                        <li>
                            <<?php echo $rrTag; ?><?php echo $rrHref ? ' href="' . htmlspecialchars($rrHref, ENT_QUOTES, 'UTF-8') . '"' : ''; ?> class="flex items-center gap-3 px-3.5 py-2.5 <?php echo $rrHref ? 'dash-row-link ' : ''; ?>rounded-xl">
                                <div class="fl-tile <?php echo $sTone; ?> dash-tile-sm flex-shrink-0">
                                    <i class="fa-solid <?php echo $sm['icon']; ?>"></i>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <p class="text-[11px] fl-t-sub font-mono"><?php echo htmlspecialchars($docLabel, ENT_QUOTES, 'UTF-8'); ?></p>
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

<script src="assets/js/chart.umd.min.js?v=<?php echo file_exists(__DIR__ . '/assets/js/chart.umd.min.js') ? filemtime(__DIR__ . '/assets/js/chart.umd.min.js') : '1'; ?>"></script>
<script>
(function() {
    var rawItems = <?php echo json_encode($dashCatJs ?? [], JSON_UNESCAPED_UNICODE); ?>;
    var statusTotals = [
        <?php echo (int)$workingAssets; ?>,
        <?php echo (int)$repairAssets; ?>,
        <?php echo (int)$brokenAssets; ?>,
        <?php echo (int)$disposedAssets; ?>
    ];
    var statusNames = ['ใช้งานได้', 'ส่งซ่อม', 'ชำรุด', 'จำหน่าย'];

    function escHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function readThemeTokens() {
        var isDark = document.documentElement.classList.contains('dark');
        var cs = getComputedStyle(document.documentElement);
        return {
            isDark: isDark,
            inkStrong: (cs.getPropertyValue('--ink-strong') || (isDark ? '#f1f5f9' : '#0f172a')).trim(),
            inkSubtle: (cs.getPropertyValue('--ink-subtle') || (isDark ? '#94a3b8' : '#64748b')).trim(),
            border:    (cs.getPropertyValue('--border')     || (isDark ? 'rgba(148,163,184,0.18)' : '#e2e8f0')).trim(),
            surface:   (cs.getPropertyValue('--surface')    || (isDark ? '#0f172a' : '#ffffff')).trim(),
            colors: isDark
                ? ['#34d399', '#fbbf24', '#fb7185', '#64748b']
                : ['#10b981', '#f59e0b', '#f43f5e', '#94a3b8']
        };
    }

    var sortedItems = rawItems.slice();
    var catChart = null;
    var donutChart = null;

    function sortCategoryItems(mode) {
        sortedItems = rawItems.slice().sort(function(a, b) {
            if (mode === 'issue_desc') {
                if (b.issues !== a.issues) return b.issues - a.issues;
                return b.total - a.total;
            }
            if (mode === 'ready_asc') {
                if (a.ready_pct !== b.ready_pct) return a.ready_pct - b.ready_pct;
                return b.issues - a.issues;
            }
            return b.total - a.total;
        });
    }

    function renderCardsMatrix() {
        var grid = document.getElementById('dashCatCardsGrid');
        if (!grid) return;
        grid.innerHTML = sortedItems.map(function(item) {
            var tot = Math.max(1, item.total);
            var wPct = Math.round((item.working / tot) * 100);
            var rPct = Math.round((item.repairing / tot) * 100);
            var bPct = Math.round((item.broken / tot) * 100);
            var dPct = Math.max(0, 100 - wPct - rPct - bPct);
            var rTone = item.ready_pct >= 85 ? 'fl-tone-ok' : (item.ready_pct >= 60 ? 'fl-tone-warn' : 'fl-tone-bad');

            return '<a href="asset_list?category=' + encodeURIComponent(item.slug) + '" class="dash-cat-card">'
                + '<div class="flex items-center justify-between gap-2 mb-2">'
                +   '<div class="flex items-center gap-2 min-w-0">'
                +     '<div class="fl-tile ' + escHtml(item.tone) + ' dash-tile-xs flex-shrink-0"><i class="fa-solid ' + escHtml(item.icon) + '"></i></div>'
                +     '<span class="text-xs font-bold fl-t-strong truncate" title="' + escHtml(item.label) + '">' + escHtml(item.label) + '</span>'
                +   '</div>'
                +   '<div class="flex items-center gap-1.5 flex-shrink-0">'
                +     '<span class="fl-status ' + rTone + ' text-[10px] pm-num">' + item.ready_pct + '%</span>'
                +     '<strong class="text-sm fl-t-strong pm-num">' + item.total.toLocaleString() + '</strong>'
                +   '</div>'
                + '</div>'
                + '<div class="flex h-2 rounded-full overflow-hidden" style="background: var(--border);">'
                +   '<div class="dash-bar-ok" style="width:' + wPct + '%"></div>'
                +   '<div class="dash-bar-warn" style="width:' + rPct + '%"></div>'
                +   '<div class="dash-bar-bad" style="width:' + bPct + '%"></div>'
                +   '<div class="dash-bar-muted" style="width:' + dPct + '%"></div>'
                + '</div>'
                + '<div class="flex flex-wrap items-center justify-between gap-1 mt-2 text-[11px] fl-t-sub pm-num">'
                +   '<span class="inline-flex items-center gap-1"><span class="dash-dot dash-dot-ok"></span>ปกติ ' + item.working.toLocaleString() + '</span>'
                +   '<span class="inline-flex items-center gap-1"><span class="dash-dot dash-dot-warn"></span>ซ่อม ' + item.repairing.toLocaleString() + '</span>'
                +   '<span class="inline-flex items-center gap-1"><span class="dash-dot dash-dot-bad"></span>ชำรุด ' + item.broken.toLocaleString() + '</span>'
                +   '<span class="inline-flex items-center gap-1"><span class="dash-dot dash-dot-muted"></span>จำหน่าย ' + item.disposed.toLocaleString() + '</span>'
                + '</div>'
                + '</a>';
        }).join('');
    }

    function buildOrUpdateCategoryChart() {
        var canvas = document.getElementById('dashCategoryChart');
        if (!canvas || typeof Chart === 'undefined' || !sortedItems.length) return;
        var tk = readThemeTokens();
        var labels = sortedItems.map(function(x) {
            return x.label.length > 26 ? (x.label.slice(0, 25) + '…') : x.label;
        });

        var dsValues = [
            sortedItems.map(function(x) { return x.working; }),
            sortedItems.map(function(x) { return x.repairing; }),
            sortedItems.map(function(x) { return x.broken; }),
            sortedItems.map(function(x) { return x.disposed; })
        ];

        if (catChart) {
            catChart.data.labels = labels;
            catChart.data.datasets.forEach(function(ds, idx) {
                ds.data = dsValues[idx];
                ds.backgroundColor = tk.colors[idx];
            });
            catChart.options.scales.x.ticks.color = tk.inkSubtle;
            catChart.options.scales.x.grid.color = tk.border;
            catChart.options.scales.y.ticks.color = tk.inkStrong;
            catChart.options.plugins.tooltip.backgroundColor = tk.isDark ? '#1e293b' : '#0f172a';
            catChart.update();
            return;
        }

        catChart = new Chart(canvas, {
            type: 'bar',
            data: {
                labels: labels,
                datasets: statusNames.map(function(stLabel, idx) {
                    return {
                        label: stLabel,
                        data: dsValues[idx],
                        backgroundColor: tk.colors[idx],
                        borderRadius: 5,
                        borderSkipped: false,
                        barThickness: 18,
                        maxBarThickness: 22
                    };
                })
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'nearest', axis: 'y', intersect: false },
                onHover: function(evt, elements) {
                    if (evt && evt.native && evt.native.target) {
                        evt.native.target.style.cursor = elements.length ? 'pointer' : 'default';
                    }
                },
                onClick: function(evt, elements) {
                    if (!elements.length) return;
                    var el = elements[0];
                    var item = sortedItems[el.index];
                    var st = statusNames[el.datasetIndex] || '';
                    if (!item) return;
                    var url = 'asset_list?category=' + encodeURIComponent(item.slug);
                    if (st) url += '&status=' + encodeURIComponent(st);
                    window.location.href = url;
                },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: tk.isDark ? '#1e293b' : '#0f172a',
                        titleColor: '#f8fafc',
                        bodyColor: '#e2e8f0',
                        footerColor: '#34d399',
                        padding: 11,
                        cornerRadius: 10,
                        callbacks: {
                            title: function(ctx) {
                                var it = sortedItems[ctx[0].dataIndex];
                                return it ? it.label : ctx[0].label;
                            },
                            label: function(ctx) {
                                var it = sortedItems[ctx.dataIndex];
                                var val = Number(ctx.raw || 0);
                                var pct = it && it.total > 0 ? ((val * 100) / it.total).toFixed(1) : '0.0';
                                return ' ' + ctx.dataset.label + ': ' + val.toLocaleString() + ' รายการ (' + pct + '%)';
                            },
                            footer: function(ctx) {
                                var it = sortedItems[ctx[0].dataIndex];
                                if (!it) return '';
                                return 'รวมหมวดนี้ ' + it.total.toLocaleString() + ' รายการ · พร้อมใช้งาน ' + it.ready_pct + '%';
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        stacked: true,
                        beginAtZero: true,
                        ticks: { color: tk.inkSubtle, precision: 0, font: { size: 11 } },
                        grid: { color: tk.border }
                    },
                    y: {
                        stacked: true,
                        ticks: { color: tk.inkStrong, font: { size: 12, weight: '600' } },
                        grid: { display: false }
                    }
                }
            }
        });
    }

    function buildOrUpdateDonutChart() {
        var canvas = document.getElementById('dashStatusDonutChart');
        if (!canvas || typeof Chart === 'undefined') return;
        var tk = readThemeTokens();

        if (donutChart) {
            donutChart.data.datasets[0].backgroundColor = tk.colors;
            donutChart.data.datasets[0].borderColor = tk.surface;
            donutChart.update();
            return;
        }

        donutChart = new Chart(canvas, {
            type: 'doughnut',
            data: {
                labels: statusNames,
                datasets: [{
                    data: statusTotals,
                    backgroundColor: tk.colors,
                    borderColor: tk.surface,
                    borderWidth: 3,
                    hoverOffset: 5
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '68%',
                onHover: function(evt, elements) {
                    if (evt && evt.native && evt.native.target) {
                        evt.native.target.style.cursor = elements.length ? 'pointer' : 'default';
                    }
                },
                onClick: function(evt, elements) {
                    if (!elements.length) return;
                    var st = statusNames[elements[0].index];
                    if (st) window.location.href = 'asset_list?status=' + encodeURIComponent(st);
                },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: tk.isDark ? '#1e293b' : '#0f172a',
                        padding: 10,
                        cornerRadius: 10,
                        callbacks: {
                            label: function(ctx) {
                                var tot = statusTotals.reduce(function(s, n) { return s + n; }, 0) || 1;
                                var val = Number(ctx.raw || 0);
                                var pct = ((val * 100) / tot).toFixed(1);
                                return ' ' + ctx.label + ': ' + val.toLocaleString() + ' รายการ (' + pct + '%)';
                            }
                        }
                    }
                }
            }
        });
    }

    sortCategoryItems('total_desc');
    renderCardsMatrix();
    buildOrUpdateCategoryChart();
    buildOrUpdateDonutChart();

    // Sort selector
    var sortSel = document.getElementById('dashCatSort');
    if (sortSel) {
        sortSel.addEventListener('change', function() {
            sortCategoryItems(sortSel.value);
            renderCardsMatrix();
            buildOrUpdateCategoryChart();
        });
    }

    // View switcher (Chart vs 2-column Cards)
    var chartViewEl = document.getElementById('dashCatChartView');
    var cardsViewEl = document.getElementById('dashCatCardsView');
    var hintEl      = document.getElementById('dashCatHint');
    document.querySelectorAll('#dashCatViewToggle button').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var v = btn.getAttribute('data-view');
            document.querySelectorAll('#dashCatViewToggle button').forEach(function(b) {
                b.classList.toggle('fl-on', b === btn);
            });
            var showCards = (v === 'cards');
            if (chartViewEl) {
                chartViewEl.hidden = showCards;
                chartViewEl.classList.toggle('hidden', showCards);
            }
            if (cardsViewEl) {
                cardsViewEl.hidden = !showCards;
                cardsViewEl.classList.toggle('hidden', !showCards);
            }
            if (hintEl) {
                hintEl.textContent = showCards
                    ? 'คลิกการ์ดหมวดครุภัณฑ์เพื่อดูรายการในทะเบียน'
                    : 'คลิกป้ายเพื่อซ่อน/แสดง · คลิกแท่งกราฟเพื่อดูรายการ';
            }
            if (!showCards && catChart) {
                catChart.resize();
            }
        });
    });

    // Interactive Legend Pills (toggle Chart.js dataset visibility)
    document.querySelectorAll('#dashCatLegend .dash-legend-pill').forEach(function(pill) {
        pill.addEventListener('click', function() {
            if (!catChart) return;
            var dsIdx = parseInt(pill.getAttribute('data-ds'), 10);
            var visible = catChart.isDatasetVisible(dsIdx);
            catChart.setDatasetVisibility(dsIdx, !visible);
            pill.classList.toggle('is-muted', visible);
            catChart.update();
        });
    });

    // Live Light / Dark & Palette Theme Observer
    if (typeof MutationObserver !== 'undefined') {
        var themeObs = new MutationObserver(function() {
            buildOrUpdateCategoryChart();
            buildOrUpdateDonutChart();
        });
        themeObs.observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-palette'] });
    }
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
