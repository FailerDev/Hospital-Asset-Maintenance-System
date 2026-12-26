<?php
// =============================================================================
// public/pm_schedule.php — ศูนย์สอบเทียบเครื่องมือแพทย์มาตรฐาน HA ISO 17025 (สท.) และแผน PM ทุกหมวด (บร.)
// Tab 1: ทะเบียนและบันทึกผลสอบเทียบเครื่องมือแพทย์ & ห้องปฏิบัติการ (สท.) + แนบใบรับรอง PDF + กักเครื่องอัตโนมัติเมื่อไม่ผ่าน
// Tab 2: แผนบำรุงรักษาเชิงป้องกัน (PM) ทุกหมวดครุภัณฑ์ & อาคาร (บร.) + บันทึกเช็กลิสต์ + เปิดใบซ่อมต่อเนื่องอัตโนมัติ
// กฎเหล็ก: 0 Unicode Emojis — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Semantic Tokens
// =============================================================================
$pageTitle = 'ศูนย์สอบเทียบเครื่องมือแพทย์ HA และแผน PM';
require_once __DIR__ . '/../src/init.php';

requirePermission('repair.repair.manage');

require_once __DIR__ . '/../src/modules/repairs/pm_calibrations.php';
require_once __DIR__ . '/../src/modules/repairs/locations.php';
require_once __DIR__ . '/../src/modules/shared/attachments.php';

