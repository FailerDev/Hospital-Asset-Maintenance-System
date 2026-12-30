<?php
// =============================================================================
// repair_print.php — พิมพ์ใบงาน "บันทึกข้อความ รายงานขอซ่อม" (A4 portrait)
// =============================================================================
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn()) {
    http_response_code(403);
    exit('ไม่มีสิทธิ์เข้าถึง กรุณาเข้าสู่ระบบก่อน');
}

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit('ไม่พบเลขที่ใบงานขอซ่อม');
}

$stmt = $pdo->prepare("
    SELECT r.*, a.asset_code, a.name AS asset_name, a.category AS asset_category,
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
    exit('คุณไม่มีสิทธิ์เข้าถึงใบงานซ่อมนี้');
}

$hospitalName   = getSetting('hospital_name', 'โรงพยาบาล');
$province       = getSetting('hospital_province', '');
$documentPrefix = getSetting('document_form_prefix', 'นม. 0033');
$directorName   = getSetting('director_name', '');
$directorTitle  = getSetting('director_title', 'ผู้อำนวยการ' . $hospitalName);
$chiefName      = getSetting('admin_chief_name', '');
$chiefTitle     = getSetting('admin_chief_title', 'หัวหน้ากลุ่มงานบริหารทั่วไป');

function thaiDateFull($timestamp) {
    if (!$timestamp) return '';
    $months = ['', 'มกราคม','กุมภาพันธ์','มีนาคม','เมษายน','พฤษภาคม','มิถุนายน','กรกฎาคม','สิงหาคม','กันยายน','ตุลาคม','พฤศจิกายน','ธันวาคม'];
    $t = strtotime($timestamp);
    return (int)date('j', $t) . ' ' . $months[(int)date('n', $t)] . ' ' . (date('Y', $t) + 543);
}

$repairCode  = 'R' . str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT);
$createdThai = thaiDate($r['created_at'], false);
$asset_label = $r['model'] ?: ($r['asset_name'] ?? '-');
$asset_code  = $r['asset_code'] ?? '';
$serial      = $r['serial_number'] ?? '';
$department  = $r['department'] ?: ($r['dept_from_asset'] ?? '');

$itemDescription = trim($asset_label);
if ($asset_code !== '') $itemDescription .= ' (' . $asset_code . ')';
if ($serial !== '' && $serial !== $asset_code) $itemDescription .= ' S/N: ' . $serial;

