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

/* ===== Executive Bento Workspace (Light & Dark Adaptive via FL-CLAIM Tokens) ===== */
.dash-exec-bento {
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

.dash-ne-arrow {
    display: inline-block;
    transform: rotate(-45deg);
    font-size: 11px;
    transition: transform 0.18s ease;
}

/* 1) Top 4-Card KPI Bento Strip */
.dash-kpi-strip {
    display: grid;
    grid-template-columns: 1fr;
    border-bottom: 1px solid var(--fl-border);
}
@media (min-width: 600px) {
    .dash-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (min-width: 1120px) {
    .dash-kpi-strip { grid-template-columns: repeat(4, minmax(0, 1fr)); }
}

.dash-kpi-cell {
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
.dash-kpi-cell:last-child { border-bottom: 0; }
@media (min-width: 600px) and (max-width: 1119px) {
    .dash-kpi-cell:nth-child(odd) { border-right: 1px solid var(--fl-border); }
    .dash-kpi-cell:nth-child(n+3) { border-bottom: 0; }
}
@media (min-width: 1120px) {
    .dash-kpi-cell {
        border-bottom: 0;
        border-right: 1px solid var(--fl-border);
    }
    .dash-kpi-cell:last-child { border-right: 0; }
}
a.dash-kpi-cell:hover:not(.is-hero) {
    background: color-mix(in srgb, var(--fl-sunken) 46%, var(--fl-surface));
}
a.dash-kpi-cell:hover .dash-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}

/* Hero Card 1 — Soft Ambient Theme-Accent Glow */
.dash-kpi-cell.is-hero {
    background:
        radial-gradient(125% 115% at 96% 100%, color-mix(in srgb, var(--fl-accent) 26%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 12%, transparent) 48%, transparent 80%),
        linear-gradient(145deg, var(--fl-surface) 14%, color-mix(in srgb, var(--t-brand) 78%, var(--fl-surface)) 100%);
}
.dark .dash-kpi-cell.is-hero {
    background:
        radial-gradient(130% 120% at 96% 100%, color-mix(in srgb, var(--fl-accent) 46%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 22%, transparent) 50%, transparent 82%),
        linear-gradient(148deg, var(--fl-surface) 10%, color-mix(in srgb, var(--fl-accent) 25%, var(--fl-surface)) 100%);
}

.dash-kpi-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.dash-kpi-title {
    font-size: 13px;
    font-weight: 500;
    color: var(--fl-text-body);
    letter-spacing: -0.005em;
}
.dash-kpi-cell.is-hero .dash-kpi-title {
    color: var(--fl-text);
    font-weight: 600;
}

.dash-arrow-circle {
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
    transition: background-color 0.16s ease, border-color 0.16s ease, transform 0.16s ease;
}
a.dash-kpi-cell:hover .dash-arrow-circle:not(.is-solid) {
    border-color: color-mix(in srgb, var(--fl-accent) 45%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-accent) 12%, var(--fl-surface));
}
.dash-arrow-circle.is-solid {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
    box-shadow: 0 6px 16px -6px rgba(0, 0, 0, 0.28);
}

.dash-kpi-metric {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 8px 10px;
}
.dash-kpi-num {
    font-size: 42px;
    font-weight: 600;
    line-height: 1;
    letter-spacing: -0.035em;
    color: var(--fl-text);
}
.dash-kpi-sub {
    font-size: 12px;
    font-weight: 500;
    color: var(--fl-text-sub);
    line-height: 1.3;
}
.dash-kpi-cell.is-hero .dash-kpi-sub {
    color: var(--fl-text-body);
}

/* 2) Lower 2-Column Executive Workspace (Left 6 / Right 6) */
.dash-main-workspace {
    display: grid;
    grid-template-columns: 1fr;
}
@media (min-width: 1024px) {
    .dash-main-workspace {
        grid-template-columns: repeat(12, minmax(0, 1fr));
    }
    .dash-left-col {
        grid-column: span 6 / span 6;
        border-right: 1px solid var(--fl-border);
    }
    .dash-right-col {
        grid-column: span 6 / span 6;
    }
}
@media (max-width: 1023px) {
    .dash-left-col {
        border-bottom: 1px solid var(--fl-border);
    }
}

.dash-panel-pad {
    padding: 22px 24px;
}

.dash-panel-hdr {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}
.dash-panel-title {
    margin: 0;
    font-size: 17px;
    font-weight: 600;
    color: var(--fl-text);
    letter-spacing: -0.01em;
}

/* Rounded Pill Select / Button (matches "This week v" / "Last 2 weeks v") */
.dash-pill-select,
.dash-pill-link {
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
.dash-pill-select {
    padding: 0 28px 0 13px;
    cursor: pointer;
    outline: none;
}
.dash-pill-select:hover,
.dash-pill-select:focus,
.dash-pill-link:hover {
    border-color: color-mix(in srgb, var(--fl-accent) 48%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-accent) 10%, var(--fl-surface));
}
.dash-pill-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0 13px;
    text-decoration: none;
}

/* Segmented Status Filter Pills with Circular Count Badges */
.dash-status-pills {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 7px;
    margin-top: 16px;
}
.dash-filter-pill {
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
.dash-filter-pill:hover:not(.is-active) {
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-sunken) 60%, transparent);
    color: var(--fl-text);
}
.dash-filter-badge {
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
    transition: all 0.16s ease;
}
.dark .dash-filter-badge {
    background: var(--fl-text);
    color: var(--page);
}
.dash-filter-pill.is-active {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
    font-weight: 600;
    box-shadow: 0 6px 16px -8px rgba(0, 0, 0, 0.32);
}
.dash-filter-pill.is-active .dash-filter-badge {
    background: var(--fl-surface);
    color: var(--fl-text);
}
.dark .dash-filter-pill.is-active .dash-filter-badge {
    background: var(--page);
    color: var(--fl-text);
}

