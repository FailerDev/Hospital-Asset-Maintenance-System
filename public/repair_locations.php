<?php
// =============================================================================
// public/repair_locations.php — ทะเบียนจุดติดตั้งและป้าย QR อาคารสถานที่ / สาธารณูปโภค (Module C)
// รองรับ CRUD จุดติดตั้ง (facility_locations) + พิมพ์สติกเกอร์ QR ความร้อน 50x30 มม. และกระดาษ A4
// กฎเหล็ก: 0 Unicode Emojis — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Semantic Tokens
// =============================================================================
$pageTitle = 'จุดติดตั้งและอาคาร QR';
require_once __DIR__ . '/../src/init.php';

requirePermission('repair.repair.manage');

require_once __DIR__ . '/../src/modules/repairs/locations.php';

function rlocEsc(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

// โหมดพิมพ์ป้าย QR (?print_qr=1&ids=1,2,3&layout=a4|thermal50x30)
if (isset($_GET['print_qr']) && $_GET['print_qr'] === '1') {
    $rawIds = trim((string)($_GET['ids'] ?? ''));
    $ids    = array_values(array_unique(array_filter(array_map('intval', explode(',', $rawIds)), fn($v) => $v > 0)));
    $allLoc = facilityLocationList(['active_only' => false]);
    if (!empty($ids)) {
        $allLoc = array_values(array_filter($allLoc, fn($r) => in_array((int)$r['id'], $ids, true)));
    }
    $layout = in_array($_GET['layout'] ?? '', ['a4', 'thermal50x30'], true) ? $_GET['layout'] : 'a4';

    $baseUrl = '';
    foreach ([rtrim((string)env('APP_URL', ''), '/'), rtrim((string)getSetting('system_url', ''), '/')] as $cand) {
        if ($cand === '') continue;
        $p = parse_url($cand);
        if (in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) && !empty($p['host']) && strtolower($p['host']) !== 'knhre.example.com') {
            $baseUrl = $cand;
            break;
        }
    }
    if ($baseUrl === '') {
        $det = detectBaseUrl();
        $baseUrl = $det !== '' ? rtrim($det, '/') : 'http://localhost';
    }

    $hospitalName = getSetting('hospital_name', 'โรงพยาบาลแก่งสนามนาง');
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
    <title>ป้าย QR แจ้งซ่อมอาคารและจุดบริการ (<?php echo count($allLoc); ?> จุด)</title>
    <link rel="stylesheet" href="assets/css/tokens.css?v=<?php echo $tokensVer; ?>">
    <link rel="stylesheet" href="assets/css/kit.css?v=<?php echo $kitVer; ?>">
    <link rel="stylesheet" href="assets/css/print.css?v=<?php echo $printVer; ?>">
    <link rel="stylesheet" href="assets/css/fontawesome.min.css?v=<?php echo $faVer; ?>">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?php echo $fontsVer; ?>">
    <script src="assets/js/qrcode.min.js?v=<?php echo $qrVer; ?>"></script>
    <style>
        body { font-family: 'Sarabun', sans-serif; }
        <?php if ($layout === 'thermal50x30'): ?>
        .loc-qr-grid { display: flex; flex-direction: column; gap: 4mm; align-items: center; }
        .loc-qr-card {
            width: 50mm; height: 30mm; box-sizing: border-box;
            border: 1px dashed #94a3b8; border-radius: 3px; padding: 2mm;
            display: flex; align-items: center; gap: 2.5mm; background: #fff; color: #0f172a;
            page-break-after: always; break-after: page; overflow: hidden;
        }
        .loc-qr-box { flex-shrink: 0; background: #fff; }
        .loc-qr-meta { flex: 1; min-width: 0; text-align: left; line-height: 1.2; }
        .loc-qr-hosp { font-size: 7.5px; color: #475569; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .loc-qr-code { font-family: monospace; font-size: 10px; font-weight: 700; color: #000; margin-top: 1px; }
        .loc-qr-room { font-size: 9.5px; font-weight: 700; color: #0f172a; max-height: 2.4em; overflow: hidden; margin-top: 1px; }
        .loc-qr-zone { font-size: 7.5px; color: #334155; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        @media print {
            @page { size: 50mm 30mm; margin: 0; }
            .loc-qr-card { border: 0; border-radius: 0; }
            .print-page { padding: 0 !important; margin: 0 !important; box-shadow: none !important; }
        }
        <?php else: ?>
        .loc-qr-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 4mm; }
        .loc-qr-card {
            border: 1.5px dashed #94a3b8; border-radius: 8px; padding: 5mm 4mm;
            text-align: center; display: flex; flex-direction: column; align-items: center; gap: 4px;
            background: #fff; color: #0f172a; break-inside: avoid; page-break-inside: avoid;
        }
        .loc-qr-hosp { font-size: 10px; font-weight: 600; color: #475569; }
        .loc-qr-code { font-family: monospace; font-size: 13px; font-weight: 700; color: #000; margin-top: 2px; }
        .loc-qr-room { font-size: 13px; font-weight: 700; color: #0f172a; line-height: 1.25; }
        .loc-qr-zone { font-size: 10.5px; background: #f1f5f9; color: #334155; padding: 1px 8px; border-radius: 999px; }
        .loc-qr-hint { font-size: 9.5px; color: #0f766e; font-weight: 600; margin-top: 2px; }
        @media print {
            @page { size: A4 portrait; margin: 8mm 6mm; }
            .loc-qr-grid { grid-template-columns: repeat(3, 1fr) !important; }
        }
        <?php endif; ?>
    </style>
</head>
<body>
    <div class="no-print print-toolbar">
        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
            <i class="fa-solid fa-qrcode fl-t-brand"></i>
            <strong class="fl-t-strong">ป้าย QR แจ้งซ่อมอาคารสถานที่ (<?php echo number_format(count($allLoc)); ?> จุด)</strong>
            <div class="fl-segmented">
                <a href="?print_qr=1&amp;layout=a4&amp;ids=<?php echo rlocEsc($rawIds); ?>" class="<?php echo $layout === 'a4' ? 'fl-on' : ''; ?>">กระดาษ A4 (3 คอลัมน์)</a>
                <a href="?print_qr=1&amp;layout=thermal50x30&amp;ids=<?php echo rlocEsc($rawIds); ?>" class="<?php echo $layout === 'thermal50x30' ? 'fl-on' : ''; ?>">สติกเกอร์ความร้อน 50x30 มม.</a>
            </div>
        </div>
        <div style="display:flex; gap:8px;">
            <a href="repair_locations" class="cc-btn cc-btn-ghost cc-btn-sm"><i class="fa-solid fa-arrow-left text-xs"></i> กลับ</a>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-primary cc-btn-sm"><i class="fa-solid fa-print text-xs"></i> สั่งพิมพ์</button>
        </div>
    </div>
    <div class="print-page">
        <div class="loc-qr-grid">
            <?php foreach ($allLoc as $loc):
                $qrUrl = $baseUrl . '/repair?mode=facility&loc_token=' . rawurlencode($loc['qr_token'] ?: $loc['code']);
                $flText = trim((string)($loc['floor'] ?? ''));
                if ($flText !== '' && mb_strpos($flText, 'ชั้น') !== 0) {
                    $flText = 'ชั้น ' . $flText;
                }
                $bldgFloor = trim(($loc['building'] ?: '') . ($flText !== '' ? ' ' . $flText : ''));
            ?>
            <div class="loc-qr-card">
                <div class="loc-qr-box" data-url="<?php echo rlocEsc($qrUrl); ?>" data-size="<?php echo $layout === 'thermal50x30' ? '68' : '112'; ?>"></div>
                <?php if ($layout === 'thermal50x30'): ?>
                <div class="loc-qr-meta">
                    <div class="loc-qr-hosp"><?php echo rlocEsc($hospitalName); ?></div>
                    <div class="loc-qr-code"><?php echo rlocEsc($loc['code']); ?></div>
                    <div class="loc-qr-room"><?php echo rlocEsc($loc['room_name']); ?></div>
                    <div class="loc-qr-zone"><?php echo rlocEsc($bldgFloor ?: ($loc['utility_zone'] ?: 'สแกนแจ้งซ่อม')); ?></div>
                </div>
                <?php else: ?>
                <div class="loc-qr-hosp"><?php echo rlocEsc($hospitalName); ?></div>
                <div class="loc-qr-code"><?php echo rlocEsc($loc['code']); ?></div>
                <div class="loc-qr-room"><?php echo rlocEsc($loc['room_name']); ?></div>
                <?php if ($bldgFloor !== ''): ?><div class="text-xs" style="color:#475569;"><?php echo rlocEsc($bldgFloor); ?></div><?php endif; ?>
                <div class="loc-qr-zone"><?php echo rlocEsc($loc['utility_zone'] ?: 'อาคารทั่วไป'); ?></div>
                <div class="loc-qr-hint">สแกน QR เพื่อแจ้งซ่อมจุดนี้ทันที</div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.loc-qr-box').forEach(function(el) {
            var sz = parseInt(el.getAttribute('data-size') || '110', 10);
            new QRCode(el, { text: el.getAttribute('data-url'), width: sz, height: sz, correctLevel: QRCode.CorrectLevel.M });
        });
    });
    </script>
</body>
</html>
    <?php
    exit;
}

// POST Handler: สร้าง / แก้ไขจุดติดตั้งอาคาร
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $_SESSION['error'] = 'Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่';
        header('Location: repair_locations');
        exit;
    }

    $action = (string)($_POST['action'] ?? '');
    $payload = [
        'code'          => $_POST['code'] ?? '',
        'building'      => $_POST['building'] ?? '',
        'floor'         => $_POST['floor'] ?? '',
        'room_name'     => $_POST['room_name'] ?? '',
        'department_id' => !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null,
        'utility_zone'  => $_POST['utility_zone'] ?? 'อาคารทั่วไป',
        'note'          => $_POST['note'] ?? '',
        'is_active'     => isset($_POST['is_active']) ? 1 : 0,
    ];

    try {
        if ($action === 'create') {
            facilityLocationCreate($payload, $userId);
            $_SESSION['success'] = 'เพิ่มจุดติดตั้งและสร้างรหัสป้าย QR เรียบร้อยแล้ว';
        } elseif ($action === 'update') {
            $locId = (int)($_POST['id'] ?? 0);
            facilityLocationUpdate($locId, $payload, $userId);
            $_SESSION['success'] = 'บันทึกการแก้ไขจุดติดตั้งเรียบร้อยแล้ว';
        }
    } catch (PDOException $e) {
        error_log('repair_locations.php: ' . $e->getMessage());
        $_SESSION['error'] = 'เกิดข้อผิดพลาดในฐานข้อมูล กรุณาลองใหม่อีกครั้ง';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['error'] = $e->getMessage();
    }
    header('Location: repair_locations');
    exit;
}

$zoneFilter = trim((string)($_GET['zone'] ?? ''));
$deptFilter = isset($_GET['dept']) && ctype_digit((string)$_GET['dept']) ? (int)$_GET['dept'] : 0;
$search     = trim((string)($_GET['q'] ?? ''));

$locations   = facilityLocationList([
    'utility_zone'  => $zoneFilter !== '' ? $zoneFilter : null,
    'department_id' => $deptFilter > 0 ? $deptFilter : null,
    'search'        => $search !== '' ? $search : null,
]);
$departments = getActiveDepartments();

$flashSuccess = $_SESSION['success'] ?? '';
$flashError   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

include __DIR__ . '/../src/header.php';
?>

<div class="pm-th max-w-7xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม', 'href' => 'repair_list'],
        ['label' => 'จุดติดตั้งและอาคาร QR'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ทะเบียนจุดติดตั้งอาคาร &amp; ป้าย QR สาธารณูปโภค</h2>
            <p class="text-sm fl-t-sub mt-0.5">ติดสติกเกอร์ QR หน้าห้องตรวจ ห้องน้ำ หอผู้ป่วย หรือห้องเครื่อง เพื่อให้บุคลากรสแกนแจ้งแอร์เสีย ไฟดับ น้ำรั่ว ได้ทันทีโดยไม่ต้องใช้เลขครุภัณฑ์</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" id="btnPrintSelectedQr" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-qrcode text-xs"></i> พิมพ์ป้าย QR (<span id="selectedLocCount" class="pm-num">ทั้งหมด</span>)
            </button>
            <button type="button" onclick="openLocModal(null)" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-plus text-xs"></i> เพิ่มจุดติดตั้งใหม่
            </button>
        </div>
    </div>

    <?php if ($flashSuccess !== '') echo renderFlash('ok', $flashSuccess); ?>
    <?php if ($flashError !== '') echo renderFlash('bad', $flashError); ?>

    <!-- Filter Bar -->
    <div class="fl-box">
        <div class="fl-box-body">
            <form method="GET" class="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
                <div>
                    <label for="loc_q" class="cc-label">ค้นหาจุดติดตั้ง</label>
                    <input type="search" id="loc_q" name="q" value="<?php echo rlocEsc($search); ?>" placeholder="รหัส FAC-..., อาคาร, ห้อง..." class="cc-input">
                </div>
                <div>
                    <label for="loc_zone" class="cc-label">หมวดระบบสาธารณูปโภค</label>
                    <select id="loc_zone" name="zone" class="cc-select">
                        <option value="">ทั้งหมดทุกหมวด</option>
                        <?php foreach (FACILITY_UTILITY_ZONES as $z): ?>
                        <option value="<?php echo rlocEsc($z); ?>" <?php echo $zoneFilter === $z ? 'selected' : ''; ?>><?php echo rlocEsc($z); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="loc_dept" class="cc-label">หน่วยงานดูแล</label>
                    <select id="loc_dept" name="dept" class="cc-select">
                        <option value="">ทั้งหมด</option>
                        <?php foreach ($departments as $d): ?>
                        <option value="<?php echo (int)$d['id']; ?>" <?php echo $deptFilter === (int)$d['id'] ? 'selected' : ''; ?>><?php echo rlocEsc($d['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary flex-1"><i class="fa-solid fa-magnifying-glass text-xs"></i> กรอง</button>
                    <a href="repair_locations" class="cc-btn cc-btn-ghost"><i class="fa-solid fa-rotate-left text-xs"></i></a>
                </div>
            </form>
        </div>
    </div>

    <!-- Locations Table -->
    <div class="fl-box">
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[860px]">
                <thead>
                    <tr>
                        <th style="width:2.75rem;"><input type="checkbox" id="locCheckAll" aria-label="เลือกทั้งหมด"></th>
                        <th>รหัสจุดติดตั้ง</th>
                        <th>ห้อง / จุดบริการ</th>
                        <th>อาคาร / ชั้น</th>
                        <th>หมวดสาธารณูปโภค</th>
                        <th>หน่วยงาน</th>
                        <th>สถานะ / งานซ่อมค้าง</th>
                        <th class="text-right">การจัดการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($locations)): ?>
                    <tr>
                        <td colspan="8">
                            <div class="fl-empty">
                                <i class="fa-solid fa-building-circle-exclamation"></i>
                                <b>ไม่พบข้อมูลจุดติดตั้งตามเงื่อนไข</b>
                            </div>
                        </td>
                    </tr>
                    <?php else: foreach ($locations as $loc):
                        $active = (int)$loc['is_active'] === 1;
                        $openCnt = (int)($loc['open_repair_count'] ?? 0);
                    ?>
                    <tr>
                        <td><input type="checkbox" class="loc-row-cb" value="<?php echo (int)$loc['id']; ?>" aria-label="เลือก <?php echo rlocEsc($loc['code']); ?>"></td>
                        <td class="font-mono font-semibold fl-t-strong"><?php echo rlocEsc($loc['code']); ?></td>
                        <td>
                            <div class="font-semibold fl-t-strong"><?php echo rlocEsc($loc['room_name']); ?></div>
                            <?php if (!empty($loc['note'])): ?>
                            <div class="text-xs fl-t-sub truncate max-w-xs"><?php echo rlocEsc($loc['note']); ?></div>
                            <?php endif; ?>
                        </td>
                        <?php
                            $rowFl = trim((string)($loc['floor'] ?? ''));
                            if ($rowFl !== '' && mb_strpos($rowFl, 'ชั้น') !== 0) {
                                $rowFl = 'ชั้น ' . $rowFl;
                            }
                        ?>
                        <td><?php echo rlocEsc(trim(($loc['building'] ?: '-') . ($rowFl !== '' ? ' · ' . $rowFl : ''))); ?></td>
                        <td><span class="fl-status fl-tone-info"><?php echo rlocEsc($loc['utility_zone'] ?: 'อาคารทั่วไป'); ?></span></td>
                        <td><?php echo rlocEsc($loc['department_name'] ?: 'ส่วนกลาง'); ?></td>
                        <td>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="fl-status <?php echo $active ? 'fl-tone-ok' : 'fl-tone-neutral'; ?>">
                                    <i class="fa-solid <?php echo $active ? 'fa-circle-check' : 'fa-ban'; ?>"></i>
                                    <?php echo $active ? 'เปิดใช้งาน' : 'ปิดชั่วคราว'; ?>
                                </span>
                                <?php if ($openCnt > 0): ?>
                                <a href="repair_list?q=<?php echo urlencode($loc['code']); ?>" class="fl-status fl-tone-warn pm-num">
                                    ซ่อมค้าง <?php echo $openCnt; ?>
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <a href="repair?mode=facility&amp;loc_token=<?php echo rawurlencode($loc['qr_token'] ?: $loc['code']); ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="ทดสอบแจ้งซ่อมจุดนี้">
                                    <i class="fa-solid fa-screwdriver-wrench text-xs"></i>
                                </a>
                                <a href="repair_locations?print_qr=1&amp;layout=thermal50x30&amp;ids=<?php echo (int)$loc['id']; ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm" title="พิมพ์สติกเกอร์ QR 50x30 มม.">
                                    <i class="fa-solid fa-qrcode text-xs"></i> QR
                                </a>
                                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm"
                                        onclick='openLocModal(<?php echo rlocEsc(json_encode($loc, JSON_UNESCAPED_UNICODE)); ?>)'>
                                    <i class="fa-solid fa-pen text-xs"></i> แก้ไข
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal เพิ่ม/แก้ไขจุดติดตั้ง -->
<dialog id="locFormDialog" class="fl-modal">
    <div class="fl-modal-card" style="max-width: 36rem;">
        <div class="fl-modal-head">
            <h3 id="locModalTitle" class="text-base font-bold fl-t-strong">เพิ่มจุดติดตั้งอาคาร</h3>
            <button type="button" onclick="document.getElementById('locFormDialog').close()" class="fl-iconbtn" aria-label="ปิด">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <form method="POST" id="locForm">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" id="loc_action" value="create">
            <input type="hidden" name="id" id="loc_id" value="">
            <div class="fl-modal-body space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="f_loc_code" class="cc-label">รหัสจุดติดตั้ง (A-Z, 0-9, -) <span style="color: var(--danger-soft-ink);">*</span></label>
                        <input type="text" id="f_loc_code" name="code" required maxlength="40" pattern="[A-Za-z0-9_\-]+" placeholder="เช่น FAC-OPD-02" class="cc-input font-mono uppercase">
                    </div>
                    <div>
                        <label for="f_loc_zone" class="cc-label">หมวดระบบสาธารณูปโภค</label>
                        <select id="f_loc_zone" name="utility_zone" class="cc-select">
                            <?php foreach (FACILITY_UTILITY_ZONES as $z): ?>
                            <option value="<?php echo rlocEsc($z); ?>"><?php echo rlocEsc($z); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div>
                    <label for="f_loc_room" class="cc-label">ชื่อห้อง / พื้นที่จุดบริการ <span style="color: var(--danger-soft-ink);">*</span></label>
                    <input type="text" id="f_loc_room" name="room_name" required maxlength="150" placeholder="เช่น ห้องตรวจโรคทั่วไป 2 / ห้องน้ำผู้ป่วยนอกชาย" class="cc-input">
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="f_loc_building" class="cc-label">อาคาร</label>
                        <input type="text" id="f_loc_building" name="building" maxlength="120" placeholder="เช่น อาคารผู้ป่วยนอก" class="cc-input">
                    </div>
                    <div>
                        <label for="f_loc_floor" class="cc-label">ชั้น</label>
                        <input type="text" id="f_loc_floor" name="floor" maxlength="40" placeholder="เช่น 1" class="cc-input">
                    </div>
                </div>
                <div>
                    <label for="f_loc_dept" class="cc-label">หน่วยงานที่ดูแลพื้นที่</label>
                    <select id="f_loc_dept" name="department_id" class="cc-select">
                        <option value="">-- ส่วนกลางโรงพยาบาล --</option>
                        <?php foreach ($departments as $d): ?>
                        <option value="<?php echo (int)$d['id']; ?>"><?php echo rlocEsc($d['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="f_loc_note" class="cc-label">หมายเหตุ / จุดสังเกต</label>
                    <input type="text" id="f_loc_note" name="note" maxlength="255" placeholder="เช่น แอร์ 24,000 BTU 2 เครื่อง + อ่างล้างมือ" class="cc-input">
                </div>
                <label class="inline-flex items-center gap-2 cursor-pointer text-sm fl-t-strong">
                    <input type="checkbox" id="f_loc_active" name="is_active" value="1" checked>
                    <span>เปิดใช้งานให้สแกนแจ้งซ่อมได้</span>
                </label>
            </div>
            <div class="fl-modal-foot">
                <button type="button" onclick="document.getElementById('locFormDialog').close()" class="cc-btn cc-btn-ghost">ยกเลิก</button>
                <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-floppy-disk text-xs"></i> บันทึกจุดติดตั้ง</button>
            </div>
        </form>
    </div>
</dialog>

<script>
function openLocModal(loc) {
    var dlg = document.getElementById('locFormDialog');
    document.getElementById('locModalTitle').textContent = loc ? ('แก้ไขจุดติดตั้ง ' + loc.code) : 'เพิ่มจุดติดตั้งอาคารใหม่';
    document.getElementById('loc_action').value = loc ? 'update' : 'create';
    document.getElementById('loc_id').value = loc ? loc.id : '';
    document.getElementById('f_loc_code').value = loc ? (loc.code || '') : '';
    document.getElementById('f_loc_room').value = loc ? (loc.room_name || '') : '';
    document.getElementById('f_loc_building').value = loc ? (loc.building || '') : '';
    document.getElementById('f_loc_floor').value = loc ? (loc.floor || '') : '';
    document.getElementById('f_loc_zone').value = loc ? (loc.utility_zone || 'อาคารทั่วไป') : 'อาคารทั่วไป';
    document.getElementById('f_loc_dept').value = loc && loc.department_id ? String(loc.department_id) : '';
    document.getElementById('f_loc_note').value = loc ? (loc.note || '') : '';
    document.getElementById('f_loc_active').checked = !loc || parseInt(loc.is_active, 10) === 1;
    dlg.showModal();
}

(function() {
    var checkAll = document.getElementById('locCheckAll');
    var countEl  = document.getElementById('selectedLocCount');
    var btnPrint = document.getElementById('btnPrintSelectedQr');

    function syncCount() {
        var checked = Array.from(document.querySelectorAll('.loc-row-cb:checked')).map(function(c) { return c.value; });
        if (countEl) countEl.textContent = checked.length > 0 ? (checked.length + ' จุด') : 'ทั้งหมด';
        return checked;
    }

    if (checkAll) {
        checkAll.addEventListener('change', function() {
            document.querySelectorAll('.loc-row-cb').forEach(function(cb) { cb.checked = checkAll.checked; });
            syncCount();
        });
    }
    document.querySelectorAll('.loc-row-cb').forEach(function(cb) {
        cb.addEventListener('change', syncCount);
    });
    if (btnPrint) {
        btnPrint.addEventListener('click', function() {
            var ids = syncCount();
            var url = 'repair_locations?print_qr=1&layout=a4' + (ids.length ? ('&ids=' + encodeURIComponent(ids.join(','))) : '');
            window.open(url, '_blank');
        });
    }
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
