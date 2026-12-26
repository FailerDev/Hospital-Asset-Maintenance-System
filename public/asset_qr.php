<?php
// =============================================================================
// asset_qr.php — แสดง QR code ของ asset พร้อมพิมพ์เป็นสติกเกอร์
//   ?id=X        → 1 QR
//   ?ids=1,2,3   → batch (หลาย QR ในหน้าเดียว)
// QR encode: APP_URL/repair?asset_id=X
// =============================================================================
require_once __DIR__ . '/../src/init.php';

requirePermission('asset.asset.view');

$ids = [];
if (!empty($_GET['id'])) {
    $ids[] = (int)$_GET['id'];
} elseif (!empty($_GET['ids'])) {
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $_GET['ids'])))));
}

if (empty($ids)) {
    http_response_code(400);
    exit('ไม่พบรหัสครุภัณฑ์ที่ต้องการพิมพ์ QR Code');
}

// limit batch size 100
$ids = array_slice($ids, 0, 100);
$placeholders = implode(',', array_fill(0, count($ids), '?'));
$stmt = $pdo->prepare("
    SELECT a.id, a.asset_code, a.name, a.location, d.name AS dept_name, a.category
    FROM assets a
    LEFT JOIN departments d ON d.id = a.department_id
    WHERE a.id IN ($placeholders) AND a.deleted_at IS NULL
    ORDER BY a.asset_code, a.name
");
$stmt->execute($ids);
$assets = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($assets)) {
    http_response_code(404);
    exit('ไม่พบครุภัณฑ์ที่ระบุ');
}

// ลำดับความสำคัญของ base URL (กัน Host Header Injection):
//   1. ค่า APP_URL ใน .env (ไม่เอาค่าตัวอย่าง knhre.example.com) หรือ system_url ใน settings
//   2. fallback ไป detectBaseUrl() เฉพาะเมื่อไม่ได้ตั้งค่าไว้
$baseUrl = '';
$configuredCandidates = [
    rtrim((string)env('APP_URL', ''), '/'),
    rtrim((string)getSetting('system_url', ''), '/'),
];
foreach ($configuredCandidates as $cand) {
    if ($cand === '') continue;
    $parsed = parse_url($cand);
    $scheme = strtolower($parsed['scheme'] ?? '');
    $host   = strtolower($parsed['host'] ?? '');
    if (in_array($scheme, ['http', 'https'], true) && $host !== '' && $host !== 'knhre.example.com') {
        $baseUrl = $cand;
        break;
    }
}
if ($baseUrl === '') {
    $detected = detectBaseUrl();
    $parsed   = parse_url($detected);
    if ($detected !== '' && in_array(strtolower($parsed['scheme'] ?? ''), ['http', 'https'], true)) {
        $baseUrl = rtrim($detected, '/');
    }
}
if ($baseUrl === '') {
    $baseUrl = 'http://localhost';
}

