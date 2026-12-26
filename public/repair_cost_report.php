<?php
// =============================================================================
// repair_cost_report.php — รายงานค่าใช้จ่ายในการซ่อม (admin/editor only)
// =============================================================================
$pageTitle = "รายงานค่าใช้จ่ายในการซ่อม";
require_once __DIR__ . '/../src/init.php';

requirePermission('report.cost.view');

// ---- Filters (strict calendar date validation + swap) ----
$_validDate = function (?string $d): ?string {
    if (!$d) return null;
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return ($dt && $dt->format('Y-m-d') === $d) ? $d : null;
};
$start_date = $_validDate($_GET['start_date'] ?? null) ?: date('Y-m-01', strtotime('-2 months')); // 3 เดือนล่าสุด
$end_date   = $_validDate($_GET['end_date']   ?? null) ?: date('Y-m-t');
if ($start_date > $end_date) { [$start_date, $end_date] = [$end_date, $start_date]; }

$departments  = getActiveDepartments();
$deptById     = [];
foreach ($departments as $d) { $deptById[(string)$d['id']] = $d['name']; }
$dept_filter  = array_key_exists((string)($_GET['dept'] ?? ''), $deptById) ? (string)$_GET['dept'] : 'all';

$validCategories = array_keys(assetCategories());
$category_filter = in_array($_GET['category'] ?? '', $validCategories, true) ? $_GET['category'] : 'all';

$validStatuses = repairStatuses();
$status_raw    = (string)($_GET['status'] ?? 'ซ่อมเสร็จ');
$status_filter = ($status_raw === 'all' || in_array($status_raw, $validStatuses, true)) ? $status_raw : 'ซ่อมเสร็จ';

// ถ้า ?export=csv ส่งออก CSV
$exportCsv = isset($_GET['export']) && $_GET['export'] === 'csv';

// ---- WHERE clause ----
$where  = [
    "r.created_at BETWEEN ? AND ?",
    "r.estimated_cost IS NOT NULL",
    "r.estimated_cost > 0",
];
$params = [$start_date . ' 00:00:00', $end_date . ' 23:59:59'];

if ($status_filter !== 'all') {
    $where[]  = "r.status = ?";
    $params[] = $status_filter;
}
if ($dept_filter !== 'all') {
    $where[]  = "(a.department_id = ? OR (r.asset_id IS NULL AND r.department = ?))";
    $params[] = (int)$dept_filter;
    $params[] = $deptById[$dept_filter];
}
if ($category_filter !== 'all') {
    $where[]  = "(a.category = ? OR r.asset_category_label = ?)";
    $params[] = $category_filter;
    $params[] = assetCategoryMeta($category_filter)['label'];
}
$where_sql = implode(" AND ", $where);

