<?php
// =============================================================================
// public/repair_cost_report.php — รายงานต้นทุนซ่อมที่แท้จริง (True TCO) และ SLA / BER
// รวมต้นทุนอะไหล่ที่เบิกจ่ายจริงจากคลังช่าง + ค่าแรงซ่อมภายนอก + ค่าอะไหล่ภายนอก (ไม่ตกหล่นงานซ่อมเองใน รพ.)
// กฎเหล็ก: 0 Unicode Emojis — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Semantic Tokens
// =============================================================================
$pageTitle = 'รายงานต้นทุนงานซ่อมที่แท้จริง (True TCO) และ SLA';
require_once __DIR__ . '/../src/init.php';

requirePermission('report.cost.view');

require_once __DIR__ . '/../src/modules/repairs/repairs.php';
require_once __DIR__ . '/../src/modules/shared/fiscal_year.php';

function tcoEsc(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$_validDate = function (?string $d): ?string {
    if (!$d) return null;
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return ($dt && $dt->format('Y-m-d') === $d) ? $d : null;
};

$fiscalYears  = listFiscalYears();
$fyFilter     = isset($_GET['fy']) && ctype_digit((string)$_GET['fy']) ? (int)$_GET['fy'] : 0;
$startDate    = $_validDate($_GET['start_date'] ?? null) ?: date('Y-m-01', strtotime('-5 months'));
$endDate      = $_validDate($_GET['end_date'] ?? null) ?: date('Y-m-t');
if ($startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}

$departments     = getActiveDepartments();
$deptFilter      = isset($_GET['dept']) && ctype_digit((string)$_GET['dept']) ? (int)$_GET['dept'] : 0;
$validCategories = array_keys(assetCategories());
$categoryFilter  = in_array($_GET['category'] ?? '', $validCategories, true) ? $_GET['category'] : '';
$costedOnly      = ($_GET['scope'] ?? 'all') === 'costed';

$reportFilters = [
    'fiscal_year_id' => $fyFilter > 0 ? $fyFilter : null,
    'date_from'      => $fyFilter > 0 ? null : $startDate,
    'date_to'        => $fyFilter > 0 ? null : $endDate,
    'department_id'  => $deptFilter > 0 ? $deptFilter : null,
    'category'       => $categoryFilter !== '' ? $categoryFilter : null,
    'costed_only'    => $costedOnly,
];

$tco = repairTrueTcoReport($reportFilters);
$sla = repairSlaAndMttrMetrics([
    'date_from' => $reportFilters['date_from'],
    'date_to'   => $reportFilters['date_to'],
]);

$extCombinedTotal = bcadd(
    bcadd((string)$tco['external_labor_total'], (string)$tco['external_parts_total'], 2),
    (string)$tco['legacy_external_total'],
    2
);

// =============================================================================
// ส่งออก UTF-8 BOM CSV (?export=csv)
// =============================================================================
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $safeRow = fn(array $r): array => array_map('csvSafeCell', $r);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="repair_true_tco_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $safeRow(['รายงานต้นทุนงานซ่อมที่แท้จริง (True TCO) และ SLA โรงพยาบาลแก่งสนามนาง']));
    fputcsv($out, $safeRow(['ช่วงข้อมูล', $fyFilter > 0 ? ('ปีงบประมาณ ID #' . $fyFilter) : ($startDate . ' ถึง ' . $endDate)]));
    fputcsv($out, $safeRow(['จำนวนใบงานซ่อม', (int)$tco['repair_count']]));
    fputcsv($out, $safeRow(['ค่าอะไหล่เบิกคลังจริงรวม (บาท)', $tco['warehouse_parts_total']]));
    fputcsv($out, $safeRow(['ค่าซ่อม/อะไหล่ภายนอกรวม (บาท)', $extCombinedTotal]));
    fputcsv($out, $safeRow(['ต้นทุนซ่อมที่แท้จริงรวม True TCO (บาท)', $tco['grand_true_tco']]));
    fputcsv($out, $safeRow(['จำนวนงานเคลมในระยะรับประกัน/MA', (int)$tco['warranty_claim_count']]));
    fputcsv($out, []);
    fputcsv($out, $safeRow(['เลขที่ใบงาน', 'วันที่แจ้ง', 'รหัสครุภัณฑ์/จุดซ่อม', 'รายการ', 'หน่วยงาน', 'สถานะ', 'เคลมประกัน', 'ค่าอะไหล่คลังจริง', 'ค่าแรงภายนอก', 'ค่าอะไหล่ภายนอก', 'ต้นทุนซ่อมจริงรวม (True TCO)', 'ราคาประเมินเดิม', 'สัดส่วนต่อราคาทุน (BER %)']));

    foreach ($tco['items'] as $item) {
        $docNo    = $item['doc_no'] ?: ('R' . str_pad((string)$item['id'], 4, '0', STR_PAD_LEFT));
        $extL     = bcadd((string)($item['external_labor_cost'] ?? '0'), '0', 2);
        $extP     = bcadd((string)($item['external_parts_cost'] ?? '0'), '0', 2);
        $legExt   = (string)($item['legacy_external_cost'] ?? '0.00');
        if (bccomp($legExt, '0.00', 2) > 0 && bccomp($extL, '0.00', 2) === 0) {
            $extL = $legExt;
        }
        $aPrice   = (float)($item['asset_price'] ?? 0);
        $trueVal  = (float)$item['true_repair_cost'];
        $berPct   = $aPrice > 0 ? number_format(($trueVal * 100.0) / $aPrice, 1) . '%' : '-';

        fputcsv($out, $safeRow([
            $docNo,
            substr((string)$item['created_at'], 0, 10),
            $item['asset_code'] ?: ($item['serial_number'] ?: '-'),
            $item['model'],
            $item['department_name'],
            $item['status'],
            (int)$item['is_warranty_claim'] === 1 ? 'เคลมในประกัน/MA' : 'ทั่วไป',
            $item['warehouse_parts_cost'],
            $extL,
            $extP,
            $item['true_repair_cost'],
            $item['estimated_cost'] ?? '0.00',
            $berPct,
        ]));
    }
    fclose($out);
    exit;
}