function pmEsc(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId    = (int)$_SESSION['user_id'];
$activeTab = ($_GET['tab'] ?? 'calibration') === 'pm' ? 'pm' : 'calibration';

// =============================================================================
// POST Handlers: record_calibration | save_pm_schedule | execute_pm
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $_SESSION['error'] = 'Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่อีกครั้ง';
        header('Location: pm_schedule?tab=' . urlencode($activeTab));
        exit;
    }

    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'record_calibration') {
            $calId = recordAssetCalibration([
                'asset_id'               => (int)($_POST['asset_id'] ?? 0),
                'calibration_date'       => $_POST['calibration_date'] ?? date('Y-m-d'),
                'next_calibration_date'  => $_POST['next_calibration_date'] ?? '',
                'performed_by_type'      => $_POST['performed_by_type'] ?? 'moph_me',
                'vendor_id'              => !empty($_POST['vendor_id']) ? (int)$_POST['vendor_id'] : null,
                'agency_name'            => $_POST['agency_name'] ?? '',
                'certificate_no'         => $_POST['certificate_no'] ?? '',
                'sticker_code'           => $_POST['sticker_code'] ?? '',
                'tolerance_summary'      => $_POST['tolerance_summary'] ?? '',
                'electrical_safety_pass' => !empty($_POST['electrical_safety_pass']) ? 1 : 0,
                'result'                 => $_POST['result'] ?? 'pass',
                'auto_create_repair'     => !empty($_POST['auto_create_repair']) ? 1 : 0,
                'cost'                   => $_POST['cost'] ?? '0',
                'note'                   => $_POST['note'] ?? '',
            ], $userId);

            if (!empty($_FILES['cert_file']) && (int)($_FILES['cert_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                attachFile('asset_calibration', $calId, $_FILES['cert_file'], $userId);
            }

            $_SESSION['success'] = 'บันทึกผลสอบเทียบเครื่องมือแพทย์ (เอกสาร สท.) และอัปเดตวันครบกำหนดรอบถัดไปเรียบร้อยแล้ว';
            header('Location: pm_schedule?tab=calibration');
            exit;
        }

        if ($action === 'save_pm_schedule') {
            $schedId = !empty($_POST['schedule_id']) ? (int)$_POST['schedule_id'] : null;
            pmScheduleSave([
                'target_type'          => $_POST['target_type'] ?? 'asset',
                'asset_id'             => !empty($_POST['asset_id']) ? (int)$_POST['asset_id'] : null,
                'facility_location_id' => !empty($_POST['facility_location_id']) ? (int)$_POST['facility_location_id'] : null,
                'title'                => $_POST['title'] ?? '',
                'interval_months'      => (int)($_POST['interval_months'] ?? 6),
                'responsible_team'     => $_POST['responsible_team'] ?? 'biomed',
                'assigned_user_id'     => !empty($_POST['assigned_user_id']) ? (int)$_POST['assigned_user_id'] : null,
                'checklist_text'       => $_POST['checklist_text'] ?? '',
                'next_due_date'        => $_POST['next_due_date'] ?? '',
                'is_active'            => isset($_POST['is_active']) ? 1 : 0,
            ], $userId, $schedId);

            $_SESSION['success'] = $schedId ? 'บันทึกการแก้ไขแผน PM เรียบร้อยแล้ว' : 'สร้างแผนบำรุงรักษาเชิงป้องกัน (PM) ใหม่เรียบร้อยแล้ว';
            header('Location: pm_schedule?tab=pm');
            exit;
        }

        if ($action === 'execute_pm') {
            $pmLogId = recordPmExecution([
                'schedule_id'           => !empty($_POST['schedule_id']) ? (int)$_POST['schedule_id'] : null,
                'asset_id'              => !empty($_POST['asset_id']) ? (int)$_POST['asset_id'] : null,
                'facility_location_id'  => !empty($_POST['facility_location_id']) ? (int)$_POST['facility_location_id'] : null,
                'performed_date'        => $_POST['performed_date'] ?? date('Y-m-d'),
                'next_due_date'         => $_POST['next_due_date'] ?? '',
                'vendor_id'             => !empty($_POST['vendor_id']) ? (int)$_POST['vendor_id'] : null,
                'checklist_result_text' => $_POST['checklist_result_text'] ?? '',
                'result'                => $_POST['result'] ?? 'pass',
                'auto_create_repair'    => !empty($_POST['auto_create_repair']) ? 1 : 0,
                'cost'                  => $_POST['cost'] ?? '0',
                'note'                  => $_POST['note'] ?? '',
            ], $userId);

            if (!empty($_FILES['pm_file']) && (int)($_FILES['pm_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                attachFile('pm_log', $pmLogId, $_FILES['pm_file'], $userId);
            }

            $_SESSION['success'] = 'บันทึกใบงานปฏิบัติงาน PM (เอกสาร บร.) และเลื่อนวันครบกำหนดรอบถัดไปเรียบร้อยแล้ว';
            header('Location: pm_schedule?tab=pm');
            exit;
        }
    } catch (PDOException $e) {
        error_log('pm_schedule POST error: ' . $e->getMessage());
        $_SESSION['error'] = 'เกิดข้อผิดพลาดในฐานข้อมูล กรุณาลองใหม่อีกครั้ง';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['error'] = $e->getMessage();
    }

    header('Location: pm_schedule?tab=' . urlencode($_POST['return_tab'] ?? $activeTab));
    exit;
}

// =============================================================================
// โหลดข้อมูลแสดงผลทั้ง 2 แท็บ
// =============================================================================
$hubMetrics  = pmAndCalibrationHubMetrics();
$preAssetId  = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : 0;
$teamFilter  = in_array($_GET['team'] ?? '', PM_RESPONSIBLE_TEAMS, true) ? $_GET['team'] : '';
$dueFilter   = in_array($_GET['due'] ?? '', ['overdue', 'due_30d'], true) ? $_GET['due'] : '';
$searchQuery = trim((string)($_GET['q'] ?? ''));

// Tab 1: สถานะสอบเทียบเครื่องมือแพทย์ทั้งหมด + ประวัติใบสอบเทียบ สท.
$medStmt = $pdo->query("
    SELECT a.id, a.asset_code, a.name, a.location, a.status, a.risk_level,
           ms.brand, ms.model_number, ms.calibration_date, ms.next_calibration,
           d.name AS dept_name,
           DATEDIFF(ms.next_calibration, CURDATE()) AS days_until
    FROM assets a
    LEFT JOIN medical_specs ms ON ms.asset_id = a.id
    LEFT JOIN departments d ON d.id = a.department_id
    WHERE a.deleted_at IS NULL AND a.category = 'medical' AND a.status != 'จำหน่าย'
    ORDER BY ms.next_calibration IS NULL ASC, ms.next_calibration ASC, a.id ASC
");
$medicalAssets = $medStmt->fetchAll(PDO::FETCH_ASSOC);

if ($dueFilter === 'overdue') {
    $medicalAssets = array_values(array_filter($medicalAssets, fn($r) => $r['next_calibration'] !== null && (int)$r['days_until'] < 0));
} elseif ($dueFilter === 'due_30d') {
    $medicalAssets = array_values(array_filter($medicalAssets, fn($r) => $r['next_calibration'] !== null && (int)$r['days_until'] >= 0 && (int)$r['days_until'] <= 30));
}
if ($searchQuery !== '') {
    $kwLower = mb_strtolower($searchQuery);
    $medicalAssets = array_values(array_filter($medicalAssets, function ($r) use ($kwLower) {
        $hay = mb_strtolower(($r['asset_code'] ?? '') . ' ' . $r['name'] . ' ' . ($r['dept_name'] ?? '') . ' ' . ($r['location'] ?? ''));
        return mb_strpos($hay, $kwLower) !== false;
    }));
}

$calibrationHistory = assetCalibrationList([
    'search' => $searchQuery !== '' ? $searchQuery : null,
]);

// โหลดไฟล์แนบใบรับรองสอบเทียบแบบ Batch
$calAttachments = [];
if (!empty($calibrationHistory)) {
    $calIds = array_map(fn($c) => (int)$c['id'], $calibrationHistory);
    $ph = implode(',', array_fill(0, count($calIds), '?'));
    $attStmt = $pdo->prepare("SELECT id, entity_id, original_name FROM attachments WHERE entity_type = 'asset_calibration' AND entity_id IN ($ph) ORDER BY id DESC");
    $attStmt->execute($calIds);
    foreach ($attStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
        $calAttachments[(int)$ar['entity_id']][] = $ar;
    }
}

// Tab 2: แผน PM ทุกหมวด + ประวัติใบงานทำ PM (บร.)
$pmSchedules = pmScheduleList([
    'active_only'      => false,
    'responsible_team' => $teamFilter !== '' ? $teamFilter : null,
    'due_state'        => $dueFilter !== '' ? $dueFilter : null,
    'search'           => $searchQuery !== '' ? $searchQuery : null,
]);
$pmLogs = pmLogList();

$pmLogAttachments = [];
if (!empty($pmLogs)) {
    $plIds = array_map(fn($p) => (int)$p['id'], $pmLogs);
    $ph2 = implode(',', array_fill(0, count($plIds), '?'));
    $att2 = $pdo->prepare("SELECT id, entity_id, original_name FROM attachments WHERE entity_type = 'pm_log' AND entity_id IN ($ph2) ORDER BY id DESC");
    $att2->execute($plIds);
    foreach ($att2->fetchAll(PDO::FETCH_ASSOC) as $ar2) {
        $pmLogAttachments[(int)$ar2['entity_id']][] = $ar2;
    }
}

// รายการครุภัณฑ์ทั้งหมด + จุดติดตั้งอาคาร + ผู้ขาย + ช่าง สำหรับ Combobox ใน Modal
$allActiveAssets = $pdo->query("
    SELECT a.id, a.asset_code, a.name, a.category, a.risk_level, a.location, d.name AS dept_name
    FROM assets a LEFT JOIN departments d ON d.id = a.department_id
    WHERE a.deleted_at IS NULL AND a.status != 'จำหน่าย'
    ORDER BY a.category = 'medical' DESC, a.asset_code ASC, a.name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$allFacilities = facilityLocationList(['active_only' => true]);
$vendors = $pdo->query("SELECT id, vendor_code, name FROM vendors WHERE is_active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$techUsers = $pdo->query("SELECT id, fullname FROM users WHERE status = 'active' ORDER BY fullname ASC")->fetchAll(PDO::FETCH_ASSOC);

$teamLabels = [
    'biomed'   => 'เครื่องมือแพทย์ (Biomed)',
    'it'       => 'คอมพิวเตอร์และเครือข่าย (IT)',
    'facility' => 'อาคารสถานที่และสาธารณูปโภค',
    'vehicle'  => 'ยานพาหนะและรถพยาบาล EMS',
];
$riskMeta = [
    'high'        => ['label' => 'ความเสี่ยงสูง (High)',   'tone' => 'fl-tone-bad'],
    'medium'      => ['label' => 'ความเสี่ยงกลาง (Med)',   'tone' => 'fl-tone-warn'],
    'low'         => ['label' => 'ความเสี่ยงต่ำ (Low)',    'tone' => 'fl-tone-ok'],
    'non_medical' => ['label' => 'ทั่วไป',                 'tone' => 'fl-tone-neutral'],
];

$flashSuccess = $_SESSION['success'] ?? '';
$flashError   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

include __DIR__ . '/../src/header.php';
?>

<style>
.pm-portal-pop {
    position: fixed; z-index: 99999; background: var(--surface);
    border: 1px solid var(--border-strong, var(--border)); border-radius: 12px;
    box-shadow: var(--shadow-hover, 0 16px 36px rgba(15,23,42,.2));
    overflow-y: auto; max-height: 240px;
}
.pm-portal-pop[hidden] { display: none !important; }
.pm-combo-opt { padding: 8px 12px; cursor: pointer; border-bottom: 1px solid var(--border); font-size: 12.5px; }
.pm-combo-opt:last-child { border-bottom: 0; }
.pm-combo-opt:hover, .pm-combo-opt.is-active { background: var(--t-brand); }
</style>

<div class="pm-th max-w-7xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม', 'href' => 'repair_list'],
        ['label' => 'ศูนย์สอบเทียบ HA และแผน PM'],
    ]); ?>

    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ศูนย์สอบเทียบเครื่องมือแพทย์ HA ISO 17025 (สท.) และแผน PM (บร.)</h2>
            <p class="text-sm fl-t-sub mt-0.5">แยกบันทึกใบรับรองสอบเทียบเครื่องมือแพทย์ (Calibration) ออกจากแผนบำรุงรักษาเชิงป้องกัน (PM) ทุกหมวดครุภัณฑ์และอาคาร</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" onclick="openCalModal(0)" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-compass-drafting text-xs"></i> บันทึกผลสอบเทียบ (สท.)
            </button>
            <button type="button" onclick="openPmPlanModal(null)" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-calendar-plus text-xs"></i> สร้างแผน PM ใหม่
            </button>
        </div>
    </div>

    <?php if ($flashSuccess !== '') echo renderFlash('ok', $flashSuccess); ?>
    <?php if ($flashError !== '') echo renderFlash('bad', $flashError); ?>

    <!-- KPI Strip -->
    <div class="fl-kpis">
        <a href="pm_schedule?tab=calibration" class="fl-kpi fl-tone-brand">
            <div class="fl-tile"><i class="fa-solid fa-award"></i></div>
            <div class="fl-kpi-body">
                <small>ความสอดคล้องสอบเทียบ HA</small>
                <b class="pm-num"><?php echo number_format((float)$hubMetrics['ha_calibration_compliance'], 1); ?>%</b>
                <em>เครื่องมือแพทย์ <?php echo number_format((int)$hubMetrics['tracked_medical_assets']); ?> รายการ</em>
            </div>
        </a>
        <a href="pm_schedule?tab=calibration&amp;due=overdue" class="fl-kpi <?php echo $hubMetrics['overdue_calibration_count'] > 0 ? 'fl-tone-bad' : 'fl-tone-ok'; ?>">
            <div class="fl-tile"><i class="fa-solid fa-compass-drafting"></i></div>
            <div class="fl-kpi-body">
                <small>สอบเทียบเกินกำหนด / ใกล้ครบ 30 วัน</small>
                <b class="pm-num"><?php echo number_format((int)$hubMetrics['overdue_calibration_count']); ?> / <?php echo number_format((int)$hubMetrics['due_30d_calibration_count']); ?></b>
                <em>ไม่ผ่านเกณฑ์สะสม <?php echo number_format((int)$hubMetrics['failed_calibration_count']); ?> ครั้ง</em>
            </div>
        </a>
        <a href="pm_schedule?tab=pm" class="fl-kpi fl-tone-info">
            <div class="fl-tile"><i class="fa-solid fa-calendar-check"></i></div>
            <div class="fl-kpi-body">
                <small>แผน PM ที่เปิดใช้งาน</small>
                <b class="pm-num"><?php echo number_format((int)$hubMetrics['active_pm_schedules']); ?></b>
                <em>ครอบคลุมทุกหมวดครุภัณฑ์และอาคาร</em>
            </div>
        </a>
        <a href="pm_schedule?tab=pm&amp;due=overdue" class="fl-kpi <?php echo $hubMetrics['overdue_pm_count'] > 0 ? 'fl-tone-warn' : 'fl-tone-ok'; ?>">
            <div class="fl-tile"><i class="fa-solid fa-screwdriver-wrench"></i></div>
            <div class="fl-kpi-body">
                <small>แผน PM เกินกำหนด / ใกล้ครบ 30 วัน</small>
                <b class="pm-num"><?php echo number_format((int)$hubMetrics['overdue_pm_count']); ?> / <?php echo number_format((int)$hubMetrics['due_30d_pm_count']); ?></b>
                <em>คลิกเพื่อกรองงานเร่งด่วน</em>
            </div>
        </a>
    </div>

    <!-- Main Dual Tabs -->
    <div class="fl-tabs" role="tablist">
        <a href="pm_schedule?tab=calibration" class="<?php echo $activeTab === 'calibration' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-compass-drafting text-xs"></i>
            <span>1. สอบเทียบเครื่องมือแพทย์ HA ISO 17025 (เอกสาร สท.)</span>
        </a>
        <a href="pm_schedule?tab=pm" class="<?php echo $activeTab === 'pm' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-calendar-check text-xs"></i>
            <span>2. แผนบำรุงรักษาเชิงป้องกัน PM ทุกหมวด &amp; อาคาร (เอกสาร บร.)</span>
        </a>
    </div>

    <!-- Filter Bar -->
    <div class="fl-box">
        <div class="fl-box-body">
            <form method="GET" class="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
                <input type="hidden" name="tab" value="<?php echo pmEsc($activeTab); ?>">
                <div class="<?php echo $activeTab === 'pm' ? '' : 'sm:col-span-2'; ?>">
                    <label for="pm_q" class="cc-label">ค้นหารหัส / ชื่อเครื่อง / ใบรับรอง</label>
                    <input type="search" id="pm_q" name="q" value="<?php echo pmEsc($searchQuery); ?>" placeholder="ค้นหารหัสครุภัณฑ์ ชื่อเครื่อง หรือเลขที่เอกสาร..." class="cc-input">
                </div>
                <?php if ($activeTab === 'pm'): ?>
                <div>
                    <label for="pm_team" class="cc-label">ทีมช่างผู้รับผิดชอบ</label>
                    <select id="pm_team" name="team" class="cc-select">
                        <option value="">ทุกทีม</option>
                        <?php foreach ($teamLabels as $tk => $tl): ?>
                        <option value="<?php echo pmEsc($tk); ?>" <?php echo $teamFilter === $tk ? 'selected' : ''; ?>><?php echo pmEsc($tl); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div>
                    <label for="pm_due" class="cc-label">สถานะกำหนดการ</label>
                    <select id="pm_due" name="due" class="cc-select">
                        <option value="">ทั้งหมด</option>
                        <option value="overdue" <?php echo $dueFilter === 'overdue' ? 'selected' : ''; ?>>เกินกำหนดดำเนินการ</option>
                        <option value="due_30d" <?php echo $dueFilter === 'due_30d' ? 'selected' : ''; ?>>ครบกำหนดภายใน 30 วัน</option>
                    </select>
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary flex-1"><i class="fa-solid fa-magnifying-glass text-xs"></i> กรอง</button>
                    <a href="pm_schedule?tab=<?php echo pmEsc($activeTab); ?>" class="cc-btn cc-btn-ghost"><i class="fa-solid fa-rotate-left text-xs"></i></a>
                </div>
            </form>
        </div>
    </div>

    <?php if ($activeTab === 'calibration'): ?>
    <!-- =================================================================
         TAB 1: สอบเทียบเครื่องมือแพทย์ HA ISO 17025 (สท.)
         ================================================================= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-stethoscope fl-t-brand"></i> ทะเบียนเครื่องมือแพทย์ที่ต้องควบคุมการสอบเทียบ (<?php echo number_format(count($medicalAssets)); ?> รายการ)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[920px]">
                <thead>
                    <tr>
                        <th>รหัส / ชื่อเครื่องมือแพทย์</th>
                        <th>ระดับความเสี่ยง</th>
                        <th>หน่วยงาน / ที่ตั้ง</th>
                        <th>สอบเทียบล่าสุด</th>
                        <th>ครบกำหนดถัดไป</th>
                        <th class="text-right">ดำเนินการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($medicalAssets)): ?>
                    <tr><td colspan="6"><div class="fl-empty"><i class="fa-solid fa-stethoscope"></i><b>ไม่พบรายการเครื่องมือแพทย์ตามเงื่อนไข</b></div></td></tr>
                    <?php else: foreach ($medicalAssets as $ma):
                        $rm = $riskMeta[$ma['risk_level'] ?? 'medium'] ?? $riskMeta['medium'];
                        $du = $ma['next_calibration'] !== null ? (int)$ma['days_until'] : null;
                        $dueBadge = $du === null
                            ? '<span class="fl-status fl-tone-neutral">ยังไม่กำหนดรอบ</span>'
                            : ($du < 0
                                ? '<span class="fl-status fl-tone-bad pm-num">เกินกำหนด ' . abs($du) . ' วัน</span>'
                                : ($du <= 30
                                    ? '<span class="fl-status fl-tone-warn pm-num">อีก ' . $du . ' วัน</span>'
                                    : '<span class="fl-status fl-tone-ok pm-num">อีก ' . $du . ' วัน</span>'));
                    ?>
                    <tr>
                        <td>
                            <p class="text-sm font-semibold fl-t-strong"><?php echo pmEsc($ma['name']); ?></p>
                            <p class="text-xs fl-t-sub font-mono"><?php echo pmEsc($ma['asset_code'] ?: ('ID #' . $ma['id'])); ?><?php echo !empty($ma['brand']) ? (' · ' . pmEsc($ma['brand'])) : ''; ?></p>
                        </td>
                        <td><span class="fl-status <?php echo $rm['tone']; ?>"><?php echo pmEsc($rm['label']); ?></span></td>
                        <td>
                            <p class="text-sm fl-t-strong"><?php echo pmEsc($ma['dept_name'] ?: '-'); ?></p>
                            <p class="text-xs fl-t-sub"><?php echo pmEsc($ma['location'] ?: '-'); ?></p>
                        </td>
                        <td class="pm-num text-xs"><?php echo $ma['calibration_date'] ? pmEsc(thaiDate($ma['calibration_date'], false)) : '-'; ?></td>
                        <td>
                            <?php if ($ma['next_calibration']): ?>
                            <div class="text-xs font-semibold fl-t-strong pm-num mb-1"><?php echo pmEsc(thaiDate($ma['next_calibration'], false)); ?></div>
                            <?php endif; ?>
                            <?php echo $dueBadge; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <button type="button" onclick="openCalModal(<?php echo (int)$ma['id']; ?>)" class="cc-btn cc-btn-primary cc-btn-sm">
                                    <i class="fa-solid fa-compass-drafting text-xs"></i> บันทึกผลสอบเทียบ
                                </button>
                                <a href="<?php echo pmEsc(publicUrl('pm/asset/detail?asset_id=' . (int)$ma['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="สมุดประวัติครุภัณฑ์">
                                    <i class="fa-solid fa-book-medical text-xs"></i>
                                </a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ประวัติใบสอบเทียบ สท. -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-certificate fl-t-brand"></i> ประวัติใบรับรองผลการสอบเทียบ (เอกสาร สท. · <?php echo number_format(count($calibrationHistory)); ?> รายการล่าสุด)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[960px]">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร / วันที่</th>
                        <th>เครื่องมือแพทย์</th>
                        <th>หน่วยงานผู้สอบเทียบ / เลขใบรับรอง</th>
                        <th>ค่าคลาดเคลื่อน &amp; ความปลอดภัยไฟฟ้า</th>
                        <th>ผลการสอบเทียบ</th>
                        <th>ใบรับรอง / ใบซ่อมต่อเนื่อง</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($calibrationHistory)): ?>
                    <tr><td colspan="6"><div class="fl-empty"><i class="fa-solid fa-file-shield"></i><b>ยังไม่มีประวัติบันทึกใบสอบเทียบ สท.</b></div></td></tr>
                    <?php else: foreach ($calibrationHistory as $ch):
                        $resTone = match ($ch['result']) {
                            'pass'                => 'fl-tone-ok',
                            'adjusted_pass'       => 'fl-tone-warn',
                            'fail_out_of_service' => 'fl-tone-bad',
                            default               => 'fl-tone-neutral',
                        };
                        $resLabel = match ($ch['result']) {
                            'pass'                => 'ผ่านเกณฑ์มาตรฐาน',
                            'adjusted_pass'       => 'ปรับตั้งค่าแล้วผ่าน',
                            'fail_out_of_service' => 'ไม่ผ่าน — งดใช้งาน/กักเครื่อง',
                            default               => $ch['result'],
                        };
                        $atts = $calAttachments[(int)$ch['id']] ?? [];
                    ?>
                    <tr>
                        <td class="whitespace-nowrap">
                            <p class="text-xs font-mono font-bold fl-t-strong"><?php echo pmEsc($ch['doc_no']); ?></p>
                            <p class="text-xs fl-t-sub"><?php echo pmEsc(thaiDate($ch['calibration_date'], false)); ?></p>
                            <p class="text-[11px] fl-t-sub">รอบถัดไป: <?php echo pmEsc(thaiDate($ch['next_calibration_date'], false)); ?></p>
                        </td>
                        <td>
                            <p class="text-sm font-semibold fl-t-strong"><?php echo pmEsc($ch['asset_name']); ?></p>
                            <p class="text-xs fl-t-sub font-mono"><?php echo pmEsc($ch['asset_code'] ?: '-'); ?> · <?php echo pmEsc($ch['department_name'] ?: '-'); ?></p>
                        </td>
                        <td>
                            <p class="text-xs font-semibold fl-t-strong"><?php echo pmEsc($ch['effective_agency_name'] ?: '-'); ?></p>
                            <p class="text-xs fl-t-sub font-mono">
                                Cert: <?php echo pmEsc($ch['certificate_no'] ?: '-'); ?>
                                <?php if (!empty($ch['sticker_code'])): ?> · Sticker: <?php echo pmEsc($ch['sticker_code']); ?><?php endif; ?>
                            </p>
                        </td>
                        <td class="text-xs">
                            <div><?php echo pmEsc($ch['tolerance_summary'] ?: 'ตามเกณฑ์มาตรฐาน'); ?></div>
                            <span class="fl-status <?php echo (int)$ch['electrical_safety_pass'] === 1 ? 'fl-tone-ok' : 'fl-tone-bad'; ?> text-[10px] mt-1">
                                <i class="fa-solid fa-bolt"></i> ไฟฟ้าปลอดภัย: <?php echo (int)$ch['electrical_safety_pass'] === 1 ? 'ผ่าน' : 'ไม่ผ่าน'; ?>
                            </span>
                        </td>
                        <td><span class="fl-status <?php echo $resTone; ?>"><?php echo pmEsc($resLabel); ?></span></td>
                        <td class="whitespace-nowrap">
                            <div class="flex flex-wrap gap-1.5">
                                <?php foreach ($atts as $at): ?>
                                <a href="pm/attachment?id=<?php echo (int)$at['id']; ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm" title="<?php echo pmEsc($at['original_name']); ?>">
                                    <i class="fa-solid fa-file-pdf text-xs"></i> ใบรับรอง
                                </a>
                                <?php endforeach; ?>
                                <?php if (!empty($ch['followup_repair_id'])): ?>
                                <a href="repair_list?q=<?php echo urlencode($ch['followup_repair_doc_no'] ?: (string)$ch['followup_repair_id']); ?>" class="fl-status fl-tone-bad text-xs hover:underline">
                                    <i class="fa-solid fa-screwdriver-wrench"></i> <?php echo pmEsc($ch['followup_repair_doc_no'] ?: ('ซ่อม #' . $ch['followup_repair_id'])); ?>
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php else: ?>
    <!-- =================================================================
         TAB 2: แผนบำรุงรักษาเชิงป้องกัน PM ทุกหมวดครุภัณฑ์ & อาคาร (บร.)
         ================================================================= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-calendar-check fl-t-brand"></i> แผนบำรุงรักษาเชิงป้องกัน (PM Schedules · <?php echo number_format(count($pmSchedules)); ?> แผน)</h3>
            <button type="button" onclick="openPmPlanModal(null)" class="cc-btn cc-btn-primary cc-btn-sm">
                <i class="fa-solid fa-plus text-xs"></i> เพิ่มแผน PM
            </button>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[940px]">
                <thead>
                    <tr>
                        <th>หัวข้อแผน PM / ความถี่</th>
                        <th>ครุภัณฑ์ หรือจุดติดตั้งอาคาร</th>
                        <th>ทีมผู้รับผิดชอบ</th>
                        <th>ทำล่าสุด</th>
                        <th>กำหนดครั้งถัดไป</th>
                        <th class="text-right">ปฏิบัติงาน / แก้ไข</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($pmSchedules)): ?>
                    <tr>
                        <td colspan="6">
                            <div class="fl-empty">
                                <i class="fa-solid fa-calendar-plus"></i>
                                <b>ยังไม่มีแผน PM ตามตัวกรองที่เลือก</b>
                                <button type="button" onclick="openPmPlanModal(null)" class="cc-btn cc-btn-primary cc-btn-sm mt-2">
                                    <i class="fa-solid fa-plus text-xs"></i> สร้างแผน PM แรก
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php else: foreach ($pmSchedules as $ps):
                        $du = (int)($ps['days_until_due'] ?? 0);
                        $dueTone = $du < 0 ? 'fl-tone-bad' : ($du <= 30 ? 'fl-tone-warn' : 'fl-tone-ok');
                        $dueTxt  = $du < 0 ? ('เกินกำหนด ' . abs($du) . ' วัน') : ($du === 0 ? 'ครบกำหนดวันนี้' : ('อีก ' . $du . ' วัน'));
                        $targetName = $ps['target_type'] === 'facility'
                            ? (($ps['facility_code'] ? $ps['facility_code'] . ' — ' : '') . ($ps['facility_room_name'] ?: '-'))
                            : (($ps['asset_code'] ? $ps['asset_code'] . ' — ' : '') . ($ps['asset_name'] ?: '-'));
                    ?>
                    <tr>
                        <td>
                            <p class="text-sm font-semibold fl-t-strong"><?php echo pmEsc($ps['title']); ?></p>
                            <p class="text-xs fl-t-sub">ทุก <?php echo (int)$ps['interval_months']; ?> เดือน <?php echo (int)$ps['is_active'] === 0 ? '· (หยุดแผนชั่วคราว)' : ''; ?></p>
                        </td>
                        <td>
                            <p class="text-sm fl-t-strong"><?php echo pmEsc($targetName); ?></p>
                            <p class="text-xs fl-t-sub"><?php echo pmEsc($ps['department_name'] ?: 'ส่วนกลาง'); ?></p>
                        </td>
                        <td>
                            <span class="fl-status fl-tone-info"><?php echo pmEsc($teamLabels[$ps['responsible_team']] ?? $ps['responsible_team']); ?></span>
                            <?php if (!empty($ps['assigned_user_name'])): ?>
                            <div class="text-[11px] fl-t-sub mt-0.5"><?php echo pmEsc($ps['assigned_user_name']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="pm-num text-xs"><?php echo $ps['last_done_date'] ? pmEsc(thaiDate($ps['last_done_date'], false)) : '-'; ?></td>
                        <td>
                            <div class="text-xs font-semibold fl-t-strong pm-num mb-1"><?php echo pmEsc(thaiDate($ps['next_due_date'], false)); ?></div>
                            <span class="fl-status <?php echo $dueTone; ?> pm-num"><?php echo pmEsc($dueTxt); ?></span>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <button type="button" class="cc-btn cc-btn-primary cc-btn-sm"
                                        onclick='openPmExecModal(<?php echo pmEsc(json_encode($ps, JSON_UNESCAPED_UNICODE)); ?>)'>
                                    <i class="fa-solid fa-clipboard-check text-xs"></i> บันทึกทำ PM
                                </button>
                                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm"
                                        onclick='openPmPlanModal(<?php echo pmEsc(json_encode($ps, JSON_UNESCAPED_UNICODE)); ?>)'>
                                    <i class="fa-solid fa-pen text-xs"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ประวัติใบงานทำ PM (บร.) -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-clock-rotate-left fl-t-brand"></i> ประวัติใบงานปฏิบัติงาน PM (เอกสาร บร. · <?php echo number_format(count($pmLogs)); ?> รายการล่าสุด)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[900px]">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร / วันที่ทำ</th>
                        <th>แผน PM / เป้าหมาย</th>
                        <th>ผู้ปฏิบัติงาน</th>
                        <th>ผลการตรวจเช็ค</th>
                        <th class="fl-num">ค่าใช้จ่าย</th>
                        <th>ไฟล์แนบ / ใบซ่อมต่อเนื่อง</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($pmLogs)): ?>
                    <tr><td colspan="6"><div class="fl-empty"><i class="fa-solid fa-clipboard-list"></i><b>ยังไม่มีประวัติใบงานทำ PM</b></div></td></tr>
                    <?php else: foreach ($pmLogs as $pl):
                        $pTone = match ($pl['result']) {
                            'pass'              => 'fl-tone-ok',
                            'conditional'       => 'fl-tone-warn',
                            'fail_needs_repair' => 'fl-tone-bad',
                            default             => 'fl-tone-neutral',
                        };
                        $pLabel = match ($pl['result']) {
                            'pass'              => 'ผ่านปกติ',
                            'conditional'       => 'ผ่านแบบเฝ้าระวัง',
                            'fail_needs_repair' => 'พบความผิดปกติ — ส่งซ่อมต่อ',
                            default             => $pl['result'],
                        };
                        $pAtts = $pmLogAttachments[(int)$pl['id']] ?? [];
                    ?>
                    <tr>
                        <td class="whitespace-nowrap">
                            <p class="text-xs font-mono font-bold fl-t-strong"><?php echo pmEsc($pl['doc_no']); ?></p>
                            <p class="text-xs fl-t-sub"><?php echo pmEsc(thaiDate($pl['performed_date'], false)); ?></p>
                        </td>
                        <td>
                            <p class="text-sm font-semibold fl-t-strong"><?php echo pmEsc($pl['schedule_title'] ?: 'บำรุงรักษาเชิงป้องกัน'); ?></p>
                            <p class="text-xs fl-t-sub"><?php echo pmEsc($pl['asset_name'] ?: ($pl['facility_room_name'] ?: '-')); ?></p>
                        </td>
                        <td class="text-xs"><?php echo pmEsc($pl['effective_performer'] ?: ($pl['vendor_name'] ?: '-')); ?></td>
                        <td>
                            <span class="fl-status <?php echo $pTone; ?>"><?php echo pmEsc($pLabel); ?></span>
                            <?php if (!empty($pl['note'])): ?>
                            <p class="text-xs fl-t-sub mt-0.5 truncate max-w-xs"><?php echo pmEsc($pl['note']); ?></p>
                            <?php endif; ?>
                        </td>
                        <td class="pm-num-r"><?php echo number_format((float)$pl['cost'], 2); ?></td>
                        <td class="whitespace-nowrap">
                            <div class="flex flex-wrap gap-1.5">
                                <?php foreach ($pAtts as $pa): ?>
                                <a href="pm/attachment?id=<?php echo (int)$pa['id']; ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm">
                                    <i class="fa-solid fa-paperclip text-xs"></i> ไฟล์แนบ
                                </a>
                                <?php endforeach; ?>
                                <?php if (!empty($pl['followup_repair_id'])): ?>
                                <a href="repair_list?q=<?php echo urlencode($pl['followup_repair_doc_no'] ?: (string)$pl['followup_repair_id']); ?>" class="fl-status fl-tone-bad text-xs hover:underline">
                                    <i class="fa-solid fa-screwdriver-wrench"></i> <?php echo pmEsc($pl['followup_repair_doc_no'] ?: ('ซ่อม #' . $pl['followup_repair_id'])); ?>
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
</div>

