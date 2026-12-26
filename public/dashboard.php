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
.dash-dot { width: 8px; height: 8px; border-radius: 999px; display: inline-block; flex-shrink: 0; }
.dash-dot-ok { background: var(--ok-soft-ink); }
.dash-dot-warn { background: var(--warn-soft-ink); }
.dash-dot-bad { background: var(--danger-soft-ink); }
.dash-dot-muted { background: var(--ink-muted); }
.dash-bar-ok { background: var(--ok-soft-ink); }
.dash-bar-warn { background: var(--warn-soft-ink); }
.dash-bar-bad { background: var(--danger-soft-ink); }
.dash-bar-muted { background: var(--ink-muted); }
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
    <section>
        <div class="flex items-end justify-between mb-3">
            <div>
                <h2 class="text-base font-bold fl-t-strong flex items-center gap-2">
                    <i class="fa-solid fa-boxes-stacked fl-t-brand text-sm"></i>
                    ภาพรวมครุภัณฑ์
                </h2>
                <p class="text-xs fl-t-sub mt-0.5">การกระจายตามหมวดครุภัณฑ์และสถานะปัจจุบัน</p>
            </div>
            <a href="asset_list" class="cc-btn cc-btn-ghost cc-btn-sm">ดูทะเบียนทั้งหมด <i class="fa-solid fa-arrow-right text-[10px]"></i></a>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 dash-grid">
            <div class="lg:col-span-2 fl-box">
                <div class="fl-box-head">
                    <h3>แยกตามประเภทครุภัณฑ์</h3>
                    <span class="fl-status fl-tone-neutral pm-num"><?php echo count($assetStatsByCategory); ?> ประเภท</span>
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
                            $w = round(($t['working']  / $tot) * 100);
                            $r = round(($t['repairing']/ $tot) * 100);
                            $b = round(($t['broken']   / $tot) * 100);
                            $d = round(($t['disposed'] / $tot) * 100);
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
                                <span class="text-sm font-bold fl-t-strong ml-2 pm-num"><?php echo number_format((int)$t['total']); ?></span>
                            </div>
                            <div class="flex h-2 rounded-full overflow-hidden fl-bg-sunken">
                                <div class="dash-bar-ok"    style="width: <?php echo $w; ?>%" title="ใช้งานได้ <?php echo (int)$t['working']; ?>"></div>
                                <div class="dash-bar-warn"  style="width: <?php echo $r; ?>%" title="ส่งซ่อม <?php echo (int)$t['repairing']; ?>"></div>
                                <div class="dash-bar-bad"   style="width: <?php echo $b; ?>%" title="ชำรุด <?php echo (int)$t['broken']; ?>"></div>
                                <div class="dash-bar-muted" style="width: <?php echo $d; ?>%" title="จำหน่าย <?php echo (int)$t['disposed']; ?>"></div>
                            </div>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <div class="mt-4 pt-3 border-t fl-bd flex flex-wrap gap-x-4 gap-y-1.5 text-xs fl-t-sub">
                        <span class="inline-flex items-center gap-1.5"><span class="dash-dot dash-dot-ok"></span>ใช้งานได้</span>
                        <span class="inline-flex items-center gap-1.5"><span class="dash-dot dash-dot-warn"></span>ส่งซ่อม</span>
                        <span class="inline-flex items-center gap-1.5"><span class="dash-dot dash-dot-bad"></span>ชำรุด</span>
                        <span class="inline-flex items-center gap-1.5"><span class="dash-dot dash-dot-muted"></span>จำหน่าย</span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="fl-box">
                <div class="fl-box-head">
                    <h3>ระบบปฏิบัติการ &amp; แผน PM</h3>
                    <span class="fl-status fl-tone-neutral">ภาพรวมความพร้อม</span>
                </div>
                <div class="fl-box-body space-y-4">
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
                    <ul class="space-y-2.5">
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

<?php include __DIR__ . '/../src/footer.php'; ?>
