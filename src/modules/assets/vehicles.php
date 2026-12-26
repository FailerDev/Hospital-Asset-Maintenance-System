<?php
/**
 * src/modules/assets/vehicles.php
 *
 * ระบบบริหารยานพาหนะและตรวจเช็คความพร้อมรถพยาบาลฉุกเฉิน (Ambulance / Vehicle EMS Readiness, Trip & Fuel Log — Module F)
 * - ตรวจเช็คความพร้อมก่อนขึ้นเวร (เช้า/บ่าย/ดึก: ออกซิเจน PSI, AED/Defib, Suction, ไซเรน, ยาง/เบรก)
 *   หากพบความผิดปกติ (overall_ready = 0) สามารถเปิดใบแจ้งซ่อมเชื่อมโยงอัตโนมัติทันที
 * - บันทึกการออกปฏิบัติงาน/ส่งต่อผู้ป่วย (Refer/ราชการ) พร้อมอัปเดตเลขไมล์สะสมใน vehicle_specs อัตโนมัติ
 * - บันทึกการเติมเชื้อเพลิงพร้อมคำนวณอัตราสิ้นเปลือง (กม./ลิตร) เทียบกับเลขไมล์ครั้งก่อนอัตโนมัติ
 */
require_once __DIR__ . '/../repairs/repairs.php';

const VEHICLE_SHIFTS      = ['เช้า', 'บ่าย', 'ดึก'];
const VEHICLE_FUEL_LEVELS = ['full', 'three_quarters', 'half', 'quarter', 'low'];
const VEHICLE_TRIP_TYPES  = ['ems_refer', 'official', 'community', 'supply'];

/**
 * รายการยานพาหนะและรถพยาบาลทั้งหมดในโรงพยาบาล พร้อมสถานะพร้อมใช้ล่าสุดและทริปที่กำลังวิ่งอยู่
 */