$garudaPath = __DIR__ . '/assets/img/garuda.png';
$logoPath   = __DIR__ . '/assets/img/logo.png';
if (file_exists($garudaPath)) {
    $emblemFile = 'assets/img/garuda.png';
    $emblemVer  = filemtime($garudaPath);
} elseif (file_exists($logoPath)) {
    $emblemFile = 'assets/img/logo.png';
    $emblemVer  = filemtime($logoPath);
} else {
    $emblemFile = '';
    $emblemVer  = 0;
}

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
    <title>ใบงานขอซ่อม <?php echo htmlspecialchars($repairCode, ENT_QUOTES, 'UTF-8'); ?></title>
    <link rel="stylesheet" href="assets/css/tokens.css?v=<?php echo $tokensVer; ?>">
    <link rel="stylesheet" href="assets/css/kit.css?v=<?php echo $kitVer; ?>">
    <link rel="stylesheet" href="assets/css/print.css?v=<?php echo $printVer; ?>">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css?v=<?php echo $faVer; ?>">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?php echo $fontsVer; ?>">
    <style>
        .memo-sheet {
            font-family: 'Sarabun', 'TH Sarabun New', sans-serif;
            color: #000;
            font-size: 14px;
            line-height: 1.4;
        }
        .memo-sheet p { margin: 0 0 3px 0; }
        .header {
            position: relative;
            margin-bottom: 6px;
            min-height: 88px;
        }
        .header .emblem {
            position: absolute; top: 0; left: 0;
            width: 72px; height: 72px;
        }
        .header .emblem img { width: 100%; height: 100%; object-fit: contain; }
        .header .emblem-fallback {
            width: 100%; height: 100%;
            border: 1px dashed #999;
            display: flex; align-items: center; justify-content: center;
            font-size: 11px; color: #999;
        }
        .header .title {
            text-align: center;
            font-size: 24px;
            font-weight: 700;
            letter-spacing: 1px;
            padding-top: 72px;
        }
        .header .ref-box {
            position: absolute; top: 4px; right: 0;
            width: 190px;
            border: 1px solid #000;
            padding: 3px 6px;
            font-size: 12px;
            line-height: 1.5;
            text-align: left;
        }
        .header .ref-box .ref-title {
            text-align: right; margin-bottom: 1px; font-style: italic;
            border-bottom: 1px dotted #aaa; padding-bottom: 1px;
        }
        .leader {
            border-bottom: 1px dotted #555;
            display: inline-block;
            min-width: 90px;
            max-width: 100%;
            vertical-align: baseline;
        }
        .leader-wrap {
            display: inline;
            text-decoration: underline dotted #555;
            text-underline-offset: 4px;
            overflow-wrap: break-word;
            word-break: break-word;
        }
        .italic-label { font-style: italic; }
        .indent { padding-left: 56px; }
        .doc-meta-row {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 4px 16px;
            margin-bottom: 3px;
        }
        .check-box {
            display: inline-block;
            position: relative;
            width: 14px; height: 14px;
            border: 1.5px solid #000;
            vertical-align: -3px;
            margin: 0 4px 0 6px;
        }
        .check-box.checked::after {
            content: "";
            position: absolute;
            left: 3px;
            top: 0px;
            width: 4px;
            height: 8px;
            border: solid #000;
            border-width: 0 2px 2px 0;
            transform: rotate(45deg);
        }
        table.form-table {
            border-collapse: collapse;
            width: 100%;
            margin: 6px 0;
            font-size: 13px;
        }
        table.form-table th,
        table.form-table td {
            border: 1px solid #000;
            padding: 4px 6px;
            vertical-align: top;
            background: transparent;
        }
        table.form-table th { font-weight: 600; text-align: center; }
        table.form-table td.idx,
        table.form-table td.center { text-align: center; }
        table.form-table tbody tr { height: 24px; }
        .sig-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px 20px;
            margin-top: 6px;
        }
        .sig-line {
            border-bottom: 1px dotted #555;
            display: inline-block;
            min-width: 170px;
        }
        .name-line { text-align: center; padding-left: 28px; }
        .underline-heading { text-decoration: underline; font-weight: 600; }
        @media print {
            @page { size: A4 portrait; margin: 10mm 14mm; }
        }
    </style>
