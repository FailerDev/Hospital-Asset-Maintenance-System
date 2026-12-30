<?php
// public/pm/asset/vehicle_ems.php — ระบบบริหารยานพาหนะและตรวจความพร้อมรถพยาบาลฉุกเฉิน EMS (Module F)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'รถพยาบาล EMS ยานพาหนะ และสมุดคุมเชื้อเพลิง';
require __DIR__ . '/../../../src/init.php';

if (!can('asset.asset.view') && !can('asset.asset.manage') && !can('repair.repair.create')) {
    $_SESSION['error'] = 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้';
    header('Location: ' . homeUrl());
    exit;
}

require_once __DIR__ . '/../../../src/modules/assets/vehicles.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId       = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$canManage    = can('asset.asset.manage');
$filterVehId  = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : 0;
$activeTab    = (string)($_GET['tab'] ?? 'readiness');
if (!in_array($activeTab, ['readiness', 'trips', 'fuel'], true)) {
    $activeTab = 'readiness';
}

$fuelLevelLabels = [
    'full'           => 'เต็มถัง (100%)',
    'three_quarters' => '3/4 ถัง (75%)',
    'half'           => 'ครึ่งถัง (50%)',
    'quarter'        => '1/4 ถัง (25% - ควรเติม)',
    'low'            => 'ไฟเตือนน้ำมันต่ำ (ต้องเติมด่วน)',
];

$tripTypeLabels = [
    'ems_refer' => 'ฉุกเฉิน / ส่งต่อผู้ป่วย (EMS / Refer)',
    'official'  => 'ติดต่อราชการ',
    'community' => 'ออกหน่วยชุมชน / เยี่ยมบ้าน รพ.สต.',
    'supply'    => 'รับ-ส่งยา เวชภัณฑ์ และพัสดุ',
];