$grandEstimatedTotal = (string)($tco['grand_estimated_total'] ?? '0.00');

$deptAnalyticsJs = array_map(static fn(array $d): array => [
    'name'                 => (string)$d['department_name'],
    'repair_count'         => (int)$d['repair_count'],
    'warehouse_parts_cost' => (float)$d['warehouse_parts_cost'],
    'external_cost'        => (float)$d['external_cost'],
    'estimated_cost'       => (float)($d['estimated_cost'] ?? 0),
    'true_tco'             => (float)$d['true_tco'],
], $tco['by_department']);

$catAnalyticsJs = array_map(static fn(array $c): array => [
    'label'          => (string)$c['category_label'],
    'repair_count'   => (int)$c['repair_count'],
    'estimated_cost' => (float)($c['estimated_cost'] ?? 0),
    'true_tco'       => (float)$c['true_tco'],
], $tco['by_category']);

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

$exportQs = http_build_query([
    'fy'         => $fyFilter ?: '',
    'start_date' => $startDate,
    'end_date'   => $endDate,
    'dept'       => $deptFilter ?: '',
    'category'   => $categoryFilter,
    'scope'      => $costedOnly ? 'costed' : 'all',
    'export'     => 'csv',
]);

include __DIR__ . '/../src/header.php';
?>

<style>
.tco-exec-bento {
    --fl-accent: var(--from);
    --fl-accent-2: var(--to);
    --fl-surface: var(--surface);
    --fl-sunken: var(--sunken);
    --fl-border: var(--border);
    --fl-text: var(--ink-strong);
    --fl-text-body: var(--ink);
    --fl-text-sub: var(--ink-subtle);

    border-radius: 20px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    box-shadow: var(--shadow-card);
    overflow: hidden;
}

.tco-bento-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px 16px;
    padding: 18px 22px;
    border-bottom: 1px solid var(--fl-border);
    background: var(--fl-surface);
}

.tco-metric-pills {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 7px;
}

.tco-metric-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    height: 34px;
    padding: 0 6px 0 13px;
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
.tco-metric-pill:hover:not(.is-active) {
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-sunken) 60%, transparent);
    color: var(--fl-text);
}
.tco-metric-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 24px;
    height: 24px;
    padding: 0 8px;
    border-radius: 999px;
    background: color-mix(in srgb, var(--fl-accent) 14%, var(--fl-sunken));
    color: var(--fl-text);
    font-size: 11px;
    font-weight: 700;
    line-height: 1;
    transition: all 0.16s ease;
}
.dark .tco-metric-badge {
    background: var(--fl-text);
    color: var(--page);
}
.tco-metric-pill.is-active {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
    font-weight: 600;
    box-shadow: 0 6px 16px -8px rgba(0, 0, 0, 0.30);
}
.tco-metric-pill.is-active .tco-metric-badge {
    background: var(--fl-surface);
    color: var(--fl-text);
}
.dark .tco-metric-pill.is-active .tco-metric-badge {
    background: var(--page);
    color: var(--fl-text);
}

.tco-charts-grid {
    display: grid;
    grid-template-columns: 1fr;
}
@media (min-width: 1024px) {
    .tco-charts-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .tco-chart-col-left {
        border-right: 1px solid var(--fl-border);
    }
}
@media (max-width: 1023px) {
    .tco-chart-col-left {
        border-bottom: 1px solid var(--fl-border);
    }
}

.tco-chart-pad {
    padding: 20px 22px;
}
.tco-chart-col-right {
    background:
        radial-gradient(96% 94% at 75% 100%, color-mix(in srgb, var(--fl-accent) 20%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 9%, transparent) 54%, transparent 84%),
        linear-gradient(180deg, var(--fl-surface) 0%, color-mix(in srgb, var(--t-brand) 44%, var(--fl-surface)) 100%);
}
.dark .tco-chart-col-right {
    background:
        radial-gradient(96% 94% at 75% 100%, color-mix(in srgb, var(--fl-accent) 36%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 16%, transparent) 55%, transparent 85%),
        linear-gradient(180deg, var(--fl-surface) 0%, color-mix(in srgb, var(--fl-accent) 16%, var(--fl-surface)) 100%);
}

.tco-chart-hdr {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 14px;
}
.tco-chart-title {
    margin: 0;
    font-size: 15px;
    font-weight: 600;
    color: var(--fl-text);
}
.tco-unit-chip {
    display: inline-flex;
    align-items: center;
    height: 26px;
    padding: 0 10px;
    border-radius: 999px;
    border: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 65%, var(--fl-surface));
    color: var(--fl-text-sub);
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
}

.tco-chart-stage {
    position: relative;
    width: 100%;
    height: 300px;
}

.tco-empty-overlay {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    height: 300px;
    padding: 24px 20px;
    border-radius: 16px;
    border: 1px dashed color-mix(in srgb, var(--fl-accent) 32%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-sunken) 45%, var(--fl-surface));
}
.tco-empty-icon {
    width: 46px;
    height: 46px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 12px;
    background: color-mix(in srgb, var(--fl-accent) 14%, var(--fl-surface));
    border: 1px solid color-mix(in srgb, var(--fl-accent) 26%, var(--fl-border));
    color: var(--heading, var(--fl-accent));
    font-size: 17px;
}

.tco-cat-viz {
    display: grid;
    grid-template-columns: 1fr;
    align-items: center;
    gap: 16px;
    height: 300px;
}
@media (min-width: 560px) {
    .tco-cat-viz {
        grid-template-columns: 196px minmax(0, 1fr);
    }
}
.tco-donut-box {
    position: relative;
    width: 196px;
    height: 196px;
    margin: 0 auto;
}
.tco-donut-center {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    pointer-events: none;
    padding: 16px;
}
.tco-cat-legend {
    max-height: 276px;
    overflow-y: auto;
    padding-right: 4px;
}
.tco-cat-legend-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 7px 10px;
    border-radius: 10px;
    border-bottom: 1px solid color-mix(in srgb, var(--fl-border) 55%, transparent);
    font-size: 12px;
    transition: background-color 0.15s ease;
}
.tco-cat-legend-row:last-child { border-bottom-color: transparent; }
.tco-cat-legend-row:hover {
    background: color-mix(in srgb, var(--fl-accent) 12%, var(--fl-surface));
}
.tco-swatch {
    width: 9px;
    height: 9px;
    border-radius: 999px;
    flex-shrink: 0;
}
</style>