</head>
<body>
    <div class="no-print print-toolbar">
        <div style="display:flex; align-items:center; gap:10px;">
            <i class="fa-solid fa-file-lines fl-t-brand" aria-hidden="true"></i>
            <strong class="fl-t-strong" style="font-size:15px;">ใบงานขอซ่อม <?php echo htmlspecialchars($repairCode, ENT_QUOTES, 'UTF-8'); ?></strong>
        </div>
        <div style="display:flex; gap:8px;">
            <button type="button" onclick="window.close(); history.back();" class="cc-btn cc-btn-ghost cc-btn-sm">
                <i class="fa-solid fa-arrow-left text-xs" aria-hidden="true"></i>กลับ / ปิด
            </button>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-primary cc-btn-sm">
                <i class="fa-solid fa-print text-xs" aria-hidden="true"></i>พิมพ์ใบงาน
            </button>
        </div>
    </div>

    <div class="print-page memo-sheet">
        <!-- ===== Header (รูปแบบหนังสือราชการ: ครุฑซ้าย + บันทึกข้อความกลาง + กล่องเลขขวา) ===== -->
        <div class="header">
            <div class="emblem">
                <?php if ($emblemFile): ?>
                <img src="<?php echo $emblemFile; ?>?v=<?php echo $emblemVer; ?>" alt="ตราครุฑ">
                <?php else: ?>
                <div class="emblem-fallback">[ตราครุฑ]</div>
                <?php endif; ?>
            </div>
            <div class="title">บันทึกข้อความ</div>

            <div class="ref-box">
                <div class="ref-title">งานพัสดุ</div>
                <div>ใบงานที่ <span class="leader" style="min-width:110px;"><?php echo htmlspecialchars($repairCode, ENT_QUOTES, 'UTF-8'); ?></span></div>
                <div>วันที่ <span class="leader" style="min-width:130px;"></span></div>
                <div>เวลา <span class="leader" style="min-width:130px;"></span></div>
            </div>
        </div>

        <!-- ===== หัวเอกสาร ===== -->
        <p style="overflow-wrap: break-word;">
            <span class="italic-label">ส่วนราชการ</span> งาน
            <span class="leader" style="min-width:90px;"></span>
            กลุ่มงาน
            <span class="leader" style="min-width:110px;"><?php echo htmlspecialchars($department, ENT_QUOTES, 'UTF-8'); ?></span>
            <?php echo htmlspecialchars($hospitalName, ENT_QUOTES, 'UTF-8'); ?><?php echo $province !== '' ? ' ' . htmlspecialchars($province, ENT_QUOTES, 'UTF-8') : ''; ?>
        </p>
        <div class="doc-meta-row">
            <span>
                ที่ <?php echo htmlspecialchars($documentPrefix, ENT_QUOTES, 'UTF-8'); ?>
                <span class="leader" style="min-width:70px;"></span>
                /
                <span class="leader" style="min-width:50px;"></span>
            </span>
            <span>
                วันที่ <span class="leader" style="min-width:180px;"><?php echo htmlspecialchars($createdThai, ENT_QUOTES, 'UTF-8'); ?></span>
            </span>
        </div>
        <p><span class="italic-label">เรื่อง</span> &nbsp;รายงานขอซื้อ / ซ่อม / จ้าง / สร้าง</p>
        <p><span class="italic-label">เรียน</span> &nbsp;<?php echo htmlspecialchars($directorTitle, ENT_QUOTES, 'UTF-8'); ?></p>

        <!-- ===== Body ===== -->
        <p class="indent" style="margin-top:6px;">
            ด้วยงาน <span class="leader" style="min-width:130px;"></span>
            กลุ่มงาน <span class="leader" style="min-width:170px;"><?php echo htmlspecialchars($department, ENT_QUOTES, 'UTF-8'); ?></span>
            <?php echo htmlspecialchars($hospitalName, ENT_QUOTES, 'UTF-8'); ?>
        </p>
        <p>
            มีความประสงค์ต้องการ
            <span class="check-box">&nbsp;</span> ซื้อ
            <span class="check-box checked"></span> ซ่อม
            <span class="check-box">&nbsp;</span> จ้าง
            <span class="check-box">&nbsp;</span> สร้าง
            <span class="check-box">&nbsp;</span> อื่นๆ
        </p>
        <p>
            เนื่องจาก
            <span class="leader-wrap"><?php echo htmlspecialchars($r['problem_description'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span>
            ตามรายละเอียดต่อไปนี้
        </p>

        <!-- ===== ตารางรายการ ===== -->
        <table class="form-table">
            <thead>
                <tr>
                    <th style="width: 9%;">ลำดับ</th>
                    <th style="width: 38%;">รายการ</th>
                    <th style="width: 12%;">จำนวน</th>
                    <th style="width: 16%;">ราคา</th>
                    <th style="width: 25%;">ลักษณะที่ต้องการ</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td class="idx">1</td>
                    <td><?php echo htmlspecialchars($itemDescription, ENT_QUOTES, 'UTF-8'); ?></td>
                    <td class="center">1</td>
                    <td class="center"><?php echo (isset($r['estimated_cost']) && $r['estimated_cost'] !== null && (float)$r['estimated_cost'] > 0) ? number_format((float)$r['estimated_cost'], 2) : '&nbsp;'; ?></td>
                    <td>&nbsp;</td>
                </tr>
                <?php for ($i = 0; $i < 4; $i++): ?>
                <tr>
                    <td>&nbsp;</td>
                    <td>&nbsp;</td>
                    <td>&nbsp;</td>
                    <td>&nbsp;</td>
                    <td>&nbsp;</td>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>

        <p class="indent" style="margin-top: 14px;">จึงเรียนมาเพื่อโปรดทราบ และโปรดพิจารณา</p>

        <!-- ===== Block 1: หัวหน้างาน + ผู้ขอ ===== -->
        <div class="sig-grid print-avoid-break" style="margin-top: 6px;">
            <div class="sig-block">
                <p class="underline-heading">ความเห็นของหัวหน้างาน</p>
                <p>เรียน <?php echo htmlspecialchars($directorTitle, ENT_QUOTES, 'UTF-8'); ?></p>
                <p class="indent" style="padding-left:26px;">ได้ตรวจสอบรูปแบบประกอบการรายงานแล้ว</p>
                <p>จึงเรียนมาเพื่อโปรดพิจารณา</p>
            </div>
            <div class="sig-block">
                <p>ลงชื่อ <span class="sig-line"></span> หัวหน้างาน/ผู้ขอ</p>
                <p class="name-line">( <?php echo htmlspecialchars($r['staff_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?> )</p>
                <p>ตำแหน่ง <span class="sig-line" style="min-width:210px;"><?php echo htmlspecialchars($r['user_position'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span></p>
            </div>
        </div>

        <!-- ===== Block 2: ผู้ตรวจสอบ (ทางซ้ายเต็ม) ===== -->
        <div class="print-avoid-break" style="margin-top: 20px;">
            <p>ลงชื่อ <span class="sig-line" style="min-width:250px;"></span> ผู้ตรวจสอบ</p>
            <p style="padding-left: 36px;">( <span class="sig-line" style="min-width:220px;"></span> )</p>
            <p>ตำแหน่ง <span class="sig-line" style="min-width:300px;"></span></p>
        </div>

        <!-- ===== Block 3: หัวหน้าบริหาร + ผู้อนุมัติ ===== -->
        <div class="sig-grid print-avoid-break" style="margin-top: 24px;">
            <div class="sig-block">
                <p class="underline-heading">ความเห็นของหัวหน้ากลุ่มงานบริหารทั่วไป</p>
                <p>เรียน <?php echo htmlspecialchars($directorTitle, ENT_QUOTES, 'UTF-8'); ?></p>
                <p>ได้ตรวจสอบพัสดุ / งบประมาณแล้ว</p>
                <p>เห็นควร <span class="leader" style="min-width:140px;"></span> ตามรายการข้างต้น</p>
                <p style="margin-top:4px;">ลงชื่อ <span class="sig-line"></span></p>
                <p class="name-line">( <?php echo htmlspecialchars($chiefName, ENT_QUOTES, 'UTF-8'); ?> )</p>
                <p class="name-line" style="font-size: 12px;"><?php echo htmlspecialchars($chiefTitle, ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
            <div class="sig-block">
                <p><span class="check-box">&nbsp;</span> ชอบ / อนุมัติ</p>
                <p><span class="check-box">&nbsp;</span> ไม่เห็นชอบ / ไม่อนุมัติ</p>
                <p style="margin-top: 8px;">ลงชื่อ <span class="sig-line"></span> ผู้อนุมัติ</p>
                <p class="name-line">( <?php echo htmlspecialchars($directorName, ENT_QUOTES, 'UTF-8'); ?> )</p>
                <p class="name-line" style="font-size: 12px;"><?php echo htmlspecialchars($directorTitle, ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
        </div>
    </div>
</body>
</html>
