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

$deptLabels = array_map(fn($d) => $d['department_name'], array_slice($tco['by_department'], 0, 10));
$deptValues = array_map(fn($d) => (float)$d['true_tco'], array_slice($tco['by_department'], 0, 10));
$catLabels  = array_map(fn($c) => $c['category_label'], array_slice($tco['by_category'], 0, 10));
$catValues  = array_map(fn($c) => (float)$c['true_tco'], array_slice($tco['by_category'], 0, 10));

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

    <!-- Charts -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <div class="fl-box" style="margin-top:0;">
            <div class="fl-box-head"><h3>ต้นทุนซ่อมจริงแยกตามหน่วยงาน (Top 10)</h3></div>
            <div class="fl-box-body">
                <?php if (empty($deptLabels)): ?>
                    <div class="fl-empty py-8"><i class="fa-solid fa-chart-pie"></i><p>ไม่มีข้อมูลในช่วงที่เลือก</p></div>
                <?php else: ?>
                    <canvas id="tcoDeptChart" height="170"></canvas>
                <?php endif; ?>
            </div>
        </div>
        <div class="fl-box" style="margin-top:0;">
            <div class="fl-box-head"><h3>ต้นทุนซ่อมจริงแยกตามหมวดครุภัณฑ์/ระบบ</h3></div>
            <div class="fl-box-body">
                <?php if (empty($catLabels)): ?>
                    <div class="fl-empty py-8"><i class="fa-solid fa-chart-bar"></i><p>ไม่มีข้อมูลในช่วงที่เลือก</p></div>
                <?php else: ?>
                    <canvas id="tcoCatChart" height="170"></canvas>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Department Breakdown Summary -->
    <?php if (!empty($tco['by_department'])): ?>
    <div class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-sitemap fl-t-brand"></i> สรุปต้นทุนแยกตามหน่วยงาน</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[680px]">
                <thead>
                    <tr>
                        <th>หน่วยงาน</th>
                        <th class="fl-num">จำนวนใบงาน</th>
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
    if (typeof Chart === 'undefined') return;
    var cs = getComputedStyle(document.documentElement);
    var ink = (cs.getPropertyValue('--ink') || '#1E293B').trim();
    var sub = (cs.getPropertyValue('--ink-subtle') || '#64748B').trim();
    var bd  = (cs.getPropertyValue('--border') || '#E2E8F0').trim();
    var br  = (cs.getPropertyValue('--from') || '#14626B').trim();
    var ok  = (cs.getPropertyValue('--ok-soft-ink') || '#0F766E').trim();
    var wn  = (cs.getPropertyValue('--warn-soft-ink') || '#B45309').trim();
    var dg  = (cs.getPropertyValue('--danger-soft-ink') || '#BE123C').trim();
    var pal = [br, ok, wn, dg, '#2563eb', '#7c3aed', '#0891b2', '#4f46e5', '#059669', '#d97706'];

    var dEl = document.getElementById('tcoDeptChart');
    if (dEl) {
        new Chart(dEl, {
            type: 'bar',
            data: {
                labels: <?php echo json_encode($deptLabels, JSON_UNESCAPED_UNICODE); ?>,
                datasets: [{ label: 'True TCO (บาท)', data: <?php echo json_encode($deptValues); ?>, backgroundColor: br, borderRadius: 6 }]
            },
            options: {
                indexAxis: 'y',
                plugins: { legend: { display: false } },
                scales: {
                    x: { beginAtZero: true, ticks: { color: sub }, grid: { color: bd } },
                    y: { ticks: { color: ink }, grid: { display: false } }
                }
            }
        });
    }

    var cEl = document.getElementById('tcoCatChart');
    if (cEl) {
        new Chart(cEl, {
            type: 'doughnut',
            data: {
                labels: <?php echo json_encode($catLabels, JSON_UNESCAPED_UNICODE); ?>,
                datasets: [{ data: <?php echo json_encode($catValues); ?>, backgroundColor: pal }]
            },
            options: { plugins: { legend: { position: 'right', labels: { color: ink } } } }
        });
    }
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