// ---- Summary stats ----
$stmt = $pdo->prepare("
    SELECT COUNT(*) c, COALESCE(SUM(r.estimated_cost), 0) total, COALESCE(AVG(r.estimated_cost), 0) avg_cost
    FROM repairs r
    LEFT JOIN assets a ON a.id = r.asset_id
    WHERE $where_sql
");
$stmt->execute($params);
$stats = $stmt->fetch(PDO::FETCH_ASSOC);

// ---- รายเดือน ----
$stmt = $pdo->prepare("
    SELECT DATE_FORMAT(r.created_at, '%Y-%m') ym,
           COUNT(*) c,
           SUM(r.estimated_cost) total
    FROM repairs r
    LEFT JOIN assets a ON a.id = r.asset_id
    WHERE $where_sql
    GROUP BY ym ORDER BY ym
");
$stmt->execute($params);
$byMonth = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ---- แยกตามแผนก (fallback ไป r.department สำหรับงานซ่อมที่ไม่ผูก asset_id) ----
$stmt = $pdo->prepare("
    SELECT dept_name AS name,
           COUNT(*) c,
           SUM(estimated_cost) total
    FROM (
        SELECT COALESCE(d.name, NULLIF(TRIM(r.department), ''), '(ไม่ระบุแผนก)') AS dept_name,
               r.estimated_cost
        FROM repairs r
        LEFT JOIN assets a ON a.id = r.asset_id
        LEFT JOIN departments d ON d.id = a.department_id
        WHERE $where_sql
    ) t
    GROUP BY dept_name
    ORDER BY total DESC
");
$stmt->execute($params);
$byDept = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ---- แยกตามประเภท ----
$stmt = $pdo->prepare("
    SELECT COALESCE(a.category, 'other') category,
           COUNT(*) c,
           SUM(r.estimated_cost) total
    FROM repairs r
    LEFT JOIN assets a ON a.id = r.asset_id
    WHERE $where_sql
    GROUP BY a.category
    ORDER BY total DESC
");
$stmt->execute($params);
$byCategory = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ---- Breakdown table ----
$stmt = $pdo->prepare("
    SELECT r.id, r.created_at, r.model, r.asset_category_label, r.staff_name,
           r.estimated_cost, r.external_vendor, r.status,
           COALESCE(d.name, NULLIF(TRIM(r.department), ''), '-') AS dept_name,
           a.category
    FROM repairs r
    LEFT JOIN assets a ON a.id = r.asset_id
    LEFT JOIN departments d ON d.id = a.department_id
    WHERE $where_sql
    ORDER BY r.created_at DESC
");
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ---- Export CSV ----
if ($exportCsv) {
    $safeCell = function ($v): string {
        if (function_exists('csvSafeCell')) {
            return csvSafeCell($v);
        }
        $s = (string)($v ?? '');
        if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
            return "'" . $s;
        }
        return $s;
    };
    $safeRow = fn(array $r): array => array_map($safeCell, $r);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="repair_cost_' . $start_date . '_' . $end_date . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM
    fputcsv($out, $safeRow(['รายงานค่าใช้จ่ายในการซ่อม']));
    fputcsv($out, $safeRow(['ช่วงวันที่', date('d/m/Y', strtotime($start_date)) . ' - ' . date('d/m/Y', strtotime($end_date))]));
    fputcsv($out, $safeRow(['สถานะที่รวม', $status_filter === 'all' ? 'ทั้งหมด (รวมประมาณการ)' : $status_filter]));
    fputcsv($out, $safeRow(['จำนวนรายการ', (int)$stats['c']]));
    fputcsv($out, $safeRow(['ยอดรวม', number_format((float)$stats['total'], 2)]));
    fputcsv($out, $safeRow(['ค่าเฉลี่ย', number_format((float)$stats['avg_cost'], 2)]));
    fputcsv($out, []);
    fputcsv($out, ['วันที่', 'รายการ', 'ประเภท', 'แผนก', 'ผู้แจ้ง', 'ผู้รับเหมา', 'สถานะ', 'ค่าใช้จ่าย']);
    foreach ($rows as $r) {
        $catMeta = assetCategoryMeta($r['category'] ?? 'other');
        $catText = !empty($r['category']) ? $catMeta['label'] : ($r['asset_category_label'] ?: $catMeta['label']);
        fputcsv($out, $safeRow([
            date('d/m/Y', strtotime($r['created_at'])),
            $r['model'],
            $catText,
            $r['dept_name'],
            $r['staff_name'],
            $r['external_vendor'] ?: '-',
            $r['status'],
            number_format((float)$r['estimated_cost'], 2),
        ]));
    }
    fclose($out);
    exit;
}

// ---- Prepare chart data (JSON) ----
$monthLabels = []; $monthData = [];
foreach ($byMonth as $m) {
    $months = ['', 'ม.ค.','ก.พ.','มี.ค.','เม.ย.','พ.ค.','มิ.ย.','ก.ค.','ส.ค.','ก.ย.','ต.ค.','พ.ย.','ธ.ค.'];
    [$y, $mo] = explode('-', $m['ym']);
    $monthLabels[] = $months[(int)$mo] . ' ' . ((int)$y + 543);
    $monthData[] = (float)$m['total'];
}
$deptLabels = array_map(fn($r) => $r['name'], $byDept);
$deptData   = array_map(fn($r) => (float)$r['total'], $byDept);
$catLabels  = array_map(fn($r) => assetCategoryMeta($r['category'])['label'], $byCategory);
$catData    = array_map(fn($r) => (float)$r['total'], $byCategory);

$repairToneMap = [
    'รอดำเนินการ'  => 'fl-tone-warn',
    'รับงานแล้ว'   => 'fl-tone-info',
    'กำลังซ่อม'    => 'fl-tone-brand',
    'รออะไหล่'     => 'fl-tone-warn',
    'ส่งต่อภายนอก' => 'fl-tone-info',
    'ซ่อมเสร็จ'    => 'fl-tone-ok',
];

include __DIR__ . '/../src/header.php';
?>

<style>
.cost-chart-grid > .fl-box { margin-top: 0; }
</style>

<div class="space-y-5 max-w-7xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม', 'href' => 'repair_list'],
        ['label' => 'รายงานค่าใช้จ่ายในการซ่อม'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายงานค่าใช้จ่ายในการซ่อม</h2>
            <p class="text-sm fl-t-sub mt-0.5">สรุปค่าใช้จ่ายจากการซ่อมตามช่วงเวลา · แยกตามแผนกและประเภท</p>
        </div>
        <a href="?<?php echo http_build_query(['start_date'=>$start_date,'end_date'=>$end_date,'dept'=>$dept_filter,'category'=>$category_filter,'status'=>$status_filter,'export'=>'csv']); ?>"
           class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-file-csv text-xs" aria-hidden="true"></i>ส่งออก CSV
        </a>
    </div>

    <!-- Filter -->
    <div class="fl-box">
        <div class="fl-box-body">
            <form method="GET" class="grid grid-cols-1 md:grid-cols-6 gap-3 items-end">
                <div>
                    <label for="cost_start_date" class="cc-label">ตั้งแต่</label>
                    <input type="date" name="start_date" id="cost_start_date" value="<?php echo htmlspecialchars($start_date, ENT_QUOTES, 'UTF-8'); ?>" class="cc-input">
                </div>
                <div>
                    <label for="cost_end_date" class="cc-label">ถึง</label>
                    <input type="date" name="end_date" id="cost_end_date" value="<?php echo htmlspecialchars($end_date, ENT_QUOTES, 'UTF-8'); ?>" class="cc-input">
                </div>
                <div>
                    <label for="cost_dept" class="cc-label">แผนก</label>
                    <select name="dept" id="cost_dept" class="cc-select">
                        <option value="all">ทั้งหมด</option>
                        <?php foreach ($departments as $d): ?>
                        <option value="<?php echo (int)$d['id']; ?>" <?php echo $dept_filter === (string)$d['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="cost_category" class="cc-label">ประเภท</label>
                    <select name="category" id="cost_category" class="cc-select">
                        <option value="all">ทั้งหมด</option>
                        <?php foreach (assetCategories() as $k => $v): ?>
                        <option value="<?php echo htmlspecialchars($k, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $category_filter === $k ? 'selected' : ''; ?>><?php echo htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="cost_status" class="cc-label">สถานะงานซ่อม</label>
                    <select name="status" id="cost_status" class="cc-select">
                        <option value="ซ่อมเสร็จ" <?php echo $status_filter === 'ซ่อมเสร็จ' ? 'selected' : ''; ?>>ซ่อมเสร็จ (ต้นทุนจริง)</option>
                        <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>ทั้งหมด (รวมประมาณการ)</option>
                        <?php foreach ($validStatuses as $s): if ($s === 'ซ่อมเสร็จ') continue; ?>
                        <option value="<?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $status_filter === $s ? 'selected' : ''; ?>><?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="flex-1 cc-btn cc-btn-primary">
                        <i class="fa-solid fa-magnifying-glass text-xs" aria-hidden="true"></i>ค้นหา
                    </button>
                    <a href="repair_cost_report" class="cc-btn cc-btn-ghost" title="ล้างตัวกรอง" aria-label="ล้างตัวกรอง">
                        <i class="fa-solid fa-rotate-left text-xs" aria-hidden="true"></i>
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- Summary cards -->
    <div class="fl-kpis">
        <div class="fl-kpi">
            <div class="fl-tile fl-tone-brand"><i class="fa-solid fa-screwdriver-wrench" aria-hidden="true"></i></div>
            <div class="fl-kpi-body">
                <small>จำนวนรายการ</small>
                <b><?php echo number_format((int)$stats['c']); ?></b>
                <em>รายการซ่อมที่บันทึกค่าใช้จ่าย</em>
            </div>
        </div>
        <div class="fl-kpi">
            <div class="fl-tile fl-tone-ok"><i class="fa-solid fa-coins" aria-hidden="true"></i></div>
            <div class="fl-kpi-body">
                <small>ยอดรวม</small>
                <b><?php echo number_format((float)$stats['total'], 2); ?></b>
                <em>บาท</em>
            </div>
        </div>
        <div class="fl-kpi">
            <div class="fl-tile fl-tone-info"><i class="fa-solid fa-chart-line" aria-hidden="true"></i></div>
            <div class="fl-kpi-body">
                <small>เฉลี่ยต่อรายการ</small>
                <b><?php echo number_format((float)$stats['avg_cost'], 2); ?></b>
                <em>บาท</em>
            </div>
        </div>
    </div>

    <!-- Chart row -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 cost-chart-grid">
        <div class="fl-box">
            <div class="fl-box-head"><h3>ค่าใช้จ่ายรายเดือน</h3></div>
            <div class="fl-box-body">
                <?php if (empty($monthLabels)): ?>
                    <div class="fl-empty py-8"><i class="fa-solid fa-chart-column" aria-hidden="true"></i><p>ไม่มีข้อมูลรายเดือนในช่วงที่เลือก</p></div>
                <?php else: ?>
                    <canvas id="chartMonth" height="180"></canvas>
                <?php endif; ?>
            </div>
        </div>
        <div class="fl-box">
            <div class="fl-box-head"><h3>แยกตามแผนก</h3></div>
            <div class="fl-box-body">
                <?php if (empty($deptLabels)): ?>
                    <div class="fl-empty py-8"><i class="fa-solid fa-chart-pie" aria-hidden="true"></i><p>ไม่มีข้อมูลแยกแผนกในช่วงที่เลือก</p></div>
                <?php else: ?>
                    <canvas id="chartDept" height="180"></canvas>
                <?php endif; ?>
            </div>
        </div>
        <div class="fl-box lg:col-span-2">
            <div class="fl-box-head"><h3>แยกตามประเภทครุภัณฑ์</h3></div>
            <div class="fl-box-body">
                <?php if (empty($catLabels)): ?>
                    <div class="fl-empty py-8"><i class="fa-solid fa-chart-bar" aria-hidden="true"></i><p>ไม่มีข้อมูลแยกประเภทในช่วงที่เลือก</p></div>
                <?php else: ?>
                    <canvas id="chartCat" height="100"></canvas>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Detail table -->
    <div class="fl-box">
        <div class="fl-box-head">
            <h3>รายละเอียด (<span class="pm-num"><?php echo number_format(count($rows)); ?></span> รายการ)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table">
                <thead>
                    <tr>
                        <th>เลขที่ / วันที่</th>
                        <th>รายการ</th>
                        <th>ประเภท</th>
                        <th>แผนก</th>
                        <th>ผู้รับเหมา</th>
                        <th>สถานะ</th>
                        <th class="fl-num">ค่าใช้จ่าย (บาท)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="7">
                            <div class="fl-empty">
                                <i class="fa-regular fa-folder-open" aria-hidden="true"></i>
                                <b>ไม่มีข้อมูลในช่วงที่เลือก</b>
                            </div>
                        </td>
                    </tr>
                    <?php else: foreach ($rows as $r):
                        $cm = assetCategoryMeta($r['category'] ?? 'other');
                        $sm = repairStatusMeta($r['status'] ?? '');
                        $sTone = $repairToneMap[$r['status'] ?? ''] ?? 'fl-tone-neutral';
                    ?>
                    <tr>
                        <td class="whitespace-nowrap">
                            <p class="text-xs fl-t-sub font-mono">#R<?php echo str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT); ?></p>
                            <p class="text-xs fl-t-strong mt-0.5"><?php echo htmlspecialchars(thaiDate($r['created_at'], false), ENT_QUOTES, 'UTF-8'); ?></p>
                        </td>
                        <td class="font-semibold fl-t-strong"><?php echo htmlspecialchars($r['model'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td>
                            <span class="fl-status fl-tone-neutral">
                                <?php echo htmlspecialchars($cm['label'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </td>
                        <td class="fl-t"><?php echo htmlspecialchars($r['dept_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td class="fl-t-sub"><?php echo htmlspecialchars($r['external_vendor'] ?: '-', ENT_QUOTES, 'UTF-8'); ?></td>
                        <td>
                            <span class="fl-status <?php echo $sTone; ?>">
                                <i class="fa-solid <?php echo $sm['icon']; ?> text-[10px]" aria-hidden="true"></i>
                                <?php echo htmlspecialchars($sm['label'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </td>
                        <td class="fl-num font-mono font-semibold fl-t-strong"><?php echo number_format((float)$r['estimated_cost'], 2); ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
                <?php if (!empty($rows)): ?>
                <tfoot>
                    <tr>
                        <td colspan="6" class="text-right">รวมทั้งสิ้น</td>
                        <td class="fl-num font-mono"><?php echo number_format((float)$stats['total'], 2); ?></td>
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
    const cs = getComputedStyle(document.documentElement);
    const inkColor    = (cs.getPropertyValue('--ink') || '#1E293B').trim();
    const subtleColor = (cs.getPropertyValue('--ink-subtle') || '#64748B').trim();
    const borderColor = (cs.getPropertyValue('--border') || '#E2E8F0').trim();
    const brandFrom   = (cs.getPropertyValue('--from') || '#14626B').trim();

    const palette = [brandFrom,'#10b981','#f59e0b','#ef4444','#0ea5e9','#a855f7','#ec4899','#84cc16','#14b8a6','#f97316','#3b82f6','#8b5cf6'];

    const monthEl = document.getElementById('chartMonth');
    if (monthEl) {
        new Chart(monthEl, {
            type: 'bar',
            data: {
                labels: <?php echo json_encode($monthLabels, JSON_UNESCAPED_UNICODE); ?>,
                datasets: [{
                    label: 'ยอดรวม (บาท)',
                    data: <?php echo json_encode($monthData); ?>,
                    backgroundColor: brandFrom,
                    borderRadius: 6,
                }]
            },
            options: {
                plugins: { legend: { display: false } },
                scales: {
                    x: { ticks: { color: subtleColor }, grid: { color: borderColor } },
                    y: { beginAtZero: true, ticks: { color: subtleColor, callback: v => v.toLocaleString() }, grid: { color: borderColor } }
                }
            }
        });
    }

    const deptEl = document.getElementById('chartDept');
    if (deptEl) {
        new Chart(deptEl, {
            type: 'doughnut',
            data: {
                labels: <?php echo json_encode($deptLabels, JSON_UNESCAPED_UNICODE); ?>,
                datasets: [{
                    data: <?php echo json_encode($deptData); ?>,
                    backgroundColor: palette,
                }]
            },
            options: {
                plugins: {
                    legend: {
                        position: window.innerWidth < 640 ? 'bottom' : 'right',
                        labels: { color: inkColor }
                    }
                }
            }
        });
    }

    const catEl = document.getElementById('chartCat');
    if (catEl) {
        new Chart(catEl, {
            type: 'bar',
            data: {
                labels: <?php echo json_encode($catLabels, JSON_UNESCAPED_UNICODE); ?>,
                datasets: [{
                    label: 'ยอดรวม (บาท)',
                    data: <?php echo json_encode($catData); ?>,
                    backgroundColor: palette,
                    borderRadius: 6,
                }]
            },
            options: {
                indexAxis: 'y',
                plugins: { legend: { display: false } },
                scales: {
                    x: { beginAtZero: true, ticks: { color: subtleColor, callback: v => v.toLocaleString() }, grid: { color: borderColor } },
                    y: { ticks: { color: subtleColor }, grid: { color: borderColor } }
                }
            }
        });
    }
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
