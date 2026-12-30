<?php
// =============================================================================
// public/scan.php — ตัวค้นหาและถอดรหัสสากลสำหรับครุภัณฑ์และจุดติดตั้งอาคาร QR (Universal Resolver)
// รองรับ: ?asset_id=, ?code=, ?loc=, ?loc_token= หรือสตริง URL ของระบบ KNHRE ทุกหน้า
// กฎเหล็ก: 0 Unicode Emojis — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Semantic Tokens
// =============================================================================
$pageTitle = 'ค้นหาครุภัณฑ์และจุดติดตั้ง QR';
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn()) {
    header('Location: login');
    exit;
}

require_once __DIR__ . '/../src/modules/repairs/repairs.php';
require_once __DIR__ . '/../src/modules/repairs/locations.php';
require_once __DIR__ . '/../src/modules/assets/service_contracts.php';

function scanEsc(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$canRepMgr    = canManageRepairs();
$canAssetView = can('asset.asset.view');
$deptId       = (int)($_SESSION['department_id'] ?? 0);
if (!$deptId && !$canRepMgr) {
    $ds = $pdo->prepare('SELECT department_id FROM users WHERE id = ? LIMIT 1');
    $ds->execute([(int)$_SESSION['user_id']]);
    $deptId = (int)$ds->fetchColumn();
    if ($deptId) {
        $_SESSION['department_id'] = $deptId;
    }
}

$rawInput = trim((string)($_GET['code'] ?? $_GET['q'] ?? ''));
$directAssetId = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : 0;
$directLoc     = trim((string)($_GET['loc_token'] ?? $_GET['loc'] ?? ''));

// หากผู้ใช้สแกน/วาง URL ของระบบเข้ามาเต็ม ๆ ให้สกัด parameter ออกอัตโนมัติ
if ($rawInput !== '' && preg_match('/^https?:\/\//i', $rawInput)) {
    $qPart = (string)(parse_url($rawInput, PHP_URL_QUERY) ?? '');
    parse_str($qPart, $qArr);
    if (!empty($qArr['asset_id'])) {
        $directAssetId = (int)$qArr['asset_id'];
    } elseif (!empty($qArr['loc_token'])) {
        $directLoc = trim((string)$qArr['loc_token']);
    } elseif (!empty($qArr['loc'])) {
        $directLoc = trim((string)$qArr['loc']);
    } elseif (!empty($qArr['code'])) {
        $rawInput = trim((string)$qArr['code']);
    }
}

$resolvedAsset          = null;
$resolvedCoverage       = null;
$resolvedDupRep         = null;
$resolvedFacility       = null;
$notFound               = false;
$deptMismatchWarn       = false;
$maskSensitiveAssetMeta = false;

if ($directLoc !== '') {
    $resolvedFacility = facilityLocationGetByCodeOrToken($directLoc);
    if ($resolvedFacility === null) {
        $notFound = true;
    }
} elseif ($directAssetId > 0 || $rawInput !== '') {
    // 1) ลองค้นหาในจุดติดตั้งอาคารสถานที่ (FAC-* หรือ LOC-*) ก่อนหากไม่ได้ระบุ asset_id
    if ($directAssetId <= 0) {
        $resolvedFacility = facilityLocationGetByCodeOrToken($rawInput);
    }

    // 2) หากไม่ใช่จุดติดตั้งอาคาร ให้ค้นหาครุภัณฑ์ตาม id / asset_code / serial_number
    if ($resolvedFacility === null) {
        if ($directAssetId > 0) {
            $stmt = $pdo->prepare("
                SELECT a.*, d.name AS department_name,
                       ms.calibration_date, ms.next_calibration,
                       DATEDIFF(ms.next_calibration, CURDATE()) AS cal_days_left
                FROM assets a
                LEFT JOIN departments d ON d.id = a.department_id
                LEFT JOIN medical_specs ms ON ms.asset_id = a.id
                WHERE a.id = ? AND a.deleted_at IS NULL
                LIMIT 1
            ");
            $stmt->execute([$directAssetId]);
        } else {
            $stmt = $pdo->prepare("
                SELECT a.*, d.name AS department_name,
                       ms.calibration_date, ms.next_calibration,
                       DATEDIFF(ms.next_calibration, CURDATE()) AS cal_days_left
                FROM assets a
                LEFT JOIN departments d ON d.id = a.department_id
                LEFT JOIN medical_specs ms ON ms.asset_id = a.id
                WHERE (a.asset_code = ? OR a.serial_number = ?) AND a.deleted_at IS NULL
                ORDER BY a.id ASC
                LIMIT 1
            ");
            $stmt->execute([$rawInput, $rawInput]);
        }
        $found = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($found) {
            $resolvedAsset = $found;
            if (!$canRepMgr && $deptId > 0 && !empty($found['department_id']) && (int)$found['department_id'] !== $deptId) {
                $deptMismatchWarn = true;
            }
            // ผู้ใช้ที่ไม่มีทั้ง asset.asset.view และ repair.repair.manage และสแกนครุภัณฑ์นอกหน่วยงานตน
            // ให้ซ่อนข้อมูลเชิงลึก (ราคา, สัญญา MA/ประกัน, สอบเทียบ, รายละเอียดใบแจ้งซ่อมค้าง)
            $maskSensitiveAssetMeta = !$canRepMgr && !$canAssetView && (
                $deptId <= 0 || empty($found['department_id']) || (int)$found['department_id'] !== $deptId
            );
            if ($maskSensitiveAssetMeta) {
                unset($resolvedAsset['price'], $resolvedAsset['calibration_date'], $resolvedAsset['next_calibration'], $resolvedAsset['cal_days_left']);
            } else {
                $resolvedCoverage = checkAssetWarrantyAndMaCoverage((int)$found['id']);
                $resolvedDupRep   = findActiveDuplicateRepair((int)$found['id']);
            }
            // หากระบุ ?go=repair และครุภัณฑ์พร้อมแจ้งซ่อมทันที
            if (($_GET['go'] ?? '') === 'repair' && $found['status'] !== 'จำหน่าย' && !$deptMismatchWarn) {
                header('Location: repair?asset_id=' . (int)$found['id']);
                exit;
            }
        } else {
            $notFound = true;
        }
    } elseif (($_GET['go'] ?? '') === 'repair') {
        header('Location: repair?loc_token=' . rawurlencode($resolvedFacility['qr_token'] ?: $resolvedFacility['code']));
        exit;
    }
}

$suggestions = [];
if ($canRepMgr) {
    $stmt = $pdo->query("
        SELECT id, asset_code, name, location
        FROM assets
        WHERE asset_code IS NOT NULL AND asset_code != '' AND status != 'จำหน่าย' AND deleted_at IS NULL
        ORDER BY updated_at DESC LIMIT 6
    ");
    $suggestions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($deptId > 0) {
    $stmt = $pdo->prepare("
        SELECT id, asset_code, name, location
        FROM assets
        WHERE department_id = ? AND asset_code IS NOT NULL AND asset_code != '' AND status != 'จำหน่าย' AND deleted_at IS NULL
        ORDER BY updated_at DESC LIMIT 6
    ");
    $stmt->execute([$deptId]);
    $suggestions = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$facilitySuggestions = facilityLocationList(['active_only' => true]);
$facilitySuggestions = array_slice($facilitySuggestions, 0, 6);

include __DIR__ . '/../src/header.php';
?>

<style>
.scan-tile-sm { width: 36px; height: 36px; font-size: 13px; border-radius: 10px; }
.scan-row-link { transition: background-color 0.15s ease; }
.scan-row-link:hover { background-color: var(--sunken); }
</style>

<div class="pm-th max-w-3xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'ค้นหาครุภัณฑ์และจุดติดตั้ง QR'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong flex items-center gap-2">
                <i class="fa-solid fa-magnifying-glass fl-t-brand text-base"></i>
                ค้นหาครุภัณฑ์ หรือจุดติดตั้งอาคาร QR
            </h2>
            <p class="text-sm fl-t-sub mt-0.5">พิมพ์เลขครุภัณฑ์ / Serial / รหัสจุดอาคาร (เช่น FAC-ER-01) เพื่อตรวจประกัน สอบเทียบ และแจ้งซ่อมทันที</p>
        </div>
        <div class="fl-segmented self-start sm:self-auto" role="tablist" aria-label="วิธีค้นหา">
            <a href="scan" class="fl-on" aria-current="page">
                <i class="fa-solid fa-barcode text-xs"></i> พิมพ์/ยิงรหัส
            </a>
            <a href="scan_qr">
                <i class="fa-solid fa-qrcode text-xs"></i> สแกนกล้อง QR
            </a>
        </div>
    </div>

    <!-- Search Box -->
    <div class="fl-box">
        <div class="fl-box-body">
            <form method="GET" class="space-y-4">
                <div class="fl-field">
                    <label for="scan_code" class="cc-label">
                        เลขครุภัณฑ์ / Serial Number / รหัสจุดติดตั้งอาคาร <span style="color: var(--danger-soft-ink);">*</span>
                    </label>
                    <div class="relative">
                        <i class="fa-solid fa-barcode absolute left-3.5 top-1/2 -translate-y-1/2 fl-t-sub pointer-events-none" aria-hidden="true"></i>
                        <input type="text" id="scan_code" name="code" autofocus required
                               value="<?php echo scanEsc($rawInput ?: $directLoc); ?>"
                               placeholder="เช่น MED-69-0001, FAC-ER-01 หรือยิงเครื่องสแกนบาร์โค้ด..."
                               autocomplete="off"
                               class="cc-input font-mono" style="padding-left: 2.5rem; height: 44px;">
                    </div>
                </div>

                <?php if ($notFound): ?>
                    <?php echo renderFlash('bad', 'ไม่พบครุภัณฑ์หรือจุดติดตั้งอาคารรหัส "' . ($rawInput ?: $directLoc ?: ('#' . $directAssetId)) . '" ในระบบ'); ?>
                <?php endif; ?>

                <div class="flex flex-wrap gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary flex-1">
                        <i class="fa-solid fa-magnifying-glass text-xs"></i>
                        ตรวจสอบสถานะและเลือกคำสั่ง
                    </button>
                    <a href="repair" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-screwdriver-wrench text-xs"></i>
                        เปิดฟอร์มแจ้งซ่อมโดยตรง
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- Resolved Asset Card -->
    <?php if ($resolvedAsset !== null):
        $st = (string)$resolvedAsset['status'];
        $stTone = match ($st) {
            'ใช้งานได้' => 'fl-tone-ok',
            'ส่งซ่อม'   => 'fl-tone-warn',
            'ชำรุด'     => 'fl-tone-bad',
            default     => 'fl-tone-neutral',
        };
    ?>
    <section class="fl-box">
        <div class="fl-box-head">
            <div class="flex items-center gap-3 min-w-0">
                <div class="fl-tile fl-tone-brand scan-tile-sm flex-shrink-0">
                    <i class="fa-solid fa-stethoscope"></i>
                </div>
                <div class="min-w-0">
                    <h3 class="truncate"><?php echo scanEsc($resolvedAsset['name']); ?></h3>
                    <p class="text-xs fl-t-sub font-mono"><?php echo scanEsc($resolvedAsset['asset_code'] ?: ('ID #' . (int)$resolvedAsset['id'])); ?></p>
                </div>
            </div>
            <span class="fl-status <?php echo $stTone; ?>"><?php echo scanEsc($st); ?></span>
        </div>
        <div class="fl-box-body space-y-4">
            <dl class="fl-details">
                <div>
                    <dt>หน่วยงานผู้ดูแล</dt>
                    <dd><?php echo scanEsc($resolvedAsset['department_name'] ?: '-'); ?></dd>
                </div>
                <?php if (!$maskSensitiveAssetMeta): ?>
                <div>
                    <dt>สถานที่ติดตั้ง</dt>
                    <dd><?php echo scanEsc($resolvedAsset['location'] ?: '-'); ?></dd>
                </div>
                <div>
                    <dt>ผู้รับผิดชอบ</dt>
                    <dd><?php echo scanEsc($resolvedAsset['responsible_person'] ?: '-'); ?></dd>
                </div>
                <div>
                    <dt>ระดับความเสี่ยง</dt>
                    <dd><?php echo scanEsc((string)($resolvedAsset['risk_level'] ?? 'ทั่วไป')); ?></dd>
                </div>
                <?php endif; ?>
            </dl>

            <?php if ($maskSensitiveAssetMeta): ?>
            <div class="flex flex-wrap gap-2">
                <span class="fl-status fl-tone-neutral">
                    <i class="fa-solid fa-eye-slash"></i>
                    ซ่อนข้อมูลราคา ประกัน/สัญญา MA และประวัติแจ้งซ่อม (ครุภัณฑ์นอกหน่วยงานของคุณ)
                </span>
            </div>
            <?php else: ?>
            <!-- Warranty & Calibration Badges -->
            <div class="flex flex-wrap gap-2">
                <?php if (!empty($resolvedCoverage['is_covered'])): ?>
                <span class="fl-status fl-tone-ok">
                    <i class="fa-solid fa-shield-halved"></i>
                    <?php echo scanEsc($resolvedCoverage['coverage_summary']); ?>
                </span>
                <?php else: ?>
                <span class="fl-status fl-tone-neutral">
                    <i class="fa-solid fa-shield"></i> ไม่อยู่ในระยะรับประกัน/สัญญา MA
                </span>
                <?php endif; ?>

                <?php if (!empty($resolvedAsset['next_calibration'])):
                    $cd = (int)$resolvedAsset['cal_days_left'];
                    $calTone = $cd < 0 ? 'fl-tone-bad' : ($cd <= 30 ? 'fl-tone-warn' : 'fl-tone-ok');
                    $calTxt  = $cd < 0
                        ? ('เกินกำหนดสอบเทียบ ' . abs($cd) . ' วัน')
                        : ('สอบเทียบถัดไป ' . thaiDate($resolvedAsset['next_calibration'], false) . ' (อีก ' . $cd . ' วัน)');
                ?>
                <span class="fl-status <?php echo $calTone; ?>">
                    <i class="fa-solid fa-compass-drafting"></i>
                    <?php echo scanEsc($calTxt); ?>
                </span>
                <?php endif; ?>
            </div>

            <?php if ($resolvedDupRep !== null): ?>
                <?php echo renderFlash('warn', 'ครุภัณฑ์นี้มีใบแจ้งซ่อมเปิดค้างอยู่แล้ว (' . ($resolvedDupRep['doc_no'] ?: ('#R' . $resolvedDupRep['id'])) . ' · สถานะ: ' . $resolvedDupRep['status'] . ' · อาการ: ' . $resolvedDupRep['problem_description'] . ')'); ?>
            <?php endif; ?>
            <?php endif; ?>

            <?php if ($deptMismatchWarn): ?>
                <?php echo renderFlash('warn', 'ครุภัณฑ์นี้อยู่ในแผนก "' . ($resolvedAsset['department_name'] ?: '-') . '" คุณยังสามารถเปิดหน้าแจ้งซ่อมหรือดูข้อมูลตามสิทธิ์ของคุณได้'); ?>
            <?php endif; ?>

            <div class="flex flex-wrap gap-2 pt-2 border-t fl-bd">
                <?php if ($st !== 'จำหน่าย' && can('repair.repair.create')): ?>
                <a href="repair?asset_id=<?php echo (int)$resolvedAsset['id']; ?>" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-screwdriver-wrench text-xs"></i> แจ้งซ่อมครุภัณฑ์นี้
                </a>
                <?php endif; ?>
                <?php if ($canAssetView): ?>
                <a href="<?php echo scanEsc(publicUrl('pm/asset/detail?asset_id=' . (int)$resolvedAsset['id'])); ?>" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-book-medical text-xs"></i> สมุดประวัติครุภัณฑ์ 360 องศา
                </a>
                <?php endif; ?>
                <?php if ($canRepMgr && $resolvedAsset['category'] === 'medical'): ?>
                <a href="pm_schedule?tab=calibration&amp;asset_id=<?php echo (int)$resolvedAsset['id']; ?>" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-compass-drafting text-xs"></i> บันทึกผลสอบเทียบ HA
                </a>
                <?php endif; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- Resolved Facility Location Card -->
    <?php if ($resolvedFacility !== null): ?>
    <section class="fl-box">
        <div class="fl-box-head">
            <div class="flex items-center gap-3 min-w-0">
                <div class="fl-tile fl-tone-info scan-tile-sm flex-shrink-0">
                    <i class="fa-solid fa-building-circle-check"></i>
                </div>
                <div class="min-w-0">
                    <h3 class="truncate"><?php echo scanEsc($resolvedFacility['room_name']); ?></h3>
                    <p class="text-xs fl-t-sub font-mono"><?php echo scanEsc($resolvedFacility['code']); ?> · <?php echo scanEsc($resolvedFacility['utility_zone'] ?: 'อาคารทั่วไป'); ?></p>
                </div>
            </div>
            <span class="fl-status fl-tone-ok"><i class="fa-solid fa-qrcode"></i> จุดติดตั้งอาคาร QR</span>
        </div>
        <div class="fl-box-body space-y-4">
            <dl class="fl-details">
                <div>
                    <dt>อาคาร / ชั้น</dt>
                    <?php
                        $scFl = trim((string)($resolvedFacility['floor'] ?? ''));
                        if ($scFl !== '' && mb_strpos($scFl, 'ชั้น') !== 0) {
                            $scFl = 'ชั้น ' . $scFl;
                        }
                    ?>
                    <dd><?php echo scanEsc(trim(($resolvedFacility['building'] ?: '-') . ($scFl !== '' ? ' ' . $scFl : ''))); ?></dd>
                </div>
                <div>
                    <dt>หน่วยงานที่รับผิดชอบ</dt>
                    <dd><?php echo scanEsc($resolvedFacility['department_name'] ?: 'ส่วนกลางโรงพยาบาล'); ?></dd>
                </div>
                <div>
                    <dt>หมวดระบบสาธารณูปโภค</dt>
                    <dd><?php echo scanEsc($resolvedFacility['utility_zone'] ?: 'อาคารทั่วไป'); ?></dd>
                </div>
            </dl>
            <div class="flex flex-wrap gap-2 pt-2 border-t fl-bd">
                <a href="repair?mode=facility&amp;loc_token=<?php echo rawurlencode($resolvedFacility['qr_token'] ?: $resolvedFacility['code']); ?>" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-screwdriver-wrench text-xs"></i> แจ้งซ่อมอาคาร/สาธารณูปโภคจุดนี้ทันที
                </a>
                <?php if ($canRepMgr): ?>
                <a href="repair_locations" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-building text-xs"></i> จัดการป้าย QR จุดติดตั้ง
                </a>
                <?php endif; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- Quick Suggestions -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-cube fl-t-brand text-sm"></i> <?php echo $canRepMgr ? 'ครุภัณฑ์ล่าสุด' : 'ครุภัณฑ์ในแผนกของคุณ'; ?></h3>
            </div>
            <?php if (!empty($suggestions)): ?>
            <ul class="divide-y fl-bd">
                <?php foreach ($suggestions as $s): ?>
                <li>
                    <a href="scan?asset_id=<?php echo (int)$s['id']; ?>" class="flex items-center gap-3 px-4 py-2.5 scan-row-link">
                        <div class="fl-tile fl-tone-brand scan-tile-sm flex-shrink-0"><i class="fa-solid fa-cube"></i></div>
                        <div class="flex-1 min-w-0">
                            <p class="text-sm font-semibold fl-t-strong truncate"><?php echo scanEsc($s['name']); ?></p>
                            <p class="text-xs fl-t-sub font-mono truncate"><?php echo scanEsc($s['asset_code']); ?> · <?php echo scanEsc($s['location'] ?? '-'); ?></p>
                        </div>
                        <i class="fa-solid fa-chevron-right fl-t-sub text-xs"></i>
                    </a>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php else: ?>
            <div class="fl-empty p-6 text-center"><p class="text-xs fl-t-sub">ไม่มีรายการแนะนำ</p></div>
            <?php endif; ?>
        </div>

        <div class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-building-circle-check fl-t-brand text-sm"></i> จุดติดตั้งอาคาร &amp; สาธารณูปโภค</h3>
            </div>
            <?php if (!empty($facilitySuggestions)): ?>
            <ul class="divide-y fl-bd">
                <?php foreach ($facilitySuggestions as $fl): ?>
                <li>
                    <a href="repair?mode=facility&amp;loc_token=<?php echo rawurlencode($fl['qr_token'] ?: $fl['code']); ?>" class="flex items-center gap-3 px-4 py-2.5 scan-row-link">
                        <div class="fl-tile fl-tone-info scan-tile-sm flex-shrink-0"><i class="fa-solid fa-location-dot"></i></div>
                        <div class="flex-1 min-w-0">
                            <p class="text-sm font-semibold fl-t-strong truncate"><?php echo scanEsc($fl['room_name']); ?></p>
                            <p class="text-xs fl-t-sub truncate"><span class="font-mono"><?php echo scanEsc($fl['code']); ?></span> · <?php echo scanEsc($fl['utility_zone'] ?: 'อาคารทั่วไป'); ?></p>
                        </div>
                        <i class="fa-solid fa-arrow-right fl-t-sub text-xs"></i>
                    </a>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php else: ?>
            <div class="fl-empty p-6 text-center"><p class="text-xs fl-t-sub">ยังไม่มีจุดติดตั้งอาคาร</p></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../src/footer.php'; ?>
