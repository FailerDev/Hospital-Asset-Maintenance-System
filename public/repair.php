<?php
// =============================================================================
// public/repair.php — แจ้งซ่อมอัจฉริยะ 15 วินาที (Smart Repair 2.0)
// รองรับ 3 โหมด: ครุภัณฑ์ (asset) | อาคารสถานที่/สาธารณูปโภค (facility) | บริการไอที (it_service)
// Body-Portaled Fixed Combobox + กล้องสแกน QR อัตโนมัติ + เตือนประกัน/ซ่อมซ้ำ + แนบรูปถ่ายหน้างาน
// กฎเหล็ก: 0 Unicode Emojis — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Semantic Tokens
// =============================================================================
$pageTitle = 'แจ้งซ่อมครุภัณฑ์และอาคารสถานที่';
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn()) {
    header('Location: login');
    exit;
}
requirePermission('repair.repair.create');

require_once __DIR__ . '/../src/modules/repairs/repairs.php';
require_once __DIR__ . '/../src/modules/repairs/locations.php';
require_once __DIR__ . '/../src/modules/assets/service_contracts.php';
require_once __DIR__ . '/../src/modules/shared/attachments.php';

function repEsc(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId       = (int)$_SESSION['user_id'];
$canRepMgr    = canManageRepairs();
$userDeptId   = (int)($_SESSION['department_id'] ?? 0);
if (!$userDeptId) {
    $ds = $pdo->prepare('SELECT department_id FROM users WHERE id = ? LIMIT 1');
    $ds->execute([$userId]);
    $userDeptId = (int)$ds->fetchColumn();
    if ($userDeptId) {
        $_SESSION['department_id'] = $userDeptId;
    }
}

// =============================================================================
// AJAX: ดึงข้อมูลความฉลาดของครุภัณฑ์ทันทีที่เลือก (ประกัน/MA, ใบซ่อมค้าง, ประวัติซ่อม 12 เดือน, BER %)
// =============================================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'asset_intel') {
    header('Content-Type: application/json; charset=UTF-8');
    $aid = (int)($_GET['asset_id'] ?? 0);
    if ($aid <= 0) {
        echo json_encode(['ok' => false, 'message' => 'ไม่พบรหัสครุภัณฑ์'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $aStmt = $pdo->prepare("
            SELECT a.id, a.asset_code, a.name, a.category, a.status, a.location,
                   a.responsible_person, a.department_id, a.price, a.unit_price, a.risk_level,
                   d.name AS department_name
            FROM assets a
            LEFT JOIN departments d ON d.id = a.department_id
            WHERE a.id = ? AND a.deleted_at IS NULL
            LIMIT 1
        ");
        $aStmt->execute([$aid]);
        $aRow = $aStmt->fetch(PDO::FETCH_ASSOC);
        if (!$aRow) {
            echo json_encode(['ok' => false, 'message' => 'ไม่พบข้อมูลครุภัณฑ์ในทะเบียน'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $cov = checkAssetWarrantyAndMaCoverage($aid);
        $dup = findActiveDuplicateRepair($aid);

        $cntStmt = $pdo->prepare("
            SELECT COUNT(*) AS cnt_12m,
                   COALESCE(SUM(COALESCE(external_labor_cost,0) + COALESCE(external_parts_cost,0) +
                       CASE WHEN COALESCE(external_labor_cost,0)+COALESCE(external_parts_cost,0)=0 THEN COALESCE(estimated_cost,0) ELSE 0 END
                   ), 0) AS ext_sum
            FROM repairs
            WHERE asset_id = ? AND status != 'ยกเลิก'
              AND created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
        ");
        $cntStmt->execute([$aid]);
        $hist = $cntStmt->fetch(PDO::FETCH_ASSOC) ?: ['cnt_12m' => 0, 'ext_sum' => 0];

        $pStmt = $pdo->prepare("
            SELECT COALESCE(SUM(COALESCE(rqi.qty,0) * COALESCE(rqi.unit_cost,0)), 0)
            FROM requisitions req
            JOIN repairs r ON r.id = req.repair_id
            JOIN requisition_items reqi ON reqi.requisition_id = req.id
            JOIN requisition_issues rqi ON rqi.requisition_item_id = reqi.id
            WHERE r.asset_id = ? AND r.status != 'ยกเลิก'
        ");
        $pStmt->execute([$aid]);
        $partsAll = (float)$pStmt->fetchColumn();

        $allExtStmt = $pdo->prepare("
            SELECT COALESCE(SUM(COALESCE(external_labor_cost,0) + COALESCE(external_parts_cost,0) +
                CASE WHEN COALESCE(external_labor_cost,0)+COALESCE(external_parts_cost,0)=0 THEN COALESCE(estimated_cost,0) ELSE 0 END
            ), 0)
            FROM repairs WHERE asset_id = ? AND status != 'ยกเลิก'
        ");
        $allExtStmt->execute([$aid]);
        $tcoAll = $partsAll + (float)$allExtStmt->fetchColumn();

        $basePrice = (float)($aRow['unit_price'] > 0 ? $aRow['unit_price'] : $aRow['price']);
        $berPct    = $basePrice > 0 ? round(($tcoAll * 100.0) / $basePrice, 1) : 0.0;

        echo json_encode([
            'ok'               => true,
            'asset'            => $aRow,
            'coverage'         => $cov,
            'duplicate'        => $dup,
            'repair_12m_count' => (int)$hist['cnt_12m'],
            'true_tco_total'   => round($tcoAll, 2),
            'ber_percent'      => $berPct,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'message' => 'ไม่สามารถดึงข้อมูลครุภัณฑ์ได้'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// =============================================================================
// POST: บันทึกใบแจ้งซ่อมผ่าน createRepairTicket() + แนบรูปภาพสูงสุด 3 รูป
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_repair'])) {
    if (!verifyCsrfToken()) {
        $_SESSION['error'] = 'Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่';
        header('Location: repair');
        exit;
    }

    $repairType         = in_array($_POST['repair_type'] ?? '', ['asset', 'facility', 'it_service'], true) ? $_POST['repair_type'] : 'asset';
    $assetId            = ($repairType === 'asset' && !empty($_POST['asset_id'])) ? (int)$_POST['asset_id'] : null;
    $facilityLocationId = ($repairType === 'facility' && !empty($_POST['facility_location_id'])) ? (int)$_POST['facility_location_id'] : null;
    $staffName          = trim((string)($_POST['staff_name'] ?? ''));
    $contactPhone       = trim((string)($_POST['contact_phone'] ?? ''));
    $departmentId       = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : ($userDeptId ?: null);
    $departmentLabel    = trim((string)($_POST['department'] ?? ''));
    $repairLocation     = trim((string)($_POST['repair_location'] ?? ''));
    $model              = trim((string)($_POST['model'] ?? ''));
    $categoryLabel      = trim((string)($_POST['asset_category_label'] ?? ''));
    $serialNumber       = trim((string)($_POST['serial_number'] ?? ''));
    $problemDescription = trim((string)($_POST['problem_description'] ?? ''));
    $urgency            = in_array($_POST['urgency'] ?? '', ['ปกติ', 'ด่วน', 'ด่วนมาก'], true) ? $_POST['urgency'] : 'ปกติ';
    $clinicalImpact     = in_array($_POST['clinical_impact'] ?? '', ['none', 'degraded', 'patient_critical'], true) ? $_POST['clinical_impact'] : 'none';
    $allowDuplicate     = !empty($_POST['allow_duplicate']);
    $needBackupDevice   = !empty($_POST['need_backup_device']);

    if ($needBackupDevice && strpos($problemDescription, '[ขอเครื่องสำรองระหว่างซ่อม]') === false) {
        $problemDescription = "[ขอเครื่องสำรองระหว่างซ่อม] " . $problemDescription;
    }

    $oldInput = [
        'repair_type'          => $repairType,
        'asset_id'             => $assetId,
        'facility_location_id' => $facilityLocationId,
        'staff_name'           => $staffName,
        'contact_phone'        => $contactPhone,
        'department_id'        => $departmentId,
        'department'           => $departmentLabel,
        'repair_location'      => $repairLocation,
        'model'                => $model,
        'asset_category_label' => $categoryLabel,
        'serial_number'        => $serialNumber,
        'urgency'              => $urgency,
        'clinical_impact'      => $clinicalImpact,
        'problem_description'  => trim((string)($_POST['problem_description'] ?? '')),
        'allow_duplicate'      => $allowDuplicate ? 1 : 0,
        'need_backup_device'   => $needBackupDevice ? 1 : 0,
    ];

    try {
        // ตรวจสิทธิ์แผนกกรณีผู้ใช้ทั่วไปแจ้งซ่อมครุภัณฑ์
        if ($repairType === 'asset' && $assetId !== null && !$canRepMgr && $userDeptId > 0) {
            $dChk = $pdo->prepare('SELECT department_id FROM assets WHERE id = ? AND deleted_at IS NULL');
            $dChk->execute([$assetId]);
            $aDept = (int)$dChk->fetchColumn();
            if ($aDept > 0 && $aDept !== $userDeptId) {
                throw new RuntimeException('ครุภัณฑ์นี้อยู่ในหน่วยงานอื่น คุณสามารถแจ้งซ่อมครุภัณฑ์ในหน่วยงานของคุณ หรือแจ้งผ่านโหมดอาคารสถานที่/บริการไอที');
            }
        }

        // โหมดซ่อมครุภัณฑ์ที่ไม่ได้ผูกทะเบียน (กรอกมือกรณีพิเศษ) รองรับเป็น facility/it_service หรือต้องเลือกครุภัณฑ์
        if ($repairType === 'asset' && $assetId === null) {
            throw new InvalidArgumentException('กรุณาค้นหาและเลือกครุภัณฑ์ที่ต้องการแจ้งซ่อม (หากแจ้งซ่อมแอร์ ไฟ ประปา อาคาร หรือระบบคอมพิวเตอร์ทั่วไป ให้สลับแท็บด้านบนเป็น "ซ่อมอาคาร/สาธารณูปโภค" หรือ "บริการระบบ IT")');
        }
        if ($repairType === 'facility' && $facilityLocationId === null && $repairLocation === '') {
            throw new InvalidArgumentException('กรุณาเลือกจุดติดตั้งอาคาร หรือระบุสถานที่/ห้องที่ชำรุด');
        }

        $repairId = createRepairTicket([
            'repair_type'          => $repairType,
            'asset_id'             => $assetId,
            'facility_location_id' => $facilityLocationId,
            'department_id'        => $departmentId,
            'department'           => $departmentLabel,
            'staff_name'           => $staffName,
            'contact_phone'        => $contactPhone,
            'repair_location'      => $repairLocation,
            'model'                => $model,
            'asset_category_label' => $categoryLabel,
            'serial_number'        => $serialNumber,
            'urgency'              => $urgency,
            'clinical_impact'      => $clinicalImpact,
            'problem_description'  => $problemDescription,
            'allow_duplicate'      => $allowDuplicate,
        ], $userId);

        // แนบรูปภาพหน้างานสูงสุด 3 ไฟล์ (ถ้ามี)
        $uploadedPhotos = 0;
        $photoWarnings  = [];
        if (!empty($_FILES['repair_photos']) && is_array($_FILES['repair_photos']['name'])) {
            $names = $_FILES['repair_photos']['name'];
            $maxFiles = min(3, count($names));
            for ($i = 0; $i < $maxFiles; $i++) {
                $errCode = (int)($_FILES['repair_photos']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                if ($errCode === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $singleFile = [
                    'name'     => $_FILES['repair_photos']['name'][$i] ?? '',
                    'type'     => $_FILES['repair_photos']['type'][$i] ?? '',
                    'tmp_name' => $_FILES['repair_photos']['tmp_name'][$i] ?? '',
                    'error'    => $errCode,
                    'size'     => $_FILES['repair_photos']['size'][$i] ?? 0,
                ];
                try {
                    attachFile('repair', $repairId, $singleFile, $userId);
                    $uploadedPhotos++;
                } catch (Throwable $attErr) {
                    $photoWarnings[] = $attErr->getMessage();
                }
            }
        }

        $savedRow = repairGet($repairId);
        $docLabel = !empty($savedRow['doc_no']) ? $savedRow['doc_no'] : ('R' . str_pad((string)$repairId, 4, '0', STR_PAD_LEFT));

        $channels = [];
        if ($savedRow !== null && function_exists('sendAllRepairNotifications')) {
            try {
                $notifRes = sendAllRepairNotifications($savedRow);
                if (!empty($notifRes['telegram'])) $channels[] = 'Telegram';
                if (!empty($notifRes['moph']))     $channels[] = 'MOPH Notify';
            } catch (Throwable $ne) {
                error_log('Repair notification error: ' . $ne->getMessage());
            }
        }

        $msg = "เปิดใบแจ้งซ่อมเรียบร้อยแล้ว (เลขที่: {$docLabel})";
        if ($uploadedPhotos > 0) {
            $msg .= " · แนบรูปถ่าย {$uploadedPhotos} ไฟล์";
        }
        if (!empty($savedRow['is_warranty_claim'])) {
            $msg .= ' · ระบบติดป้าย "อยู่ในประกัน/สัญญา MA" ให้ทีมช่างอัตโนมัติ';
        }
        if (!empty($channels)) {
            $msg .= ' · แจ้งเตือนผ่าน ' . implode(', ', $channels);
        }
        if (!empty($photoWarnings)) {
            $msg .= ' (หมายเหตุไฟล์แนบ: ' . implode(', ', $photoWarnings) . ')';
        }

        $_SESSION['success'] = $msg;
        header('Location: my_repairs');
        exit;
    } catch (PDOException $e) {
        error_log('repair.php submit error: ' . $e->getMessage());
        $_SESSION['old_repair'] = $oldInput;
        $_SESSION['error']      = 'เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง';
        header('Location: repair');
        exit;
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['old_repair'] = $oldInput;
        $_SESSION['error']      = $e->getMessage();
        header('Location: repair');
        exit;
    }
}

// =============================================================================
// โหลดข้อมูลสำหรับฟอร์ม
// =============================================================================
if ($canRepMgr) {
    $assetsStmt = $pdo->query("
        SELECT a.id, a.name, a.asset_code, a.serial_number, a.category, a.status,
               a.location, a.responsible_person, a.department_id, a.warranty_expiry, a.risk_level,
               d.name AS department_name
        FROM assets a
        LEFT JOIN departments d ON d.id = a.department_id
        WHERE a.status != 'จำหน่าย' AND a.deleted_at IS NULL
        ORDER BY a.asset_code ASC, a.name ASC
    ");
    $assets = $assetsStmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $assetsStmt = $pdo->prepare("
        SELECT a.id, a.name, a.asset_code, a.serial_number, a.category, a.status,
               a.location, a.responsible_person, a.department_id, a.warranty_expiry, a.risk_level,
               d.name AS department_name
        FROM assets a
        LEFT JOIN departments d ON d.id = a.department_id
        WHERE a.status != 'จำหน่าย' AND a.deleted_at IS NULL
          AND (a.department_id = ? OR a.department_id IS NULL)
        ORDER BY a.asset_code ASC, a.name ASC
    ");
    $assetsStmt->execute([$userDeptId]);
    $assets = $assetsStmt->fetchAll(PDO::FETCH_ASSOC);
}

$assetJsList = [];
foreach ($assets as $a) {
    $cm = assetCategoryMeta($a['category']);
    $assetJsList[] = [
        'id'             => (int)$a['id'],
        'code'           => (string)($a['asset_code'] ?? ''),
        'serial'         => (string)($a['serial_number'] ?? ''),
        'name'           => (string)$a['name'],
        'category'       => (string)$a['category'],
        'category_label' => (string)$cm['label'],
        'status'         => (string)$a['status'],
        'location'       => (string)($a['location'] ?? ''),
        'responsible'    => (string)($a['responsible_person'] ?? ''),
        'dept_id'        => $a['department_id'] !== null ? (int)$a['department_id'] : 0,
        'dept_name'      => (string)($a['department_name'] ?? ''),
        'warranty'       => (string)($a['warranty_expiry'] ?? ''),
        'risk'           => (string)($a['risk_level'] ?? ''),
    ];
}

$facilityLocations = facilityLocationList(['active_only' => true]);
$facilityJsList = [];
foreach ($facilityLocations as $fl) {
    $facilityJsList[] = [
        'id'        => (int)$fl['id'],
        'code'      => (string)$fl['code'],
        'qr_token'  => (string)($fl['qr_token'] ?? ''),
        'room_name' => (string)$fl['room_name'],
        'building'  => (string)($fl['building'] ?? ''),
        'floor'     => (string)($fl['floor'] ?? ''),
        'zone'      => (string)($fl['utility_zone'] ?? 'อาคารทั่วไป'),
        'dept_id'   => $fl['department_id'] !== null ? (int)$fl['department_id'] : 0,
        'dept_name' => (string)($fl['department_name'] ?? ''),
    ];
}

$departments = getActiveDepartments();

$oldRepair = $_SESSION['old_repair'] ?? [];
unset($_SESSION['old_repair']);

$initialMode    = in_array($_GET['mode'] ?? '', ['asset', 'facility', 'it_service'], true)
    ? $_GET['mode']
    : ($oldRepair['repair_type'] ?? 'asset');
$preAssetId     = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : (int)($oldRepair['asset_id'] ?? 0);
$preFacilityId  = (int)($oldRepair['facility_location_id'] ?? 0);
$preselectAlert = '';

if ($preAssetId <= 0 && !empty($_GET['code'])) {
    $codeQ = trim((string)$_GET['code']);
    $facTry = facilityLocationGetByCodeOrToken($codeQ);
    if ($facTry !== null) {
        $initialMode   = 'facility';
        $preFacilityId = (int)$facTry['id'];
    } else {
        $cStmt = $pdo->prepare("SELECT id FROM assets WHERE (asset_code = ? OR serial_number = ?) AND deleted_at IS NULL LIMIT 1");
        $cStmt->execute([$codeQ, $codeQ]);
        $preAssetId = (int)$cStmt->fetchColumn();
    }
}

$locTokenGet = trim((string)($_GET['loc_token'] ?? $_GET['loc'] ?? ''));
if ($locTokenGet !== '') {
    $facFound = facilityLocationGetByCodeOrToken($locTokenGet);
    if ($facFound !== null) {
        $initialMode   = 'facility';
        $preFacilityId = (int)$facFound['id'];
    } else {
        $preselectAlert = 'ไม่พบจุดติดตั้งอาคารจากรหัสป้าย QR ที่สแกน กรุณาเลือกจุดติดตั้งจากรายการค้นหา';
    }
}

if ($preAssetId > 0) {
    $inList = false;
    foreach ($assetJsList as $aj) {
        if ($aj['id'] === $preAssetId) {
            $inList = true;
            break;
        }
    }
    if (!$inList) {
        $chk = $pdo->prepare('SELECT name, status FROM assets WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        $chk->execute([$preAssetId]);
        $cRow = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$cRow) {
            $preselectAlert = 'ไม่พบครุภัณฑ์ที่ระบุในระบบ';
        } elseif ($cRow['status'] === 'จำหน่าย') {
            $preselectAlert = 'ครุภัณฑ์ "' . $cRow['name'] . '" จำหน่ายไปแล้ว ไม่สามารถแจ้งซ่อมได้';
        } else {
            $preselectAlert = 'ครุภัณฑ์ "' . $cRow['name'] . '" อยู่ในหน่วยงานอื่น กรุณาติดต่อผู้ดูแลงานซ่อมหากต้องการเปิดใบงานข้ามแผนก';
        }
        $preAssetId = 0;
    }
}

// รายการซ่อมล่าสุดด้านขวา
$recentRepairs = repairList($canRepMgr ? ['limit' => 8] : ['user_id' => $userId, 'limit' => 8]);

$flashSuccess = $_SESSION['success'] ?? '';
$flashError   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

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

include __DIR__ . '/../src/header.php';
?>

<style>
.rep-portal-pop {
    position: fixed;
    z-index: 9999;
    background: var(--surface);
    border: 1px solid var(--border-strong, var(--border));
    border-radius: 12px;
    box-shadow: var(--shadow-hover, 0 16px 36px rgba(15,23,42,.18));
    overflow-y: auto;
    max-height: 300px;
}
.rep-portal-pop[hidden] { display: none !important; }
.rep-combo-opt {
    padding: 9px 12px;
    cursor: pointer;
    border-bottom: 1px solid var(--border);
    transition: background-color .12s ease;
}
.rep-combo-opt:last-child { border-bottom: 0; }
.rep-combo-opt:hover, .rep-combo-opt.is-active {
    background: var(--t-brand);
}
.rep-chip {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 5px 11px; border-radius: 999px; font-size: 12px; font-weight: 600;
    border: 1px solid var(--border); background: var(--surface); color: var(--ink);
    cursor: pointer; transition: all .14s ease;
}
.rep-chip:hover {
    border-color: var(--from); background: var(--t-brand); color: var(--k-brand);
}
.rep-recent-card { background: var(--sunken); transition: background-color .15s ease, border-color .15s ease; }
.rep-recent-card:hover { background: var(--surface); border-color: var(--card-border); }
</style>

<div class="pm-th max-w-7xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม', 'href' => $canRepMgr ? 'repair_list' : 'my_repairs'],
        ['label' => 'แจ้งซ่อมอัจฉริยะ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">แจ้งซ่อมด่วน 15 วินาที (Smart Trouble Ticket)</h2>
            <p class="text-sm fl-t-sub mt-0.5">สแกน QR หรือค้นหาครุภัณฑ์ / จุดติดตั้งอาคารสถานที่ / ระบบ IT พร้อมตรวจประกันอัตโนมัติ</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" id="btnOpenInlineQr" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-qrcode text-xs"></i> สแกน QR ด้วยกล้อง
            </button>
            <a href="my_repairs" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-list-check text-xs"></i> งานซ่อมของฉัน
            </a>
            <?php if ($canRepMgr): ?>
            <a href="repair_list" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-clipboard-list text-xs"></i> โต๊ะงานช่างทั้งหมด
            </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flashSuccess !== '') echo renderFlash('ok', $flashSuccess); ?>
    <?php if ($flashError !== '') echo renderFlash('bad', $flashError); ?>
    <?php if ($preselectAlert !== '') echo renderFlash('warn', $preselectAlert); ?>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- ฟอร์มแจ้งซ่อมหลัก -->
        <div class="lg:col-span-2">
            <div class="fl-box">
                <div class="fl-box-head flex-wrap gap-3">
                    <h3><i class="fa-solid fa-screwdriver-wrench fl-t-brand"></i> เลือกประเภทงานแจ้งซ่อม</h3>
                    <div class="fl-segmented" id="repTypeTabs" role="tablist" aria-label="ประเภทการแจ้งซ่อม">
                        <button type="button" data-type="asset" class="<?php echo $initialMode === 'asset' ? 'fl-on' : ''; ?>">
                            <i class="fa-solid fa-stethoscope text-xs"></i> ครุภัณฑ์
                        </button>
                        <button type="button" data-type="facility" class="<?php echo $initialMode === 'facility' ? 'fl-on' : ''; ?>">
                            <i class="fa-solid fa-building-circle-exclamation text-xs"></i> อาคาร / สาธารณูปโภค
                        </button>
                        <button type="button" data-type="it_service" class="<?php echo $initialMode === 'it_service' ? 'fl-on' : ''; ?>">
                            <i class="fa-solid fa-network-wired text-xs"></i> บริการระบบ IT / HIS
                        </button>
                    </div>
                </div>

                <div class="fl-box-body">
                    <form method="POST" id="repairForm" enctype="multipart/form-data" class="space-y-5">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="repair_type" id="f_repair_type" value="<?php echo repEsc($initialMode); ?>">
                        <input type="hidden" name="asset_id" id="f_asset_id" value="<?php echo $preAssetId > 0 ? $preAssetId : ''; ?>">
                        <input type="hidden" name="facility_location_id" id="f_facility_location_id" value="<?php echo $preFacilityId > 0 ? $preFacilityId : ''; ?>">

                        <!-- ============ โหมด 1: ซ่อมครุภัณฑ์ ============ -->
                        <div id="panelAssetMode" class="fl-bg-sunken border fl-bd rounded-xl p-4 space-y-3 <?php echo $initialMode === 'asset' ? '' : 'hidden'; ?>">
                            <div class="flex items-center justify-between gap-2 flex-wrap">
                                <label for="assetComboInput" class="text-sm font-bold fl-t-strong flex items-center gap-2">
                                    <i class="fa-solid fa-magnifying-glass fl-t-brand text-xs"></i>
                                    ค้นหาครุภัณฑ์ที่ชำรุด <span style="color: var(--danger-soft-ink);">*</span>
                                </label>
                                <div class="flex items-center gap-2">
                                    <?php if (!$canRepMgr): ?>
                                    <span class="fl-status fl-tone-neutral text-xs">
                                        <i class="fa-solid fa-building-user text-[10px]"></i> แผนก <?php echo repEsc($_SESSION['department'] ?? '-'); ?>
                                    </span>
                                    <?php endif; ?>
                                    <button type="button" onclick="repOpenQrDialog()" class="cc-btn cc-btn-ghost cc-btn-sm">
                                        <i class="fa-solid fa-qrcode text-xs"></i> สแกน QR บนเครื่อง
                                    </button>
                                </div>
                            </div>

                            <div class="relative">
                                <input type="text" id="assetComboInput" autocomplete="off"
                                       placeholder="พิมพ์รหัสครุภัณฑ์ ชื่อเครื่อง ยี่ห้อ ห้อง หรือยิงบาร์โค้ด... (จำนวน <?php echo number_format(count($assetJsList)); ?> รายการ)"
                                       class="cc-input" style="padding-right: 2.5rem;">
                                <button type="button" id="assetComboClear" class="hidden absolute right-2.5 top-1/2 -translate-y-1/2 fl-t-sub hover:fl-t-strong" aria-label="ล้างครุภัณฑ์ที่เลือก">
                                    <i class="fa-solid fa-circle-xmark"></i>
                                </button>
                            </div>

                            <!-- การ์ดความฉลาดของครุภัณฑ์ (แสดงทันทีเมื่อเลือกครุภัณฑ์) -->
                            <div id="assetIntelCard" class="hidden rounded-xl border fl-bd p-3.5 space-y-2.5" style="background: var(--surface);">
                                <div class="flex items-start justify-between gap-2 flex-wrap">
                                    <div>
                                        <p class="text-sm font-bold fl-t-strong" id="intelAssetTitle"></p>
                                        <p class="text-xs fl-t-sub font-mono mt-0.5" id="intelAssetSub"></p>
                                    </div>
                                    <div class="flex flex-wrap gap-1.5" id="intelBadges"></div>
                                </div>

                                <div id="intelWarrantyBox" class="hidden fl-flash fl-flash-ok text-xs" style="margin:0;"></div>
                                <div id="intelBerBox" class="hidden fl-flash fl-flash-warn text-xs" style="margin:0;"></div>

                                <div id="intelDupBox" class="hidden fl-flash fl-flash-bad text-xs flex-col items-start gap-2" style="margin:0;">
                                    <div id="intelDupText"></div>
                                    <label class="inline-flex items-center gap-2 font-semibold cursor-pointer">
                                        <input type="checkbox" name="allow_duplicate" id="f_allow_duplicate" value="1" <?php echo !empty($oldRepair['allow_duplicate']) ? 'checked' : ''; ?>>
                                        <span>ยืนยันเปิดใบแจ้งซ่อมแยกอีกใบสำหรับอาการเพิ่มเติม</span>
                                    </label>
                                </div>

                                <label id="intelBackupWrap" class="inline-flex items-center gap-2 text-xs font-semibold fl-t-strong cursor-pointer pt-1">
                                    <input type="checkbox" name="need_backup_device" value="1" <?php echo !empty($oldRepair['need_backup_device']) ? 'checked' : ''; ?>>
                                    <span><i class="fa-solid fa-hand-holding-medical fl-t-brand mr-1"></i>ต้องการขอเครื่องสำรองใช้งานระหว่างรอซ่อม</span>
                                </label>
                            </div>
                        </div>

                        <!-- ============ โหมด 2: ซ่อมอาคารสถานที่ / สาธารณูปโภค ============ -->
                        <div id="panelFacilityMode" class="fl-bg-sunken border fl-bd rounded-xl p-4 space-y-3 <?php echo $initialMode === 'facility' ? '' : 'hidden'; ?>">
                            <div class="flex items-center justify-between gap-2 flex-wrap">
                                <label for="facilityComboInput" class="text-sm font-bold fl-t-strong flex items-center gap-2">
                                    <i class="fa-solid fa-building-circle-check fl-t-brand text-xs"></i>
                                    เลือกจุดติดตั้งอาคาร / ห้องบริการ (ไม่ต้องมีเลขครุภัณฑ์)
                                </label>
                                <button type="button" onclick="repOpenQrDialog()" class="cc-btn cc-btn-ghost cc-btn-sm">
                                    <i class="fa-solid fa-qrcode text-xs"></i> สแกนป้าย QR หน้าห้อง
                                </button>
                            </div>
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                                <div class="md:col-span-2 relative">
                                    <input type="text" id="facilityComboInput" autocomplete="off"
                                           placeholder="ค้นหาห้องตรวจ หอผู้ป่วย ห้องน้ำ หรือรหัส FAC-..."
                                           class="cc-input" style="padding-right: 2.25rem;">
                                    <button type="button" id="facilityComboClear" class="hidden absolute right-2.5 top-1/2 -translate-y-1/2 fl-t-sub" aria-label="ล้างจุดติดตั้ง">
                                        <i class="fa-solid fa-circle-xmark"></i>
                                    </button>
                                </div>
                                <div>
                                    <select id="facilityZoneSelect" class="cc-select" aria-label="ระบบสาธารณูปโภค">
                                        <?php foreach (FACILITY_UTILITY_ZONES as $z): ?>
                                        <option value="<?php echo repEsc($z); ?>"><?php echo repEsc($z); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <p class="text-xs fl-t-sub">เลือกจากจุดที่มีป้าย QR หรือพิมพ์ระบุอาคาร/ชั้น/ห้องในช่องสถานที่ด้านล่างได้เลย</p>
                        </div>

                        <!-- ============ โหมด 3: บริการระบบ IT / เครือข่าย / HOSxP ============ -->
                        <div id="panelItMode" class="fl-bg-sunken border fl-bd rounded-xl p-4 space-y-3 <?php echo $initialMode === 'it_service' ? '' : 'hidden'; ?>">
                            <h4 class="text-sm font-bold fl-t-strong flex items-center gap-2">
                                <i class="fa-solid fa-network-wired fl-t-brand text-xs"></i>
                                แจ้งปัญหาระบบ IT / เครือข่ายอินเทอร์เน็ต / HOSxP / สิทธิ์ผู้ใช้งาน
                            </h4>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label for="itSystemTopic" class="cc-label">หัวข้อระบบที่ต้องการแจ้ง</label>
                                    <select id="itSystemTopic" class="cc-select">
                                        <option value="ระบบ HOSxP / HIS โรงพยาบาล">ระบบ HOSxP / HIS โรงพยาบาล</option>
                                        <option value="อินเทอร์เน็ต / เครือข่าย Wi-Fi / LAN">อินเทอร์เน็ต / เครือข่าย Wi-Fi / LAN</option>
                                        <option value="เครื่องพิมพ์ / สติกเกอร์ยา / แชร์ปริ้นเตอร์">เครื่องพิมพ์ / สติกเกอร์ยา / แชร์ปริ้นเตอร์</option>
                                        <option value="ระบบเคลมประกันสุขภาพ / ThaiD / หมอพร้อม">ระบบเคลม / ThaiD / หมอพร้อม</option>
                                        <option value="ขอสิทธิ์ใช้งาน / รีเซ็ตรหัสผ่าน">ขอสิทธิ์ใช้งาน / รีเซ็ตรหัสผ่าน</option>
                                    </select>
                                </div>
                                <div>
                                    <label for="itAnydesk" class="cc-label">หมายเลข AnyDesk / IP เครื่อง (ถ้าทราบ)</label>
                                    <input type="text" id="itAnydesk" placeholder="เช่น AnyDesk 123 456 789" class="cc-input font-mono">
                                </div>
                            </div>
                        </div>

                        <!-- รายละเอียดจุดซ่อม & ผู้แจ้ง (ยุบให้กระชับ เติมค่าอัตโนมัติ) -->
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                            <div>
                                <label for="repair_model" class="cc-label">รายการ / ชื่อเครื่อง / จุดที่แจ้ง <span style="color: var(--danger-soft-ink);">*</span></label>
                                <input type="text" name="model" id="repair_model" required maxlength="255"
                                       value="<?php echo repEsc($oldRepair['model'] ?? ''); ?>"
                                       placeholder="เติมอัตโนมัติเมื่อเลือกครุภัณฑ์/จุดอาคาร" class="cc-input">
                            </div>
                            <div>
                                <label for="repair_location" class="cc-label">สถานที่ / ห้องหน้างาน <span style="color: var(--danger-soft-ink);">*</span></label>
                                <input type="text" name="repair_location" id="repair_location" required maxlength="255"
                                       value="<?php echo repEsc($oldRepair['repair_location'] ?? ''); ?>"
                                       placeholder="เช่น ห้องฉุกเฉิน ER เตียง 2" class="cc-input">
                            </div>
                            <div>
                                <label for="repair_serial" class="cc-label">รหัสอ้างอิง / เลขครุภัณฑ์</label>
                                <input type="text" name="serial_number" id="repair_serial" maxlength="100"
                                       value="<?php echo repEsc($oldRepair['serial_number'] ?? ''); ?>"
                                       placeholder="ไม่บังคับสำหรับงานอาคาร/IT" class="cc-input font-mono">
                                <input type="hidden" name="asset_category_label" id="repair_cat_label" value="<?php echo repEsc($oldRepair['asset_category_label'] ?? ''); ?>">
                            </div>
                        </div>

                        <!-- อาการเสีย + Quick Chips + รูปถ่าย -->
                        <div class="fl-bg-sunken border fl-bd rounded-xl p-4 space-y-4">
                            <div>
                                <span class="cc-label">อาการที่พบบ่อย (คลิกเพื่อเติมข้อความด่วน)</span>
                                <div id="symptomChipsWrap" class="flex flex-wrap gap-1.5 mt-1"></div>
                            </div>

                            <div>
                                <div class="flex items-center justify-between mb-1">
                                    <label for="problem_description" class="cc-label" style="margin-bottom:0;">รายละเอียดอาการ / ปัญหาที่พบ <span style="color: var(--danger-soft-ink);">*</span></label>
                                    <span id="problemCounter" class="text-xs fl-t-sub pm-num">0 / 5000</span>
                                </div>
                                <textarea name="problem_description" id="problem_description" required rows="3" maxlength="5000"
                                          class="cc-textarea"
                                          placeholder="ระบุอาการเสีย รหัส Error บนหน้าจอ หรือจุดที่ชำรุด..."><?php echo repEsc($oldRepair['problem_description'] ?? ''); ?></textarea>
                            </div>

                            <!-- แนบรูปถ่ายหน้างาน -->
                            <div>
                                <label for="repair_photos" class="cc-label">
                                    <i class="fa-solid fa-camera fl-t-brand mr-1"></i>แนบรูปถ่ายอาการเสีย / หน้าจอ Error (สูงสุด 3 ไฟล์ · JPG, PNG, WebP, PDF)
                                </label>
                                <input type="file" name="repair_photos[]" id="repair_photos" accept="image/jpeg,image/png,image/webp,application/pdf" multiple class="cc-input" style="padding-top:6px;">
                                <div id="photoPreviewList" class="flex flex-wrap gap-2 mt-2"></div>
                            </div>

                            <!-- ความเร่งด่วน & ผลกระทบทางคลินิก (SLA) -->
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-1">
                                <div>
                                    <span class="cc-label">ระดับความเร่งด่วน (เกณฑ์ SLA) <span style="color: var(--danger-soft-ink);">*</span></span>
                                    <div class="grid grid-cols-3 gap-2">
                                        <?php
                                        $curUrg = $oldRepair['urgency'] ?? 'ปกติ';
                                        $urgOpts = [
                                            ['ปกติ',    'fl-tone-ok',   'fa-circle-check',         'SLA 72 ชม.'],
                                            ['ด่วน',    'fl-tone-warn', 'fa-circle-exclamation',   'SLA 24 ชม.'],
                                            ['ด่วนมาก', 'fl-tone-bad',  'fa-triangle-exclamation', 'SLA 4 ชม.'],
                                        ];
                                        foreach ($urgOpts as [$uVal, $uTone, $uIcon, $uSla]):
                                            $uChk = ($curUrg === $uVal);
                                        ?>
                                        <label class="cursor-pointer">
                                            <input type="radio" name="urgency" value="<?php echo $uVal; ?>" class="sr-only rep-urg-radio" data-tone="<?php echo $uTone; ?>" <?php echo $uChk ? 'checked' : ''; ?>>
                                            <div class="rep-urg-box p-2.5 border-2 rounded-xl text-center transition-all <?php echo $uChk ? ('fl-toned ' . $uTone) : 'fl-bd'; ?>" style="<?php echo $uChk ? '' : 'background: var(--surface);'; ?>">
                                                <div class="font-bold text-xs flex items-center justify-center gap-1">
                                                    <i class="fa-solid <?php echo $uIcon; ?>"></i> <?php echo $uVal; ?>
                                                </div>
                                                <div class="text-[11px] opacity-80 pm-num mt-0.5"><?php echo $uSla; ?></div>
                                            </div>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <div>
                                    <label for="f_clinical_impact" class="cc-label">ผลกระทบต่อการดูแลผู้ป่วย (มาตรฐาน HA)</label>
                                    <?php $curImp = $oldRepair['clinical_impact'] ?? 'none'; ?>
                                    <select name="clinical_impact" id="f_clinical_impact" class="cc-select">
                                        <option value="none" <?php echo $curImp === 'none' ? 'selected' : ''; ?>>ทั่วไป — ไม่กระทบผู้ป่วยโดยตรง</option>
                                        <option value="degraded" <?php echo $curImp === 'degraded' ? 'selected' : ''; ?>>กระทบงานบริการ — ล่าช้า/มีเครื่องอื่นทดแทนชั่วคราว</option>
                                        <option value="patient_critical" <?php echo $curImp === 'patient_critical' ? 'selected' : ''; ?>>วิกฤตต่อผู้ป่วย — เครื่องช่วยชีวิต/หยุดบริการทันที</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <!-- ข้อมูลผู้แจ้ง -->
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label for="staff_name" class="cc-label">ผู้แจ้งซ่อม <span style="color: var(--danger-soft-ink);">*</span></label>
                                <input type="text" name="staff_name" id="staff_name" required maxlength="255"
                                       value="<?php echo repEsc($oldRepair['staff_name'] ?? ($_SESSION['fullname'] ?? '')); ?>" class="cc-input">
                            </div>
                            <div>
                                <label for="f_department_id" class="cc-label">หน่วยงานผู้แจ้ง</label>
                                <?php $selDept = (int)($oldRepair['department_id'] ?? $userDeptId); ?>
                                <select name="department_id" id="f_department_id" class="cc-select">
                                    <option value="">-- ระบุหน่วยงาน --</option>
                                    <?php foreach ($departments as $d): ?>
                                    <option value="<?php echo (int)$d['id']; ?>" <?php echo $selDept === (int)$d['id'] ? 'selected' : ''; ?>><?php echo repEsc($d['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label for="contact_phone" class="cc-label">เบอร์โทรภายใน / มือถือ</label>
                                <input type="tel" name="contact_phone" id="contact_phone" maxlength="20"
                                       value="<?php echo repEsc($oldRepair['contact_phone'] ?? ($_SESSION['phone'] ?? '')); ?>"
                                       placeholder="เช่น ต่อ 104 หรือ 089-xxx-xxxx" class="cc-input">
                            </div>
                        </div>

                        <div class="flex flex-col sm:flex-row gap-3 pt-2">
                            <button type="button" id="repResetBtn" class="cc-btn cc-btn-ghost sm:w-40">
                                <i class="fa-solid fa-rotate-left text-xs"></i> ล้างฟอร์ม
                            </button>
                            <button type="submit" name="submit_repair" id="repSubmitBtn" class="cc-btn cc-btn-primary flex-1">
                                <i class="fa-solid fa-paper-plane text-xs" id="repSubmitIcon"></i>
                                <span id="repSubmitText">ยืนยันส่งใบแจ้งซ่อม</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- คอลัมน์ขวา: รายการแจ้งซ่อมล่าสุด -->
        <div class="lg:col-span-1 space-y-5">
            <div class="fl-box">
                <div class="fl-box-head">
                    <h3><i class="fa-solid fa-clock-rotate-left fl-t-brand"></i> <?php echo $canRepMgr ? 'ใบแจ้งซ่อมล่าสุดของโรงพยาบาล' : 'ใบแจ้งซ่อมล่าสุดของคุณ'; ?></h3>
                </div>
                <div class="fl-box-body space-y-2.5">
                    <?php if (empty($recentRepairs)): ?>
                        <div class="fl-empty py-6">
                            <i class="fa-solid fa-inbox"></i>
                            <p>ยังไม่มีประวัติใบแจ้งซ่อม</p>
                        </div>
                    <?php else: foreach ($recentRepairs as $rp):
                        $sTone = $repairToneMap[$rp['status']] ?? 'fl-tone-neutral';
                        $docNo = !empty($rp['doc_no']) ? $rp['doc_no'] : ('#R' . str_pad((string)$rp['id'], 4, '0', STR_PAD_LEFT));
                        $href  = $canRepMgr ? ('repair_list?q=' . urlencode($docNo)) : 'my_repairs';
                    ?>
                    <a href="<?php echo repEsc($href); ?>" class="block p-3 rounded-xl border fl-bd rep-recent-card">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0 flex-1">
                                <p class="text-xs font-mono fl-t-sub"><?php echo repEsc($docNo); ?> · <?php echo repEsc($rp['repair_location']); ?></p>
                                <p class="text-sm font-semibold fl-t-strong truncate mt-0.5"><?php echo repEsc($rp['model']); ?></p>
                            </div>
                            <span class="fl-status <?php echo $sTone; ?> text-[11px]"><?php echo repEsc($rp['status']); ?></span>
                        </div>
                        <p class="text-xs fl-t-sub truncate mt-1"><?php echo repEsc($rp['problem_description']); ?></p>
                    </a>
                    <?php endforeach; endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Body-Portaled Combobox Popovers -->
<div id="repAssetPop" class="rep-portal-pop pm-th" hidden></div>
<div id="repFacilityPop" class="rep-portal-pop pm-th" hidden></div>

<!-- Inline Camera QR Dialog -->
<dialog id="repQrDialog" class="fl-modal">
    <div class="fl-modal-card" style="max-width: 30rem;">
        <div class="fl-modal-head">
            <h3 class="text-base font-bold fl-t-strong"><i class="fa-solid fa-qrcode fl-t-brand mr-1.5"></i>สแกน QR ครุภัณฑ์ หรือป้ายจุดติดตั้งอาคาร</h3>
            <button type="button" onclick="repCloseQrDialog()" class="fl-iconbtn" aria-label="ปิด"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="fl-modal-body space-y-3">
            <div id="repQrReader" style="min-height: 260px; background: #000; border-radius: 12px; overflow: hidden;"></div>
            <p id="repQrHint" class="text-xs fl-t-sub text-center">นำกล้องส่องสติกเกอร์ QR บนเครื่องมือแพทย์ คอมพิวเตอร์ หรือป้ายหน้าห้อง ระบบจะเติมข้อมูลให้อัตโนมัติ</p>
        </div>
        <div class="fl-modal-foot">
            <button type="button" onclick="repCloseQrDialog()" class="cc-btn cc-btn-ghost">ปิดกล้อง</button>
        </div>
    </div>
</dialog>

<script src="assets/js/html5-qrcode.min.js?v=<?php echo file_exists(__DIR__ . '/assets/js/html5-qrcode.min.js') ? filemtime(__DIR__ . '/assets/js/html5-qrcode.min.js') : '1'; ?>"></script>
<script>
var REP_ASSETS     = <?php echo json_encode($assetJsList, JSON_UNESCAPED_UNICODE); ?>;
var REP_FACILITIES = <?php echo json_encode($facilityJsList, JSON_UNESCAPED_UNICODE); ?>;
var REP_PRE_ASSET  = <?php echo (int)$preAssetId; ?>;
var REP_PRE_FAC    = <?php echo (int)$preFacilityId; ?>;

var REP_SYMPTOM_CHIPS = {
    medical:  ['เครื่องเปิดไม่ติด', 'หน้าจอขึ้น Error Code', 'แบตเตอรี่เสื่อม/ไม่เก็บไฟ', 'ค่าที่วัดได้คลาดเคลื่อน', 'สายเซนเซอร์/โพรบชำรุด', 'เสียงเตือนผิดปกติ'],
    computer: ['เปิดเครื่องไม่ติด', 'เข้าโปรแกรม HOSxP ไม่ได้', 'พิมพ์เอกสาร/สติกเกอร์ไม่ออก', 'อินเทอร์เน็ต/เครือข่ายหลุด', 'หน้าจอค้าง/ช้าผิดปกติ', 'สำรองไฟ UPS ร้องเตือน'],
    facility: ['แอร์ไม่เย็น/น้ำแอร์หยด', 'หลอดไฟดับ/กะพริบ', 'ท่อน้ำรั่ว/ก๊อกน้ำชำรุด', 'ชักโครก/ท่อระบายน้ำตัน', 'ประตู/ลูกบิด/กลอนชำรุด', 'ปลั๊กไฟ/สวิตช์ชำรุด'],
    it_service: ['เข้าระบบ HOSxP ไม่ได้', 'ปริ้นเตอร์แชร์พิมพ์ไม่ออก', 'อินเทอร์เน็ตใช้งานไม่ได้', 'สแกนลายนิ้วมือ/บัตรสมาร์ทการ์ดไม่ติด', 'ขอปลดล็อกบัญชี/รีเซ็ตรหัสผ่าน'],
    general:  ['เปิดไม่ติด/ไม่ทำงาน', 'ชำรุดเสียหายจากการใช้งาน', 'มีเสียง/กลิ่นผิดปกติ', 'สายไฟ/อะแดปเตอร์ชำรุด']
};

function repEscHtml(s) {
    return String(s == null ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// ===== Body-Portaled Fixed Popover Engine =====
var repOpenPopEl = null;
var repOpenAnchor = null;

function repEnsureBodyPortal(pop) {
    if (pop && pop.parentNode !== document.body) {
        document.body.appendChild(pop);
    }
}

function repPositionPortal(anchor, pop) {
    if (!anchor || !pop || pop.hidden) return;
    var r = anchor.getBoundingClientRect();
    var vw = window.innerWidth || document.documentElement.clientWidth;
    var vh = window.innerHeight || document.documentElement.clientHeight;
    var w = Math.max(r.width, 300);
    var left = Math.min(Math.max(8, r.left), Math.max(8, vw - w - 8));
    pop.style.width = w + 'px';
    pop.style.left = left + 'px';

    var spaceBelow = vh - r.bottom - 12;
    var spaceAbove = r.top - 12;
    if (spaceBelow < 200 && spaceAbove > spaceBelow) {
        var maxH = Math.min(300, spaceAbove);
        pop.style.maxHeight = maxH + 'px';
        pop.style.top = Math.max(8, r.top - pop.offsetHeight - 4) + 'px';
    } else {
        pop.style.maxHeight = Math.min(300, Math.max(140, spaceBelow)) + 'px';
        pop.style.top = (r.bottom + 4) + 'px';
    }
}

function repOpenPortal(anchor, pop) {
    repEnsureBodyPortal(pop);
    if (repOpenPopEl && repOpenPopEl !== pop) repOpenPopEl.hidden = true;
    repOpenPopEl = pop;
    repOpenAnchor = anchor;
    pop.hidden = false;
    repPositionPortal(anchor, pop);
}

function repClosePortal(pop) {
    var target = pop || repOpenPopEl;
    if (target) target.hidden = true;
    if (!pop || pop === repOpenPopEl) {
        repOpenPopEl = null;
        repOpenAnchor = null;
    }
}

document.addEventListener('mousedown', function(e) {
    if (!repOpenPopEl) return;
    if (repOpenPopEl.contains(e.target) || (repOpenAnchor && repOpenAnchor.contains(e.target))) return;
    repClosePortal();
});
document.addEventListener('focusin', function(e) {
    if (!repOpenPopEl) return;
    if (repOpenPopEl.contains(e.target) || (repOpenAnchor && repOpenAnchor.contains(e.target))) return;
    repClosePortal();
});
window.addEventListener('scroll', function() {
    if (repOpenPopEl && repOpenAnchor) repPositionPortal(repOpenAnchor, repOpenPopEl);
}, true);
window.addEventListener('resize', function() {
    if (repOpenPopEl && repOpenAnchor) repPositionPortal(repOpenAnchor, repOpenPopEl);
});

function repHandleComboKeynav(e, pop, onOpen, onPick) {
    if (e.key === 'Escape') {
        if (!pop.hidden) { e.preventDefault(); repClosePortal(pop); }
        return;
    }
    if (pop.hidden && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
        e.preventDefault();
        onOpen();
        return;
    }
    if (pop.hidden) return;
    var opts = Array.from(pop.querySelectorAll('.rep-combo-opt'));
    if (!opts.length) return;
    var idx = opts.findIndex(function(o) { return o.classList.contains('is-active'); });
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (idx >= 0) opts[idx].classList.remove('is-active');
        idx = (idx + 1) % opts.length;
        opts[idx].classList.add('is-active');
        opts[idx].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (idx >= 0) opts[idx].classList.remove('is-active');
        idx = idx <= 0 ? opts.length - 1 : idx - 1;
        opts[idx].classList.add('is-active');
        opts[idx].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'Enter') {
        e.preventDefault();
        var target = idx >= 0 ? opts[idx] : opts[0];
        if (target) onPick(target);
    }
}

// ===== Symptom Chips =====
function repRenderChips(chipGroup) {
    var wrap = document.getElementById('symptomChipsWrap');
    var list = REP_SYMPTOM_CHIPS[chipGroup] || REP_SYMPTOM_CHIPS.general;
    wrap.innerHTML = list.map(function(txt) {
        return '<button type="button" class="rep-chip" data-symptom="' + repEscHtml(txt) + '"><i class="fa-solid fa-plus text-[10px]"></i>' + repEscHtml(txt) + '</button>';
    }).join('');
}

document.getElementById('symptomChipsWrap').addEventListener('click', function(e) {
    var btn = e.target.closest('.rep-chip');
    if (!btn) return;
    var txt = btn.getAttribute('data-symptom') || '';
    var ta  = document.getElementById('problem_description');
    var cur = ta.value.trim();
    ta.value = cur ? (cur + (cur.endsWith('.') || cur.endsWith(' ') ? '' : ' · ') + txt) : txt;
    ta.dispatchEvent(new Event('input'));
    ta.focus();
});

// ===== Mode Switching =====
function repSetMode(mode) {
    document.getElementById('f_repair_type').value = mode;
    document.querySelectorAll('#repTypeTabs button').forEach(function(b) {
        b.classList.toggle('fl-on', b.getAttribute('data-type') === mode);
    });
    document.getElementById('panelAssetMode').classList.toggle('hidden', mode !== 'asset');
    document.getElementById('panelFacilityMode').classList.toggle('hidden', mode !== 'facility');
    document.getElementById('panelItMode').classList.toggle('hidden', mode !== 'it_service');
    repClosePortal();

    if (mode === 'facility') {
        document.getElementById('f_asset_id').value = '';
        repRenderChips('facility');
        var zone = document.getElementById('facilityZoneSelect').value;
        document.getElementById('repair_cat_label').value = zone;
    } else if (mode === 'it_service') {
        document.getElementById('f_asset_id').value = '';
        document.getElementById('f_facility_location_id').value = '';
        repRenderChips('it_service');
        var topic = document.getElementById('itSystemTopic').value;
        document.getElementById('repair_model').value = topic;
        document.getElementById('repair_cat_label').value = 'บริการระบบ IT';
    } else {
        document.getElementById('f_facility_location_id').value = '';
        repRenderChips('general');
    }
}

document.querySelectorAll('#repTypeTabs button').forEach(function(b) {
    b.addEventListener('click', function() { repSetMode(b.getAttribute('data-type')); });
});

document.getElementById('itSystemTopic').addEventListener('change', function() {
    if (document.getElementById('f_repair_type').value === 'it_service') {
        document.getElementById('repair_model').value = this.value;
    }
});
document.getElementById('itAnydesk').addEventListener('change', function() {
    if (document.getElementById('f_repair_type').value === 'it_service' && this.value.trim()) {
        document.getElementById('repair_serial').value = this.value.trim();
    }
});
document.getElementById('facilityZoneSelect').addEventListener('change', function() {
    if (document.getElementById('f_repair_type').value === 'facility') {
        document.getElementById('repair_cat_label').value = this.value;
    }
});

// ===== Asset Combobox + Live Intelligence Fetch =====
var assetInput = document.getElementById('assetComboInput');
var assetPop   = document.getElementById('repAssetPop');
var assetClear = document.getElementById('assetComboClear');

function repRenderAssetOptions(q) {
    var kw = String(q || '').trim().toLowerCase();
    var matched = REP_ASSETS.filter(function(a) {
        if (!kw) return true;
        var hay = (a.code + ' ' + a.serial + ' ' + a.name + ' ' + a.location + ' ' + a.dept_name + ' ' + a.category_label).toLowerCase();
        return hay.indexOf(kw) !== -1;
    }).slice(0, 40);

    if (!matched.length) {
        assetPop.innerHTML = '<div class="p-3 text-xs fl-t-sub text-center">ไม่พบครุภัณฑ์ที่ตรงกับคำค้น — หากต้องการแจ้งซ่อมแอร์/ไฟ/อาคาร ให้สลับไปแท็บ "อาคาร / สาธารณูปโภค"</div>';
    } else {
        assetPop.innerHTML = matched.map(function(a, i) {
            var stBadge = a.status === 'ส่งซ่อม'
                ? '<span class="fl-status fl-tone-warn text-[10px]">กำลังส่งซ่อม</span>'
                : (a.status === 'ชำรุด' ? '<span class="fl-status fl-tone-bad text-[10px]">ชำรุด</span>' : '');
            return '<div class="rep-combo-opt' + (i === 0 ? ' is-active' : '') + '" data-aid="' + a.id + '">'
                + '<div class="flex items-center justify-between gap-2">'
                + '<span class="font-semibold text-sm fl-t-strong truncate">' + repEscHtml(a.name) + '</span>'
                + stBadge
                + '</div>'
                + '<div class="text-xs fl-t-sub mt-0.5">'
                + '<span class="font-mono font-semibold">' + repEscHtml(a.code || '-') + '</span>'
                + ' · ' + repEscHtml(a.category_label)
                + (a.location ? (' · ' + repEscHtml(a.location)) : '')
                + (a.dept_name ? (' (' + repEscHtml(a.dept_name) + ')') : '')
                + '</div></div>';
        }).join('');
    }
    repOpenPortal(assetInput, assetPop);
}

function repSelectAssetById(aid) {
    var found = REP_ASSETS.find(function(x) { return x.id === parseInt(aid, 10); });
    if (!found) return;
    document.getElementById('f_asset_id').value = found.id;
    assetInput.value = (found.code ? (found.code + ' — ') : '') + found.name;
    assetClear.classList.remove('hidden');

    document.getElementById('repair_model').value = found.name;
    document.getElementById('repair_serial').value = found.code || found.serial || '';
    document.getElementById('repair_location').value = found.location || found.dept_name || '';
    document.getElementById('repair_cat_label').value = found.category_label || '';

    var chipCat = found.category === 'medical' ? 'medical' : (found.category === 'computer' ? 'computer' : 'general');
    repRenderChips(chipCat);
    if (found.risk === 'high') {
        document.getElementById('f_clinical_impact').value = 'patient_critical';
    }
    repClosePortal(assetPop);
    repFetchAssetIntel(found.id);
}

function repFetchAssetIntel(aid) {
    var card = document.getElementById('assetIntelCard');
    card.classList.remove('hidden');
    document.getElementById('intelAssetTitle').textContent = 'กำลังตรวจสอบสิทธิ์ประกันและประวัติซ่อม...';
    fetch('repair?ajax=asset_intel&asset_id=' + encodeURIComponent(aid), { credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if (!res.ok) return;
            var a = res.asset;
            document.getElementById('intelAssetTitle').textContent = a.name;
            document.getElementById('intelAssetSub').textContent = (a.asset_code || '-') + ' · ' + (a.department_name || '-') + (a.location ? (' · ' + a.location) : '');

            var badges = [];
            if (res.repair_12m_count > 0) {
                badges.push('<span class="fl-status fl-tone-info pm-num text-xs"><i class="fa-solid fa-clock-rotate-left"></i> ซ่อม 12 เดือนล่าสุด ' + res.repair_12m_count + ' ครั้ง</span>');
            }
            if (a.risk_level === 'high') {
                badges.push('<span class="fl-status fl-tone-bad text-xs"><i class="fa-solid fa-heart-pulse"></i> เครื่องมือแพทย์ความเสี่ยงสูง</span>');
            }
            document.getElementById('intelBadges').innerHTML = badges.join('');

            var wBox = document.getElementById('intelWarrantyBox');
            if (res.coverage && res.coverage.is_covered) {
                wBox.innerHTML = '<i class="fa-solid fa-shield-halved"></i><span><strong>อยู่ในความคุ้มครองประกัน/MA:</strong> ' + repEscHtml(res.coverage.coverage_summary) + ' (ระบบจะติดป้ายเคลมประกันให้ช่างอัตโนมัติ)</span>';
                wBox.classList.remove('hidden');
            } else {
                wBox.classList.add('hidden');
            }

            var berBox = document.getElementById('intelBerBox');
            if (res.ber_percent >= 50) {
                berBox.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i><span><strong>เตือนความคุ้มค่าซ่อม (BER ' + res.ber_percent + '%):</strong> ต้นทุนซ่อมสะสมสูงถึง ' + res.true_tco_total.toLocaleString() + ' บาท ทีมช่างควรประเมินความคุ้มค่าก่อนซ่อมใหญ่</span>';
                berBox.classList.remove('hidden');
            } else {
                berBox.classList.add('hidden');
            }

            var dupBox = document.getElementById('intelDupBox');
            if (res.duplicate) {
                var dNo = res.duplicate.doc_no || ('#R' + res.duplicate.id);
                document.getElementById('intelDupText').innerHTML = '<i class="fa-solid fa-circle-exclamation mr-1"></i><strong>มีใบแจ้งซ่อมเปิดค้างอยู่แล้ว (' + repEscHtml(dNo) + ' · สถานะ: ' + repEscHtml(res.duplicate.status) + '):</strong> "' + repEscHtml(res.duplicate.problem_description) + '"';
                dupBox.classList.remove('hidden');
            } else {
                dupBox.classList.add('hidden');
                document.getElementById('f_allow_duplicate').checked = false;
            }
        }).catch(function() {});
}

assetInput.addEventListener('focus', function() { repRenderAssetOptions(assetInput.value); });
assetInput.addEventListener('input', function() {
    document.getElementById('f_asset_id').value = '';
    assetClear.classList.toggle('hidden', !assetInput.value);
    document.getElementById('assetIntelCard').classList.add('hidden');
    repRenderAssetOptions(assetInput.value);
});
assetInput.addEventListener('keydown', function(e) {
    repHandleComboKeynav(e, assetPop, function() { repRenderAssetOptions(assetInput.value); }, function(opt) {
        repSelectAssetById(opt.getAttribute('data-aid'));
    });
});
assetPop.addEventListener('mousedown', function(e) {
    var opt = e.target.closest('.rep-combo-opt');
    if (!opt) return;
    e.preventDefault();
    repSelectAssetById(opt.getAttribute('data-aid'));
});
assetClear.addEventListener('click', function() {
    document.getElementById('f_asset_id').value = '';
    assetInput.value = '';
    assetClear.classList.add('hidden');
    document.getElementById('assetIntelCard').classList.add('hidden');
    assetInput.focus();
});

// ===== Facility Location Combobox =====
var facInput = document.getElementById('facilityComboInput');
var facPop   = document.getElementById('repFacilityPop');
var facClear = document.getElementById('facilityComboClear');

function repRenderFacilityOptions(q) {
    var kw = String(q || '').trim().toLowerCase();
    var matched = REP_FACILITIES.filter(function(f) {
        if (!kw) return true;
        var hay = (f.code + ' ' + f.room_name + ' ' + f.building + ' ' + f.zone + ' ' + f.dept_name).toLowerCase();
        return hay.indexOf(kw) !== -1;
    }).slice(0, 30);

    if (!matched.length) {
        facPop.innerHTML = '<div class="p-3 text-xs fl-t-sub text-center">ไม่พบในทะเบียนจุดติดตั้ง — สามารถพิมพ์ชื่อห้องในช่อง "สถานที่ / ห้องหน้างาน" ด้านล่างได้ทันที</div>';
    } else {
        facPop.innerHTML = matched.map(function(f, i) {
        var flLabel = f.floor ? (String(f.floor).indexOf('ชั้น') === 0 ? f.floor : ('ชั้น ' + f.floor)) : '';
        return '<div class="rep-combo-opt' + (i === 0 ? ' is-active' : '') + '" data-fid="' + f.id + '">'
                + '<div class="font-semibold text-sm fl-t-strong">' + repEscHtml(f.room_name) + ' <span class="font-mono text-xs fl-t-sub">(' + repEscHtml(f.code) + ')</span></div>'
                + '<div class="text-xs fl-t-sub mt-0.5">' + repEscHtml((f.building ? f.building + ' ' : '') + (flLabel ? flLabel + ' · ' : '') + f.zone) + '</div>'
                + '</div>';
        }).join('');
    }
    repOpenPortal(facInput, facPop);
}

function repSelectFacilityById(fid) {
    var f = REP_FACILITIES.find(function(x) { return x.id === parseInt(fid, 10); });
    if (!f) return;
    document.getElementById('f_facility_location_id').value = f.id;
    facInput.value = f.code + ' — ' + f.room_name;
    facClear.classList.remove('hidden');
    if (f.zone) document.getElementById('facilityZoneSelect').value = f.zone;
    document.getElementById('repair_model').value = f.room_name;
    var flPicked = f.floor ? (String(f.floor).indexOf('ชั้น') === 0 ? f.floor : ('ชั้น ' + f.floor)) : '';
    document.getElementById('repair_location').value = ((f.building ? f.building + ' ' : '') + (flPicked ? flPicked + ' ' : '') + f.room_name).trim();
    document.getElementById('repair_serial').value = f.code;
    document.getElementById('repair_cat_label').value = f.zone || 'อาคารสถานที่';
    repClosePortal(facPop);
}

facInput.addEventListener('focus', function() { repRenderFacilityOptions(facInput.value); });
facInput.addEventListener('input', function() {
    document.getElementById('f_facility_location_id').value = '';
    facClear.classList.toggle('hidden', !facInput.value);
    repRenderFacilityOptions(facInput.value);
});
facInput.addEventListener('keydown', function(e) {
    repHandleComboKeynav(e, facPop, function() { repRenderFacilityOptions(facInput.value); }, function(opt) {
        repSelectFacilityById(opt.getAttribute('data-fid'));
    });
});
facPop.addEventListener('mousedown', function(e) {
    var opt = e.target.closest('.rep-combo-opt');
    if (!opt) return;
    e.preventDefault();
    repSelectFacilityById(opt.getAttribute('data-fid'));
});
facClear.addEventListener('click', function() {
    document.getElementById('f_facility_location_id').value = '';
    facInput.value = '';
    facClear.classList.add('hidden');
    facInput.focus();
});

// ===== Inline Camera QR Scanner =====
var repQrScanner = null;
function repOpenQrDialog() {
    var dlg = document.getElementById('repQrDialog');
    if (!window.isSecureContext) {
        window.pmAlert('การเปิดกล้องต้องใช้งานผ่าน HTTPS หรือ localhost กรุณาพิมพ์ค้นหารหัสในช่องค้นหาแทน', 'warning');
        return;
    }
    if (typeof Html5Qrcode === 'undefined') {
        window.pmAlert('ไม่พบโมดูลสแกนกล้องในเบราว์เซอร์นี้', 'warning');
        return;
    }
    if (!dlg.open) dlg.showModal();
    repQrScanner = new Html5Qrcode('repQrReader');
    repQrScanner.start(
        { facingMode: 'environment' },
        { fps: 10, qrbox: { width: 230, height: 230 } },
        function(decoded) {
            repCloseQrDialog();
            repResolveScannedQr(decoded);
        },
        function() {}
    ).catch(function() {
        repCloseQrDialog();
        window.pmAlert('ไม่สามารถเปิดกล้องได้ กรุณาอนุญาตสิทธิ์การใช้กล้อง', 'warning');
    });
}

function repCloseQrDialog() {
    var dlg = document.getElementById('repQrDialog');
    if (repQrScanner) {
        var qr = repQrScanner;
        repQrScanner = null;
        qr.stop().then(function() { qr.clear(); }).catch(function() {});
    }
    if (dlg && dlg.open) dlg.close();
}

function repResolveScannedQr(raw) {
    var txt = String(raw || '').trim();
    if (!txt) return;
    var aid = 0, locCode = '', code = txt;
    if (/^https?:\/\//i.test(txt)) {
        try {
            var u = new URL(txt);
            aid = parseInt(u.searchParams.get('asset_id') || '0', 10);
            locCode = u.searchParams.get('loc_token') || u.searchParams.get('loc') || '';
            code = u.searchParams.get('code') || '';
        } catch (e) {}
    }
    if (aid > 0) {
        repSetMode('asset');
        repSelectAssetById(aid);
        return;
    }
    var facHit = REP_FACILITIES.find(function(f) {
        return (locCode && (f.qr_token === locCode || f.code === locCode)) || f.qr_token === txt || f.code.toLowerCase() === txt.toLowerCase();
    });
    if (facHit) {
        repSetMode('facility');
        repSelectFacilityById(facHit.id);
        return;
    }
    var assetHit = REP_ASSETS.find(function(a) {
        var c = (code || txt).toLowerCase();
        return (a.code && a.code.toLowerCase() === c) || (a.serial && a.serial.toLowerCase() === c);
    });
    if (assetHit) {
        repSetMode('asset');
        repSelectAssetById(assetHit.id);
        return;
    }
    window.pmAlert('ไม่พบรหัส "' + txt + '" ในรายการที่เลือกได้ของแผนกคุณ', 'warning');
}

document.getElementById('btnOpenInlineQr').addEventListener('click', repOpenQrDialog);

// ===== Urgency Visual State, Counter, Photo Preview & Submit =====
(function() {
    var radios = document.querySelectorAll('.rep-urg-radio');
    function syncUrgency() {
        radios.forEach(function(r) {
            var box = r.parentElement.querySelector('.rep-urg-box');
            var tone = r.getAttribute('data-tone');
            box.classList.remove('fl-toned', 'fl-tone-ok', 'fl-tone-warn', 'fl-tone-bad', 'fl-bd');
            if (r.checked) {
                box.classList.add('fl-toned', tone);
                box.style.background = '';
            } else {
                box.classList.add('fl-bd');
                box.style.background = 'var(--surface)';
            }
        });
    }
    radios.forEach(function(r) { r.addEventListener('change', syncUrgency); });

    var ta = document.getElementById('problem_description');
    var cnt = document.getElementById('problemCounter');
    function updCnt() { cnt.textContent = ta.value.length.toLocaleString() + ' / 5000'; }
    ta.addEventListener('input', updCnt);
    updCnt();

    var fileInput = document.getElementById('repair_photos');
    var previewEl = document.getElementById('photoPreviewList');
    fileInput.addEventListener('change', function() {
        previewEl.innerHTML = '';
        var files = Array.from(fileInput.files || []).slice(0, 3);
        files.forEach(function(f) {
            var badge = document.createElement('span');
            badge.className = 'fl-status fl-tone-info text-xs';
            badge.innerHTML = '<i class="fa-solid fa-paperclip"></i> ' + repEscHtml(f.name) + ' (' + Math.round(f.size / 1024) + ' KB)';
            previewEl.appendChild(badge);
        });
    });

    document.getElementById('repResetBtn').addEventListener('click', function() {
        document.getElementById('repairForm').reset();
        document.getElementById('f_asset_id').value = '';
        document.getElementById('f_facility_location_id').value = '';
        assetInput.value = '';
        facInput.value = '';
        assetClear.classList.add('hidden');
        facClear.classList.add('hidden');
        document.getElementById('assetIntelCard').classList.add('hidden');
        previewEl.innerHTML = '';
        syncUrgency();
        updCnt();
    });

    document.getElementById('repairForm').addEventListener('submit', function(e) {
        var mode = document.getElementById('f_repair_type').value;
        if (mode === 'asset' && !document.getElementById('f_asset_id').value) {
            e.preventDefault();
            assetInput.focus();
            window.pmAlert('กรุณาค้นหาและเลือกครุภัณฑ์จากรายการค้นหา (หรือสลับเป็นแท็บ "อาคาร / สาธารณูปโภค" หากไม่มีเลขครุภัณฑ์)', 'warning');
            return;
        }
        var btn = document.getElementById('repSubmitBtn');
        document.getElementById('repSubmitIcon').className = 'fa-solid fa-spinner fa-spin text-xs';
        document.getElementById('repSubmitText').textContent = 'กำลังบันทึกใบแจ้งซ่อม...';
        setTimeout(function() { btn.disabled = true; }, 0);
    });

    repSetMode(document.getElementById('f_repair_type').value);
    if (REP_PRE_ASSET > 0) repSelectAssetById(REP_PRE_ASSET);
    if (REP_PRE_FAC > 0) repSelectFacilityById(REP_PRE_FAC);
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