<div class="pm-th max-w-7xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม', 'href' => 'repair_list'],
        ['label' => 'รายงานต้นทุนซ่อมจริง (True TCO)'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายงานต้นทุนงานซ่อมที่แท้จริง (True TCO) และ SLA</h2>
            <p class="text-sm fl-t-sub mt-0.5">รวมต้นทุนอะไหล่เบิกจากคลังช่างจริง + ค่าจ้างซ่อมภายนอกจริง เทียบกับราคาประเมินและสัดส่วนความคุ้มค่าซ่อม (BER)</p>
        </div>
        <a href="?<?php echo tcoEsc($exportQs); ?>" class="cc-btn cc-btn-primary">
            <i class="fa-solid fa-file-csv text-xs"></i> ส่งออกรายงาน CSV (UTF-8)
        </a>
    </div>

    <!-- Filter Form -->
    <div class="fl-box">
        <div class="fl-box-body">
            <form method="GET" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
                <div>
                    <label for="f_fy" class="cc-label">ปีงบประมาณ</label>
                    <select name="fy" id="f_fy" class="cc-select">
                        <option value="0">-- ตามช่วงวันที่ --</option>
                        <?php foreach ($fiscalYears as $fy): ?>
                        <option value="<?php echo (int)$fy['id']; ?>" <?php echo $fyFilter === (int)$fy['id'] ? 'selected' : ''; ?>>
                            ปีงบ พ.ศ. <?php echo (int)$fy['year_be']; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="f_start_date" class="cc-label">ตั้งแต่วันที่ (พ.ศ.)</label>
                    <input type="date" name="start_date" id="f_start_date" value="<?php echo tcoEsc($startDate); ?>" class="cc-input pm-num">
                </div>
                <div>
                    <label for="f_end_date" class="cc-label">ถึงวันที่ (พ.ศ.)</label>
                    <input type="date" name="end_date" id="f_end_date" value="<?php echo tcoEsc($endDate); ?>" class="cc-input pm-num">
                </div>
                <div>
                    <label for="f_dept" class="cc-label">หน่วยงาน</label>
                    <select name="dept" id="f_dept" class="cc-select">
                        <option value="0">ทุกหน่วยงาน</option>
                        <?php foreach ($departments as $d): ?>
                        <option value="<?php echo (int)$d['id']; ?>" <?php echo $deptFilter === (int)$d['id'] ? 'selected' : ''; ?>><?php echo tcoEsc($d['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="f_scope" class="cc-label">ขอบเขตรายการ</label>
                    <select name="scope" id="f_scope" class="cc-select">
                        <option value="all" <?php echo !$costedOnly ? 'selected' : ''; ?>>ทุกรายการ (รวมเคลมฟรี/ซ่อมเอง 0 บ.)</option>
                        <option value="costed" <?php echo $costedOnly ? 'selected' : ''; ?>>เฉพาะที่มีต้นทุนเกิดขึ้นจริง (&gt; 0 บ.)</option>
                    </select>
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary flex-1"><i class="fa-solid fa-magnifying-glass text-xs"></i> วิเคราะห์</button>
                    <a href="repair_cost_report" class="cc-btn cc-btn-ghost" title="ล้างตัวกรอง"><i class="fa-solid fa-rotate-left text-xs"></i></a>
                </div>
            </form>
        </div>
    </div>

    <!-- KPI Strip -->
    <div class="fl-kpis">
        <div class="fl-kpi fl-tone-brand">
            <div class="fl-tile"><i class="fa-solid fa-coins"></i></div>
            <div class="fl-kpi-body">
                <small>ต้นทุนซ่อมจริงรวม (True TCO)</small>
                <b class="pm-num"><?php echo number_format((float)$tco['grand_true_tco'], 2); ?></b>
                <em>บาท (จาก <?php echo number_format((int)$tco['repair_count']); ?> ใบงาน)</em>
            </div>
        </div>
        <div class="fl-kpi fl-tone-info">
            <div class="fl-tile"><i class="fa-solid fa-boxes-packing"></i></div>
            <div class="fl-kpi-body">
                <small>ค่าอะไหล่เบิกคลังช่างจริง</small>
                <b class="pm-num"><?php echo number_format((float)$tco['warehouse_parts_total'], 2); ?></b>
                <em>บาท (หักคืนคลังแล้ว)</em>
            </div>
        </div>
        <div class="fl-kpi fl-tone-warn">
            <div class="fl-tile"><i class="fa-solid fa-truck-fast"></i></div>
            <div class="fl-kpi-body">
                <small>ค่าจ้างและอะไหล่ภายนอกจริง</small>
                <b class="pm-num"><?php echo number_format((float)$extCombinedTotal, 2); ?></b>
                <em>ค่าแรง <?php echo number_format((float)$tco['external_labor_total'], 2); ?> · อะไหล่นอก <?php echo number_format((float)$tco['external_parts_total'], 2); ?></em>
            </div>
        </div>
        <div class="fl-kpi fl-tone-ok">
            <div class="fl-tile"><i class="fa-solid fa-shield-halved"></i></div>
            <div class="fl-kpi-body">
                <small>เคลมในประกัน / SLA ผ่านเกณฑ์</small>
                <b class="pm-num"><?php echo number_format((int)$tco['warranty_claim_count']); ?> งาน · <?php echo number_format((float)$sla['sla_pass_percent'], 1); ?>%</b>
                <em>MTTR เฉลี่ย <?php echo number_format((float)$sla['avg_mttr_hours'], 1); ?> ชม.</em>
            </div>
        </div>
    </div>

    <!-- Executive Bento Analytics Workspace (Department Top 10 & True Category Breakdown) -->
    <section class="tco-exec-bento" aria-label="กราฟวิเคราะห์ต้นทุนและปริมาณงานซ่อม">
        <div class="tco-bento-bar">
            <div>
                <h3 class="text-base font-bold fl-t-strong" style="margin:0;">วิเคราะห์สัดส่วนต้นทุนและปริมาณงานซ่อม</h3>
                <p class="text-xs fl-t-sub mt-0.5 pm-num" id="tcoMetricSub">
                    มุมมองเริ่มต้น: ต้นทุนซ่อมจริงรวม <?php echo number_format((float)$tco['grand_true_tco'], 2); ?> บาท · จาก <?php echo number_format((int)$tco['repair_count']); ?> ใบงาน
                </p>
            </div>
            <div class="tco-metric-pills" id="tcoMetricPills" role="tablist" aria-label="สลับตัวชี้วัดกราฟ">
                <button type="button" class="tco-metric-pill is-active" data-metric="true_tco" role="tab" aria-selected="true">
                    <span>ต้นทุนซ่อมจริง (บาท)</span>
                    <span class="tco-metric-badge pm-num"><?php echo number_format((float)$tco['grand_true_tco'], 2); ?></span>
                </button>
                <button type="button" class="tco-metric-pill" data-metric="estimated_cost" role="tab" aria-selected="false">
                    <span>ราคาประเมิน (บาท)</span>
                    <span class="tco-metric-badge pm-num"><?php echo number_format((float)$grandEstimatedTotal, 2); ?></span>
                </button>
                <button type="button" class="tco-metric-pill" data-metric="repair_count" role="tab" aria-selected="false">
                    <span>จำนวนใบงาน (งาน)</span>
                    <span class="tco-metric-badge pm-num"><?php echo number_format((int)$tco['repair_count']); ?></span>
                </button>
            </div>
        </div>

        <div class="tco-charts-grid">
            <!-- Left Chart: Top 10 Departments -->
            <div class="tco-chart-col-left tco-chart-pad">
                <div class="tco-chart-hdr">
                    <h3 class="tco-chart-title" id="tcoDeptTitle">ต้นทุนซ่อมจริงแยกตามหน่วยงาน (Top 10)</h3>
                    <span class="tco-unit-chip pm-num" id="tcoDeptChip"><?php echo number_format(count($deptAnalyticsJs)); ?> หน่วยงาน</span>
                </div>
                <div class="tco-chart-stage">
                    <div id="tcoDeptCanvasWrap" style="position:relative;width:100%;height:300px;">
                        <canvas id="tcoDeptChart" aria-label="กราฟแท่งแนวนอนแสดงข้อมูลงานซ่อมแยกตามหน่วยงาน" role="img"></canvas>
                    </div>
                    <div id="tcoDeptEmpty" class="tco-empty-overlay hidden" hidden>
                        <span class="tco-empty-icon" aria-hidden="true"><i class="fa-solid fa-coins"></i></span>
                        <p class="text-sm font-bold fl-t-strong" id="tcoDeptEmptyTitle">ยังไม่มีข้อมูลต้นทุนซ่อมจริงในตัวกรองนี้ (0.00 บาท)</p>
                        <p class="text-xs fl-t-sub mt-1 max-w-md pm-num" id="tcoDeptEmptyDesc"></p>
                        <?php if ((int)$tco['repair_count'] > 0): ?>
                        <button type="button" class="cc-btn cc-btn-primary cc-btn-sm mt-3 tco-switch-count-btn">
                            <i class="fa-solid fa-chart-simple text-xs"></i>
                            <span>สลับดูตามจำนวนใบงาน (<?php echo number_format((int)$tco['repair_count']); ?> งาน)</span>
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Right Chart: True Asset Category / System Type Breakdown -->
            <div class="tco-chart-col-right tco-chart-pad">
                <div class="tco-chart-hdr">
                    <h3 class="tco-chart-title" id="tcoCatTitle">ต้นทุนซ่อมจริงแยกตามหมวดครุภัณฑ์ / ระบบงาน</h3>
                    <span class="tco-unit-chip pm-num" id="tcoCatChip"><?php echo number_format(count($catAnalyticsJs)); ?> หมวด</span>
                </div>
                <div class="tco-chart-stage">
                    <div id="tcoCatVizWrap" class="tco-cat-viz">
                        <div class="tco-donut-box">
                            <canvas id="tcoCatChart" aria-label="กราฟโดนัทแสดงสัดส่วนงานซ่อมแยกตามหมวดครุภัณฑ์และระบบงาน" role="img"></canvas>
                            <div class="tco-donut-center">
                                <strong class="text-lg font-bold fl-t-strong pm-num leading-tight" id="tcoCatCenterVal">0</strong>
                                <span class="text-[11px] fl-t-sub mt-0.5" id="tcoCatCenterSub">รวมทั้งหมด</span>
                            </div>
                        </div>
                        <div id="tcoCatLegendList" class="tco-cat-legend scroll-clean"></div>
                    </div>
                    <div id="tcoCatEmpty" class="tco-empty-overlay hidden" hidden>
                        <span class="tco-empty-icon" aria-hidden="true"><i class="fa-solid fa-layer-group"></i></span>
                        <p class="text-sm font-bold fl-t-strong" id="tcoCatEmptyTitle">ยังไม่มีข้อมูลต้นทุนซ่อมจริงในตัวกรองนี้ (0.00 บาท)</p>
                        <p class="text-xs fl-t-sub mt-1 max-w-md pm-num" id="tcoCatEmptyDesc"></p>
                        <?php if ((int)$tco['repair_count'] > 0): ?>
                        <button type="button" class="cc-btn cc-btn-primary cc-btn-sm mt-3 tco-switch-count-btn">
                            <i class="fa-solid fa-chart-pie text-xs"></i>
                            <span>สลับดูตามจำนวนใบงาน (<?php echo number_format((int)$tco['repair_count']); ?> งาน)</span>
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Department Breakdown Summary -->
    <?php if (!empty($tco['by_department'])): ?>
    <div class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-sitemap fl-t-brand"></i> สรุปต้นทุนและปริมาณงานแยกตามหน่วยงาน</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[740px]">
                <thead>
                    <tr>
                        <th>หน่วยงาน</th>
                        <th class="fl-num">จำนวนใบงาน</th>
                        <th class="fl-num">ราคาประเมิน (บาท)</th>
                        <th class="fl-num">ค่าอะไหล่คลังจริง (บาท)</th>
                        <th class="fl-num">ค่าจ้างซ่อมภายนอก (บาท)</th>
                        <th class="fl-num">ต้นทุนซ่อมจริงรวม (บาท)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tco['by_department'] as $dRow): ?>
                    <tr>
                        <td class="font-semibold fl-t-strong"><?php echo tcoEsc($dRow['department_name']); ?></td>
                        <td class="pm-num-r"><?php echo number_format((int)$dRow['repair_count']); ?></td>
                        <td class="pm-num-r fl-t-sub"><?php echo number_format((float)($dRow['estimated_cost'] ?? 0), 2); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$dRow['warehouse_parts_cost'], 2); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$dRow['external_cost'], 2); ?></td>
                        <td class="pm-num-r font-bold fl-t-strong"><?php echo number_format((float)$dRow['true_tco'], 2); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- Ticket Detail Table -->
    <div class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-table-list fl-t-brand"></i> รายละเอียดใบงานซ่อมรายใบ (<?php echo number_format(count($tco['items'])); ?> รายการ)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[980px]">
                <thead>
                    <tr>
                        <th>เลขที่ใบงาน / วันที่</th>
                        <th>ครุภัณฑ์ / จุดซ่อม</th>
                        <th>หน่วยงาน</th>
                        <th>สถานะ</th>
                        <th class="fl-num">อะไหล่คลังจริง</th>
                        <th class="fl-num">ซ่อมภายนอกจริง</th>
                        <th class="fl-num">ต้นทุนจริงรวม (TCO)</th>
                        <th class="fl-num">ราคาประเมิน</th>
                        <th>ความคุ้มค่า (BER)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($tco['items'])): ?>
                    <tr>
                        <td colspan="9">
                            <div class="fl-empty"><i class="fa-regular fa-folder-open"></i><b>ไม่พบข้อมูลใบงานซ่อมในช่วงที่เลือก</b></div>
                        </td>
                    </tr>
                    <?php else: foreach ($tco['items'] as $it):
                        $docNo   = $it['doc_no'] ?: ('#R' . str_pad((string)$it['id'], 4, '0', STR_PAD_LEFT));
                        $sTone   = $repairToneMap[$it['status']] ?? 'fl-tone-neutral';
                        $extCost = bcadd(
                            bcadd((string)($it['external_labor_cost'] ?? '0'), (string)($it['external_parts_cost'] ?? '0'), 2),
                            (string)($it['legacy_external_cost'] ?? '0'),
                            2
                        );
                        $aPrice  = (float)($it['asset_price'] ?? 0);
                        $trueVal = (float)$it['true_repair_cost'];
                        $ber     = $aPrice > 0 ? round(($trueVal * 100.0) / $aPrice, 1) : null;
                    ?>
                    <tr>
                        <td class="whitespace-nowrap">
                            <p class="text-xs font-mono font-semibold fl-t-strong"><?php echo tcoEsc($docNo); ?></p>
                            <p class="text-xs fl-t-sub"><?php echo tcoEsc(thaiDate($it['created_at'], false)); ?></p>
                        </td>
                        <td>
                            <p class="text-sm font-semibold fl-t-strong"><?php echo tcoEsc($it['model']); ?></p>
                            <p class="text-xs fl-t-sub font-mono">
                                <?php echo tcoEsc($it['asset_code'] ?: ($it['serial_number'] ?: '-')); ?>
                                <?php if ((int)$it['is_warranty_claim'] === 1): ?>
                                <span class="fl-status fl-tone-ok text-[10px] ml-1"><i class="fa-solid fa-shield-halved"></i> เคลมประกัน/MA</span>
                                <?php endif; ?>
                            </p>
                        </td>
                        <td><?php echo tcoEsc($it['department_name']); ?></td>
                        <td><span class="fl-status <?php echo $sTone; ?>"><?php echo tcoEsc($it['status']); ?></span></td>
                        <td class="pm-num-r <?php echo (float)$it['warehouse_parts_cost'] > 0 ? 'font-semibold fl-t-brand' : 'fl-t-sub'; ?>">
                            <?php echo number_format((float)$it['warehouse_parts_cost'], 2); ?>
                        </td>
                        <td class="pm-num-r"><?php echo number_format((float)$extCost, 2); ?></td>
                        <td class="pm-num-r font-bold fl-t-strong"><?php echo number_format($trueVal, 2); ?></td>
                        <td class="pm-num-r fl-t-sub"><?php echo $it['estimated_cost'] !== null ? number_format((float)$it['estimated_cost'], 2) : '-'; ?></td>
                        <td class="whitespace-nowrap">
                            <?php if ($ber !== null && $ber >= 50): ?>
                                <span class="fl-status fl-tone-bad pm-num" title="ต้นทุนซ่อมครั้งเดียวเกิน 50% ของราคาซื้อ ควรพิจารณาความคุ้มค่าหรือจำหน่าย">
                                    <i class="fa-solid fa-triangle-exclamation"></i> <?php echo $ber; ?>% (ไม่คุ้มซ่อม)
                                </span>
                            <?php elseif ($ber !== null && $ber > 0): ?>
                                <span class="fl-status fl-tone-neutral pm-num"><?php echo $ber; ?>%</span>
                            <?php else: ?>
                                <span class="text-xs fl-t-sub">-</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
                <?php if (!empty($tco['items'])): ?>
                <tfoot>
                    <tr>
                        <td colspan="4" class="text-right font-bold">รวมทั้งสิ้น</td>
                        <td class="pm-num-r font-bold"><?php echo number_format((float)$tco['warehouse_parts_total'], 2); ?></td>
                        <td class="pm-num-r font-bold"><?php echo number_format((float)$extCombinedTotal, 2); ?></td>
                        <td class="pm-num-r font-bold fl-t-brand"><?php echo number_format((float)$tco['grand_true_tco'], 2); ?></td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </div>