$tokensVer = file_exists(__DIR__ . '/assets/css/tokens.css') ? filemtime(__DIR__ . '/assets/css/tokens.css') : '1';
$kitVer    = file_exists(__DIR__ . '/assets/css/kit.css') ? filemtime(__DIR__ . '/assets/css/kit.css') : '1';
$printVer  = file_exists(__DIR__ . '/assets/css/print.css') ? filemtime(__DIR__ . '/assets/css/print.css') : '1';
$faVer     = file_exists(__DIR__ . '/assets/css/fontawesome.min.css') ? filemtime(__DIR__ . '/assets/css/fontawesome.min.css') : '1';
$fontsVer  = file_exists(__DIR__ . '/assets/css/fonts.css') ? filemtime(__DIR__ . '/assets/css/fonts.css') : '1';
$qrVer     = file_exists(__DIR__ . '/assets/js/qrcode.min.js') ? filemtime(__DIR__ . '/assets/js/qrcode.min.js') : '1';
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>QR Code ครุภัณฑ์ (<?php echo count($assets); ?> รายการ)</title>
    <link rel="stylesheet" href="assets/css/tokens.css?v=<?php echo $tokensVer; ?>">
    <link rel="stylesheet" href="assets/css/kit.css?v=<?php echo $kitVer; ?>">
    <link rel="stylesheet" href="assets/css/print.css?v=<?php echo $printVer; ?>">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css?v=<?php echo $faVer; ?>">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?php echo $fontsVer; ?>">
    <script src="assets/js/qrcode.min.js?v=<?php echo $qrVer; ?>"></script>
    <style>
        .qr-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 4mm;
        }
        @media screen and (max-width: 640px) {
            .qr-grid { grid-template-columns: repeat(2, 1fr); }
        }
        .qr-card {
            border: 1.5px dashed #94a3b8;
            border-radius: 6px;
            padding: 6mm 4mm;
            text-align: center;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
            break-inside: avoid;
            page-break-inside: avoid;
        }
        .qr-card .qr-box { background: #fff; padding: 2mm; }
        .qr-card .qr-box canvas,
        .qr-card .qr-box img { display: block; }
        .qr-card .asset-code {
            font-family: 'Courier New', monospace;
            font-weight: 700;
            font-size: 13px;
            margin-top: 4px;
            color: #000;
        }
        .qr-card .asset-name {
            font-size: 12px;
            line-height: 1.25;
            max-height: 2.6em;
            overflow: hidden;
            word-break: break-word;
            color: #0f172a;
        }
        .qr-card .dept-tag {
            font-size: 10px;
            background: #f1f5f9;
            padding: 1px 6px;
            border-radius: 999px;
            color: #334155;
        }
        .qr-card .loc-tag {
            font-size: 10px;
            color: #475569;
        }
        .qr-card .hint {
            font-size: 9px;
            color: #64748b;
            margin-top: 2px;
        }
        @media print {
            @page { size: A4 portrait; margin: 8mm 6mm; }
            .qr-grid { grid-template-columns: repeat(3, 1fr) !important; }
            .qr-card { border-color: #cbd5e1; }
        }
    </style>
</head>
<body>
    <div class="no-print print-toolbar">
        <div style="display:flex; align-items:center; gap:10px;">
            <i class="fa-solid fa-qrcode fl-t-brand" aria-hidden="true"></i>
            <strong class="fl-t-strong" style="font-size:16px;">QR Code ครุภัณฑ์ (<?php echo number_format(count($assets)); ?> รายการ)</strong>
        </div>
        <div style="display:flex; gap:8px;">
            <button type="button" onclick="window.close(); history.back();" class="cc-btn cc-btn-ghost cc-btn-sm">
                <i class="fa-solid fa-arrow-left text-xs" aria-hidden="true"></i>กลับ / ปิด
            </button>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-primary cc-btn-sm">
                <i class="fa-solid fa-print text-xs" aria-hidden="true"></i>พิมพ์สติกเกอร์ QR
            </button>
        </div>
    </div>

    <div class="print-page">
        <div class="qr-grid">
            <?php foreach ($assets as $a):
                $url = $baseUrl . '/repair?asset_id=' . (int)$a['id'];
                $assetCodeText = $a['asset_code'] ?: ('A-' . str_pad((string)$a['id'], 4, '0', STR_PAD_LEFT));
            ?>
            <div class="qr-card print-avoid-break">
                <div class="qr-box" data-url="<?php echo htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); ?>"></div>
                <div class="asset-code"><?php echo htmlspecialchars($assetCodeText, ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="asset-name"><?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                <?php if (!empty($a['dept_name'])): ?>
                <div class="dept-tag"><?php echo htmlspecialchars($a['dept_name'], ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <?php if (!empty($a['location'])): ?>
                <div class="loc-tag"><?php echo htmlspecialchars($a['location'], ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <div class="hint">สแกนเพื่อแจ้งซ่อม</div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('.qr-box').forEach(el => {
            new QRCode(el, {
                text: el.dataset.url,
                width: 110,
                height: 110,
                correctLevel: QRCode.CorrectLevel.M
            });
        });
    });
    </script>
</body>
</html>