/* Minimalist Category Table */
.dash-cat-head {
    display: grid;
    grid-template-columns: minmax(0, 1.85fr) 92px 62px 98px;
    align-items: center;
    gap: 10px;
    padding: 16px 12px 10px;
    border-bottom: 1px solid color-mix(in srgb, var(--fl-border) 75%, transparent);
    font-size: 11.5px;
    font-weight: 500;
    color: var(--fl-text-sub);
}
.dash-cat-rows {
    max-height: 452px;
    overflow-y: auto;
    padding-top: 4px;
}
.dash-cat-row {
    display: grid;
    grid-template-columns: minmax(0, 1.85fr) 92px 62px 98px;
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
.dash-cat-row:last-child {
    border-bottom-color: transparent;
}
.dash-cat-row:hover,
.dash-cat-row.is-active {
    background: linear-gradient(90deg,
        color-mix(in srgb, var(--fl-accent) 7%, var(--fl-surface)) 0%,
        color-mix(in srgb, var(--fl-accent) 20%, var(--fl-surface)) 54%,
        color-mix(in srgb, var(--fl-accent) 11%, var(--fl-surface)) 100%);
    border-color: color-mix(in srgb, var(--fl-accent) 30%, transparent);
    box-shadow: 0 8px 20px -12px color-mix(in srgb, var(--fl-accent) 42%, transparent);
}
.dark .dash-cat-row:hover,
.dark .dash-cat-row.is-active {
    background: linear-gradient(90deg,
        color-mix(in srgb, var(--fl-accent) 10%, var(--fl-surface)) 0%,
        color-mix(in srgb, var(--fl-accent) 28%, var(--fl-surface)) 55%,
        color-mix(in srgb, var(--fl-accent) 16%, var(--fl-surface)) 100%);
    border-color: color-mix(in srgb, var(--fl-accent) 36%, transparent);
}

.dash-cat-icon {
    width: 30px;
    height: 30px;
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
.dash-cat-row.is-active .dash-cat-icon,
.dash-cat-row:hover .dash-cat-icon {
    background: color-mix(in srgb, var(--fl-accent) 22%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--fl-accent) 38%, transparent);
}

.dash-slim-track {
    width: 36px;
    height: 4px;
    border-radius: 999px;
    background: color-mix(in srgb, var(--fl-border) 88%, transparent);
    overflow: hidden;
    flex-shrink: 0;
}
.dash-slim-fill {
    height: 100%;
    border-radius: 999px;
    background: var(--fl-accent);
}

/* Soft Refined Status Capsules (No Neon Traffic Lights) */
.dash-state-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    height: 27px;
    padding: 0 10px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 600;
    white-space: nowrap;
}
.dash-state-pill.is-soft {
    background: color-mix(in srgb, var(--fl-accent) 20%, var(--fl-surface));
    color: var(--fl-text);
    border: 1px solid color-mix(in srgb, var(--fl-accent) 34%, transparent);
}
.dark .dash-state-pill.is-soft {
    background: color-mix(in srgb, var(--fl-accent) 34%, var(--fl-surface));
    color: var(--fl-text);
    border-color: color-mix(in srgb, var(--fl-accent) 48%, transparent);
}
.dash-state-pill.is-quiet {
    background: color-mix(in srgb, var(--fl-sunken) 78%, var(--fl-surface));
    color: var(--fl-text-body);
    border: 1px solid var(--fl-border);
}

@media (max-width: 639px) {
    .dash-cat-head,
    .dash-cat-row {
        grid-template-columns: minmax(0, 1.7fr) 68px 50px 84px;
        gap: 6px;
        padding-left: 8px;
        padding-right: 8px;
    }
    .dash-slim-track { display: none; }
}

/* Right Top Panel — Ambient Vertical Column Chart */
.dash-chart-surface {
    padding: 22px 24px 18px;
    border-bottom: 1px solid var(--fl-border);
    background:
        radial-gradient(95% 92% at 68% 100%, color-mix(in srgb, var(--fl-accent) 22%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 10%, transparent) 54%, transparent 84%),
        linear-gradient(180deg, var(--fl-surface) 0%, color-mix(in srgb, var(--t-brand) 52%, var(--fl-surface)) 100%);
}
.dark .dash-chart-surface {
    background:
        radial-gradient(96% 94% at 68% 100%, color-mix(in srgb, var(--fl-accent) 40%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 18%, transparent) 55%, transparent 85%),
        linear-gradient(180deg, var(--fl-surface) 0%, color-mix(in srgb, var(--fl-accent) 19%, var(--fl-surface)) 100%);
}