</div>

<script src="assets/js/chart.umd.min.js?v=<?php echo file_exists(__DIR__ . '/assets/js/chart.umd.min.js') ? filemtime(__DIR__ . '/assets/js/chart.umd.min.js') : '1'; ?>"></script>
<script>
(function() {
    var deptRaw = <?php echo json_encode($deptAnalyticsJs, JSON_UNESCAPED_UNICODE); ?>;
    var catRaw  = <?php echo json_encode($catAnalyticsJs, JSON_UNESCAPED_UNICODE); ?>;
    var totalTicketCount = <?php echo (int)$tco['repair_count']; ?>;

    var METRIC_META = {
        true_tco: {
            deptTitle: 'ต้นทุนซ่อมจริงแยกตามหน่วยงาน (Top 10)',
            catTitle:  'ต้นทุนซ่อมจริงแยกตามหมวดครุภัณฑ์ / ระบบงาน',
            unit:      'บาท',
            isMoney:   true,
            emptyTitle:'ยังไม่มีข้อมูลต้นทุนซ่อมจริงในตัวกรองนี้ (0.00 บาท)',
            emptyDesc: totalTicketCount > 0
                ? ('พบใบงานซ่อม ' + totalTicketCount.toLocaleString() + ' รายการในช่วงเวลานี้ แต่ยังไม่มีการบันทึกค่าอะไหล่คลังหรือค่าจ้างซ่อมภายนอก')
                : 'ไม่พบใบงานซ่อมในช่วงเวลาหรือตัวกรองที่เลือก'
        },
        estimated_cost: {
            deptTitle: 'ราคาประเมินก่อนซ่อมแยกตามหน่วยงาน (Top 10)',
            catTitle:  'ราคาประเมินก่อนซ่อมแยกตามหมวดครุภัณฑ์ / ระบบงาน',
            unit:      'บาท',
            isMoney:   true,
            emptyTitle:'ยังไม่มีข้อมูลราคาประเมินในตัวกรองนี้ (0.00 บาท)',
            emptyDesc: totalTicketCount > 0
                ? ('พบใบงานซ่อม ' + totalTicketCount.toLocaleString() + ' รายการในช่วงเวลานี้ แต่ยังไม่มีการบันทึกราคาประเมินก่อนซ่อม')
                : 'ไม่พบใบงานซ่อมในช่วงเวลาหรือตัวกรองที่เลือก'
        },
        repair_count: {
            deptTitle: 'จำนวนใบงานซ่อมแยกตามหน่วยงาน (Top 10)',
            catTitle:  'สัดส่วนใบงานซ่อมแยกตามหมวดครุภัณฑ์ / ระบบงาน',
            unit:      'งาน',
            isMoney:   false,
            emptyTitle:'ไม่พบข้อมูลใบงานซ่อมในช่วงที่เลือก (0 งาน)',
            emptyDesc: 'ลองขยายช่วงวันที่หรือล้างตัวกรองเพื่อดูข้อมูล'
        }
    };

    var activeMetric  = 'true_tco';
    var activeDeptIdx = 0;
    var topDepts      = [];
    var topCats       = [];
    var deptChart     = null;
    var catChart      = null;

    function escHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function setHidden(el, hide) {
        if (!el) return;
        el.hidden = !!hide;
        el.classList.toggle('hidden', !!hide);
    }

    function fmtVal(val, isMoney) {
        var n = Number(val || 0);
        if (isMoney) {
            return n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        return Math.round(n).toLocaleString('en-US');
    }

    function fmtCompactMoney(n) {
        var v = Number(n || 0);
        if (v >= 1000000) return (v / 1000000).toFixed(1) + 'M';
        if (v >= 10000) return (v / 1000).toFixed(1) + 'k';
        return v.toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    }

    function parseRgb(colorStr) {
        var s = String(colorStr || '').trim();
        var h6 = s.match(/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i);
        if (h6) return [parseInt(h6[1], 16), parseInt(h6[2], 16), parseInt(h6[3], 16)];
        var h3 = s.match(/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i);
        if (h3) return [parseInt(h3[1] + h3[1], 16), parseInt(h3[2] + h3[2], 16), parseInt(h3[3] + h3[3], 16)];
        var rm = s.match(/rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)/i);
        if (rm) return [parseInt(rm[1], 10), parseInt(rm[2], 10), parseInt(rm[3], 10)];
        return [20, 98, 107];
    }

    function toRgba(rgb, a) {
        return 'rgba(' + rgb[0] + ', ' + rgb[1] + ', ' + rgb[2] + ', ' + a + ')';
    }

    function mixRgb(a, b, t) {
        return [
            Math.round(a[0] + (b[0] - a[0]) * t),
            Math.round(a[1] + (b[1] - a[1]) * t),
            Math.round(a[2] + (b[2] - a[2]) * t)
        ];
    }

    function readTokens() {
        var isDark = document.documentElement.classList.contains('dark');
        var cs = getComputedStyle(document.documentElement);
        var accent  = (cs.getPropertyValue('--from')       || (isDark ? '#7EC4C8' : '#14626B')).trim();
        var accent2 = (cs.getPropertyValue('--to')         || (isDark ? '#88BBAE' : '#2B6E63')).trim();
        var gold    = (cs.getPropertyValue('--accent-gold')|| (isDark ? '#E8CF8F' : '#B8892F')).trim();
        var strong  = (cs.getPropertyValue('--ink-strong') || (isDark ? '#F2FAFA' : '#08292E')).trim();
        var subtle  = (cs.getPropertyValue('--ink-subtle') || (isDark ? '#82A7AB' : '#5D7B82')).trim();
        var border  = (cs.getPropertyValue('--border')     || (isDark ? '#21464F' : '#D5E6E8')).trim();
        var surface = (cs.getPropertyValue('--surface')    || (isDark ? '#0E2227' : '#FFFFFF')).trim();

        var c1 = parseRgb(accent);
        var c2 = parseRgb(accent2);
        var cg = parseRgb(gold);
        var cb = parseRgb(subtle);

        // Harmonious Executive Tonal Palette derived from active theme tokens (0 loud rainbow hues)
        var donutColors = [
            toRgba(c1, isDark ? 0.96 : 0.94),
            toRgba(mixRgb(c1, c2, 0.5), isDark ? 0.86 : 0.84),
            toRgba(c2, isDark ? 0.78 : 0.76),
            toRgba(mixRgb(c1, cg, 0.55), isDark ? 0.82 : 0.80),
            toRgba(cg, isDark ? 0.78 : 0.76),
            toRgba(mixRgb(c1, cb, 0.40), isDark ? 0.72 : 0.68),
            toRgba(mixRgb(c2, cb, 0.55), isDark ? 0.64 : 0.60),
            toRgba(cb, isDark ? 0.54 : 0.50),
            toRgba(c1, isDark ? 0.42 : 0.38),
            toRgba(c2, isDark ? 0.32 : 0.28)
        ];

        return {
            isDark:      isDark,
            accent:      accent,
            accentRgb:   c1,
            accent2Rgb:  c2,
            borderRgb:   parseRgb(border),
            inkStrong:   strong,
            inkSubtle:   subtle,
            surface:     surface,
            donutColors: donutColors
        };
    }

    function makeDeptBarFill(context) {
        var chart = context.chart;
        var area  = chart.chartArea;
        var tk    = readTokens();
        var isPeak = (context.dataIndex === activeDeptIdx);
        if (!area) {
            return isPeak ? (tk.isDark ? '#FFFFFF' : tk.accent) : toRgba(tk.accentRgb, 0.42);
        }
        var grad = chart.ctx.createLinearGradient(area.left, 0, area.right, 0);
        if (isPeak) {
            if (tk.isDark) {
                grad.addColorStop(0, toRgba(tk.accentRgb, 0.75));
                grad.addColorStop(1, '#FFFFFF');
            } else {
                grad.addColorStop(0, toRgba(tk.accent2Rgb, 0.88));
                grad.addColorStop(1, tk.accent);
            }
            return grad;
        }
        grad.addColorStop(0, toRgba(tk.accentRgb, tk.isDark ? 0.22 : 0.18));
        grad.addColorStop(1, toRgba(tk.accentRgb, tk.isDark ? 0.58 : 0.48));
        return grad;
    }

    function prepareMetricSlices() {
        var sortedD = deptRaw.slice().sort(function(a, b) {
            var diff = Number(b[activeMetric] || 0) - Number(a[activeMetric] || 0);
            return diff !== 0 ? diff : (b.repair_count - a.repair_count);
        });
        topDepts = sortedD.slice(0, 10);
        activeDeptIdx = 0;

        var sortedC = catRaw.slice().sort(function(a, b) {
            var diff = Number(b[activeMetric] || 0) - Number(a[activeMetric] || 0);
            return diff !== 0 ? diff : (b.repair_count - a.repair_count);
        });
        if (sortedC.length > 8) {
            var head = sortedC.slice(0, 7);
            var tail = sortedC.slice(7);
            var otherObj = { label: 'หมวดอื่น ๆ รวม (' + tail.length + ' หมวด)', repair_count: 0, estimated_cost: 0, true_tco: 0 };
            tail.forEach(function(x) {
                otherObj.repair_count   += Number(x.repair_count || 0);
                otherObj.estimated_cost += Number(x.estimated_cost || 0);
                otherObj.true_tco       += Number(x.true_tco || 0);
            });
            head.push(otherObj);
            topCats = head;
        } else {
            topCats = sortedC;
        }
    }

    function renderAnalytics() {
        var m = METRIC_META[activeMetric] || METRIC_META.true_tco;
        prepareMetricSlices();

        var deptSum = deptRaw.reduce(function(s, x) { return s + Number(x[activeMetric] || 0); }, 0);
        var catSum  = catRaw.reduce(function(s, x)  { return s + Number(x[activeMetric] || 0); }, 0);

        document.getElementById('tcoDeptTitle').textContent = m.deptTitle;
        document.getElementById('tcoCatTitle').textContent  = m.catTitle;
        document.getElementById('tcoMetricSub').textContent =
            'กำลังแสดง: ' + m.deptTitle.replace(' (Top 10)', '') + ' · รวมทั้งสิ้น ' + fmtVal(deptSum, m.isMoney) + ' ' + m.unit;

        var tk = readTokens();

        // 1) Left Department Chart vs Zero-Sum Empty State
        var deptCanvasWrap = document.getElementById('tcoDeptCanvasWrap');
        var deptEmpty      = document.getElementById('tcoDeptEmpty');
        if (deptSum <= 0 || !topDepts.length || typeof Chart === 'undefined') {
            setHidden(deptCanvasWrap, true);
            setHidden(deptEmpty, false);
            document.getElementById('tcoDeptEmptyTitle').textContent = m.emptyTitle;
            document.getElementById('tcoDeptEmptyDesc').textContent  = m.emptyDesc;
        } else {
            setHidden(deptEmpty, true);
            setHidden(deptCanvasWrap, false);

            var dLabels = topDepts.map(function(d) {
                return d.name.length > 22 ? (d.name.slice(0, 21) + '...') : d.name;
            });
            var dVals = topDepts.map(function(d) { return Number(d[activeMetric] || 0); });

            if (deptChart) {
                deptChart.data.labels = dLabels;
                deptChart.data.datasets[0].data = dVals;
                deptChart.data.datasets[0].backgroundColor = makeDeptBarFill;
                deptChart.options.scales.x.ticks.color = tk.inkSubtle;
                deptChart.options.scales.x.grid.color = toRgba(tk.borderRgb, tk.isDark ? 0.35 : 0.55);
                deptChart.options.scales.y.ticks.color = tk.inkStrong;
                deptChart.options.plugins.tooltip.backgroundColor = tk.isDark ? 'rgba(7, 20, 23, 0.95)' : 'rgba(8, 41, 46, 0.95)';
                deptChart.update();
            } else {
                deptChart = new Chart(document.getElementById('tcoDeptChart'), {
                    type: 'bar',
                    data: {
                        labels: dLabels,
                        datasets: [{
                            data: dVals,
                            backgroundColor: makeDeptBarFill,
                            borderRadius: 7,
                            borderSkipped: false,
                            maxBarThickness: 22
                        }]
                    },
                    options: {
                        indexAxis: 'y',
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: { mode: 'nearest', axis: 'y', intersect: false },
                        onHover: function(evt, els) {
                            if (els.length && els[0].index !== activeDeptIdx) {
                                activeDeptIdx = els[0].index;
                                deptChart.update('none');
                            }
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
                                    title: function(ctx) {
                                        var d = topDepts[ctx[0].dataIndex];
                                        return d ? d.name : ctx[0].label;
                                    },
                                    label: function(ctx) {
                                        var d = topDepts[ctx.dataIndex];
                                        if (!d) return '';
                                        return [
                                            'จำนวนใบงาน: ' + d.repair_count.toLocaleString() + ' งาน',
                                            'ต้นทุนซ่อมจริง (TCO): ' + fmtVal(d.true_tco, true) + ' บาท',
                                            'อะไหล่คลัง ' + fmtVal(d.warehouse_parts_cost, true) + ' · ซ่อมนอก ' + fmtVal(d.external_cost, true) + ' บาท',
                                            'ราคาประเมิน: ' + fmtVal(d.estimated_cost, true) + ' บาท'
                                        ];
                                    }
                                }
                            }
                        },
                        scales: {
                            x: {
                                beginAtZero: true,
                                border: { display: false },
                                ticks: {
                                    color: tk.inkSubtle,
                                    precision: m.isMoney ? undefined : 0,
                                    font: { size: 11 }
                                },
                                grid: { color: toRgba(tk.borderRgb, tk.isDark ? 0.35 : 0.55) }
                            },
                            y: {
                                border: { display: false },
                                ticks: { color: tk.inkStrong, font: { size: 12, weight: '500' } },
                                grid: { display: false }
                            }
                        }
                    }
                });
            }
        }

        // 2) Right Category Doughnut + Ranked Breakdown vs Zero-Sum Empty State
        var catVizWrap = document.getElementById('tcoCatVizWrap');
        var catEmpty   = document.getElementById('tcoCatEmpty');
        if (catSum <= 0 || !topCats.length || typeof Chart === 'undefined') {
            setHidden(catVizWrap, true);
            setHidden(catEmpty, false);
            document.getElementById('tcoCatEmptyTitle').textContent = m.emptyTitle;
            document.getElementById('tcoCatEmptyDesc').textContent  = m.emptyDesc;
        } else {
            setHidden(catEmpty, true);
            setHidden(catVizWrap, false);

            var cLabels = topCats.map(function(c) { return c.label; });
            var cVals   = topCats.map(function(c) { return Number(c[activeMetric] || 0); });
            var colors  = cVals.map(function(_, idx) { return tk.donutColors[idx % tk.donutColors.length]; });

            document.getElementById('tcoCatCenterVal').textContent = m.isMoney ? fmtCompactMoney(catSum) : fmtVal(catSum, false);
            document.getElementById('tcoCatCenterSub').textContent = m.isMoney ? 'บาท (รวม)' : 'ใบงานทั้งหมด';

            var legendEl = document.getElementById('tcoCatLegendList');
            if (legendEl) {
                legendEl.innerHTML = topCats.map(function(c, idx) {
                    var val = Number(c[activeMetric] || 0);
                    var pct = catSum > 0 ? ((val * 100) / catSum).toFixed(1) : '0.0';
                    return '<div class="tco-cat-legend-row">'
                        + '<div class="flex items-center gap-2 min-w-0">'
                        +   '<span class="tco-swatch" style="background:' + colors[idx] + '"></span>'
                        +   '<span class="font-medium fl-t-strong truncate" title="' + escHtml(c.label) + '">' + escHtml(c.label) + '</span>'
                        + '</div>'
                        + '<div class="text-right flex-shrink-0 pm-num">'
                        +   '<strong class="fl-t-strong">' + fmtVal(val, m.isMoney) + '</strong>'
                        +   '<span class="fl-t-sub ml-1">(' + pct + '%)</span>'
                        + '</div>'
                        + '</div>';
                }).join('');
            }

            if (catChart) {
                catChart.data.labels = cLabels;
                catChart.data.datasets[0].data = cVals;
                catChart.data.datasets[0].backgroundColor = colors;
                catChart.data.datasets[0].borderColor = tk.surface;
                catChart.options.plugins.tooltip.backgroundColor = tk.isDark ? 'rgba(7, 20, 23, 0.95)' : 'rgba(8, 41, 46, 0.95)';
                catChart.update();
            } else {
                catChart = new Chart(document.getElementById('tcoCatChart'), {
                    type: 'doughnut',
                    data: {
                        labels: cLabels,
                        datasets: [{
                            data: cVals,
                            backgroundColor: colors,
                            borderColor: tk.surface,
                            borderWidth: 3,
                            hoverOffset: 5
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        cutout: '70%',
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                backgroundColor: tk.isDark ? 'rgba(7, 20, 23, 0.95)' : 'rgba(8, 41, 46, 0.95)',
                                titleColor: '#F8FAFC',
                                bodyColor: '#E2E8F0',
                                padding: 10,
                                cornerRadius: 10,
                                callbacks: {
                                    label: function(ctx) {
                                        var c = topCats[ctx.dataIndex];
                                        if (!c) return '';
                                        var val = Number(ctx.raw || 0);
                                        var pct = catSum > 0 ? ((val * 100) / catSum).toFixed(1) : '0.0';
                                        return [
                                            ' ' + fmtVal(val, m.isMoney) + ' ' + m.unit + ' (' + pct + '%)',
                                            ' จำนวนรวม ' + c.repair_count.toLocaleString() + ' งาน · TCO ' + fmtVal(c.true_tco, true) + ' บ.'
                                        ];
                                    }
                                }
                            }
                        }
                    }
                });
            }
        }
    }

    function switchMetric(metricKey) {
        if (!METRIC_META[metricKey]) return;
        activeMetric = metricKey;
        document.querySelectorAll('#tcoMetricPills .tco-metric-pill').forEach(function(btn) {
            var on = (btn.getAttribute('data-metric') === metricKey);
            btn.classList.toggle('is-active', on);
            btn.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        renderAnalytics();
    }

    document.querySelectorAll('#tcoMetricPills .tco-metric-pill').forEach(function(btn) {
        btn.addEventListener('click', function() {
            switchMetric(btn.getAttribute('data-metric') || 'true_tco');
        });
    });

    document.querySelectorAll('.tco-switch-count-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            switchMetric('repair_count');
        });
    });

    renderAnalytics();

    if (typeof MutationObserver !== 'undefined') {
        var obs = new MutationObserver(function() {
            renderAnalytics();
        });
        obs.observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-palette'] });
    }
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
