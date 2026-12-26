<?php
require_once __DIR__ . '/../src/init.php';

requirePermission('report.dashboard.view');

$validCategories = array_keys(assetCategories());
$validStatuses   = assetStatuses();
$departments     = getActiveDepartments();
$validDeptIds    = array_map(fn($d) => (string)$d['id'], $departments);

$category_filter = in_array($_GET['category'] ?? '', $validCategories, true) ? $_GET['category'] : 'all';
$status_filter   = in_array($_GET['status']   ?? '', $validStatuses,   true) ? $_GET['status']   : 'all';
$dept_raw        = (string)($_GET['dept'] ?? '');
$dept_filter     = ($dept_raw === 'unassigned' || in_array($dept_raw, $validDeptIds, true)) ? $dept_raw : 'all';
$search          = trim((string)($_GET['search'] ?? ''));
if (mb_strlen($search) > 100) { $search = mb_substr($search, 0, 100); }

$where  = ["a.deleted_at IS NULL"];
$params = [];
if ($category_filter !== 'all') {
    $where[]  = "a.category = ?";
    $params[] = $category_filter;
}
if ($status_filter !== 'all') {
    $where[]  = "a.status = ?";
    $params[] = $status_filter;
}
if ($dept_filter === 'unassigned') {
    $where[] = "a.department_id IS NULL";
} elseif ($dept_filter !== 'all') {
    $where[]  = "a.department_id = ?";
    $params[] = (int)$dept_filter;
}
if ($search !== '') {
    $where[] = "(a.name LIKE ? OR a.asset_code LIKE ? OR a.location LIKE ? OR a.responsible_person LIKE ?)";
    $term = "%$search%";
    array_push($params, $term, $term, $term, $term);
}
$whereSql = implode(' AND ', $where);

// Spec columns (เลือกชื่อคอลัมน์ชัดเจน + alias `spec_*` ไม่ใช้ s.* เพื่อกันทับ assets.brand/model)
$specHeaders    = [];
$specFieldNames = [];
$specSelectSql  = '';
$specJoinSql    = '';
if ($category_filter !== 'all') {
    $specTable = assetSpecsTable($category_filter);
    foreach (assetSpecFields($category_filter) as $f) {
        $specHeaders[]    = $f['label'];
        $specFieldNames[] = $f['name'];
    }
    if ($specTable && !empty($specFieldNames)) {
        $specJoinSql = " LEFT JOIN `{$specTable}` s ON s.asset_id = a.id";
        $specCols    = array_map(fn($col) => "s.`{$col}` AS `spec_{$col}`", $specFieldNames);
        $specSelectSql = ', ' . implode(', ', $specCols);
    }
    $catLabel = assetCategories()[$category_filter] ?? '';
} else {
    $catLabel = 'ทุกประเภท';
}

$sql = "SELECT a.*, d.name AS department_name{$specSelectSql}
        FROM assets a
        LEFT JOIN departments d ON d.id = a.department_id{$specJoinSql}
        WHERE {$whereSql}
        ORDER BY a.created_at DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$assets = $stmt->fetchAll(PDO::FETCH_ASSOC);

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
header('Content-Disposition: attachment; filename="asset_export_' . $category_filter . '_' . date('Y-m-d') . '.csv"');
header('Cache-Control: max-age=0');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");

fputcsv($out, $safeRow(['รายงานข้อมูลครุภัณฑ์ — ' . $catLabel]));
fputcsv($out, $safeRow(['วันที่ส่งออก: ' . date('d/m/Y H:i'), 'จำนวนทั้งหมด: ' . count($assets) . ' รายการ']));
fputcsv($out, []);

// Common columns (รวมแผนกด้วย)
$commonHeaders = ['เลข ครุภัณฑ์', 'ชื่อ/รุ่น', 'ประเภทครุภัณฑ์', 'แผนก', 'จำนวน', 'ราคา (บาท)', 'ปีงบประมาณ (พ.ศ.)', 'วันที่ได้รับ', 'ผู้รับผิดชอบ', 'สถานที่', 'สถานะ', 'หมายเหตุ'];

$headers = array_merge($commonHeaders, $specHeaders, ['วันที่สร้าง']);
fputcsv($out, $headers);

$toThaiDate = function ($dateStr) {
    if (empty($dateStr)) return '';
    $parts = explode(' ', $dateStr);
    $dateParts = explode('-', $parts[0]);
    if (count($dateParts) !== 3) return $dateStr;
    [$y, $m, $d] = $dateParts;
    return sprintf('%02d-%02d-%d', $d, $m, $y + 543) . (isset($parts[1]) ? ' ' . substr($parts[1], 0, 5) : '');
};

$totalQty = 0;
$totalPrice = 0.0;

foreach ($assets as $a) {
    $totalQty   += (int)($a['quantity'] ?? 0);
    $totalPrice += (float)($a['price'] ?? 0);

    $catMeta = assetCategoryMeta($a['category'] ?? '');

    $row = [
        $a['asset_code'] ?? '',
        $a['name'] ?? '',
        $catMeta['label'],
        $a['department_name'] ?? '',
        $a['quantity'] ?? '1',
        isset($a['price']) && $a['price'] !== null ? number_format((float)$a['price'], 2, '.', '') : '',
        $a['fiscal_year'] ?? '',
        $toThaiDate($a['received_date'] ?? ''),
        $a['responsible_person'] ?? '',
        $a['location'] ?? '',
        $a['status'] ?? '',
        $a['notes'] ?? '',
    ];

    foreach ($specFieldNames as $f) {
        $row[] = $a['spec_' . $f] ?? '';
    }
    $row[] = $toThaiDate($a['created_at'] ?? '');

    fputcsv($out, $safeRow($row));
}

fputcsv($out, []);
$summary = ['รวมทั้งหมด:', '', '', '', $totalQty, number_format($totalPrice, 2, '.', '')];
while (count($summary) < count($headers)) $summary[] = '';
fputcsv($out, $summary);

fclose($out);
exit;
