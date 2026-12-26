<?php
// =============================================================================
// repair_print_external.php — ใบส่งซ่อมภายนอก (สำหรับ status = "ส่งต่อภายนอก")
// =============================================================================
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn()) {
    http_response_code(403);
    exit('ไม่มีสิทธิ์เข้าถึง กรุณาเข้าสู่ระบบก่อน');
}

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit('ไม่พบเลขที่ใบส่งซ่อม');
}

$stmt = $pdo->prepare("
    SELECT r.*, a.asset_code, a.name AS asset_name,
           d.name AS dept_from_asset, u.fullname AS user_fullname, u.position AS user_position
    FROM repairs r
    LEFT JOIN assets a ON a.id = r.asset_id
    LEFT JOIN departments d ON d.id = a.department_id
    LEFT JOIN users u ON u.id = r.user_id
    WHERE r.id = ?
    LIMIT 1
");
$stmt->execute([$id]);
$r = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$r) {
    http_response_code(404);
    exit('ไม่พบข้อมูลรายการซ่อมที่ระบุ');
}

if (!can('repair.repair.manage') && (int)$r['user_id'] !== (int)$_SESSION['user_id']) {
    http_response_code(403);
    exit('คุณไม่มีสิทธิ์เข้าถึงใบส่งซ่อมนี้');
}

$hospitalName  = getSetting('hospital_name', 'โรงพยาบาล');
$directorName  = getSetting('director_name', '');
$directorTitle = getSetting('director_title', 'ผู้อำนวยการ' . $hospitalName);
$chiefName     = getSetting('admin_chief_name', '');
$chiefTitle    = getSetting('admin_chief_title', 'หัวหน้ากลุ่มงานบริหารทั่วไป');

function thaiDateShort($timestamp) {
    if (!$timestamp) return '';
    $t = strtotime($timestamp);
    return date('j', $t) . ' / ' . date('n', $t) . ' / ' . substr((date('Y', $t) + 543), -2);
}

$repairCode  = 'R' . str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT);
$dateFull    = thaiDate($r['created_at'], false);
$asset_label = $r['model'] ?: ($r['asset_name'] ?? '-');
$asset_code  = $r['asset_code'] ?? '';
$serial      = $r['serial_number'] ?? '';
$department  = $r['department'] ?: ($r['dept_from_asset'] ?? '');

// รายการที่ 1 — ชื่อครุภัณฑ์
$item1 = trim($asset_label);
if ($asset_code !== '') $item1 .= ' (' . $asset_code . ')';
if ($serial !== '' && $serial !== $asset_code) $item1 .= ' S/N: ' . $serial;
// รายการที่ 2 — อาการ + repair notes
$item2 = trim((string)($r['problem_description'] ?? ''));
if (!empty($r['repair_notes'])) $item2 .= ' — ' . $r['repair_notes'];

// ขออนุมัติซื้อ/จ้าง: ดึงจาก external_vendor + estimated_cost ถ้ามี
$purchase1 = trim((string)($r['external_vendor'] ?? ''));
if (!empty($r['estimated_cost'])) $purchase1 .= ' (ราคา ' . number_format((float)$r['estimated_cost'], 2) . ' บาท)';