function vehicleFleetList(): array
{
    global $pdo;

    $stmt = $pdo->query(
        "SELECT a.id, a.asset_code, a.name, a.status, a.location, a.responsible_person,
                d.name AS department_name,
                vs.vehicle_type, vs.license_plate, vs.brand AS spec_brand, vs.model AS spec_model,
                vs.year AS vehicle_year, vs.fuel_type, vs.mileage, vs.last_service_date,
                (SELECT vrc.overall_ready FROM `vehicle_readiness_checks` vrc
                 WHERE vrc.asset_id = a.id ORDER BY vrc.check_date DESC, vrc.id DESC LIMIT 1) AS latest_ready,
                (SELECT CONCAT(vrc2.check_date, ' (เวร', vrc2.shift_name, ')') FROM `vehicle_readiness_checks` vrc2
                 WHERE vrc2.asset_id = a.id ORDER BY vrc2.check_date DESC, vrc2.id DESC LIMIT 1) AS latest_check_label,
                (SELECT vt.id FROM `vehicle_trips` vt
                 WHERE vt.asset_id = a.id AND vt.status = 'in_transit' ORDER BY vt.id DESC LIMIT 1) AS active_trip_id
         FROM `assets` a
         LEFT JOIN `vehicle_specs` vs ON vs.asset_id = a.id
         LEFT JOIN `departments` d ON d.id = a.department_id
         WHERE a.deleted_at IS NULL
           AND a.status != 'จำหน่าย'
           AND a.category = 'vehicle'
         ORDER BY vs.license_plate ASC, a.asset_code ASC, a.id ASC"
    );
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * บันทึกผลตรวจเช็คความพร้อมรถพยาบาลประจำเวร (EMS Shift Readiness Check)
 * หากไม่พร้อมใช้งาน (overall_ready = 0) และตั้ง auto_create_repair = true จะเปิดใบแจ้งซ่อมด่วนให้อัตโนมัติ
 */
function recordVehicleReadinessCheck(array $data, ?int $userId = null): int
{
    global $pdo;

    $assetId = (int)($data['asset_id'] ?? 0);
    if ($assetId <= 0) {
        throw new InvalidArgumentException('กรุณาเลือกยานพาหนะ/รถพยาบาล');
    }

    $checkDate = trim((string)($data['check_date'] ?? date('Y-m-d')));
    $dt = DateTime::createFromFormat('Y-m-d', $checkDate);
    if ($checkDate === '' || !$dt || $dt->format('Y-m-d') !== $checkDate) {
        throw new InvalidArgumentException('วันที่ตรวจเช็ค (check_date) ไม่ถูกต้อง');
    }

    $shiftName = (string)($data['shift_name'] ?? 'เช้า');
    if (!in_array($shiftName, VEHICLE_SHIFTS, true)) {
        throw new InvalidArgumentException('เวรที่ตรวจเช็ค (shift_name) ต้องเป็น เช้า, บ่าย หรือ ดึก');
    }

    $fuelLevel = (string)($data['fuel_level'] ?? 'full');
    if (!in_array($fuelLevel, VEHICLE_FUEL_LEVELS, true)) {
        throw new InvalidArgumentException('ระดับเชื้อเพลิง (fuel_level) ไม่ถูกต้อง');
    }

    $mileage      = isset($data['mileage']) && $data['mileage'] !== '' ? max(0, (int)$data['mileage']) : null;
    $oxygenPsi    = isset($data['oxygen_psi']) && $data['oxygen_psi'] !== '' ? max(0, (int)$data['oxygen_psi']) : null;
    $defibOk      = !array_key_exists('defib_ok', $data) || !empty($data['defib_ok']) ? 1 : 0;
    $suctionOk    = !array_key_exists('suction_ok', $data) || !empty($data['suction_ok']) ? 1 : 0;
    $sirenLightOk = !array_key_exists('siren_light_ok', $data) || !empty($data['siren_light_ok']) ? 1 : 0;
    $tireBrakeOk  = !array_key_exists('tire_brake_ok', $data) || !empty($data['tire_brake_ok']) ? 1 : 0;

    $allChecksPass = ($defibOk === 1 && $suctionOk === 1 && $sirenLightOk === 1 && $tireBrakeOk === 1);
    $overallReady  = array_key_exists('overall_ready', $data)
        ? (!empty($data['overall_ready']) ? 1 : 0)
        : ($allChecksPass ? 1 : 0);

    $note = isset($data['note']) && trim((string)$data['note']) !== ''
        ? mb_substr(trim((string)$data['note']), 0, 500)
        : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $aStmt = $pdo->prepare("SELECT id, name, category, department_id, location FROM `assets` WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $aStmt->execute([$assetId]);
        $asset = $aStmt->fetch(PDO::FETCH_ASSOC);
        if ($asset === false) {
            throw new InvalidArgumentException("ไม่พบยานพาหนะรหัส {$assetId}");
        }

        $followupRepairId = null;
        if ($overallReady === 0 && !empty($data['auto_create_repair'])) {
            $failedParts = [];
            if (!$defibOk) {
                $failedParts[] = 'เครื่องกระตุกหัวใจ (AED/Defib)';
            }
            if (!$suctionOk) {
                $failedParts[] = 'เครื่องดูดเสมหะ (Suction)';
            }
            if (!$sirenLightOk) {
                $failedParts[] = 'ไฟฉุกเฉิน/ไซเรน';
            }
            if (!$tireBrakeOk) {
                $failedParts[] = 'ยาง/ระบบเบรก/ช่วงล่าง';
            }
            $problem = 'ตรวจเช็คความพร้อมรถพยาบาลก่อนขึ้นเวร' . $shiftName . ' พบความผิดปกติ: '
                . ($failedParts ? implode(', ', $failedParts) : ($note ?: 'ไม่พร้อมออกปฏิบัติการ'));

            $followupRepairId = createRepairTicket(
                [
                    'repair_type'         => 'asset',
                    'asset_id'            => $assetId,
                    'department_id'       => $asset['department_id'],
                    'repair_location'     => $asset['location'] ?: 'จุดจอดรถพยาบาล ER',
                    'urgency'             => 'ด่วนมาก',
                    'clinical_impact'     => 'patient_critical',
                    'problem_description' => $problem,
                ],
                $userId
            );
        }

        $ins = $pdo->prepare(
            "INSERT INTO `vehicle_readiness_checks`
                (asset_id, check_date, shift_name, mileage, fuel_level, oxygen_psi,
                 defib_ok, suction_ok, siren_light_ok, tire_brake_ok, overall_ready,
                 followup_repair_id, note, checked_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([
            $assetId, $checkDate, $shiftName, $mileage, $fuelLevel, $oxygenPsi,
            $defibOk, $suctionOk, $sirenLightOk, $tireBrakeOk, $overallReady,
            $followupRepairId, $note, $userId,
        ]);
        $checkId = (int)$pdo->lastInsertId();

        if ($mileage !== null && $mileage > 0) {
            $pdo->prepare(
                "INSERT INTO `vehicle_specs` (asset_id, mileage) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE mileage = GREATEST(COALESCE(mileage, 0), VALUES(mileage))"
            )->execute([$assetId, $mileage]);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            $st = $overallReady ? 'พร้อมใช้งาน' : 'ไม่พร้อมใช้งาน';
            logAudit('vehicle_readiness_check', 'vehicle_trip', $checkId, "ตรวจความพร้อมรถ {$asset['name']} เวร{$shiftName}: {$st}");
        }

        return $checkId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * บันทึกปล่อยรถออกปฏิบัติงาน/ส่งต่อผู้ป่วย (Start Trip)
 */
function startVehicleTrip(array $data, ?int $userId = null): int
{
    global $pdo;

    $assetId = (int)($data['asset_id'] ?? 0);
    if ($assetId <= 0) {
        throw new InvalidArgumentException('กรุณาเลือกยานพาหนะ');
    }

    $tripType = (string)($data['trip_type'] ?? 'ems_refer');
    if (!in_array($tripType, VEHICLE_TRIP_TYPES, true)) {
        throw new InvalidArgumentException('ประเภทภารกิจการเดินทาง (trip_type) ไม่ถูกต้อง');
    }

    $destination = trim((string)($data['destination'] ?? ''));
    if ($destination === '' || mb_strlen($destination) > 255) {
        throw new InvalidArgumentException('กรุณาระบุปลายทาง (ความยาวไม่เกิน 255 ตัวอักษร)');
    }

    $driverName = trim((string)($data['driver_name'] ?? ''));
    if ($driverName === '' || mb_strlen($driverName) > 150) {
        throw new InvalidArgumentException('กรุณาระบุชื่อพนักงานขับรถ (ความยาวไม่เกิน 150 ตัวอักษร)');
    }

    $odometerStart = (int)($data['odometer_start'] ?? -1);
    if ($odometerStart < 0) {
        throw new InvalidArgumentException('กรุณาระบุเลขไมล์ก่อนออกเดินทาง (odometer_start)');
    }

    $departAtRaw = trim((string)($data['depart_at'] ?? date('Y-m-d H:i:s')));
    $departAt = str_replace('T', ' ', $departAtRaw);
    if (strlen($departAt) === 16) {
        $departAt .= ':00';
    }

    $purpose = isset($data['purpose']) && trim((string)$data['purpose']) !== ''
        ? mb_substr(trim((string)$data['purpose']), 0, 500)
        : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $aChk = $pdo->prepare("SELECT status FROM `assets` WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $aChk->execute([$assetId]);
        $aStatus = $aChk->fetchColumn();
        if ($aStatus === false) {
            throw new InvalidArgumentException("ไม่พบยานพาหนะรหัส {$assetId}");
        }
        if ($aStatus !== 'ใช้งานได้') {
            throw new RuntimeException("ยานพาหนะนี้มีสถานะ '{$aStatus}' ไม่สามารถปล่อยรถออกเดินทางได้");
        }

        $activeChk = $pdo->prepare("SELECT COUNT(*) FROM `vehicle_trips` WHERE asset_id = ? AND status = 'in_transit'");
        $activeChk->execute([$assetId]);
        if ((int)$activeChk->fetchColumn() > 0) {
            throw new RuntimeException('ยานพาหนะคันนี้มีทริปที่กำลังเดินทางอยู่แล้ว กรุณาบันทึกกลับถึงโรงพยาบาลก่อนเปิดทริปใหม่');
        }

        $ins = $pdo->prepare(
            "INSERT INTO `vehicle_trips`
                (asset_id, trip_type, destination, purpose, driver_name, depart_at, odometer_start, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'in_transit', ?)"
        );
        $ins->execute([$assetId, $tripType, $destination, $purpose, $driverName, $departAt, $odometerStart, $userId]);
        $tripId = (int)$pdo->lastInsertId();

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('start_vehicle_trip', 'vehicle_trip', $tripId, "ปล่อยรถเดินทางไป {$destination} (คนขับ: {$driverName})");
        }

        return $tripId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * บันทึกรถกลับถึงโรงพยาบาล คำนวณระยะทางจริง และอัปเดตเลขไมล์สะสมใน vehicle_specs อัตโนมัติ
 */
function completeVehicleTrip(int $tripId, int $odometerEnd, ?string $returnAt = null, ?int $userId = null): void
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM `vehicle_trips` WHERE id = ? FOR UPDATE");
        $stmt->execute([$tripId]);
        $trip = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($trip === false) {
            throw new InvalidArgumentException("ไม่พบรายการเดินทางรหัส {$tripId}");
        }
        if ($trip['status'] !== 'in_transit') {
            throw new RuntimeException('รายการเดินทางนี้ถูกปิดทริปหรือยกเลิกไปแล้ว');
        }

        $odoStart = (int)$trip['odometer_start'];
        if ($odometerEnd < $odoStart) {
            throw new InvalidArgumentException("เลขไมล์ขากลับ ({$odometerEnd}) ต้องไม่น้อยกว่าเลขไมล์ขาไป ({$odoStart})");
        }

        $distanceKm = $odometerEnd - $odoStart;
        $retTime    = ($returnAt !== null && trim($returnAt) !== '')
            ? str_replace('T', ' ', trim($returnAt))
            : date('Y-m-d H:i:s');
        if (strlen($retTime) === 16) {
            $retTime .= ':00';
        }

        $pdo->prepare(
            "UPDATE `vehicle_trips`
             SET status = 'completed', return_at = ?, odometer_end = ?, distance_km = ?
             WHERE id = ? AND status = 'in_transit'"
        )->execute([$retTime, $odometerEnd, $distanceKm, $tripId]);

        $pdo->prepare(
            "INSERT INTO `vehicle_specs` (asset_id, mileage) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE mileage = GREATEST(COALESCE(mileage, 0), VALUES(mileage))"
        )->execute([(int)$trip['asset_id'], $odometerEnd]);

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('complete_vehicle_trip', 'vehicle_trip', $tripId, "ปิดทริปการเดินทาง ระยะทางรวม {$distanceKm} กม. (ไมล์สิ้นสุด {$odometerEnd})");
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * บันทึกการเติมเชื้อเพลิง พร้อมคำนวณอัตราสิ้นเปลือง (กม./ลิตร) เทียบกับเลขไมล์เติมครั้งก่อนอัตโนมัติ
 */
function recordVehicleFuelLog(array $data, ?int $userId = null): int
{
    global $pdo;

    $assetId = (int)($data['asset_id'] ?? 0);
    if ($assetId <= 0) {
        throw new InvalidArgumentException('กรุณาเลือกยานพาหนะ');
    }

    $fillDate = trim((string)($data['fill_date'] ?? date('Y-m-d')));
    $dt = DateTime::createFromFormat('Y-m-d', $fillDate);
    if ($fillDate === '' || !$dt || $dt->format('Y-m-d') !== $fillDate) {
        throw new InvalidArgumentException('วันที่เติมเชื้อเพลิง (fill_date) ไม่ถูกต้อง');
    }

    $odometer = (int)($data['odometer'] ?? 0);
    if ($odometer <= 0) {
        throw new InvalidArgumentException('กรุณาระบุเลขไมล์ขณะเติมเชื้อเพลิง (odometer)');
    }

    $litersStr = trim((string)($data['liters'] ?? ''));
    $totalStr  = trim((string)($data['total_cost'] ?? ''));
    if ($litersStr === '' || !preg_match('/^\d+(\.\d+)?$/', $litersStr)) {
        throw new InvalidArgumentException('ปริมาณเชื้อเพลิง (liters) ต้องเป็นตัวเลขมากกว่า 0');
    }
    $liters = bcadd($litersStr, '0', 3);
    if (bccomp($liters, '0.000', 3) <= 0) {
        throw new InvalidArgumentException('ปริมาณเชื้อเพลิง (liters) ต้องมากกว่า 0');
    }

    if ($totalStr === '' || !preg_match('/^\d+(\.\d+)?$/', $totalStr)) {
        throw new InvalidArgumentException('ยอดเงินรวม (total_cost) ต้องเป็นตัวเลขที่ถูกต้อง');
    }
    $totalCost = bcadd($totalStr, '0', 2);
    $pricePerLiter = !empty($data['price_per_liter']) && preg_match('/^\d+(\.\d+)?$/', (string)$data['price_per_liter'])
        ? bcadd((string)$data['price_per_liter'], '0', 3)
        : bcdiv($totalCost, $liters, 3);

    $station = isset($data['station_or_receipt']) && trim((string)$data['station_or_receipt']) !== ''
        ? mb_substr(trim((string)$data['station_or_receipt']), 0, 150)
        : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $prevStmt = $pdo->prepare(
            "SELECT odometer FROM `vehicle_fuel_logs`
             WHERE asset_id = ? AND odometer < ?
             ORDER BY fill_date DESC, id DESC LIMIT 1"
        );
        $prevStmt->execute([$assetId, $odometer]);
        $prevOdo = $prevStmt->fetchColumn();

        $kmPerLiter = null;
        if ($prevOdo !== false && (int)$prevOdo > 0) {
            $diffKm = $odometer - (int)$prevOdo;
            if ($diffKm > 0 && $diffKm <= 5000) {
                $kmPerLiter = bcdiv((string)$diffKm, $liters, 2);
            }
        }

        $ins = $pdo->prepare(
            "INSERT INTO `vehicle_fuel_logs`
                (asset_id, fill_date, odometer, liters, price_per_liter, total_cost, km_per_liter, station_or_receipt, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([$assetId, $fillDate, $odometer, $liters, $pricePerLiter, $totalCost, $kmPerLiter, $station, $userId]);
        $fuelId = (int)$pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO `vehicle_specs` (asset_id, mileage) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE mileage = GREATEST(COALESCE(mileage, 0), VALUES(mileage))"
        )->execute([$assetId, $odometer]);

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('record_vehicle_fuel', 'vehicle_trip', $fuelId, "บันทึกเติมเชื้อเพลิง {$liters} ลิตร ยอด {$totalCost} บาท (ไมล์ {$odometer})");
        }

        return $fuelId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * แดชบอร์ดภาพรวมยานพาหนะและรถพยาบาล EMS (รายการรถ, ผลตรวจเวรล่าสุด, ทริปการเดินทาง, ประวัติเชื้อเพลิง)
 */
function vehicleEmsDashboard(?int $assetId = null): array
{
    global $pdo;

    $fleet = vehicleFleetList();

    $whereAsset = $assetId !== null && $assetId > 0 ? ' WHERE t.asset_id = ' . (int)$assetId : '';

    $checks = $pdo->query(
        "SELECT t.*, a.asset_code, a.name AS asset_name, vs.license_plate, u.fullname AS checker_name,
                r.doc_no AS followup_repair_doc_no
         FROM `vehicle_readiness_checks` t
         JOIN `assets` a ON a.id = t.asset_id
         LEFT JOIN `vehicle_specs` vs ON vs.asset_id = t.asset_id
         LEFT JOIN `users` u ON u.id = t.checked_by
         LEFT JOIN `repairs` r ON r.id = t.followup_repair_id"
        . $whereAsset . " ORDER BY t.check_date DESC, t.id DESC LIMIT 30"
    )->fetchAll(PDO::FETCH_ASSOC);

    $trips = $pdo->query(
        "SELECT t.*, a.asset_code, a.name AS asset_name, vs.license_plate
         FROM `vehicle_trips` t
         JOIN `assets` a ON a.id = t.asset_id
         LEFT JOIN `vehicle_specs` vs ON vs.asset_id = t.asset_id"
        . $whereAsset . " ORDER BY FIELD(t.status, 'in_transit', 'completed', 'cancelled'), t.depart_at DESC, t.id DESC LIMIT 30"
    )->fetchAll(PDO::FETCH_ASSOC);

    $fuelLogs = $pdo->query(
        "SELECT t.*, a.asset_code, a.name AS asset_name, vs.license_plate, u.fullname AS recorder_name
         FROM `vehicle_fuel_logs` t
         JOIN `assets` a ON a.id = t.asset_id
         LEFT JOIN `vehicle_specs` vs ON vs.asset_id = t.asset_id
         LEFT JOIN `users` u ON u.id = t.recorded_by"
        . $whereAsset . " ORDER BY t.fill_date DESC, t.id DESC LIMIT 30"
    )->fetchAll(PDO::FETCH_ASSOC);

    $readyCount     = 0;
    $inTransitCount = 0;
    foreach ($fleet as $v) {
        if ((string)($v['latest_ready'] ?? '1') === '1' && $v['status'] === 'ใช้งานได้') {
            $readyCount++;
        }
        if (!empty($v['active_trip_id'])) {
            $inTransitCount++;
        }
    }

    return [
        'fleet'            => $fleet,
        'fleet_total'      => count($fleet),
        'ready_count'      => $readyCount,
        'in_transit_count' => $inTransitCount,
        'readiness_checks' => $checks,
        'recent_trips'     => $trips,
        'fuel_logs'        => $fuelLogs,
    ];
}
