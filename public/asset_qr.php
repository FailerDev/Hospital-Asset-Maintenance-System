<?php
// public/asset_qr.php — ระบบพิมพ์สติกเกอร์ QR Code ครุภัณฑ์ (รองรับ Thermal 50x30 มม., 60x40 มม., และกระดาษ A4 3 คอลัมน์)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

require_once __DIR__ . '/../src/init.php';

requirePermission('asset.asset.view');

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$layout = (string)($_GET['layout'] ?? 'a4_3col');
if (!in_array($layout, ['thermal_50x30', 'thermal_60x40', 'a4_3col'], true)) {
    $layout = 'a4_3col';
}

$deptFilter = isset($_GET['dept']) && $_GET['dept'] !== '' && $_GET['dept'] !== 'all' ? (int)$_GET['dept'] : 0;
$catFilter  = isset($_GET['category']) && array_key_exists((string)$_GET['category'], assetCategories()) ? (string)$_GET['category'] : '';

$ids = [];
if (!empty($_GET['id'])) {
    $ids[] = (int)$_GET['id'];
} elseif (!empty($_GET['ids'])) {
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$_GET['ids'])), fn($v) => $v > 0)));
}

$departments = getActiveDepartments();

if (!empty($ids)) {
    $ids          = array_slice($ids, 0, 150);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $where        = ["a.id IN ($placeholders)", "a.deleted_at IS NULL"];
    $params       = $ids;
    if ($deptFilter > 0) {
        $where[]  = 'a.department_id = ?';
        $params[] = $deptFilter;
    }
    if ($catFilter !== '') {
        $where[]  = 'a.category = ?';
        $params[] = $catFilter;
    }
    $stmt = $pdo->prepare(
        "SELECT a.id, a.asset_code, a.name, a.serial_number, a.location, d.name AS dept_name, a.category
         FROM assets a
         LEFT JOIN departments d ON d.id = a.department_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY a.asset_code, a.id"
    );
    $stmt->execute($params);
    $assets = $stmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($deptFilter > 0 || $catFilter !== '') {
    $where  = ["a.deleted_at IS NULL", "a.status != 'จำหน่าย'"];
    $params = [];
    if ($deptFilter > 0) {
        $where[]  = 'a.department_id = ?';
        $params[] = $deptFilter;
    }
    if ($catFilter !== '') {
        $where[]  = 'a.category = ?';
        $params[] = $catFilter;
    }
    $stmt = $pdo->prepare(
        "SELECT a.id, a.asset_code, a.name, a.serial_number, a.location, d.name AS dept_name, a.category
         FROM assets a
         LEFT JOIN departments d ON d.id = a.department_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY a.asset_code, a.id LIMIT 150"
    );
    $stmt->execute($params);
    $assets = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    http_response_code(400);
    exit('ไม่พบรหัสครุภัณฑ์หรือเงื่อนไขแผนก/หมวดที่ต้องการพิมพ์ QR Code');
}

if (empty($assets)) {
    http_response_code(404);
    exit('ไม่พบครุภัณฑ์ตามเงื่อนไขที่ระบุ');
}

$baseUrl = '';
$configuredCandidates = [
    rtrim((string)env('APP_URL', ''), '/'),
    rtrim((string)getSetting('system_url', ''), '/'),
];
foreach ($configuredCandidates as $cand) {
    if ($cand === '') {
        continue;
    }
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

$qrPixelSize = $layout === 'thermal_50x30' ? 76 : ($layout === 'thermal_60x40' ? 96 : 110);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สติกเกอร์ QR ครุภัณฑ์ (<?php echo count($assets); ?> รายการ)</title>
    <link rel="stylesheet" href="assets/css/tokens.css?v=<?php echo $tokensVer; ?>">
    <link rel="stylesheet" href="assets/css/kit.css?v=<?php echo $kitVer; ?>">
    <link rel="stylesheet" href="assets/css/print.css?v=<?php echo $printVer; ?>">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css?v=<?php echo $faVer; ?>">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?php echo $fontsVer; ?>">
    <script src="assets/js/qrcode.min.js?v=<?php echo $qrVer; ?>"></script>
    <style>
        body { background: var(--bg); color: var(--ink); }
        .qr-card.is-excluded { opacity: .32; filter: grayscale(1); }
        .qr-box { background: #fff; padding: 1.5mm; border-radius: 4px; flex-shrink: 0; }
        .qr-box canvas, .qr-box img { display: block; }

        /* Layout 1: A4 3 Columns */
        .layout-a4_3col .qr-grid {
            display: grid; grid-template-columns: repeat(3, 1fr); gap: 4mm;
        }
        .layout-a4_3col .qr-card {
            background: #fff; color: #0f172a; border: 1.5px dashed #94a3b8; border-radius: 6px;
            padding: 5mm 4mm; text-align: center; display: flex; flex-direction: column; align-items: center; gap: 3px;
            break-inside: avoid; page-break-inside: avoid; position: relative;
        }

        /* Layout 2: Thermal 50x30 mm */
        .layout-thermal_50x30 .qr-grid {
            display: flex; flex-wrap: wrap; gap: 4mm; justify-content: center;
        }
        .layout-thermal_50x30 .qr-card {
            width: 50mm; height: 30mm; box-sizing: border-box;
            background: #fff; color: #0f172a; border: 1px dashed #94a3b8; border-radius: 4px;
            padding: 2mm; display: flex; flex-direction: row; align-items: center; gap: 2mm;
            overflow: hidden; position: relative; break-inside: avoid; page-break-after: always;
        }
        .layout-thermal_50x30 .qr-meta { min-width: 0; flex: 1; text-align: left; }
        .layout-thermal_50x30 .asset-code { font-size: 9.5px; line-height: 1.15; }
        .layout-thermal_50x30 .asset-name { font-size: 8.5px; line-height: 1.2; max-height: 2.4em; overflow: hidden; }
        .layout-thermal_50x30 .dept-tag, .layout-thermal_50x30 .hint { font-size: 7.5px; }

        /* Layout 3: Thermal 60x40 mm */
        .layout-thermal_60x40 .qr-grid {
            display: flex; flex-wrap: wrap; gap: 4mm; justify-content: center;
        }
        .layout-thermal_60x40 .qr-card {
            width: 60mm; height: 40mm; box-sizing: border-box;
            background: #fff; color: #0f172a; border: 1px dashed #94a3b8; border-radius: 5px;
            padding: 2.5mm; display: flex; flex-direction: row; align-items: center; gap: 2.5mm;
            overflow: hidden; position: relative; break-inside: avoid; page-break-after: always;
        }
        .layout-thermal_60x40 .qr-meta { min-width: 0; flex: 1; text-align: left; }
        .layout-thermal_60x40 .asset-code { font-size: 11px; line-height: 1.2; }
        .layout-thermal_60x40 .asset-name { font-size: 9.5px; line-height: 1.25; max-height: 2.5em; overflow: hidden; }
        .layout-thermal_60x40 .dept-tag, .layout-thermal_60x40 .hint { font-size: 8.5px; }

        .hosp-tag { font-size: 8.5px; font-weight: 700; color: #0369a1; letter-spacing: .01em; }
        .asset-code { font-family: 'Courier New', monospace; font-weight: 700; font-size: 12.5px; color: #000; word-break: break-all; }
        .asset-name { font-size: 11.5px; line-height: 1.25; max-height: 2.5em; overflow: hidden; color: #0f172a; font-weight: 600; }
        .dept-tag { font-size: 10px; color: #334155; }
        .qr-toggle-cb { position: absolute; top: 4px; right: 4px; width: 16px; height: 16px; cursor: pointer; }

        @media print {
            body { background: #fff !important; }
            .qr-card.is-excluded, .qr-toggle-cb { display: none !important; }
            <?php if ($layout === 'thermal_50x30'): ?>
            @page { size: 50mm 30mm; margin: 0; }
            .print-page { padding: 0 !important; margin: 0 !important; }
            .layout-thermal_50x30 .qr-grid { display: block !important; }
            .layout-thermal_50x30 .qr-card { border: 0 !important; border-radius: 0 !important; }
            <?php elseif ($layout === 'thermal_60x40'): ?>
            @page { size: 60mm 40mm; margin: 0; }
            .print-page { padding: 0 !important; margin: 0 !important; }
            .layout-thermal_60x40 .qr-grid { display: block !important; }
            .layout-thermal_60x40 .qr-card { border: 0 !important; border-radius: 0 !important; }
            <?php else: ?>
            @page { size: A4 portrait; margin: 8mm 6mm; }
            .layout-a4_3col .qr-grid { grid-template-columns: repeat(3, 1fr) !important; }
            <?php endif; ?>
        }
    </style>
</head>
<body class="pm-th layout-<?php echo h($layout); ?>">
    <div class="no-print print-toolbar" style="flex-wrap:wrap; gap:10px;">
        <div style="display:flex; align-items:center; gap:10px;">
            <i class="fa-solid fa-qrcode fl-t-brand"></i>
            <strong class="fl-t-strong" style="font-size:15px;">
                พิมพ์สติกเกอร์ QR ครุภัณฑ์ (<span id="qrActiveCount" class="pm-num"><?php echo count($assets); ?></span> / <?php echo count($assets); ?> ดวง)
            </strong>
        </div>

        <form method="GET" action="asset_qr" style="display:flex; flex-wrap:wrap; align-items:center; gap:8px;">
            <?php if (!empty($_GET['id'])): ?>
                <input type="hidden" name="id" value="<?php echo (int)$_GET['id']; ?>">
            <?php elseif (!empty($_GET['ids'])): ?>
                <input type="hidden" name="ids" value="<?php echo h((string)$_GET['ids']); ?>">
            <?php endif; ?>

            <select name="layout" onchange="this.form.submit()" class="cc-select" style="width:auto; height:34px; font-size:12.5px;">
                <option value="thermal_50x30" <?php echo $layout === 'thermal_50x30' ? 'selected' : ''; ?>>สติกเกอร์ความร้อน 50x30 มม.</option>
                <option value="thermal_60x40" <?php echo $layout === 'thermal_60x40' ? 'selected' : ''; ?>>สติกเกอร์ความร้อน 60x40 มม.</option>
                <option value="a4_3col" <?php echo $layout === 'a4_3col' ? 'selected' : ''; ?>>กระดาษ A4 (3 คอลัมน์)</option>
            </select>

            <select name="dept" onchange="this.form.submit()" class="cc-select" style="width:auto; height:34px; font-size:12.5px;">
                <option value="all">ทุกแผนก</option>
                <?php foreach ($departments as $d): ?>
                <option value="<?php echo (int)$d['id']; ?>" <?php echo $deptFilter === (int)$d['id'] ? 'selected' : ''; ?>><?php echo h($d['name']); ?></option>
                <?php endforeach; ?>
            </select>

            <select name="category" onchange="this.form.submit()" class="cc-select" style="width:auto; height:34px; font-size:12.5px;">
                <option value="">ทุกหมวด</option>
                <?php foreach (assetCategories() as $ck => $cl): ?>
                <option value="<?php echo h($ck); ?>" <?php echo $catFilter === $ck ? 'selected' : ''; ?>><?php echo h($cl); ?></option>
                <?php endforeach; ?>
            </select>

            <button type="button" id="qrSelectAllBtn" class="cc-btn cc-btn-ghost cc-btn-sm">เลือกทั้งหมด</button>
            <button type="button" onclick="window.close(); history.back();" class="cc-btn cc-btn-ghost cc-btn-sm">
                <i class="fa-solid fa-arrow-left text-xs"></i> กลับ
            </button>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-primary cc-btn-sm">
                <i class="fa-solid fa-print text-xs"></i> สั่งพิมพ์สติกเกอร์
            </button>
        </form>
    </div>

    <div class="print-page">
        <div class="qr-grid">
            <?php foreach ($assets as $a):
                $url           = $baseUrl . '/repair?asset_id=' . (int)$a['id'];
                $assetCodeText = $a['asset_code'] ?: ('A-' . str_pad((string)$a['id'], 4, '0', STR_PAD_LEFT));
            ?>
            <div class="qr-card print-avoid-break">
                <input type="checkbox" class="qr-toggle-cb no-print" checked title="ติ๊กเพื่อรวมในการพิมพ์">
                <div class="qr-box" data-url="<?php echo h($url); ?>"></div>
                <div class="qr-meta">
                    <div class="hosp-tag">รพ.แก่งสนามนาง</div>
                    <div class="asset-code"><?php echo h($assetCodeText); ?></div>
                    <div class="asset-name"><?php echo h($a['name']); ?></div>
                    <?php if (!empty($a['serial_number']) && $layout !== 'thermal_50x30'): ?>
                    <div class="dept-tag" style="font-family:monospace;">S/N: <?php echo h($a['serial_number']); ?></div>
                    <?php endif; ?>
                    <?php if (!empty($a['dept_name'])): ?>
                    <div class="dept-tag"><?php echo h($a['dept_name']); ?><?php echo !empty($a['location']) ? (' · ' . h($a['location'])) : ''; ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function () {
        var qrSize = <?php echo (int)$qrPixelSize; ?>;
        document.querySelectorAll('.qr-box').forEach(function (el) {
            new QRCode(el, {
                text: el.dataset.url,
                width: qrSize,
                height: qrSize,
                correctLevel: QRCode.CorrectLevel.M
            });
        });

        var countEl = document.getElementById('qrActiveCount');
        function syncCount() {
            var c = 0;
            document.querySelectorAll('.qr-toggle-cb').forEach(function (cb) {
                var card = cb.closest('.qr-card');
                if (card) { card.classList.toggle('is-excluded', !cb.checked); }
                if (cb.checked) { c++; }
            });
            if (countEl) { countEl.textContent = String(c); }
        }
        document.querySelectorAll('.qr-toggle-cb').forEach(function (cb) {
            cb.addEventListener('change', syncCount);
        });
        var allBtn = document.getElementById('qrSelectAllBtn');
        if (allBtn) {
            allBtn.addEventListener('click', function () {
                document.querySelectorAll('.qr-toggle-cb').forEach(function (cb) { cb.checked = true; });
                syncCount();
            });
        }
    });
    </script>
</body>
</html>