/* Right Bottom Panel — 2x2 Minimalist Operations & PM Grid */
.dash-ops-surface {
    padding: 20px 24px 22px;
    background: var(--fl-surface);
}
.dash-ops-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 4px 24px;
    margin-top: 12px;
}
@media (min-width: 600px) {
    .dash-ops-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
.dash-ops-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 6px;
    border-bottom: 1px solid color-mix(in srgb, var(--fl-border) 68%, transparent);
    color: var(--fl-text);
    text-decoration: none;
    transition: background-color 0.15s ease, border-color 0.15s ease;
    border-radius: 10px 10px 0 0;
}
a.dash-ops-item:hover {
    background: color-mix(in srgb, var(--fl-sunken) 48%, transparent);
}
a.dash-ops-item:hover .dash-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}
.dash-ops-avatar {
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
</style>

<div class="pm-th space-y-6 max-w-7xl mx-auto">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <?php echo renderBreadcrumb([
            ['label' => 'หน้าหลัก', 'href' => 'index'],
            ['label' => 'Dashboard แจ้งซ่อมและครุภัณฑ์'],
        ]); ?>
        <span class="text-xs fl-t-sub pm-num">ข้อมูล ณ <?php echo htmlspecialchars(thaiDate(date('Y-m-d H:i:s'), true), ENT_QUOTES, 'UTF-8'); ?></span>
    </div>

    <?php if ($error !== ''): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <!-- SECTION 1 — Executive Asset & PM Bento Workspace -->
    <?php
    $shortCatLabels = [
        'computer'         => 'คอมฯ',
        'office'           => 'สำนักงาน',
        'vehicle'          => 'ยานพาหนะ',
        'medical'          => 'การแพทย์',
        'durable'          => 'งานบ้าน',
        'structure'        => 'โรงงาน',
        'construction'     => 'ก่อสร้าง',
        'agriculture'      => 'เกษตร',
        'electrical_radio' => 'ไฟฟ้า',
        'kitchen'          => 'เครื่องครัว',
        'advertising'      => 'โฆษณา',
        'other'            => 'อื่น ๆ',
    ];
    $dashCatJs = [];
    foreach ($assetStatsByCategory as $t) {
        $slug     = (string)$t['category'];
        $tot      = (int)$t['total'];
        $work     = (int)$t['working'];
        $rep      = (int)$t['repairing'];
        $brok     = (int)$t['broken'];
        $disp     = (int)$t['disposed'];
        $actBase  = max(1, $work + $rep + $brok);
        $readyPct = ($work + $rep + $brok) > 0 ? round(($work / $actBase) * 100, 1) : 0.0;
        $cm       = assetCategoryMeta($slug);
        $dashCatJs[] = [
            'slug'        => $slug,
            'label'       => (string)$cm['label'],
            'short_label' => $shortCatLabels[$slug] ?? mb_substr((string)$cm['label'], 0, 10),
            'icon'        => (string)$cm['icon'],
            'total'       => $tot,
            'working'     => $work,
            'repairing'   => $rep,
            'broken'      => $brok,
            'disposed'    => $disp,
            'issues'      => $rep + $brok,
            'ready_pct'   => $readyPct,
        ];
    }

    $totalOSCount = !empty($osStats) ? max(1, array_sum(array_column($osStats, 'count'))) : 0;
    $topOsName    = !empty($osStats) ? (string)$osStats[0]['os'] : '';
    $topOsCount   = !empty($osStats) ? (int)$osStats[0]['count'] : 0;
    $topOsPct     = ($totalOSCount > 0) ? round(($topOsCount / $totalOSCount) * 100) : 0;
    $osSummarySub = $topOsName !== ''
        ? ($topOsName . ' · ' . $topOsPct . '% (' . number_format($topOsCount) . ' เครื่อง)')
        : 'ดูทะเบียนหมวดคอมพิวเตอร์';
    $osAvatarIcon = $topOsName !== '' ? osIcon($topOsName) : 'fa-solid fa-desktop';

    $topKpis = [
        [
            'hero'  => true,
            'title' => 'ความพร้อมใช้งานครุภัณฑ์',
            'value' => $healthScore . '%',
            'sub'   => 'พร้อมใช้ ' . number_format($workingAssets) . ' จาก ' . number_format($activeAssetCount),
            'href'  => $canAssetView ? ('asset_list?status=' . urlencode('ใช้งานได้')) : null,
        ],
        [
            'hero'  => false,
            'title' => 'ครุภัณฑ์ทั้งหมด',
            'value' => number_format($totalAssets),
            'sub'   => number_format(count($assetStatsByCategory)) . ' หมวดในทะเบียน',
            'href'  => $canAssetView ? 'asset_list' : null,
        ],
        [
            'hero'  => false,
            'title' => 'กำลังส่งซ่อม',
            'value' => number_format($repairAssets),
            'sub'   => 'สถานะส่งซ่อมในระบบ',
            'href'  => $canAssetView ? ('asset_list?status=' . urlencode('ส่งซ่อม')) : ($canRepairManage ? 'repair_list' : null),
        ],
        [
            'hero'  => false,
            'title' => 'ชำรุด / สอบเทียบ HA',
            'value' => number_format($brokenAssets),
            'sub'   => 'รอซ่อม/จำหน่าย · HA เกิน ' . number_format((int)$pmHubMetrics['overdue_calibration_count']),
            'href'  => $canAssetView ? ('asset_list?status=' . urlencode('ชำรุด')) : null,
        ],
    ];
    ?>
    <section class="dash-exec-bento" aria-label="ภาพรวมครุภัณฑ์และแผนบำรุงรักษา">
        <!-- Top 4-Card Executive KPI Strip -->
        <div class="dash-kpi-strip">
            <?php foreach ($topKpis as $kpi):
                $kTag  = $kpi['href'] !== null ? 'a' : 'div';
                $kAttr = $kpi['href'] !== null ? (' href="' . htmlspecialchars($kpi['href'], ENT_QUOTES, 'UTF-8') . '"') : '';
                $kCls  = 'dash-kpi-cell' . ($kpi['hero'] ? ' is-hero' : '');
            ?>
            <<?php echo $kTag . $kAttr; ?> class="<?php echo $kCls; ?>">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-title"><?php echo htmlspecialchars($kpi['title'], ENT_QUOTES, 'UTF-8'); ?></span>
                    <span class="dash-arrow-circle<?php echo $kpi['hero'] ? ' is-solid' : ''; ?>" aria-hidden="true">
                        <i class="fa-solid fa-arrow-right dash-ne-arrow"></i>
                    </span>
                </div>
                <div class="dash-kpi-metric">
                    <strong class="dash-kpi-num pm-num"><?php echo htmlspecialchars($kpi['value'], ENT_QUOTES, 'UTF-8'); ?></strong>
                    <span class="dash-kpi-sub pm-num"><?php echo htmlspecialchars($kpi['sub'], ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            </<?php echo $kTag; ?>>
            <?php endforeach; ?>
        </div>

        <!-- Main 2-Column Executive Workspace (Left 6 Cols / Right 6 Cols) -->
        <div class="dash-main-workspace">
            <!-- Left Panel: Interactive Category Table -->
            <div class="dash-left-col dash-panel-pad">
                <div class="dash-panel-hdr">
                    <h2 class="dash-panel-title">ภาพรวมแยกตามหมวดครุภัณฑ์</h2>
                    <?php if (!empty($dashCatJs)): ?>
                    <div>
                        <label for="dashCatSort" class="sr-only">เรียงลำดับหมวดครุภัณฑ์</label>
                        <select id="dashCatSort" class="dash-pill-select">
                            <option value="total_desc">เรียงตามจำนวนมากสุด</option>
                            <option value="ready_desc">พร้อมใช้สูงสุด</option>
                            <option value="issue_desc">ชำรุด/ซ่อมสูงสุด</option>
                        </select>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if (empty($dashCatJs)): ?>
                <div class="fl-empty py-12 text-center">
                    <i class="fa-regular fa-folder-open text-2xl fl-t-sub mb-2 block"></i>
                    <p class="text-sm fl-t-sub">ยังไม่มีข้อมูลครุภัณฑ์ในระบบ</p>
                </div>
                <?php else: ?>
                <div class="dash-status-pills" id="dashStatusPills" role="tablist" aria-label="กรองตามสถานะครุภัณฑ์">
                    <button type="button" class="dash-filter-pill is-active" data-status-key="all" role="tab" aria-selected="true">
                        <span>ทั้งหมด</span>
                        <span class="dash-filter-badge pm-num"><?php echo number_format($totalAssets); ?></span>
                    </button>
                    <button type="button" class="dash-filter-pill" data-status-key="working" role="tab" aria-selected="false">
                        <span>ใช้งานได้</span>
                        <span class="dash-filter-badge pm-num"><?php echo number_format($workingAssets); ?></span>
                    </button>
                    <button type="button" class="dash-filter-pill" data-status-key="repairing" role="tab" aria-selected="false">
                        <span>ส่งซ่อม</span>
                        <span class="dash-filter-badge pm-num"><?php echo number_format($repairAssets); ?></span>
                    </button>
                    <button type="button" class="dash-filter-pill" data-status-key="broken" role="tab" aria-selected="false">
                        <span>ชำรุด</span>
                        <span class="dash-filter-badge pm-num"><?php echo number_format($brokenAssets); ?></span>
                    </button>
                    <button type="button" class="dash-filter-pill" data-status-key="disposed" role="tab" aria-selected="false">
                        <span>จำหน่าย</span>
                        <span class="dash-filter-badge pm-num"><?php echo number_format($disposedAssets); ?></span>
                    </button>
                </div>

                <div class="dash-cat-head">
                    <span>หมวดครุภัณฑ์</span>
                    <span>พร้อมใช้</span>
                    <span class="text-right" id="dashColCountLabel">จำนวน</span>
                    <span class="text-right">สถานะเด่น</span>
                </div>
                <div id="dashCatRows" class="dash-cat-rows scroll-clean"></div>
                <?php endif; ?>
            </div>

            <!-- Right Column: Vertical Gradient Column Chart + 2x2 Operations & PM Grid -->
            <div class="dash-right-col flex flex-col justify-between">
                <!-- Right Top: Sleek Single-Accent Vertical Column Chart -->
                <div class="dash-chart-surface">
                    <div class="dash-panel-hdr mb-2">
                        <div>
                            <h2 class="dash-panel-title">กราฟจำนวนครุภัณฑ์รายหมวด</h2>
                            <p class="text-xs fl-t-sub mt-0.5 pm-num" id="dashChartCaption">แสดงทั้งหมด · <?php echo number_format($totalAssets); ?> รายการ</p>
                        </div>
                        <?php if (!empty($dashCatJs)): ?>
                        <div>
                            <label for="dashChartMetric" class="sr-only">ตัวชี้วัดบนกราฟ</label>
                            <select id="dashChartMetric" class="dash-pill-select">
                                <option value="count">จำนวนรายการ</option>
                                <option value="ready_pct">% ความพร้อมใช้</option>
                            </select>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if (empty($dashCatJs)): ?>
                    <div class="py-12 text-center text-sm fl-t-sub">ไม่มีข้อมูลสำหรับแสดงกราฟ</div>
                    <?php else: ?>
                    <div style="position: relative; width: 100%; height: 268px;">
                        <canvas id="dashCategoryChart" aria-label="กราฟแท่งแนวตั้งแสดงจำนวนครุภัณฑ์รายหมวด" role="img"></canvas>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Right Bottom: Compact 2-Column Operations & PM Grid -->
                <div class="dash-ops-surface">
                    <div class="dash-panel-hdr">
                        <h3 class="dash-panel-title">ระบบปฏิบัติการ &amp; แผน PM</h3>
                        <?php if ($canRepairManage): ?>
                        <a href="pm_schedule" class="dash-pill-link">
                            <span>ศูนย์ PM &amp; HA</span>
                            <i class="fa-solid fa-arrow-right dash-ne-arrow" aria-hidden="true"></i>
                        </a>
                        <?php elseif ($canAssetView): ?>
                        <a href="asset_list" class="dash-pill-link">
                            <span>ทะเบียนทั้งหมด</span>
                            <i class="fa-solid fa-arrow-right dash-ne-arrow" aria-hidden="true"></i>
                        </a>
                        <?php endif; ?>
                    </div>

                    <?php
                    $pmUrl  = $canRepairManage ? 'pm_schedule?tab=pm' : null;
                    $calUrl = $canRepairManage ? 'pm_schedule?tab=calibration' : null;
                    $osUrl  = $canAssetView ? 'asset_list?category=computer' : null;
                    $opsTiles = [
                        [
                            'icon'  => 'fa-solid fa-calendar-check',
                            'title' => 'แผน PM ที่เปิดใช้งาน',
                            'sub'   => number_format((int)$pmHubMetrics['active_pm_schedules']) . ' แผนบำรุงรักษาเชิงป้องกัน',
                            'href'  => $pmUrl,
                        ],
                        [
                            'icon'  => 'fa-solid fa-clock-rotate-left',
                            'title' => 'PM เกินกำหนด / ใกล้ครบ 30 วัน',
                            'sub'   => number_format((int)$pmHubMetrics['overdue_pm_count']) . ' / ' . number_format((int)$pmHubMetrics['due_30d_pm_count']) . ' รายการ',
                            'href'  => $pmUrl,
                        ],
                        [
                            'icon'  => 'fa-solid fa-stethoscope',
                            'title' => 'สอบเทียบ HA ใกล้ครบ 30 วัน',
                            'sub'   => number_format((int)$pmHubMetrics['due_30d_calibration_count']) . ' เครื่อง · HA ' . number_format((float)$pmHubMetrics['ha_calibration_compliance'], 1) . '%',
                            'href'  => $calUrl,
                        ],
                        [
                            'icon'  => $osAvatarIcon,
                            'title' => 'ระบบปฏิบัติการคอมพิวเตอร์',
                            'sub'   => $osSummarySub,
                            'href'  => $osUrl,
                        ],
                    ];
                    ?>
                    <div class="dash-ops-grid">
                        <?php foreach ($opsTiles as $tile):
                            $tTag  = $tile['href'] !== null ? 'a' : 'div';
                            $tAttr = $tile['href'] !== null ? (' href="' . htmlspecialchars($tile['href'], ENT_QUOTES, 'UTF-8') . '"') : '';
                        ?>
                        <<?php echo $tTag . $tAttr; ?> class="dash-ops-item">
                            <span class="dash-ops-avatar" aria-hidden="true">
                                <i class="<?php echo htmlspecialchars($tile['icon'], ENT_QUOTES, 'UTF-8'); ?>"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <p class="text-xs font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($tile['title'], ENT_QUOTES, 'UTF-8'); ?></p>
                                <p class="text-xs fl-t-sub truncate pm-num mt-0.5"><?php echo htmlspecialchars($tile['sub'], ENT_QUOTES, 'UTF-8'); ?></p>
                            </div>
                            <i class="fa-solid fa-arrow-right dash-ne-arrow fl-t-sub flex-shrink-0" aria-hidden="true"></i>
                        </<?php echo $tTag; ?>>
                        <?php endforeach; ?>
                    </div>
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
    var rawItems    = <?php echo json_encode($dashCatJs ?? [], JSON_UNESCAPED_UNICODE); ?>;
    var canViewList = <?php echo $canAssetView ? 'true' : 'false'; ?>;
    if (!rawItems.length) return;

    var STATUS_META = {
        all:       { label: 'ทั้งหมด',   thaiParam: '',          total: <?php echo (int)$totalAssets; ?> },
        working:   { label: 'ใช้งานได้', thaiParam: 'ใช้งานได้', total: <?php echo (int)$workingAssets; ?> },
        repairing: { label: 'ส่งซ่อม',   thaiParam: 'ส่งซ่อม',   total: <?php echo (int)$repairAssets; ?> },
        broken:    { label: 'ชำรุด',     thaiParam: 'ชำรุด',     total: <?php echo (int)$brokenAssets; ?> },
        disposed:  { label: 'จำหน่าย',   thaiParam: 'จำหน่าย',   total: <?php echo (int)$disposedAssets; ?> }
    };

    var activeStatusKey = 'all';
    var activeSortMode  = 'total_desc';
    var activeMetric    = 'count';
    var activeSlug      = '';
    var sortedItems     = rawItems.slice();
    var catChart        = null;

    function escHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function parseRgbTuple(colorStr) {
        var s = String(colorStr || '').trim();
        var hex6 = s.match(/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i);
        if (hex6) {
            return [parseInt(hex6[1], 16), parseInt(hex6[2], 16), parseInt(hex6[3], 16)];
        }
        var hex3 = s.match(/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i);
        if (hex3) {
            return [parseInt(hex3[1] + hex3[1], 16), parseInt(hex3[2] + hex3[2], 16), parseInt(hex3[3] + hex3[3], 16)];
        }
        var rgbm = s.match(/rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)/i);
        if (rgbm) {
            return [parseInt(rgbm[1], 10), parseInt(rgbm[2], 10), parseInt(rgbm[3], 10)];
        }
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
        var surface = (cs.getPropertyValue('--surface')    || (isDark ? '#0E2227' : '#FFFFFF')).trim();
        var page    = (cs.getPropertyValue('--page')       || (isDark ? '#071417' : '#F6FAFA')).trim();
        return {
            isDark:     isDark,
            accent:     accent,
            accent2:    accent2,
            accentRgb:  parseRgbTuple(accent),
            accent2Rgb: parseRgbTuple(accent2),
            borderRgb:  parseRgbTuple(border),
            inkStrong:  strong,
            inkSubtle:  subtle,
            surface:    surface,
            page:       page
        };
    }

    function getFilteredCount(item) {
        if (activeStatusKey === 'all') return item.total;
        return Number(item[activeStatusKey] || 0);
    }

    function getMetricValue(item) {
        if (activeMetric === 'ready_pct') return Number(item.ready_pct || 0);
        return getFilteredCount(item);
    }

    function pickPeakSlug() {
        if (!sortedItems.length) return '';
        var best = sortedItems[0];
        var bestVal = getMetricValue(best);
        for (var i = 1; i < sortedItems.length; i++) {
            var v = getMetricValue(sortedItems[i]);
            if (v > bestVal) {
                bestVal = v;
                best = sortedItems[i];
            }
        }
        return best.slug;
    }

    function sortCategoryItems() {
        sortedItems = rawItems.slice().sort(function(a, b) {
            if (activeSortMode === 'ready_desc') {
                if (b.ready_pct !== a.ready_pct) return b.ready_pct - a.ready_pct;
                return getFilteredCount(b) - getFilteredCount(a);
            }
            if (activeSortMode === 'issue_desc') {
                if (b.issues !== a.issues) return b.issues - a.issues;
                return b.total - a.total;
            }
            var diff = getFilteredCount(b) - getFilteredCount(a);
            if (diff !== 0) return diff;
            return b.total - a.total;
        });
        if (!activeSlug || !sortedItems.some(function(x) { return x.slug === activeSlug; })) {
            activeSlug = pickPeakSlug();
        }
    }

    function buildDrillUrl(item) {
        var url = 'asset_list?category=' + encodeURIComponent(item.slug);
        var stParam = STATUS_META[activeStatusKey] ? STATUS_META[activeStatusKey].thaiParam : '';
        if (stParam) {
            url += '&status=' + encodeURIComponent(stParam);
        }
        return url;
    }

    function describeRowBadge(item) {
        if (activeStatusKey !== 'all') {
            var c = getFilteredCount(item);
            var pct = item.total > 0 ? Math.round((c * 100) / item.total) : 0;
            return {
                text: STATUS_META[activeStatusKey].label + ' ' + pct + '%',
                cls: c > 0 ? 'is-soft' : 'is-quiet'
            };
        }
        if (item.ready_pct >= 50 || item.issues === 0) {
            return { text: 'พร้อมใช้ดี', cls: 'is-soft' };
        }
        return { text: 'ซ่อม/ชำรุด ' + item.issues.toLocaleString(), cls: 'is-quiet' };
    }

    function renderCategoryRows() {
        var wrap = document.getElementById('dashCatRows');
        if (!wrap) return;
        var colLbl = document.getElementById('dashColCountLabel');
        if (colLbl) {
            colLbl.textContent = activeStatusKey === 'all' ? 'จำนวน' : STATUS_META[activeStatusKey].label;
        }

        wrap.innerHTML = sortedItems.map(function(item) {
            var cnt = getFilteredCount(item);
            var rPct = Math.round(item.ready_pct);
            var badge = describeRowBadge(item);
            var isAct = (item.slug === activeSlug);
            var tag = canViewList ? 'a' : 'div';
            var hrefAttr = canViewList ? (' href="' + escHtml(buildDrillUrl(item)) + '"') : '';

            return '<' + tag + hrefAttr + ' class="dash-cat-row' + (isAct ? ' is-active' : '') + '" data-slug="' + escHtml(item.slug) + '">'
                + '<div class="flex items-center gap-2.5 min-w-0">'
                +   '<span class="dash-cat-icon" aria-hidden="true"><i class="fa-solid ' + escHtml(item.icon) + '"></i></span>'
                +   '<span class="text-xs font-semibold fl-t-strong truncate" title="' + escHtml(item.label) + '">' + escHtml(item.label) + '</span>'
                + '</div>'
                + '<div class="flex items-center gap-2 pm-num">'
                +   '<span class="dash-slim-track" aria-hidden="true"><span class="dash-slim-fill" style="display:block;width:' + Math.max(4, Math.min(100, rPct)) + '%"></span></span>'
                +   '<span class="text-xs fl-t-sub">' + rPct + '%</span>'
                + '</div>'
                + '<div class="text-right text-xs font-bold fl-t-strong pm-num">' + cnt.toLocaleString() + '</div>'
                + '<div class="text-right"><span class="dash-state-pill ' + badge.cls + ' pm-num">' + escHtml(badge.text) + '</span></div>'
                + '</' + tag + '>';
        }).join('');

        wrap.querySelectorAll('.dash-cat-row').forEach(function(row) {
            row.addEventListener('mouseenter', function() {
                setActiveCategory(row.getAttribute('data-slug') || '');
            });
        });
    }

    function syncRowHighlightOnly() {
        var wrap = document.getElementById('dashCatRows');
        if (!wrap) return;
        wrap.querySelectorAll('.dash-cat-row').forEach(function(row) {
            row.classList.toggle('is-active', row.getAttribute('data-slug') === activeSlug);
        });
    }

    function setActiveCategory(slug) {
        if (!slug || slug === activeSlug) return;
        activeSlug = slug;
        syncRowHighlightOnly();
        if (catChart) {
            catChart.update('none');
        }
    }

    function updateChartCaption() {
        var cap = document.getElementById('dashChartCaption');
        if (!cap) return;
        var st = STATUS_META[activeStatusKey] || STATUS_META.all;
        if (activeMetric === 'ready_pct') {
            cap.textContent = 'อัตราความพร้อมใช้งานรายหมวด (%) · เฉลี่ยทั้ง รพ. <?php echo (int)$healthScore; ?>%';
        } else {
            cap.textContent = 'มุมมอง: ' + st.label + ' · รวม ' + Number(st.total).toLocaleString() + ' รายการ';
        }
    }

    // Custom Chart.js Plugin: Floating Pill Callout Badge above Active/Peak Bar (like "38 orders" in reference)
    var floatingCalloutPlugin = {
        id: 'dashFloatingCallout',
        afterDatasetsDraw: function(chart) {
            var idx = sortedItems.findIndex(function(x) { return x.slug === activeSlug; });
            if (idx < 0) idx = 0;
            var meta = chart.getDatasetMeta(0);
            if (!meta || !meta.data || !meta.data[idx]) return;

            var bar = meta.data[idx];
            var item = sortedItems[idx];
            if (!item) return;

            var val = getMetricValue(item);
            var text = activeMetric === 'ready_pct'
                ? (val.toFixed(1) + '% พร้อมใช้')
                : (Number(val).toLocaleString() + ' รายการ');

            var tk = readThemeTokens();
            var ctx = chart.ctx;
            var area = chart.chartArea;
            ctx.save();

            ctx.font = '600 11.5px "IBM Plex Sans Thai", "Inter", system-ui, sans-serif';
            var textW = ctx.measureText(text).width;
            var padX = 12;
            var pillW = Math.ceil(textW + padX * 2);
            var pillH = 26;
            var radius = 13;
            var triH = 5;

            var tipX = bar.x;
            var pillBottom = Math.max(area.top + pillH + 2, bar.y - 9);
            var pillTop = pillBottom - pillH;
            var halfW = pillW / 2;
            var centerX = Math.max(area.left + halfW + 2, Math.min(area.right - halfW - 2, tipX));
            var leftX = centerX - halfW;

            var pillBg   = tk.isDark ? '#FFFFFF' : tk.inkStrong;
            var pillInk  = tk.isDark ? '#071417' : '#FFFFFF';

            ctx.shadowColor = tk.isDark ? 'rgba(0, 0, 0, 0.36)' : 'rgba(8, 41, 46, 0.22)';
            ctx.shadowBlur = 12;
            ctx.shadowOffsetY = 4;
            ctx.fillStyle = pillBg;

            // Rounded capsule + pointer triangle
            ctx.beginPath();
            ctx.moveTo(leftX + radius, pillTop);
            ctx.lineTo(leftX + pillW - radius, pillTop);
            ctx.quadraticCurveTo(leftX + pillW, pillTop, leftX + pillW, pillTop + radius);
            ctx.lineTo(leftX + pillW, pillBottom - radius);
            ctx.quadraticCurveTo(leftX + pillW, pillBottom, leftX + pillW - radius, pillBottom);

            var triCenter = Math.max(leftX + radius + 5, Math.min(leftX + pillW - radius - 5, tipX));
            ctx.lineTo(triCenter + 5, pillBottom);
            ctx.lineTo(tipX, pillBottom + triH);
            ctx.lineTo(triCenter - 5, pillBottom);

            ctx.lineTo(leftX + radius, pillBottom);
            ctx.quadraticCurveTo(leftX, pillBottom, leftX, pillBottom - radius);
            ctx.lineTo(leftX, pillTop + radius);
            ctx.quadraticCurveTo(leftX, pillTop, leftX + radius, pillTop);
            ctx.closePath();
            ctx.fill();

            ctx.shadowColor = 'transparent';
            ctx.shadowBlur = 0;
            ctx.shadowOffsetY = 0;
            ctx.fillStyle = pillInk;
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(text, centerX, pillTop + (pillH / 2) + 0.5);
            ctx.restore();
        }
    };

    function makeBarFill(context) {
        var chart = context.chart;
        var area = chart.chartArea;
        var tk = readThemeTokens();
        var item = sortedItems[context.dataIndex];
        var isActive = item && item.slug === activeSlug;

        if (!area) {
            return isActive ? (tk.isDark ? '#FFFFFF' : tk.accent) : toRgba(tk.accentRgb, 0.36);
        }

        var grad = chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
        if (isActive) {
            if (tk.isDark) {
                grad.addColorStop(0, '#FFFFFF');
                grad.addColorStop(1, 'rgba(255, 255, 255, 0.90)');
            } else {
                grad.addColorStop(0, tk.accent);
                grad.addColorStop(1, toRgba(tk.accent2Rgb, 0.88));
            }
            return grad;
        }

        if (tk.isDark) {
            grad.addColorStop(0, toRgba(tk.accentRgb, 0.54));
            grad.addColorStop(1, toRgba(tk.accentRgb, 0.16));
        } else {
            grad.addColorStop(0, toRgba(tk.accentRgb, 0.42));
            grad.addColorStop(1, toRgba(tk.accentRgb, 0.13));
        }
        return grad;
    }

    function buildOrUpdateChart() {
        var canvas = document.getElementById('dashCategoryChart');
        if (!canvas || typeof Chart === 'undefined') return;
        var tk = readThemeTokens();
        var labels = sortedItems.map(function(x) { return x.short_label; });
        var values = sortedItems.map(getMetricValue);

        updateChartCaption();

        if (catChart) {
            catChart.data.labels = labels;
            catChart.data.datasets[0].data = values;
            catChart.data.datasets[0].backgroundColor = makeBarFill;
            catChart.options.scales.x.ticks.color = tk.inkSubtle;
            catChart.options.scales.y.ticks.color = tk.inkSubtle;
            catChart.options.scales.y.grid.color = toRgba(tk.borderRgb, tk.isDark ? 0.36 : 0.55);
            catChart.options.scales.y.max = activeMetric === 'ready_pct' ? 100 : undefined;
            catChart.options.plugins.tooltip.backgroundColor = tk.isDark ? 'rgba(7, 20, 23, 0.95)' : 'rgba(8, 41, 46, 0.95)';
            catChart.update();
            return;
        }

        catChart = new Chart(canvas, {
            type: 'bar',
            plugins: [floatingCalloutPlugin],
            data: {
                labels: labels,
                datasets: [{
                    data: values,
                    backgroundColor: makeBarFill,
                    borderRadius: { topLeft: 8, topRight: 8, bottomLeft: 2, bottomRight: 2 },
                    borderSkipped: false,
                    barPercentage: 0.68,
                    categoryPercentage: 0.80,
                    maxBarThickness: 32
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                layout: {
                    padding: { top: 40, right: 6, left: 2, bottom: 0 }
                },
                interaction: { mode: 'index', intersect: false },
                onHover: function(evt, elements) {
                    if (evt && evt.native && evt.native.target) {
                        evt.native.target.style.cursor = (elements.length && canViewList) ? 'pointer' : 'default';
                    }
                    if (elements.length) {
                        var hit = sortedItems[elements[0].index];
                        if (hit) setActiveCategory(hit.slug);
                    }
                },
                onClick: function(evt, elements) {
                    if (!canViewList || !elements.length) return;
                    var item = sortedItems[elements[0].index];
                    if (item) {
                        window.location.href = buildDrillUrl(item);
                    }
                },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: tk.isDark ? 'rgba(7, 20, 23, 0.95)' : 'rgba(8, 41, 46, 0.95)',
                        titleColor: '#F8FAFC',
                        bodyColor: '#E2E8F0',
                        footerColor: '#9ED6C8',
                        padding: 11,
                        cornerRadius: 11,
                        displayColors: false,
                        callbacks: {
                            title: function(ctx) {
                                var it = sortedItems[ctx[0].dataIndex];
                                return it ? it.label : ctx[0].label;
                            },
                            label: function(ctx) {
                                var it = sortedItems[ctx.dataIndex];
                                if (!it) return '';
                                return [
                                    'ทั้งหมด: ' + it.total.toLocaleString() + ' รายการ (พร้อมใช้ ' + it.ready_pct + '%)',
                                    'ใช้งานได้ ' + it.working.toLocaleString() + ' · ส่งซ่อม ' + it.repairing.toLocaleString() + ' · ชำรุด ' + it.broken.toLocaleString() + ' · จำหน่าย ' + it.disposed.toLocaleString()
                                ];
                            },
                            footer: function() {
                                return canViewList ? 'คลิกแท่งกราฟเพื่อเปิดทะเบียนหมวดนี้' : '';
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
                        max: activeMetric === 'ready_pct' ? 100 : undefined,
                        border: { display: false },
                        ticks: {
                            color: tk.inkSubtle,
                            precision: 0,
                            maxTicksLimit: 6,
                            font: { size: 11 },
                            callback: function(val) {
                                return activeMetric === 'ready_pct' ? (val + '%') : val;
                            }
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

    function refreshAll(resetPeak) {
        sortCategoryItems();
        if (resetPeak) {
            activeSlug = pickPeakSlug();
        }
        renderCategoryRows();
        buildOrUpdateChart();
    }

    refreshAll(true);

    // Status Filter Pills (ทั้งหมด | ใช้งานได้ | ส่งซ่อม | ชำรุด | จำหน่าย)
    document.querySelectorAll('#dashStatusPills .dash-filter-pill').forEach(function(pill) {
        pill.addEventListener('click', function() {
            var key = pill.getAttribute('data-status-key') || 'all';
            if (!STATUS_META[key]) return;
            activeStatusKey = key;
            document.querySelectorAll('#dashStatusPills .dash-filter-pill').forEach(function(p) {
                var on = (p === pill);
                p.classList.toggle('is-active', on);
                p.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            refreshAll(true);
        });
    });

    // Sort selector
    var sortSel = document.getElementById('dashCatSort');
    if (sortSel) {
        sortSel.addEventListener('change', function() {
            activeSortMode = sortSel.value || 'total_desc';
            refreshAll(true);
        });
    }

    // Chart metric selector (จำนวนรายการ | % ความพร้อมใช้)
    var metricSel = document.getElementById('dashChartMetric');
    if (metricSel) {
        metricSel.addEventListener('change', function() {
            activeMetric = metricSel.value || 'count';
            refreshAll(true);
        });
    }

    // Live Light / Dark & Palette Theme Observer
    if (typeof MutationObserver !== 'undefined') {
        var themeObs = new MutationObserver(function() {
            buildOrUpdateChart();
        });
        themeObs.observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-palette'] });
    }
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
