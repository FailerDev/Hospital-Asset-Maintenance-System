<?php
// download_template.php — CSV template สำหรับนำเข้าข้อมูลครุภัณฑ์ใน asset_form.php
require_once __DIR__ . '/../src/init.php';

requirePermission('asset.asset.manage');

$category = $_GET['category'] ?? 'computer';
if (!array_key_exists($category, assetCategories())) {
    $category = 'computer';
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="asset_template_' . $category . '_' . date('Ymd_His') . '.csv"');

$output = fopen('php://output', 'w');
fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

// Common headers (ใช้กับทุก category) — เพิ่ม department หลัง location
$commonHeaders = [
    'เลข ครุภัณฑ์ (asset_code)',
    'ชื่อ/รุ่น (name)*',
    'ประเภทครุภัณฑ์ (category)*',
    'สถานที่ติดตั้ง (location)',
    'แผนก (department)*',
    'ผู้รับผิดชอบ (responsible_person)*',
    'สถานะ (status)*',
    'ปีงบประมาณ พ.ศ. (fiscal_year)',
    'วันที่ได้รับ (received_date)',
    'จำนวน (quantity)',
    'ราคา (price)',
    'หมายเหตุ (notes)',
];

// Spec headers ตาม category
$specHeaders = [];
foreach (assetSpecFields($category) as $f) {
    $specHeaders[] = $f['label'] . ' (' . $f['name'] . ')';
}

fputcsv($output, array_merge($commonHeaders, $specHeaders), ',', '"', '\\');

// ตัวอย่างข้อมูล 1-2 แถว ตาม category — column order: asset_code, name, category, location, department, responsible, status, fiscal_year, date, qty, price, notes [+ spec]
$catLabel = assetCategories()[$category];
$examples = [];
switch ($category) {
    case 'computer':
        // spec order matches assetSpecFields('computer'): computer_type, cpu, ram, hdd, os, vga, monitor, peripheral
        $examples[] = ['IT-2024-001', 'Dell OptiPlex 7070', $category, 'แผนก IT ชั้น 3', 'IT', 'นายสมชาย ใจดี', 'ใช้งานได้', '2567', '15-01-2567', '1', '22500.00', 'คอมพิวเตอร์สำนักงาน',
                       'Desktop', 'Intel Core i5-10500', '8 GB DDR4', '256 GB SSD', 'Windows 10 Pro', 'Intel UHD 630', 'Dell 24"', 'Keyboard, Mouse'];
        break;
    case 'medical':
        $examples[] = ['MED-2024-001', 'เตียงตรวจ Hill-Rom AvantGuard', $category, 'OPD ห้อง 5', 'OPD', 'พยาบาลสุชาดา', 'ใช้งานได้', '2567', '15-01-2567', '1', '180000.00', '',
                       'เตียงตรวจ', 'Hill-Rom', 'AG-1000', 'Hill-Rom Inc.', '2025-06-01', '2026-06-01'];
        break;
    case 'vehicle':
        $examples[] = ['VEH-2024-001', 'รถพยาบาล Toyota Hiace', $category, 'โรงจอดรถพยาบาล', 'บริหาร', 'งานยานยนต์', 'ใช้งานได้', '2566', '01-10-2566', '1', '1500000.00', '',
                       'รถพยาบาล', 'นข 1234', 'Toyota', 'Hiace', '2023', 'ดีเซล', '50000', '2025-12-01'];
        break;
    case 'office':
        $examples[] = ['OFF-2024-001', 'โต๊ะทำงาน 4 ลิ้นชัก', $category, 'ห้องบริหาร', 'บริหาร', 'ฝ่ายบริหาร', 'ใช้งานได้', '2567', '15-01-2567', '1', '4500.00', ''];
        break;
    case 'electrical_radio':
        $examples[] = ['ELE-2024-001', 'แอร์ Daikin 24000 BTU', $category, 'ห้อง OPD', 'OPD', 'งานช่าง', 'ใช้งานได้', '2567', '15-01-2567', '1', '25000.00', ''];
        break;
    case 'construction':
        $examples[] = ['CON-2024-001', 'นั่งร้านเหล็ก', $category, 'โกดัง', 'โรงช่าง/พัสดุ', 'งานช่าง', 'ใช้งานได้', '2567', '15-01-2567', '1', '8000.00', ''];
        break;
    case 'agriculture':
        $examples[] = ['AGR-2024-001', 'เครื่องตัดหญ้า Honda', $category, 'สวน', 'โรงช่าง/พัสดุ', 'งานสวน', 'ใช้งานได้', '2567', '15-01-2567', '1', '12000.00', ''];
        break;
    case 'kitchen':
        $examples[] = ['KIT-2024-001', 'หม้อหุงข้าวอุตสาหกรรม', $category, 'ห้องอาหาร', 'โภชนาการ', 'งานโภชนาการ', 'ใช้งานได้', '2567', '15-01-2567', '1', '15000.00', ''];
        break;
    case 'advertising':
        $examples[] = ['ADV-2024-001', 'จอ Projector Epson', $category, 'ห้องประชุม', 'บริหาร', 'งานประชาสัมพันธ์', 'ใช้งานได้', '2567', '15-01-2567', '1', '35000.00', ''];
        break;
    case 'structure':
        $examples[] = ['STR-2024-001', 'หลังคาคลุมรถ', $category, 'ลานจอดรถ', 'บริหาร', 'งานอาคาร', 'ใช้งานได้', '2567', '15-01-2567', '1', '50000.00', ''];
        break;
    case 'durable':
    default:
        $examples[] = ['OTH-2024-001', 'ครุภัณฑ์อื่นๆ', $category, '-', 'บริหาร', 'ผู้รับผิดชอบ', 'ใช้งานได้', '2567', '15-01-2567', '1', '0', ''];
        break;
}

foreach ($examples as $ex) {
    fputcsv($output, $ex, ',', '"', '\\');
}

fclose($output);
exit;