$error   = null;
$success = $_SESSION['pm_veh_ems_ok'] ?? null;
unset($_SESSION['pm_veh_ems_ok']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        http_response_code(400);
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } else {
        try {
            if ($action === 'record_readiness') {
                requirePermission('asset.asset.manage');
                $activeTab = 'readiness';
                $vId = (int)($_POST['asset_id'] ?? 0);
                recordVehicleReadinessCheck([
                    'asset_id'           => $vId,
                    'check_date'         => $_POST['check_date'] ?? date('Y-m-d'),
                    'shift_name'         => $_POST['shift_name'] ?? 'เช้า',
                    'mileage'            => $_POST['mileage'] ?? null,
                    'fuel_level'         => $_POST['fuel_level'] ?? 'full',
                    'oxygen_psi'         => $_POST['oxygen_psi'] ?? null,
                    'defib_ok'           => !empty($_POST['defib_ok']) ? 1 : 0,
                    'suction_ok'         => !empty($_POST['suction_ok']) ? 1 : 0,
                    'siren_light_ok'     => !empty($_POST['siren_light_ok']) ? 1 : 0,
                    'tire_brake_ok'      => !empty($_POST['tire_brake_ok']) ? 1 : 0,
                    'auto_create_repair' => !empty($_POST['auto_create_repair']) ? 1 : 0,
                    'note'               => $_POST['note'] ?? null,
                ], $userId);

                $_SESSION['pm_veh_ems_ok'] = 'บันทึกผลตรวจเช็คความพร้อมรถพยาบาลประจำเวรเรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/asset/vehicle_ems?tab=readiness' . ($vId > 0 ? '&asset_id=' . $vId : '')));
                exit;
            } elseif ($action === 'start_trip') {
                requirePermission('asset.asset.manage');
                $activeTab = 'trips';
                $vId = (int)($_POST['asset_id'] ?? 0);
                startVehicleTrip([
                    'asset_id'       => $vId,
                    'trip_type'      => $_POST['trip_type'] ?? 'ems_refer',
                    'destination'    => $_POST['destination'] ?? '',
                    'driver_name'    => $_POST['driver_name'] ?? '',
                    'odometer_start' => (int)($_POST['odometer_start'] ?? 0),
                    'depart_at'      => $_POST['depart_at'] ?? date('Y-m-d H:i:s'),
                    'purpose'        => $_POST['purpose'] ?? null,
                ], $userId);

                $_SESSION['pm_veh_ems_ok'] = 'บันทึกปล่อยรถออกปฏิบัติงานเรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/asset/vehicle_ems?tab=trips'));
                exit;
            } elseif ($action === 'complete_trip') {
                requirePermission('asset.asset.manage');
                $activeTab = 'trips';
                $tripId = (int)($_POST['trip_id'] ?? 0);
                $odoEnd = (int)($_POST['odometer_end'] ?? 0);
                completeVehicleTrip($tripId, $odoEnd, $_POST['return_at'] ?? null, $userId);

                $_SESSION['pm_veh_ems_ok'] = 'บันทึกรถกลับถึงโรงพยาบาลและอัปเดตเลขไมล์สะสมเรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/asset/vehicle_ems?tab=trips'));
                exit;
            } elseif ($action === 'record_fuel') {
                requirePermission('asset.asset.manage');
                $activeTab = 'fuel';
                $vId = (int)($_POST['asset_id'] ?? 0);
                recordVehicleFuelLog([
                    'asset_id'           => $vId,
                    'fill_date'          => $_POST['fill_date'] ?? date('Y-m-d'),
                    'odometer'           => (int)($_POST['odometer'] ?? 0),
                    'liters'             => $_POST['liters'] ?? '',
                    'total_cost'         => $_POST['total_cost'] ?? '',
                    'station_or_receipt' => $_POST['station_or_receipt'] ?? null,
                ], $userId);

                $_SESSION['pm_veh_ems_ok'] = 'บันทึกสมุดเติมเชื้อเพลิงและคำนวณอัตราสิ้นเปลือง (กม./ลิตร) เรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/asset/vehicle_ems?tab=fuel' . ($vId > 0 ? '&asset_id=' . $vId : '')));
                exit;
            } else {
                http_response_code(400);
                $error = 'คำสั่งไม่ถูกต้อง';
            }
        } catch (PDOException $e) {
            error_log('vehicle_ems.php (' . $action . '): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            http_response_code(400);
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('vehicle_ems.php (' . $action . '): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
}

$dash = [
    'fleet'            => [],
    'fleet_total'      => 0,
    'ready_count'      => 0,
    'in_transit_count' => 0,
    'readiness_checks' => [],
    'recent_trips'     => [],
    'fuel_logs'        => [],
];
$loadError = null;
try {
    $dash = vehicleEmsDashboard($filterVehId > 0 ? $filterVehId : null);
} catch (Throwable $e) {
    error_log('vehicle_ems.php (load): ' . $e->getMessage());
    $loadError = 'ไม่สามารถโหลดข้อมูลยานพาหนะได้ในขณะนี้';
}

$fleet = $dash['fleet'];
$serviceDueCount = 0;
foreach ($fleet as $v) {
    $miles = (int)($v['mileage'] ?? 0);
    if ($miles > 0 && ($miles % 10000) >= 9000) {
        $serviceDueCount++;
    }
}

include __DIR__ . '/../../../src/header.php';
?>
<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ครุภัณฑ์', 'href' => publicUrl('asset_list?category=vehicle')],
        ['label' => 'รถพยาบาล EMS และสมุดคุมเชื้อเพลิง'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รถพยาบาลฉุกเฉิน (EMS) ยานพาหนะ และสมุดคุมเชื้อเพลิง</h2>
            <p class="text-sm fl-t-sub mt-0.5">ตรวจเช็คความพร้อมรถ Refer ก่อนรับเวร (มาตรฐาน สพฉ./HA) บันทึกระยะไมล์เดินทาง และตรวจสอบอัตราสิ้นเปลือง กม./ลิตร ตามเกณฑ์ สตง.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if (can('asset.asset.manage')): ?>
            <a href="<?php echo h(publicUrl('asset_form?category=vehicle')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-plus"></i> เพิ่มยานพาหนะ
            </a>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('asset_list?category=vehicle')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-truck-medical"></i> ทะเบียนรถทั้งหมด
            </a>
        </div>
    </div>

    <?php if ($success !== null): echo renderFlash('ok', $success); endif; ?>
    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>
    <?php if ($loadError !== null): echo renderFlash('bad', $loadError); endif; ?>

    <!-- KPI สรุปความพร้อมฝูงรถ -->
    <div class="fl-kpis">
        <div class="fl-kpi fl-tone-brand">
            <div class="fl-tile"><i class="fa-solid fa-truck-medical"></i></div>
            <div class="fl-kpi-body">
                <small>ยานพาหนะในระบบ</small>
                <b class="pm-num"><?php echo (int)$dash['fleet_total']; ?></b>
                <em>คันที่ใช้งานอยู่</em>
            </div>
        </div>
        <div class="fl-kpi fl-tone-ok">
            <div class="fl-tile"><i class="fa-solid fa-shield-heart"></i></div>
            <div class="fl-kpi-body">
                <small>พร้อมออกปฏิบัติการ Refer</small>
                <b class="pm-num"><?php echo (int)$dash['ready_count']; ?></b>
                <em>ผ่านการตรวจเช็คเวรล่าสุด</em>
            </div>
        </div>
        <div class="fl-kpi fl-tone-info">
            <div class="fl-tile"><i class="fa-solid fa-route"></i></div>
            <div class="fl-kpi-body">
                <small>กำลังออกเดินทาง</small>
                <b class="pm-num"><?php echo (int)$dash['in_transit_count']; ?></b>
                <em>ทริปที่ยังไม่กลับเข้า รพ.</em>
            </div>
        </div>
        <div class="fl-kpi <?php echo $serviceDueCount > 0 ? 'fl-tone-warn' : 'fl-tone-neutral'; ?>">
            <div class="fl-tile"><i class="fa-solid fa-gauge-high"></i></div>
            <div class="fl-kpi-body">
                <small>ใกล้ครบรอบเช็ค 10,000 กม.</small>
                <b class="pm-num"><?php echo $serviceDueCount; ?></b>
                <em>เตือนถ่ายน้ำมันเครื่อง/ตรวจเช็ค</em>
            </div>
        </div>
    </div>

    <!-- การ์ดยานพาหนะแต่ละคัน -->
    <?php if (!empty($fleet)): ?>
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
        <?php foreach ($fleet as $veh):
            $vid = (int)$veh['id'];
            $isSelected = ($filterVehId === $vid);
            $isReady = ((string)($veh['latest_ready'] ?? '1') === '1' && $veh['status'] === 'ใช้งานได้');
            $miles = (int)($veh['mileage'] ?? 0);
            $nearService = ($miles > 0 && ($miles % 10000) >= 9000);
        ?>
        <div class="fl-box" style="<?php echo $isSelected ? 'border-color: var(--from); box-shadow: 0 0 0 2px color-mix(in srgb, var(--from) 20%, transparent);' : ''; ?>">
            <div class="fl-box-body space-y-3">
                <div class="flex items-start justify-between gap-2">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="fl-tile <?php echo $isReady ? 'fl-tone-ok' : 'fl-tone-bad'; ?>">
                            <i class="fa-solid fa-truck-medical"></i>
                        </div>
                        <div class="min-w-0">
                            <div class="font-bold fl-t-strong truncate"><?php echo h($veh['license_plate'] ?: $veh['name']); ?></div>
                            <div class="text-xs fl-t-sub truncate"><?php echo h($veh['name']); ?> · <span class="pm-num"><?php echo h($veh['asset_code'] ?? '-'); ?></span></div>
                        </div>
                    </div>
                    <?php if (!empty($veh['active_trip_id'])): ?>
                        <span class="fl-status fl-tone-info"><i class="fa-solid fa-route"></i> กำลังวิ่ง</span>
                    <?php elseif ($isReady): ?>
                        <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> พร้อมใช้</span>
                    <?php else: ?>
                        <span class="fl-status fl-tone-bad"><i class="fa-solid fa-triangle-exclamation"></i> <?php echo h($veh['status']); ?></span>
                    <?php endif; ?>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs fl-t-sub pt-2 border-t fl-bd">
                    <span>เลขไมล์สะสม: <strong class="pm-num fl-t-strong"><?php echo number_format($miles); ?> กม.</strong></span>
                    <span>ตรวจล่าสุด: <?php echo h($veh['latest_check_label'] ?? 'ยังไม่เคยตรวจ'); ?></span>
                </div>
                <?php if ($nearService): ?>
                <div class="text-xs" style="color:var(--warn-soft-ink);">
                    <i class="fa-solid fa-wrench"></i> ใกล้ครบรอบเช็คระยะ 10,000 กม. ถัดไป (เหลือ <?php echo number_format(10000 - ($miles % 10000)); ?> กม.)
                </div>
                <?php endif; ?>
                <div class="flex items-center justify-between gap-2 pt-1">
                    <a href="<?php echo h(publicUrl('pm/asset/vehicle_ems?tab=' . $activeTab . ($isSelected ? '' : '&asset_id=' . $vid))); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-filter"></i> <?php echo $isSelected ? 'แสดงทุกคัน' : 'กรองเฉพาะคันนี้'; ?>
                    </a>
                    <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $vid)); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-circle-info"></i> สมุดพก
                    </a>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- แท็บปฏิบัติการ 3 ส่วน -->
    <div class="fl-tabs" role="tablist">
        <a href="<?php echo h(publicUrl('pm/asset/vehicle_ems?tab=readiness' . ($filterVehId ? '&asset_id=' . $filterVehId : ''))); ?>" class="<?php echo $activeTab === 'readiness' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-clipboard-check"></i> ตรวจความพร้อมรถพยาบาลรายเวร
        </a>
        <a href="<?php echo h(publicUrl('pm/asset/vehicle_ems?tab=trips' . ($filterVehId ? '&asset_id=' . $filterVehId : ''))); ?>" class="<?php echo $activeTab === 'trips' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-route"></i> สมุดบันทึกการเดินทาง / Refer
        </a>
        <a href="<?php echo h(publicUrl('pm/asset/vehicle_ems?tab=fuel' . ($filterVehId ? '&asset_id=' . $filterVehId : ''))); ?>" class="<?php echo $activeTab === 'fuel' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-gas-pump"></i> บันทึกเติมเชื้อเพลิง (กม./ลิตร)
        </a>
    </div>

    <?php if (empty($fleet)): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-truck-medical"></i>
                <b>ยังไม่มีครุภัณฑ์หมวดยานพาหนะและขนส่งในระบบ</b>
                <p>ลงทะเบียนรถพยาบาลหรือรถยนต์ราชการในหน้าทะเบียนครุภัณฑ์ (เลือกหมวดครุภัณฑ์ยานพาหนะและขนส่ง) เพื่อเริ่มต้นใช้งาน</p>
            </div>
        </section>
    <?php elseif ($activeTab === 'readiness'): ?>
        <!-- ===================== TAB 1: เช็กลิสต์ความพร้อมรายเวร ===================== -->
        <?php if ($canManage): ?>
        <section class="fl-box">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-clipboard-check fl-t-brand"></i> บันทึกตรวจเช็คความพร้อมรถพยาบาลก่อนขึ้นเวร (เช้า / บ่าย / ดึก)</h3>
                    <p class="text-xs fl-t-sub mt-0.5">หากมีรายการอุปกรณ์ช่วยชีวิตไม่ผ่านและเลือกเปิดใบซ่อมอัตโนมัติ ระบบจะออกใบแจ้งซ่อมระดับด่วนมากให้ทันที</p>
                </div>
            </div>
            <form method="POST" action="<?php echo h(publicUrl('pm/asset/vehicle_ems?tab=readiness')); ?>" class="fl-box-body space-y-4">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="record_readiness">

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
                    <div class="fl-field lg:col-span-2">
                        <label class="cc-label" for="rVehId">เลือกรถพยาบาล / ยานพาหนะ <span style="color:var(--danger-bg);">*</span></label>
                        <select id="rVehId" name="asset_id" required class="cc-select">
                            <?php foreach ($fleet as $v): ?>
                            <option value="<?php echo (int)$v['id']; ?>" data-odo="<?php echo (int)($v['mileage'] ?? 0); ?>" <?php echo ($filterVehId === (int)$v['id']) ? 'selected' : ''; ?>>
                                <?php echo h(($v['license_plate'] ? '[' . $v['license_plate'] . '] ' : '') . $v['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="rDate">วันที่ตรวจ <span style="color:var(--danger-bg);">*</span></label>
                        <input type="date" id="rDate" name="check_date" required value="<?php echo h(date('Y-m-d')); ?>" class="cc-input pm-num">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="rShift">ผลัดเวร <span style="color:var(--danger-bg);">*</span></label>
                        <select id="rShift" name="shift_name" class="cc-select">
                            <?php foreach (VEHICLE_SHIFTS as $sh): ?>
                            <option value="<?php echo h($sh); ?>">เวร<?php echo h($sh); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="rFuel">ระดับน้ำมันในถัง</label>
                        <select id="rFuel" name="fuel_level" class="cc-select">
                            <?php foreach ($fuelLevelLabels as $fk => $fl): ?>
                            <option value="<?php echo h($fk); ?>"><?php echo h($fl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="rMileage">เลขไมล์หน้าปัด (กม.)</label>
                        <input type="number" id="rMileage" name="mileage" min="0" value="<?php echo (int)($fleet[0]['mileage'] ?? 0); ?>" class="cc-input pm-num-r">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="rO2">แรงดันท่อออกซิเจนหลัก (PSI)</label>
                        <input type="number" id="rO2" name="oxygen_psi" min="0" max="3500" placeholder="เช่น 1500" class="cc-input pm-num-r">
                    </div>
                    <div class="fl-field sm:col-span-3">
                        <label class="cc-label" for="rNote">ข้อสังเกต / รายละเอียดอาการผิดปกติ</label>
                        <input type="text" id="rNote" name="note" maxlength="500" class="cc-input" placeholder="ระบุสภาพเพิ่มเติม (ถ้ามี)">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 p-3.5 rounded-xl border fl-bd fl-bg-sunken">
                    <label class="flex items-center gap-2 text-sm cursor-pointer">
                        <input type="checkbox" name="defib_ok" value="1" checked class="w-4 h-4">
                        <span><i class="fa-solid fa-heart-pulse fl-t-brand"></i> เครื่อง AED / Defib พร้อมใช้</span>
                    </label>
                    <label class="flex items-center gap-2 text-sm cursor-pointer">
                        <input type="checkbox" name="suction_ok" value="1" checked class="w-4 h-4">
                        <span><i class="fa-solid fa-lungs fl-t-brand"></i> เครื่องดูดเสมหะ Suction ปกติ</span>
                    </label>
                    <label class="flex items-center gap-2 text-sm cursor-pointer">
                        <input type="checkbox" name="siren_light_ok" value="1" checked class="w-4 h-4">
                        <span><i class="fa-solid fa-bell fl-t-brand"></i> ไฟวับวาบ / ไซเรน / แบตปกติ</span>
                    </label>
                    <label class="flex items-center gap-2 text-sm cursor-pointer">
                        <input type="checkbox" name="tire_brake_ok" value="1" checked class="w-4 h-4">
                        <span><i class="fa-solid fa-car-side fl-t-brand"></i> ลมยาง / เบรก / ช่วงล่างปกติ</span>
                    </label>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <label class="flex items-center gap-2 text-xs fl-t-sub cursor-pointer">
                        <input type="checkbox" name="auto_create_repair" value="1" checked class="w-4 h-4">
                        เปิดใบแจ้งซ่อมระดับ "ด่วนมาก" อัตโนมัติทันทีหากมีรายการไม่ผ่านเกณฑ์ความปลอดภัย
                    </label>
                    <button type="submit" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk"></i> บันทึกผลตรวจเช็คประจำเวร
                    </button>
                </div>
            </form>
        </section>
        <?php endif; ?>

        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-clock-rotate-left fl-t-brand"></i> ประวัติการตรวจเช็คความพร้อมล่าสุด (<?php echo count($dash['readiness_checks']); ?>)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[820px]">
                    <thead>
                        <tr>
                            <th>วันที่ / เวร</th>
                            <th>รถพยาบาล</th>
                            <th class="fl-num">เลขไมล์</th>
                            <th>น้ำมัน / ออกซิเจน</th>
                            <th>AED / Suction / ไฟ / ยาง</th>
                            <th>ผลประเมิน</th>
                            <th>ผู้ตรวจ / ใบซ่อมต่อเนื่อง</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($dash['readiness_checks'])): ?>
                        <tr><td colspan="7"><div class="fl-empty"><i class="fa-solid fa-clipboard-check"></i><b>ยังไม่มีบันทึกการตรวจเช็คประจำเวร</b></div></td></tr>
                        <?php else: foreach ($dash['readiness_checks'] as $rc): ?>
                        <tr>
                            <td class="pm-num"><?php echo h(thaiDate($rc['check_date'], false)); ?> <span class="fl-status fl-tone-neutral ml-1">เวร<?php echo h($rc['shift_name']); ?></span></td>
                            <td class="font-semibold fl-t-strong"><?php echo h(($rc['license_plate'] ?: $rc['asset_code']) . ' — ' . $rc['asset_name']); ?></td>
                            <td class="pm-num-r"><?php echo $rc['mileage'] !== null ? number_format((int)$rc['mileage']) : '-'; ?></td>
                            <td class="text-xs">
                                <?php echo h($fuelLevelLabels[$rc['fuel_level']] ?? $rc['fuel_level']); ?>
                                <?php if ($rc['oxygen_psi'] !== null): ?>
                                    <span class="pm-num block fl-t-sub">O2: <?php echo (int)$rc['oxygen_psi']; ?> PSI</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-xs pm-num">
                                <span class="<?php echo $rc['defib_ok'] ? 'fl-t-brand' : 'text-rose-600 font-bold'; ?>">AED:<?php echo $rc['defib_ok'] ? 'OK' : 'NG'; ?></span> ·
                                <span class="<?php echo $rc['suction_ok'] ? 'fl-t-brand' : 'text-rose-600 font-bold'; ?>">Suc:<?php echo $rc['suction_ok'] ? 'OK' : 'NG'; ?></span> ·
                                <span class="<?php echo $rc['siren_light_ok'] ? 'fl-t-brand' : 'text-rose-600 font-bold'; ?>">Siren:<?php echo $rc['siren_light_ok'] ? 'OK' : 'NG'; ?></span> ·
                                <span class="<?php echo $rc['tire_brake_ok'] ? 'fl-t-brand' : 'text-rose-600 font-bold'; ?>">Tire:<?php echo $rc['tire_brake_ok'] ? 'OK' : 'NG'; ?></span>
                            </td>
                            <td>
                                <?php if ((int)$rc['overall_ready'] === 1): ?>
                                    <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> พร้อมออกเหตุ</span>
                                <?php else: ?>
                                    <span class="fl-status fl-tone-bad"><i class="fa-solid fa-triangle-exclamation"></i> ไม่พร้อมใช้</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-xs">
                                <?php echo h($rc['checker_name'] ?? '-'); ?>
                                <?php if (!empty($rc['followup_repair_id'])): ?>
                                    <a href="<?php echo h(publicUrl('repair_list?q=' . urlencode((string)($rc['followup_repair_doc_no'] ?: $rc['asset_code'])))); ?>" class="fl-status fl-tone-warn ml-1">
                                        <i class="fa-solid fa-screwdriver-wrench"></i> <?php echo h($rc['followup_repair_doc_no'] ?: ('#R' . (int)$rc['followup_repair_id'])); ?>
                                    </a>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

    <?php elseif ($activeTab === 'trips'): ?>
        <!-- ===================== TAB 2: สมุดบันทึกการเดินทาง ===================== -->
        <?php if ($canManage): ?>
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-route fl-t-brand"></i> บันทึกปล่อยรถออกปฏิบัติงาน / ส่งต่อผู้ป่วย (Start Trip)</h3>
            </div>
            <form method="POST" action="<?php echo h(publicUrl('pm/asset/vehicle_ems?tab=trips')); ?>" class="fl-box-body space-y-4">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="start_trip">
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div class="fl-field">
                        <label class="cc-label" for="tVehId">ยานพาหนะ <span style="color:var(--danger-bg);">*</span></label>
                        <select id="tVehId" name="asset_id" required class="cc-select">
                            <?php foreach ($fleet as $v): ?>
                            <option value="<?php echo (int)$v['id']; ?>" data-odo="<?php echo (int)($v['mileage'] ?? 0); ?>">
                                <?php echo h(($v['license_plate'] ?: $v['asset_code']) . ' — ' . $v['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="tType">ประเภทภารกิจ <span style="color:var(--danger-bg);">*</span></label>
                        <select id="tType" name="trip_type" class="cc-select">
                            <?php foreach ($tripTypeLabels as $tk => $tl): ?>
                            <option value="<?php echo h($tk); ?>"><?php echo h($tl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="tDriver">พนักงานขับรถ <span style="color:var(--danger-bg);">*</span></label>
                        <input type="text" id="tDriver" name="driver_name" required maxlength="150" value="<?php echo h($_SESSION['fullname'] ?? ''); ?>" class="cc-input">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="tOdoStart">เลขไมล์ก่อนออกเดินทาง <span style="color:var(--danger-bg);">*</span></label>
                        <input type="number" id="tOdoStart" name="odometer_start" min="0" required value="<?php echo (int)($fleet[0]['mileage'] ?? 0); ?>" class="cc-input pm-num-r">
                    </div>
                    <div class="fl-field sm:col-span-2">
                        <label class="cc-label" for="tDest">สถานที่ปลายทาง <span style="color:var(--danger-bg);">*</span></label>
                        <input type="text" id="tDest" name="destination" required maxlength="255" placeholder="เช่น รพ.มหาราชนครราชสีมา / รพ.บัวใหญ่" class="cc-input">
                    </div>
                    <div class="fl-field sm:col-span-2">
                        <label class="cc-label" for="tPurpose">รายละเอียดภารกิจ</label>
                        <input type="text" id="tPurpose" name="purpose" maxlength="500" placeholder="เช่น ส่งต่อผู้ป่วยฉุกเฉิน ER" class="cc-input">
                    </div>
                </div>
                <div>
                    <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-play"></i> บันทึกปล่อยรถออกเดินทาง</button>
                </div>
            </form>
        </section>
        <?php endif; ?>

        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-list fl-t-brand"></i> รายการเดินทางล่าสุด (<?php echo count($dash['recent_trips']); ?>)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[840px]">
                    <thead>
                        <tr>
                            <th>ยานพาหนะ</th>
                            <th>ภารกิจ / ปลายทาง</th>
                            <th>พนักงานขับรถ</th>
                            <th>เวลาออก - กลับ</th>
                            <th class="fl-num">เลขไมล์ไป - กลับ</th>
                            <th class="fl-num">ระยะทาง (กม.)</th>
                            <th class="text-right">สถานะ / ปิดทริป</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($dash['recent_trips'])): ?>
                        <tr><td colspan="7"><div class="fl-empty"><i class="fa-solid fa-route"></i><b>ยังไม่มีประวัติการเดินทาง</b></div></td></tr>
                        <?php else: foreach ($dash['recent_trips'] as $tr): ?>
                        <tr>
                            <td class="font-semibold fl-t-strong"><?php echo h($tr['license_plate'] ?: $tr['asset_name']); ?></td>
                            <td>
                                <span class="text-xs fl-t-brand font-semibold"><?php echo h($tripTypeLabels[$tr['trip_type']] ?? $tr['trip_type']); ?></span>
                                <div class="font-semibold"><?php echo h($tr['destination']); ?></div>
                            </td>
                            <td><?php echo h($tr['driver_name']); ?></td>
                            <td class="pm-num text-xs">
                                <?php echo h(thaiDate($tr['depart_at'], true)); ?>
                                <?php if (!empty($tr['return_at'])): ?>
                                    <div class="fl-t-sub">ถึง: <?php echo h(thaiDate($tr['return_at'], true)); ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="pm-num-r text-xs">
                                <?php echo number_format((int)$tr['odometer_start']); ?>
                                <?php echo $tr['odometer_end'] !== null ? (' - ' . number_format((int)$tr['odometer_end'])) : ''; ?>
                            </td>
                            <td class="pm-num-r font-bold fl-t-strong"><?php echo $tr['distance_km'] !== null ? number_format((int)$tr['distance_km']) : '-'; ?></td>
                            <td class="text-right">
                                <?php if ($tr['status'] === 'in_transit'): ?>
                                    <?php if ($canManage): ?>
                                    <button type="button" class="cc-btn cc-btn-primary cc-btn-sm"
                                            onclick="openCompleteTripModal(<?php echo (int)$tr['id']; ?>, <?php echo (int)$tr['odometer_start']; ?>, '<?php echo h($tr['destination']); ?>')">
                                        <i class="fa-solid fa-flag-checkered"></i> บันทึกกลับถึง รพ.
                                    </button>
                                    <?php else: ?>
                                    <span class="fl-status fl-tone-info"><i class="fa-solid fa-route"></i> กำลังเดินทาง</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> จบทริปแล้ว</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <?php if ($canManage): ?>
        <dialog id="completeTripModal" class="fl-modal">
            <div class="fl-modal-card pm-th">
                <div class="fl-modal-head">
                    <h3 class="font-bold fl-t-strong"><i class="fa-solid fa-flag-checkered fl-t-brand"></i> บันทึกรถกลับถึงโรงพยาบาล</h3>
                    <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm" onclick="document.getElementById('completeTripModal').close()"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <form method="POST" action="<?php echo h(publicUrl('pm/asset/vehicle_ems?tab=trips')); ?>" class="fl-modal-body space-y-4">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="complete_trip">
                    <input type="hidden" name="trip_id" id="ctTripId" value="">
                    <p class="text-sm fl-t-sub">ภารกิจปลายทาง: <strong id="ctDestLabel" class="fl-t-strong"></strong></p>
                    <div class="fl-field">
                        <label class="cc-label" for="ctOdoEnd">เลขไมล์เมื่อกลับถึงโรงพยาบาล <span style="color:var(--danger-bg);">*</span></label>
                        <input type="number" id="ctOdoEnd" name="odometer_end" required min="0" class="cc-input pm-num-r">
                    </div>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="cc-btn cc-btn-ghost" onclick="document.getElementById('completeTripModal').close()">ยกเลิก</button>
                        <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-check"></i> ยืนยันปิดทริป</button>
                    </div>
                </form>
            </div>
        </dialog>
        <?php endif; ?>

    <?php else: ?>
        <!-- ===================== TAB 3: สมุดเติมน้ำมันเชื้อเพลิง ===================== -->
        <?php if ($canManage): ?>
        <section class="fl-box">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-gas-pump fl-t-brand"></i> บันทึกการเติมน้ำมันเชื้อเพลิง</h3>
                    <p class="text-xs fl-t-sub mt-0.5">คำนวณอัตราสิ้นเปลือง (กิโลเมตรต่อลิตร) เทียบกับเลขไมล์ครั้งก่อนให้อัตโนมัติเพื่อความโปร่งใสในการตรวจสอบภายในและ สตง.</p>
                </div>
            </div>
            <form method="POST" action="<?php echo h(publicUrl('pm/asset/vehicle_ems?tab=fuel')); ?>" class="fl-box-body space-y-4">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="record_fuel">
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-4">
                    <div class="fl-field lg:col-span-2">
                        <label class="cc-label" for="fVehId">ยานพาหนะ <span style="color:var(--danger-bg);">*</span></label>
                        <select id="fVehId" name="asset_id" required class="cc-select">
                            <?php foreach ($fleet as $v): ?>
                            <option value="<?php echo (int)$v['id']; ?>" data-odo="<?php echo (int)($v['mileage'] ?? 0); ?>" <?php echo ($filterVehId === (int)$v['id']) ? 'selected' : ''; ?>>
                                <?php echo h(($v['license_plate'] ?: $v['asset_code']) . ' — ' . $v['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="fDate">วันที่เติม <span style="color:var(--danger-bg);">*</span></label>
                        <input type="date" id="fDate" name="fill_date" required value="<?php echo h(date('Y-m-d')); ?>" class="cc-input pm-num">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="fOdo">เลขไมล์ขณะเติม <span style="color:var(--danger-bg);">*</span></label>
                        <input type="number" id="fOdo" name="odometer" min="1" required value="<?php echo max(1, (int)($fleet[0]['mileage'] ?? 1)); ?>" class="cc-input pm-num-r">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="fLiters">ปริมาณ (ลิตร) <span style="color:var(--danger-bg);">*</span></label>
                        <input type="number" id="fLiters" name="liters" step="0.001" min="0.1" required placeholder="35.500" class="cc-input pm-num-r">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="fCost">ยอดเงินรวม (บาท) <span style="color:var(--danger-bg);">*</span></label>
                        <input type="number" id="fCost" name="total_cost" step="0.01" min="1" required placeholder="1200.00" class="cc-input pm-num-r">
                    </div>
                    <div class="fl-field sm:col-span-2 lg:col-span-4">
                        <label class="cc-label" for="fStation">สถานีบริการ / เลขที่บิลน้ำมัน / Fleet Card</label>
                        <input type="text" id="fStation" name="station_or_receipt" maxlength="150" placeholder="เช่น ปตท. แก่งสนามนาง บิลเลขที่..." class="cc-input">
                    </div>
                    <div class="lg:col-span-2 flex items-end">
                        <button type="submit" class="cc-btn cc-btn-primary w-full"><i class="fa-solid fa-floppy-disk"></i> บันทึกบิลน้ำมัน</button>
                    </div>
                </div>
            </form>
        </section>
        <?php endif; ?>

        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-table-list fl-t-brand"></i> สมุดคุมการเติมเชื้อเพลิงและอัตราสิ้นเปลือง (<?php echo count($dash['fuel_logs']); ?>)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[820px]">
                    <thead>
                        <tr>
                            <th>วันที่เติม</th>
                            <th>ยานพาหนะ</th>
                            <th class="fl-num">เลขไมล์ (กม.)</th>
                            <th class="fl-num">ปริมาณ (ลิตร)</th>
                            <th class="fl-num">ราคา/ลิตร</th>
                            <th class="fl-num">ยอดเงิน (บาท)</th>
                            <th class="fl-num">อัตราสิ้นเปลือง</th>
                            <th>บิล / ผู้บันทึก</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($dash['fuel_logs'])): ?>
                        <tr><td colspan="8"><div class="fl-empty"><i class="fa-solid fa-gas-pump"></i><b>ยังไม่มีประวัติการเติมเชื้อเพลิง</b></div></td></tr>
                        <?php else: foreach ($dash['fuel_logs'] as $fl):
                            $kml = $fl['km_per_liter'] !== null ? (float)$fl['km_per_liter'] : null;
                            $isAnomaly = ($kml !== null && ($kml < 5.0 || $kml > 25.0));
                        ?>
                        <tr>
                            <td class="pm-num"><?php echo h(thaiDate($fl['fill_date'], false)); ?></td>
                            <td class="font-semibold fl-t-strong"><?php echo h($fl['license_plate'] ?: $fl['asset_name']); ?></td>
                            <td class="pm-num-r"><?php echo number_format((int)$fl['odometer']); ?></td>
                            <td class="pm-num-r"><?php echo number_format((float)$fl['liters'], 3); ?></td>
                            <td class="pm-num-r"><?php echo number_format((float)$fl['price_per_liter'], 2); ?></td>
                            <td class="pm-num-r font-semibold fl-t-strong"><?php echo number_format((float)$fl['total_cost'], 2); ?></td>
                            <td class="pm-num-r">
                                <?php if ($kml === null): ?>
                                    <span class="text-xs fl-t-sub">บิลตั้งต้น</span>
                                <?php else: ?>
                                    <span class="fl-status <?php echo $isAnomaly ? 'fl-tone-warn' : 'fl-tone-ok'; ?>">
                                        <?php echo number_format($kml, 2); ?> กม./ลิตร
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="text-xs">
                                <?php echo h($fl['station_or_receipt'] ?? '-'); ?>
                                <span class="block fl-t-sub"><?php echo h($fl['recorder_name'] ?? ''); ?></span>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</div>

<script>
window.openCompleteTripModal = function (tripId, odoStart, dest) {
    var dlg = document.getElementById('completeTripModal');
    if (!dlg) { return; }
    document.getElementById('ctTripId').value = String(tripId);
    document.getElementById('ctDestLabel').textContent = dest;
    var odoEl = document.getElementById('ctOdoEnd');
    odoEl.min = String(odoStart);
    odoEl.value = String(odoStart + 10);
    dlg.showModal();
};
['rVehId', 'tVehId', 'fVehId'].forEach(function (selId) {
    var sel = document.getElementById(selId);
    if (!sel) { return; }
    sel.addEventListener('change', function () {
        var opt = sel.options[sel.selectedIndex];
        var odo = opt ? parseInt(opt.getAttribute('data-odo') || '0', 10) : 0;
        var targetId = selId === 'rVehId' ? 'rMileage' : (selId === 'tVehId' ? 'tOdoStart' : 'fOdo');
        var inp = document.getElementById(targetId);
        if (inp && odo > 0) { inp.value = String(odo); }
    });
});
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