<!-- ============= Dialog 1: บันทึกผลสอบเทียบเครื่องมือแพทย์ HA (สท.) ============= -->
<dialog id="calRecordDialog" class="fl-modal">
    <div class="fl-modal-card" style="max-width: 42rem;">
        <div class="fl-modal-head">
            <h3 class="text-base font-bold fl-t-strong"><i class="fa-solid fa-compass-drafting fl-t-brand mr-1.5"></i>บันทึกผลสอบเทียบเครื่องมือแพทย์ (ออกเอกสาร สท.)</h3>
            <button type="button" onclick="document.getElementById('calRecordDialog').close()" class="fl-iconbtn" aria-label="ปิด"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form method="POST" enctype="multipart/form-data">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="record_calibration">
            <input type="hidden" name="return_tab" value="calibration">
            <div class="fl-modal-body space-y-4">
                <div>
                    <label for="calAssetCombo" class="cc-label">เครื่องมือแพทย์ / ครุภัณฑ์ที่สอบเทียบ <span style="color: var(--danger-soft-ink);">*</span></label>
                    <input type="hidden" name="asset_id" id="f_cal_asset_id" value="">
                    <input type="text" id="calAssetCombo" autocomplete="off" placeholder="พิมพ์ค้นหารหัสหรือชื่อเครื่องมือแพทย์..." class="cc-input">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="f_cal_date" class="cc-label">วันที่สอบเทียบ (พ.ศ.) <span style="color: var(--danger-soft-ink);">*</span></label>
                        <input type="date" name="calibration_date" id="f_cal_date" value="<?php echo date('Y-m-d'); ?>" required class="cc-input pm-num">
                    </div>
                    <div>
                        <label for="f_cal_next" class="cc-label">วันครบกำหนดครั้งถัดไป (พ.ศ.) <span style="color: var(--danger-soft-ink);">*</span></label>
                        <input type="date" name="next_calibration_date" id="f_cal_next" value="<?php echo date('Y-m-d', strtotime('+12 months')); ?>" required class="cc-input pm-num">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="f_cal_by_type" class="cc-label">ประเภทหน่วยงานผู้สอบเทียบ</label>
                        <select name="performed_by_type" id="f_cal_by_type" class="cc-select">
                            <option value="moph_me">ศูนย์วิศวกรรมการแพทย์ สบส. สธ.</option>
                            <option value="external_agency">บริษัทห้องปฏิบัติการ ISO/IEC 17025</option>
                            <option value="in_house">หน่วยเครื่องมือแพทย์ภายในโรงพยาบาล</option>
                        </select>
                    </div>
                    <div>
                        <label for="f_cal_agency" class="cc-label">ชื่อหน่วยงาน / บริษัทผู้สอบเทียบ</label>
                        <input type="text" name="agency_name" id="f_cal_agency" maxlength="200" placeholder="เช่น ศบส.9 นครราชสีมา" class="cc-input">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <label for="f_cal_cert_no" class="cc-label">เลขที่ใบรับรอง (Certificate No.)</label>
                        <input type="text" name="certificate_no" id="f_cal_cert_no" maxlength="100" placeholder="CAL-69-XXXX" class="cc-input font-mono">
                    </div>
                    <div>
                        <label for="f_cal_sticker" class="cc-label">รหัสสติกเกอร์ติดเครื่อง</label>
                        <input type="text" name="sticker_code" id="f_cal_sticker" maxlength="60" placeholder="เขียว/เหลือง/แดง" class="cc-input">
                    </div>
                    <div>
                        <label for="f_cal_cost" class="cc-label">ค่าบริการสอบเทียบ (บาท)</label>
                        <input type="number" step="0.01" min="0" name="cost" id="f_cal_cost" value="0" class="cc-input pm-num">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="f_cal_tol" class="cc-label">สรุปค่าความคลาดเคลื่อน (Max Error / Tolerance)</label>
                        <input type="text" name="tolerance_summary" id="f_cal_tol" maxlength="255" placeholder="เช่น +0.4% (เกณฑ์ยอมรับ +/- 2%)" class="cc-input">
                    </div>
                    <div>
                        <label for="f_cal_result" class="cc-label">ผลการสอบเทียบ <span style="color: var(--danger-soft-ink);">*</span></label>
                        <select name="result" id="f_cal_result" class="cc-select">
                            <option value="pass">ผ่านเกณฑ์มาตรฐาน (Pass)</option>
                            <option value="adjusted_pass">ปรับตั้งค่าแล้วผ่าน (Adjusted &amp; Pass)</option>
                            <option value="fail_out_of_service">ไม่ผ่านเกณฑ์ความปลอดภัย — ห้ามใช้กับผู้ป่วย</option>
                        </select>
                    </div>
                </div>

                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 p-3 rounded-xl fl-bg-sunken border fl-bd text-xs">
                    <label class="inline-flex items-center gap-2 font-semibold cursor-pointer">
                        <input type="checkbox" name="electrical_safety_pass" value="1" checked>
                        <span>ผ่านการทดสอบความปลอดภัยทางไฟฟ้า (Electrical Safety Analyzer)</span>
                    </label>
                    <label class="inline-flex items-center gap-2 font-semibold cursor-pointer" style="color: var(--danger-soft-ink);">
                        <input type="checkbox" name="auto_create_repair" value="1" checked>
                        <span>เปิดใบแจ้งซ่อมด่วนมากอัตโนมัติหากผลไม่ผ่าน</span>
                    </label>
                </div>

                <div>
                    <label for="f_cal_file" class="cc-label"><i class="fa-solid fa-file-pdf fl-t-brand mr-1"></i>แนบไฟล์ใบรับรองสอบเทียบ PDF หรือรูปสติกเกอร์</label>
                    <input type="file" name="cert_file" id="f_cal_file" accept="application/pdf,image/jpeg,image/png,image/webp" class="cc-input" style="padding-top:6px;">
                </div>
            </div>
            <div class="fl-modal-foot">
                <button type="button" onclick="document.getElementById('calRecordDialog').close()" class="cc-btn cc-btn-ghost">ยกเลิก</button>
                <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-floppy-disk text-xs"></i> บันทึกใบสอบเทียบ (สท.)</button>
            </div>
        </form>
    </div>