$tokensVer = file_exists(__DIR__ . '/assets/css/tokens.css') ? filemtime(__DIR__ . '/assets/css/tokens.css') : '1';
$kitVer    = file_exists(__DIR__ . '/assets/css/kit.css') ? filemtime(__DIR__ . '/assets/css/kit.css') : '1';
$printVer  = file_exists(__DIR__ . '/assets/css/print.css') ? filemtime(__DIR__ . '/assets/css/print.css') : '1';
$faVer     = file_exists(__DIR__ . '/assets/css/fontawesome.min.css') ? filemtime(__DIR__ . '/assets/css/fontawesome.min.css') : '1';
$fontsVer  = file_exists(__DIR__ . '/assets/css/fonts.css') ? filemtime(__DIR__ . '/assets/css/fonts.css') : '1';
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ใบส่งซ่อมภายนอก <?php echo htmlspecialchars($repairCode, ENT_QUOTES, 'UTF-8'); ?></title>
    <link rel="stylesheet" href="assets/css/tokens.css?v=<?php echo $tokensVer; ?>">
    <link rel="stylesheet" href="assets/css/kit.css?v=<?php echo $kitVer; ?>">
    <link rel="stylesheet" href="assets/css/print.css?v=<?php echo $printVer; ?>">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css?v=<?php echo $faVer; ?>">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?php echo $fontsVer; ?>">
    <style>
        .ext-sheet {
            font-family: 'Sarabun', 'TH Sarabun New', sans-serif;
            color: #000;
            font-size: 15px;
            line-height: 1.5;
        }
        .ext-sheet p { margin: 0 0 6px 0; }
        /* Grid 3 คอลัมน์ป้องกันชื่อโรงพยาบาลยาวชนทับหัวเรื่อง "ใบส่งซ่อม" */
        .top-header {
            display: grid;
            grid-template-columns: 1fr auto 1fr;
            align-items: start;
            gap: 12px;
            margin-bottom: 14px;
        }
        .top-header .title {
            grid-column: 2;
            text-align: center;
            font-size: 26px;
            font-weight: 700;
            letter-spacing: 1px;
            white-space: nowrap;
        }
        .top-header .hospital-info {
            grid-column: 3;
            text-align: right;
            line-height: 1.55;
            font-size: 14px;
            word-break: break-word;
        }
        .leader {
            border-bottom: 1px dotted #555;
            display: inline-block;
            min-width: 80px;
        }
        .indent { padding-left: 56px; }
        .label-bold { font-weight: 600; }
        .item-row {
            display: flex;
            align-items: baseline;
            gap: 6px;
            margin: 4px 0;
        }
        .item-row .num { width: 26px; text-align: right; }
        .item-row .content {
            flex: 1;
            border-bottom: 1px dotted #555;
            padding-bottom: 1px;
            min-height: 22px;
            overflow-wrap: break-word;
            word-break: break-word;
        }
        .sig-line {
            border-bottom: 1px dotted #555;
            display: inline-block;
            min-width: 180px;
        }
        .name-line { text-align: center; padding-left: 36px; }
        .sig-row {
            display: flex;
            justify-content: flex-end;
            margin-top: 8px;
        }
        .sig-row .sig-block { min-width: 320px; }
        .footer-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 24px;
            margin-top: 18px;
        }
        @media print {
            @page { size: A4 portrait; margin: 12mm 14mm; }
        }
    </style>
