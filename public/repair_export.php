<?php
require_once __DIR__ . '/../src/init.php';

requirePermission('repair.repair.manage');

// Validate & normalize filters ให้ตรงกับ repair_list.php ทุกพารามิเตอร์
$validStatuses   = repairStatuses();
$validUrgencies  = ['ปกติ', 'ด่วน', 'ด่วนมาก'];
$validCategories = array_keys(assetCategories());

$_validDate = function (?string $d): ?string {
    if (!$d) return null;
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return ($dt && $dt->format('Y-m-d') === $d) ? $d : null;
};

$start_date = $_validDate($_GET['start_date'] ?? null);
$end_date   = $_validDate($_GET['end_date']   ?? null);
if ($start_date === null || $end_date === null) {
    if (isset($_GET['start_date']) || isset($_GET['end_date'])) {
        http_response_code(400);
        exit('รูปแบบวันที่ไม่ถูกต้อง');
    }
    $start_date = date('Y-m-01');
    $end_date   = date('Y-m-t');
}
if ($start_date > $end_date) { [$start_date, $end_date] = [$end_date, $start_date]; }

$status_filter   = in_array($_GET['status']   ?? '', $validStatuses,   true) ? $_GET['status']   : 'all';
$urgency_filter  = in_array($_GET['urgency']  ?? '', $validUrgencies,  true) ? $_GET['urgency']  : 'all';
$category_filter = in_array($_GET['category'] ?? '', $validCategories, true) ? $_GET['category'] : 'all';
$search          = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($search) > 100) { $search = mb_substr($search, 0, 100); }

// สร้างเงื่อนไข (ตรงกับ repair_list.php)
$where_conditions = ["r.created_at BETWEEN ? AND ?"];
$params = [$start_date . ' 00:00:00', $end_date . ' 23:59:59'];

if ($status_filter !== 'all') {
    $where_conditions[] = "r.status = ?";
    $params[] = $status_filter;
}
if ($urgency_filter !== 'all') {
    $where_conditions[] = "r.urgency = ?";
    $params[] = $urgency_filter;
}
if ($category_filter !== 'all') {
    $where_conditions[] = "(a.category = ? OR r.asset_category_label = ?)";
    $params[] = $category_filter;
    $params[] = assetCategoryMeta($category_filter)['label'];
}
if ($search !== '') {
    $idSearchStr = preg_replace('/^#?r/i', '', $search);
    $idSearchVal = (is_string($idSearchStr) && $idSearchStr !== '' && ctype_digit($idSearchStr)) ? (int)$idSearchStr : -1;
    $where_conditions[] = "(r.id = ? OR r.model LIKE ? OR r.staff_name LIKE ? OR r.problem_description LIKE ? OR r.serial_number LIKE ?)";
    $like = "%{$search}%";
    array_push($params, $idSearchVal, $like, $like, $like, $like);
}

$where_sql = implode(" AND ", $where_conditions);

$sql = "
    SELECT r.*, a.name AS asset_name, a.location AS asset_location
    FROM repairs r
    LEFT JOIN assets a ON r.asset_id = a.id
    WHERE $where_sql
    ORDER BY r.created_at DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$repairs = $stmt->fetchAll(PDO::FETCH_ASSOC);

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

// CSV
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="รายการส่งซ่อม_' . date('Y-m-d') . '.csv"');
header('Cache-Control: max-age=0');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM สำหรับ Excel

$hospitalName = function_exists('getSetting') ? getSetting('hospital_name', 'โรงพยาบาล') : 'โรงพยาบาล';
fputcsv($out, $safeRow(['รายงานรายการส่งซ่อม ' . $hospitalName]));
fputcsv($out, $safeRow([
    'วันที่: ' . date('d/m/Y', strtotime($start_date)) . ' - ' . date('d/m/Y', strtotime($end_date)),
    'สถานะ: ' . ($status_filter === 'all' ? 'ทั้งหมด' : $status_filter),
    'ความเร่งด่วน: ' . ($urgency_filter === 'all' ? 'ทั้งหมด' : $urgency_filter),
]));
fputcsv($out, []);

fputcsv($out, [
    'วันที่ส่ง', 'ชื่อ/รุ่นครุภัณฑ์', 'ประเภทย่อย', 'เลข ครุภัณฑ์', 'เจ้าหน้าที่',
    'สถานที่ส่งซ่อม', 'ปัญหา', 'ความเร่งด่วน', 'สถานะ', 'ผู้รับงาน', 'ค่าใช้จ่ายประมาณการ'
]);

foreach ($repairs as $r) {
    fputcsv($out, $safeRow([
        date('d/m/Y H:i', strtotime($r['created_at'])),
        $r['model']                 ?? '',
        $r['asset_category_label']  ?? '',
        $r['serial_number']         ?? '',
        $r['staff_name']            ?? '',
        $r['repair_location']       ?? '',
        $r['problem_description']   ?? '',
        $r['urgency']               ?? '',
        $r['status']                ?? '',
        $r['assigned_to'] ?: '-',
        isset($r['estimated_cost']) && $r['estimated_cost'] !== null ? number_format((float)$r['estimated_cost'], 2, '.', '') : '',
    ]));
}

fclose($out);
exit;