</dialog>

<!-- ============= Dialog 2: สร้าง/แก้ไขแผน PM ============= -->
<dialog id="pmPlanDialog" class="fl-modal">
    <div class="fl-modal-card" style="max-width: 40rem;">
        <div class="fl-modal-head">
            <h3 id="pmPlanTitle" class="text-base font-bold fl-t-strong">สร้างแผนบำรุงรักษาเชิงป้องกัน (PM)</h3>
            <button type="button" onclick="document.getElementById('pmPlanDialog').close()" class="fl-iconbtn" aria-label="ปิด"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form method="POST">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="save_pm_schedule">
            <input type="hidden" name="return_tab" value="pm">
            <input type="hidden" name="schedule_id" id="f_pm_sched_id" value="">
            <div class="fl-modal-body space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="f_pm_target_type" class="cc-label">เป้าหมายการทำ PM</label>
                        <select name="target_type" id="f_pm_target_type" class="cc-select">
                            <option value="asset">ครุภัณฑ์ (ทุกหมวด)</option>
                            <option value="facility">จุดติดตั้งอาคาร / ระบบสาธารณูปโภค</option>
                        </select>
                    </div>
                    <div>
                        <label for="f_pm_team" class="cc-label">ทีมช่างผู้รับผิดชอบ</label>
                        <select name="responsible_team" id="f_pm_team" class="cc-select">
                            <?php foreach ($teamLabels as $tk => $tl): ?>
                            <option value="<?php echo pmEsc($tk); ?>"><?php echo pmEsc($tl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div id="pmPlanAssetWrap">
                    <label for="pmPlanAssetCombo" class="cc-label">เลือกครุภัณฑ์ <span style="color: var(--danger-soft-ink);">*</span></label>
                    <input type="hidden" name="asset_id" id="f_pm_asset_id" value="">
                    <input type="text" id="pmPlanAssetCombo" autocomplete="off" placeholder="พิมพ์รหัสหรือชื่อครุภัณฑ์..." class="cc-input">
                </div>

                <div id="pmPlanFacilityWrap" class="hidden">
                    <label for="f_pm_fac_id" class="cc-label">เลือกจุดติดตั้งอาคาร <span style="color: var(--danger-soft-ink);">*</span></label>
                    <select name="facility_location_id" id="f_pm_fac_id" class="cc-select">
                        <option value="">-- เลือกจุดติดตั้งอาคาร --</option>
                        <?php foreach ($allFacilities as $fl): ?>
                        <option value="<?php echo (int)$fl['id']; ?>"><?php echo pmEsc($fl['code'] . ' — ' . $fl['room_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label for="f_pm_title" class="cc-label">ชื่อแผนงาน PM <span style="color: var(--danger-soft-ink);">*</span></label>
                    <input type="text" name="title" id="f_pm_title" required maxlength="200" placeholder="เช่น ล้างแอร์ใหญ่ห้องผ่าตัด / ตรวจเช็คแบตเตอรี่ UPS ประจำครึ่งปี" class="cc-input">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <label for="f_pm_interval" class="cc-label">ความถี่ (ทุกกี่เดือน)</label>
                        <input type="number" name="interval_months" id="f_pm_interval" min="1" max="60" value="6" required class="cc-input pm-num">
                    </div>
                    <div>
                        <label for="f_pm_next_due" class="cc-label">กำหนดทำครั้งถัดไป (พ.ศ.) <span style="color: var(--danger-soft-ink);">*</span></label>
                        <input type="date" name="next_due_date" id="f_pm_next_due" value="<?php echo date('Y-m-d', strtotime('+1 month')); ?>" required class="cc-input pm-num">
                    </div>
                    <div>
                        <label for="f_pm_assignee" class="cc-label">ผู้รับผิดชอบหลัก</label>
                        <select name="assigned_user_id" id="f_pm_assignee" class="cc-select">
                            <option value="">-- ไม่ระบุ --</option>
                            <?php foreach ($techUsers as $tu): ?>
                            <option value="<?php echo (int)$tu['id']; ?>"><?php echo pmEsc($tu['fullname']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div>
                    <label for="f_pm_checklist" class="cc-label">รายการเช็กลิสต์ตรวจเช็ค (พิมพ์บรรทัดละ 1 หัวข้อ)</label>
                    <textarea name="checklist_text" id="f_pm_checklist" rows="3" placeholder="ตรวจสภาพสายไฟและขั้วต่อ&#10;ทดสอบการทำงานของแบตเตอรี่สำรอง&#10;ทำความสะอาดแผ่นกรองและตัวเครื่อง" class="cc-textarea"></textarea>
                </div>

                <label class="inline-flex items-center gap-2 text-xs font-semibold cursor-pointer">
                    <input type="checkbox" name="is_active" id="f_pm_active" value="1" checked>
                    <span>เปิดใช้งานแผน PM นี้</span>
                </label>
            </div>
            <div class="fl-modal-foot">
                <button type="button" onclick="document.getElementById('pmPlanDialog').close()" class="cc-btn cc-btn-ghost">ยกเลิก</button>
                <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-floppy-disk text-xs"></i> บันทึกแผน PM</button>
            </div>
        </form>
    </div>
</dialog>

<!-- ============= Dialog 3: บันทึกผลปฏิบัติงาน PM (ออกเอกสาร บร.) ============= -->
<dialog id="pmExecDialog" class="fl-modal">
    <div class="fl-modal-card" style="max-width: 40rem;">
        <div class="fl-modal-head">
            <div>
                <h3 id="pmExecTitle" class="text-base font-bold fl-t-strong">บันทึกปฏิบัติงาน PM (ออกเอกสาร บร.)</h3>
                <p id="pmExecSub" class="text-xs fl-t-sub mt-0.5"></p>
            </div>
            <button type="button" onclick="document.getElementById('pmExecDialog').close()" class="fl-iconbtn" aria-label="ปิด"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form method="POST" id="pmExecForm" enctype="multipart/form-data">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="execute_pm">
            <input type="hidden" name="return_tab" value="pm">
            <input type="hidden" name="schedule_id" id="f_exec_sched_id" value="">
            <input type="hidden" name="asset_id" id="f_exec_asset_id" value="">
            <input type="hidden" name="facility_location_id" id="f_exec_fac_id" value="">
            <input type="hidden" name="checklist_result_text" id="f_exec_checklist_out" value="">

            <div class="fl-modal-body space-y-4">
                <div id="pmExecChecklistWrap" class="p-3.5 rounded-xl fl-bg-sunken border fl-bd space-y-2">
                    <p class="text-xs font-bold fl-t-strong"><i class="fa-solid fa-list-check fl-t-brand mr-1"></i>เช็กลิสต์รายการตรวจสอบ</p>
                    <div id="pmExecChecklistItems" class="space-y-1.5 text-xs"></div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <label for="f_exec_date" class="cc-label">วันที่ปฏิบัติงาน (พ.ศ.) <span style="color: var(--danger-soft-ink);">*</span></label>
                        <input type="date" name="performed_date" id="f_exec_date" value="<?php echo date('Y-m-d'); ?>" required class="cc-input pm-num">
                    </div>
                    <div>
                        <label for="f_exec_next" class="cc-label">รอบถัดไป (เว้นว่างให้บวกอัตโนมัติ)</label>
                        <input type="date" name="next_due_date" id="f_exec_next" value="" class="cc-input pm-num">
                    </div>
                    <div>
                        <label for="f_exec_cost" class="cc-label">ค่าใช้จ่าย PM (บาท)</label>
                        <input type="number" step="0.01" min="0" name="cost" id="f_exec_cost" value="0" class="cc-input pm-num">
                    </div>
                </div>

                <div>
                    <label for="f_exec_result" class="cc-label">สรุปผลการตรวจเช็ค PM <span style="color: var(--danger-soft-ink);">*</span></label>
                    <select name="result" id="f_exec_result" class="cc-select">
                        <option value="pass">ผ่านปกติ พร้อมใช้งาน</option>
                        <option value="conditional">ผ่านแบบมีข้อสังเกต (เฝ้าระวังรอบหน้า)</option>
                        <option value="fail_needs_repair">พบความผิดปกติชำรุด — ต้องเปิดใบแจ้งซ่อมต่อเนื่อง</option>
                    </select>
                </div>

                <label class="inline-flex items-center gap-2 text-xs font-semibold cursor-pointer" style="color: var(--danger-soft-ink);">
                    <input type="checkbox" name="auto_create_repair" value="1" checked>
                    <span>เมื่อเลือก "พบความผิดปกติ" ให้ระบบเปิดใบแจ้งซ่อมด่วนต่อเนื่อง (เอกสาร ซบ.) ให้อัตโนมัติทันที</span>
                </label>

                <div>
                    <label for="f_exec_note" class="cc-label">บันทึกผลการตรวจ / ข้อสังเกต</label>
                    <textarea name="note" id="f_exec_note" rows="2" maxlength="500" placeholder="ระบุค่าที่วัดได้ หรืออาการผิดปกติที่พบ..." class="cc-textarea"></textarea>
                </div>

                <div>
                    <label for="f_exec_file" class="cc-label">แนบรูปถ่ายการทำ PM / ใบเช็คชีต PDF (ถ้ามี)</label>
                    <input type="file" name="pm_file" id="f_exec_file" accept="application/pdf,image/jpeg,image/png,image/webp" class="cc-input" style="padding-top:6px;">
                </div>
            </div>
            <div class="fl-modal-foot">
                <button type="button" onclick="document.getElementById('pmExecDialog').close()" class="cc-btn cc-btn-ghost">ยกเลิก</button>
                <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-check text-xs"></i> บันทึกใบงาน PM (บร.)</button>
            </div>
        </form>
    </div>
</dialog>

<div id="pmAssetPop" class="pm-portal-pop pm-th" hidden></div>

<script>
var PM_ASSETS  = <?php echo json_encode($allActiveAssets, JSON_UNESCAPED_UNICODE); ?>;
var PM_PRE_AID = <?php echo (int)$preAssetId; ?>;

function pmEscHtml(s) {
    return String(s == null ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// ===== Dialog-Aware Portaled Asset Combobox =====
var pmPop = document.getElementById('pmAssetPop');
var pmActiveInp = null;
var pmActiveHidden = null;
var pmMedOnly = false;

function pmOpenAssetCombo(inp, hiddenEl, medicalPrefer) {
    pmActiveInp = inp;
    pmActiveHidden = hiddenEl;
    pmMedOnly = !!medicalPrefer;
    pmRenderAssetPop(inp.value);
}

function pmRenderAssetPop(q) {
    if (!pmActiveInp) return;
    var kw = String(q || '').trim().toLowerCase();
    var list = PM_ASSETS.filter(function(a) {
        if (!kw) return pmMedOnly ? a.category === 'medical' : true;
        return ((a.asset_code || '') + ' ' + a.name + ' ' + (a.dept_name || '') + ' ' + (a.location || '')).toLowerCase().indexOf(kw) !== -1;
    }).slice(0, 35);

    if (!list.length) {
        pmPop.innerHTML = '<div class="p-3 text-xs fl-t-sub text-center">ไม่พบครุภัณฑ์ที่ตรงกับคำค้น</div>';
    } else {
        pmPop.innerHTML = list.map(function(a, i) {
            return '<div class="pm-combo-opt' + (i === 0 ? ' is-active' : '') + '" data-aid="' + a.id + '">'
                + '<div class="font-semibold fl-t-strong">' + pmEscHtml(a.name) + '</div>'
                + '<div class="text-[11px] fl-t-sub"><span class="font-mono">' + pmEscHtml(a.asset_code || ('#' + a.id)) + '</span> · ' + pmEscHtml(a.dept_name || '-') + '</div>'
                + '</div>';
        }).join('');
    }

    var host = pmActiveInp.closest('dialog[open]') || document.body;
    if (pmPop.parentNode !== host) host.appendChild(pmPop);
    pmPop.hidden = false;
    var r = pmActiveInp.getBoundingClientRect();
    var vh = window.innerHeight || document.documentElement.clientHeight;
    pmPop.style.width = Math.max(r.width, 280) + 'px';
    pmPop.style.left  = Math.max(8, r.left) + 'px';
    if (vh - r.bottom < 180 && r.top > 200) {
        pmPop.style.top = Math.max(8, r.top - pmPop.offsetHeight - 4) + 'px';
    } else {
        pmPop.style.top = (r.bottom + 4) + 'px';
    }
}

function pmPickAsset(aid) {
    var a = PM_ASSETS.find(function(x) { return parseInt(x.id, 10) === parseInt(aid, 10); });
    if (!a || !pmActiveInp || !pmActiveHidden) return;
    pmActiveHidden.value = a.id;
    pmActiveInp.value = (a.asset_code ? (a.asset_code + ' — ') : '') + a.name;
    pmPop.hidden = true;
}

function bindAssetCombo(inpId, hidId, medPrefer) {
    var inp = document.getElementById(inpId);
    var hid = document.getElementById(hidId);
    inp.addEventListener('focus', function() { pmOpenAssetCombo(inp, hid, medPrefer); });
    inp.addEventListener('input', function() {
        hid.value = '';
        pmOpenAssetCombo(inp, hid, medPrefer);
    });
    inp.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && !pmPop.hidden) { e.preventDefault(); e.stopPropagation(); pmPop.hidden = true; return; }
        if (pmPop.hidden) return;
        var opts = Array.from(pmPop.querySelectorAll('.pm-combo-opt'));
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
            var pick = idx >= 0 ? opts[idx] : opts[0];
            if (pick) pmPickAsset(pick.getAttribute('data-aid'));
        }
    });
}

bindAssetCombo('calAssetCombo', 'f_cal_asset_id', true);
bindAssetCombo('pmPlanAssetCombo', 'f_pm_asset_id', false);

pmPop.addEventListener('mousedown', function(e) {
    var opt = e.target.closest('.pm-combo-opt');
    if (!opt) return;
    e.preventDefault();
    pmPickAsset(opt.getAttribute('data-aid'));
});
document.addEventListener('mousedown', function(e) {
    if (!pmPop.hidden && !pmPop.contains(e.target) && e.target !== pmActiveInp) pmPop.hidden = true;
});

function openCalModal(assetId) {
    var dlg = document.getElementById('calRecordDialog');
    var hid = document.getElementById('f_cal_asset_id');
    var inp = document.getElementById('calAssetCombo');
    hid.value = '';
    inp.value = '';
    if (assetId > 0) {
        var a = PM_ASSETS.find(function(x) { return parseInt(x.id, 10) === parseInt(assetId, 10); });
        if (a) {
            hid.value = a.id;
            inp.value = (a.asset_code ? (a.asset_code + ' — ') : '') + a.name;
        }
    }
    dlg.showModal();
}

document.getElementById('f_pm_target_type').addEventListener('change', function() {
    var isFac = this.value === 'facility';
    document.getElementById('pmPlanAssetWrap').classList.toggle('hidden', isFac);
    document.getElementById('pmPlanFacilityWrap').classList.toggle('hidden', !isFac);
});

function openPmPlanModal(ps) {
    var dlg = document.getElementById('pmPlanDialog');
    document.getElementById('pmPlanTitle').textContent = ps ? 'แก้ไขแผนบำรุงรักษาเชิงป้องกัน' : 'สร้างแผนบำรุงรักษาเชิงป้องกันใหม่';
    document.getElementById('f_pm_sched_id').value = ps ? ps.id : '';
    document.getElementById('f_pm_target_type').value = ps ? ps.target_type : 'asset';
    document.getElementById('f_pm_target_type').dispatchEvent(new Event('change'));
    document.getElementById('f_pm_team').value = ps ? ps.responsible_team : 'biomed';
    document.getElementById('f_pm_title').value = ps ? (ps.title || '') : '';
    document.getElementById('f_pm_interval').value = ps ? ps.interval_months : '6';
    document.getElementById('f_pm_next_due').value = ps ? ps.next_due_date : <?php echo json_encode(date('Y-m-d', strtotime('+1 month'))); ?>;
    document.getElementById('f_pm_assignee').value = ps && ps.assigned_user_id ? String(ps.assigned_user_id) : '';
    document.getElementById('f_pm_checklist').value = ps ? (ps.checklist_text || '') : '';
    document.getElementById('f_pm_active').checked = !ps || parseInt(ps.is_active, 10) === 1;

    document.getElementById('f_pm_asset_id').value = ps && ps.asset_id ? ps.asset_id : '';
    document.getElementById('pmPlanAssetCombo').value = ps && ps.asset_name ? ((ps.asset_code ? ps.asset_code + ' — ' : '') + ps.asset_name) : '';
    document.getElementById('f_pm_fac_id').value = ps && ps.facility_location_id ? String(ps.facility_location_id) : '';
    dlg.showModal();
}

function openPmExecModal(ps) {
    var dlg = document.getElementById('pmExecDialog');
    document.getElementById('pmExecTitle').textContent = 'บันทึกปฏิบัติงาน PM: ' + (ps.title || '');
    document.getElementById('pmExecSub').textContent = (ps.asset_name || ps.facility_room_name || '') + ' · รอบทุก ' + ps.interval_months + ' เดือน';
    document.getElementById('f_exec_sched_id').value = ps.id;
    document.getElementById('f_exec_asset_id').value = ps.asset_id || '';
    document.getElementById('f_exec_fac_id').value = ps.facility_location_id || '';
    document.getElementById('f_exec_next').value = '';
    document.getElementById('f_exec_note').value = '';
    document.getElementById('f_exec_result').value = 'pass';

    var rawLines = String(ps.checklist_text || '').split(/\r?\n/).map(function(l) { return l.trim(); }).filter(Boolean);
    if (!rawLines.length) {
        rawLines = ['ตรวจสอบสภาพภายนอกและความสะอาด', 'ทดสอบการทำงานตามมาตรฐานผู้ผลิต', 'ตรวจสอบสายไฟและจุดเชื่อมต่อ'];
    }
    document.getElementById('pmExecChecklistItems').innerHTML = rawLines.map(function(line, idx) {
        return '<label class="flex items-center gap-2 cursor-pointer">'
            + '<input type="checkbox" class="pm-exec-cb" data-line="' + pmEscHtml(line) + '" checked>'
            + '<span>' + (idx + 1) + '. ' + pmEscHtml(line) + '</span>'
            + '</label>';
    }).join('');

    dlg.showModal();
}

document.getElementById('pmExecForm').addEventListener('submit', function() {
    var summary = Array.from(document.querySelectorAll('.pm-exec-cb')).map(function(cb) {
        return (cb.checked ? '[PASS] ' : '[FAIL] ') + cb.getAttribute('data-line');
    }).join('\n');
    document.getElementById('f_exec_checklist_out').value = summary;
});

if (PM_PRE_AID > 0) {
    document.addEventListener('DOMContentLoaded', function() { openCalModal(PM_PRE_AID); });
}
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