</head>
<body>
    <div class="no-print print-toolbar">
        <div style="display:flex; align-items:center; gap:10px;">
            <i class="fa-solid fa-file-export fl-t-brand" aria-hidden="true"></i>
            <strong class="fl-t-strong" style="font-size:15px;">ใบส่งซ่อมภายนอก <?php echo htmlspecialchars($repairCode, ENT_QUOTES, 'UTF-8'); ?></strong>
        </div>
        <div style="display:flex; gap:8px;">
            <button type="button" onclick="window.close(); history.back();" class="cc-btn cc-btn-ghost cc-btn-sm">
                <i class="fa-solid fa-arrow-left text-xs" aria-hidden="true"></i>กลับ / ปิด
            </button>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-primary cc-btn-sm">
                <i class="fa-solid fa-print text-xs" aria-hidden="true"></i>พิมพ์ใบส่งซ่อม
            </button>
        </div>
    </div>

    <div class="print-page ext-sheet">
        <!-- Header -->
        <div class="top-header">
            <div class="title">ใบส่งซ่อม</div>
            <div class="hospital-info">
                <div><?php echo htmlspecialchars($hospitalName, ENT_QUOTES, 'UTF-8'); ?></div>
                <div>วันที่ <span class="leader" style="min-width: 110px;"><?php echo htmlspecialchars($dateFull, ENT_QUOTES, 'UTF-8'); ?></span></div>
            </div>
        </div>

        <!-- เรียน + ส่งซ่อม -->
        <p><span class="label-bold">เรียน</span> &nbsp;<?php echo htmlspecialchars($directorTitle, ENT_QUOTES, 'UTF-8'); ?></p>
        <p class="indent">
            ด้วยกลุ่มงาน/ฝ่าย/แผนก <span class="leader" style="min-width: 200px;"><?php echo htmlspecialchars($department, ENT_QUOTES, 'UTF-8'); ?></span>
            ขอส่งซ่อมดังรายการต่อไปนี้
        </p>
        <p>ดังนี้ (ระบุ ชื่อ/ประเภท/สถานที่ตั้ง/อาการ สิ่งของที่ชำรุดโดยละเอียด)</p>

        <!-- รายการ (เส้นล้วน ไม่มีเลข) -->
        <div class="item-row">
            <span class="content"><?php echo htmlspecialchars($item1, ENT_QUOTES, 'UTF-8'); ?></span>
        </div>
        <div class="item-row">
            <span class="content"><?php echo htmlspecialchars($item2, ENT_QUOTES, 'UTF-8'); ?></span>
        </div>
        <div class="item-row">
            <span class="content">&nbsp;</span>
        </div>
        <div class="item-row">
            <span class="content">&nbsp;</span>
        </div>

        <!-- ลงชื่อผู้ส่งซ่อม -->
        <div class="sig-row print-avoid-break" style="margin-top: 24px;">
            <div class="sig-block">
                <p>ลงชื่อ <span class="sig-line"></span> ผู้ส่งซ่อม</p>
                <p class="name-line">( <?php echo htmlspecialchars($r['staff_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?> )</p>
            </div>
        </div>

        <!-- ส่วนที่ 2: ขออนุมัติจัดซื้อจัดจ้าง -->
        <p style="margin-top: 14px;"><span class="label-bold">เรียน</span> &nbsp;<?php echo htmlspecialchars($directorTitle, ENT_QUOTES, 'UTF-8'); ?></p>
        <p class="indent">งานซ่อมบำรุงดำเนินการซ่อมแล้ว ขออนุมัติจัดซื้อจัดจ้างดังรายการต่อไปนี้</p>

        <div class="item-row" style="margin-top: 6px;">
            <span class="num" style="width: auto;">รายการที่ 1</span>
            <span style="margin-left:4px;">ขออนุมัติซื้อ/จ้าง</span>
            <span class="content"><?php echo htmlspecialchars($purchase1, ENT_QUOTES, 'UTF-8'); ?></span>
        </div>
        <div class="item-row" style="margin-left: 86px;">
            <span class="content">&nbsp;</span>
        </div>

        <div class="item-row">
            <span class="num" style="width: auto;">รายการที่ 2</span>
            <span style="margin-left:4px;">ขออนุมัติซื้อ/จ้าง</span>
            <span class="content">&nbsp;</span>
        </div>
        <div class="item-row" style="margin-left: 86px;">
            <span class="content">&nbsp;</span>
        </div>

        <div class="item-row">
            <span class="num" style="width: auto;">รายการที่ 3</span>
            <span style="margin-left:4px;">ขออนุมัติซื้อ/จ้าง</span>
            <span class="content">&nbsp;</span>
        </div>
        <div class="item-row" style="margin-left: 86px;">
            <span class="content">&nbsp;</span>
        </div>

        <div class="item-row">
            <span class="num" style="width: auto;">รายการที่ 4</span>
            <span style="margin-left:4px;">ขออนุมัติซื้อ/จ้าง</span>
            <span class="content">&nbsp;</span>
        </div>
        <div class="item-row" style="margin-left: 86px;">
            <span class="content">&nbsp;</span>
        </div>

        <!-- จึงเรียนมาเพื่อโปรดพิจารณา + ช่าง/ผู้ขอซื้อ -->
        <p class="indent" style="margin-top: 10px;">จึงเรียนมาเพื่อโปรดพิจารณา</p>
        <div class="sig-row print-avoid-break" style="margin-top: 4px;">
            <div class="sig-block">
                <p>ลงชื่อ <span class="sig-line"></span> ช่าง/ผู้ขอซื้อ</p>
                <p class="name-line">( <span class="sig-line" style="min-width:170px;"><?php echo htmlspecialchars($r['assigned_to'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span> )</p>
            </div>
        </div>

        <!-- Footer: หัวหน้าเจ้าหน้าที่ + ผู้อนุมัติ -->
        <div class="footer-grid print-avoid-break">
            <div>
                <p><span class="label-bold">เรียน</span> &nbsp;<?php echo htmlspecialchars($directorTitle, ENT_QUOTES, 'UTF-8'); ?></p>
                <p class="indent" style="padding-left: 32px;">เพื่อโปรดพิจารณา</p>
                <p style="margin-top: 26px;">ลงชื่อ <span class="sig-line"></span> หัวหน้าเจ้าหน้าที่</p>
                <p class="name-line">( <?php echo htmlspecialchars($chiefName, ENT_QUOTES, 'UTF-8'); ?> )</p>
                <p class="name-line" style="font-size: 14px;"><?php echo htmlspecialchars($chiefTitle, ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
            <div style="text-align: center;">
                <p class="label-bold">อนุมัติ</p>
                <p style="margin-top: 38px;">ลงชื่อ <span class="sig-line"></span></p>
                <p>( <?php echo htmlspecialchars($directorName, ENT_QUOTES, 'UTF-8'); ?> )</p>
                <p style="font-size: 14px;"><?php echo htmlspecialchars($directorTitle, ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
        </div>
    </div>
</body>
</html>
