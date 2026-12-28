<?php
/**
 * src/modules/repairs/repairs.php
 *
 * เครื่องยนต์ระบบแจ้งซ่อมอัจฉริยะ 2.0 (Smart Repair 2.0, SLA/MTTR, Handover Sign-Off & True TCO Engine)
 * - รองรับทั้งแจ้งซ่อมครุภัณฑ์ (asset), อาคารสถานที่/สาธารณูปโภค (facility), บริการไอทีทั่วไป (it_service) และซ่อมต่อเนื่องจาก PM (pm_followup)
 * - จ่ายเลขที่ใบงานซ่อมราชการ 'rep' (ซบ.NNN/2569) อัตโนมัติ
 * - บันทึกไทม์ไลน์การเปลี่ยนสถานะและมอบหมายช่างทุกขั้นตอนลง repair_status_logs
 * - ตรวจสอบความคุ้มครองประกันและสัญญา MA (Warranty/MA Cost Guard) ก่อนอนุญาตให้ลงค่าจ้างซ่อมภายนอก
 * - รองรับขั้นตอนผู้แจ้งตรวจรับงานซ่อมคืนพร้อมให้คะแนนความพึงพอใจ 1-5 ดาว (verifyRepairHandover)
 * - แก้ปัญหา N+1 Query ในหน้ารายการงานซ่อม และรวมต้นทุนซ่อมจริง (อะไหล่คลัง + ค่าแรงนอก + อะไหล่นอก) ในรายงาน True TCO
 */
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/attachments.php';
require_once __DIR__ . '/../assets/service_contracts.php';
require_once __DIR__ . '/locations.php';

const REPAIR_TYPES            = ['asset', 'facility', 'it_service', 'pm_followup'];
const REPAIR_URGENCIES        = ['ปกติ', 'ด่วน', 'ด่วนมาก'];
const REPAIR_CLINICAL_IMPACTS = ['none', 'degraded', 'patient_critical'];
const REPAIR_CLOSED_STATUSES  = ['ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก'];

/**
 * ตรวจหาใบแจ้งซ่อมที่ยังเปิดค้างอยู่ของครุภัณฑ์ชิ้นเดียวกัน เพื่อแจ้งเตือนป้องกันการแจ้งซ้ำซ้อน
 */
function findActiveDuplicateRepair(int $assetId): ?array
{
    global $pdo;

    if ($assetId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare(
        "SELECT id, doc_no, status, urgency, staff_name, problem_description, created_at
         FROM `repairs`
         WHERE asset_id = ?
           AND status NOT IN ('ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก')
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$assetId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/**
 * ซิงค์สถานะครุภัณฑ์ (assets.status) ให้สอดคล้องกับสถานะใบซ่อมทั้งหมดของครุภัณฑ์ชิ้นนั้นอย่างปลอดภัย
 * - ถ้าครุภัณฑ์จำหน่ายไปแล้ว ห้ามแตะเด็ดขาด
 * - ถ้ายังมีใบซ่อมอื่นที่เปิดค้างอยู่ ให้คงสถานะ 'ส่งซ่อม'
 * - ถ้าใบซ่อมล่าสุดจบด้วย 'ซ่อมไม่ได้' ให้ปรับเป็น 'ชำรุด' เพื่อส่งเข้าที่ปรึกษาจำหน่าย (BER Advisor)
 * - ถ้าซ่อมเสร็จหรือยกเลิกและไม่มีใบซ่อมค้างอื่น ให้คืนสถานะเป็น 'ใช้งานได้'
 */
function _syncAssetStatusFromRepairs(int $assetId, string $latestRepairStatus): void
{
    global $pdo;

    if ($assetId <= 0) {
        return;
    }

    $aStmt = $pdo->prepare("SELECT status, deleted_at FROM `assets` WHERE id = ? FOR UPDATE");
    $aStmt->execute([$assetId]);
    $asset = $aStmt->fetch(PDO::FETCH_ASSOC);
    if ($asset === false || $asset['deleted_at'] !== null || $asset['status'] === 'จำหน่าย') {
        return;
    }

    $openStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM `repairs`
         WHERE asset_id = ? AND status NOT IN ('ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก')"
    );
    $openStmt->execute([$assetId]);
    $openCount = (int)$openStmt->fetchColumn();

    if ($openCount > 0) {
        $targetStatus = 'ส่งซ่อม';
    } elseif ($latestRepairStatus === 'ซ่อมไม่ได้') {
        $targetStatus = 'ชำรุด';
    } else {
        $targetStatus = 'ใช้งานได้';
    }

    if ($asset['status'] !== $targetStatus) {
        $pdo->prepare("UPDATE `assets` SET status = ? WHERE id = ?")->execute([$targetStatus, $assetId]);
    }
}

/**
 * สร้างใบแจ้งซ่อมใหม่ (รองรับทั้งครุภัณฑ์ อาคารสถานที่/สาธารณูปโภค และบริการไอที)
 */
function createRepairTicket(array $data, ?int $userId = null): int
{
    global $pdo;

    $repairType = (string)($data['repair_type'] ?? 'asset');
    if (!in_array($repairType, REPAIR_TYPES, true)) {
        throw new InvalidArgumentException('ประเภทการแจ้งซ่อม (repair_type) ไม่ถูกต้อง');
    }

    $assetId            = !empty($data['asset_id']) ? (int)$data['asset_id'] : null;
    $facilityLocationId = !empty($data['facility_location_id']) ? (int)$data['facility_location_id'] : null;

    if ($repairType === 'asset' && $assetId === null) {
        throw new InvalidArgumentException('การแจ้งซ่อมครุภัณฑ์ต้องระบุครุภัณฑ์ที่ต้องการแจ้งซ่อม');
    }

    $problem = trim((string)($data['problem_description'] ?? ''));
    if ($problem === '') {
        throw new InvalidArgumentException('กรุณาระบุอาการเสียหรือรายละเอียดปัญหาที่ต้องการแจ้งซ่อม');
    }

    $urgency = (string)($data['urgency'] ?? 'ปกติ');
    if (!in_array($urgency, REPAIR_URGENCIES, true)) {
        $urgency = 'ปกติ';
    }

    $clinicalImpact = (string)($data['clinical_impact'] ?? 'none');
    if (!in_array($clinicalImpact, REPAIR_CLINICAL_IMPACTS, true)) {
        $clinicalImpact = 'none';
    }

    $actorId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);

    $staffName    = trim((string)($data['staff_name'] ?? ''));
    $contactPhone = isset($data['contact_phone']) && trim((string)$data['contact_phone']) !== ''
        ? mb_substr(trim((string)$data['contact_phone']), 0, 20) : null;
    $deptId       = !empty($data['department_id']) ? (int)$data['department_id'] : null;
    $deptLabel    = isset($data['department']) && trim((string)$data['department']) !== ''
        ? mb_substr(trim((string)$data['department']), 0, 255) : null;

    if ($actorId !== null && ($staffName === '' || $deptId === null)) {
        $uStmt = $pdo->prepare(
            "SELECT u.fullname, u.phone, u.department, u.department_id, d.name AS dept_name
             FROM `users` u LEFT JOIN `departments` d ON d.id = u.department_id
             WHERE u.id = ?"
        );
        $uStmt->execute([$actorId]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if ($uRow !== false) {
            if ($staffName === '') {
                $staffName = (string)$uRow['fullname'];
            }
            if ($contactPhone === null && !empty($uRow['phone'])) {
                $contactPhone = mb_substr((string)$uRow['phone'], 0, 20);
            }
            if ($deptId === null && !empty($uRow['department_id'])) {
                $deptId = (int)$uRow['department_id'];
            }
            if ($deptLabel === null) {
                $deptLabel = $uRow['dept_name'] ?: ($uRow['department'] ?: null);
            }
        }
    }
    if ($staffName === '') {
        $staffName = 'ผู้แจ้งซ่อม';
    }

    $repairLocation     = trim((string)($data['repair_location'] ?? ''));
    $modelSnapshot      = trim((string)($data['model'] ?? ''));
    $catLabelSnapshot   = trim((string)($data['asset_category_label'] ?? ''));
    $serialSnapshot     = trim((string)($data['serial_number'] ?? ''));
    $isWarrantyClaim    = !empty($data['is_warranty_claim']) ? 1 : 0;
    $serviceContractId  = !empty($data['service_contract_id']) ? (int)$data['service_contract_id'] : null;
    $vendorId           = !empty($data['vendor_id']) ? (int)$data['vendor_id'] : null;

    $fiscalYearId = !empty($data['fiscal_year_id']) ? (int)$data['fiscal_year_id'] : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        $fiscalYearId = null;
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        if ($assetId !== null) {
            $aStmt = $pdo->prepare(
                "SELECT a.*, ac.name_th AS cat_name_th, d.name AS dept_name
                 FROM `assets` a
                 LEFT JOIN `asset_categories` ac ON ac.id = a.category_id
                 LEFT JOIN `departments` d ON d.id = a.department_id
                 WHERE a.id = ? AND a.deleted_at IS NULL FOR UPDATE"
            );
            $aStmt->execute([$assetId]);
            $asset = $aStmt->fetch(PDO::FETCH_ASSOC);
            if ($asset === false) {
                throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$assetId}");
            }
            if ($asset['status'] === 'จำหน่าย') {
                throw new RuntimeException('ครุภัณฑ์รายการนี้จำหน่ายไปแล้ว ไม่สามารถเปิดใบแจ้งซ่อมได้');
            }

            if (empty($data['allow_duplicate'])) {
                $dup = findActiveDuplicateRepair($assetId);
                if ($dup !== null) {
                    $dupLabel = $dup['doc_no'] ?: ('#' . $dup['id']);
                    throw new RuntimeException(
                        "ครุภัณฑ์นี้มีใบแจ้งซ่อมที่ยังเปิดอยู่แล้ว ({$dupLabel} สถานะ: {$dup['status']}) หากต้องการเปิดใบงานแยกอีกใบกรุณายืนยันแจ้งซ้ำ"
                    );
                }
            }

            if ($modelSnapshot === '') {
                $modelSnapshot = trim($asset['name'] . (!empty($asset['model']) ? ' ' . $asset['model'] : ''));
            }
            if ($catLabelSnapshot === '') {
                $catLabelSnapshot = (string)($asset['cat_name_th'] ?: $asset['category']);
            }
            if ($serialSnapshot === '') {
                $serialSnapshot = (string)($asset['asset_code'] ?: ($asset['serial_number'] ?: ''));
            }
            if ($repairLocation === '') {
                $repairLocation = (string)($asset['location'] ?: ($asset['dept_name'] ?: 'ไม่ระบุสถานที่'));
            }
            if ($deptId === null && !empty($asset['department_id'])) {
                $deptId = (int)$asset['department_id'];
            }
            if ($deptLabel === null && !empty($asset['dept_name'])) {
                $deptLabel = (string)$asset['dept_name'];
            }

            // ตรวจสิทธิ์ประกัน/MA อัตโนมัติเพื่อผูกสัญญาถ้าอยู่ในความคุ้มครอง
            $cov = checkAssetWarrantyAndMaCoverage($assetId);
            if ($cov['cost_guard_alert'] && !array_key_exists('is_warranty_claim', $data)) {
                $isWarrantyClaim = 1;
            }
            if ($serviceContractId === null && !empty($cov['active_ma']['id'])) {
                $serviceContractId = (int)$cov['active_ma']['id'];
            }
            if ($vendorId === null && !empty($cov['active_ma']['vendor_id'])) {
                $vendorId = (int)$cov['active_ma']['vendor_id'];
            } elseif ($vendorId === null && !empty($cov['asset_vendor_id']) && $cov['under_warranty']) {
                $vendorId = (int)$cov['asset_vendor_id'];
            }
        }

        if ($facilityLocationId !== null) {
            $loc = facilityLocationGet($facilityLocationId);
            if ($loc === null) {
                throw new InvalidArgumentException("ไม่พบจุดติดตั้งอาคารสถานที่รหัส {$facilityLocationId}");
            }
            $locFull = trim(($loc['building'] ? $loc['building'] . ' ' : '') . ($loc['floor'] ? 'ชั้น ' . $loc['floor'] . ' ' : '') . $loc['room_name']);
            if ($repairLocation === '') {
                $repairLocation = $locFull;
            }
            if ($modelSnapshot === '') {
                $modelSnapshot = $loc['room_name'];
            }
            if ($catLabelSnapshot === '') {
                $catLabelSnapshot = $loc['utility_zone'] ?: 'อาคารสถานที่';
            }
            if ($serialSnapshot === '') {
                $serialSnapshot = $loc['code'];
            }
            if ($deptId === null && !empty($loc['department_id'])) {
                $deptId    = (int)$loc['department_id'];
                $deptLabel = $deptLabel ?: $loc['department_name'];
            }
        }

        if ($deptId !== null && $deptLabel === null) {
            $dStmt = $pdo->prepare("SELECT name FROM `departments` WHERE id = ?");
            $dStmt->execute([$deptId]);
            $deptLabel = $dStmt->fetchColumn() ?: null;
        }
        if ($catLabelSnapshot === '') {
            $catLabelSnapshot = ($repairType === 'it_service') ? 'บริการไอที/เครือข่าย' : 'อาคารสถานที่';
        }
        if ($modelSnapshot === '') {
            $modelSnapshot = $repairLocation !== '' ? $repairLocation : $catLabelSnapshot;
        }

        $docNo = ($fiscalYearId !== null && $fiscalYearId > 0) ? nextDocNo('rep', $fiscalYearId) : null;
        $downtimeStart = !empty($data['downtime_start'])
            ? str_replace('T', ' ', trim((string)$data['downtime_start']))
            : date('Y-m-d H:i:s');

        $ins = $pdo->prepare(
            "INSERT INTO `repairs`
                (doc_no, fiscal_year_id, repair_type, asset_id, facility_location_id, department_id,
                 staff_name, contact_phone, department, repair_location, model, asset_category_label,
                 serial_number, urgency, clinical_impact, problem_description, status,
                 vendor_id, is_warranty_claim, service_contract_id, downtime_start, user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'รอดำเนินการ', ?, ?, ?, ?, ?)"
        );
        $ins->execute([
            $docNo, $fiscalYearId, $repairType, $assetId, $facilityLocationId, $deptId,
            mb_substr($staffName, 0, 255), $contactPhone, $deptLabel, mb_substr($repairLocation, 0, 255),
            mb_substr($modelSnapshot, 0, 255), mb_substr($catLabelSnapshot, 0, 100),
            mb_substr($serialSnapshot, 0, 100), $urgency, $clinicalImpact, $problem,
            $vendorId, $isWarrantyClaim, $serviceContractId, $downtimeStart, $actorId,
        ]);
        $repairId = (int)$pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO `repair_status_logs` (repair_id, from_status, to_status, actor_user_id, note)
             VALUES (?, NULL, 'รอดำเนินการ', ?, ?)"
        )->execute([$repairId, $actorId, mb_substr('เปิดใบแจ้งซ่อม: ' . $problem, 0, 500)]);

        if ($assetId !== null && empty($data['skip_asset_status_sync'])) {
            _syncAssetStatusFromRepairs($assetId, 'รอดำเนินการ');
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            $label = $docNo ?: "#{$repairId}";
            logAudit('create_repair', 'repair', $repairId, "เปิดใบแจ้งซ่อม {$label} ({$modelSnapshot}) ความเร่งด่วน: {$urgency}");
        }

        return $repairId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * อัปเดตสถานะ มอบหมายช่าง บันทึกการซ่อม ต้นทุนซ่อมภายนอก และซิงค์สถานะครุภัณฑ์อย่างปลอดภัย
 */
function updateRepairStatus(int $repairId, array $data, ?int $actorUserId = null): void
{
    global $pdo;

    $actorId = $actorUserId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM `repairs` WHERE id = ? FOR UPDATE");
        $stmt->execute([$repairId]);
        $cur = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($cur === false) {
            throw new InvalidArgumentException("ไม่พบใบแจ้งซ่อมรหัส {$repairId}");
        }

        $validStatuses = function_exists('repairStatuses')
            ? repairStatuses(true)
            : ['รอดำเนินการ', 'รับงานแล้ว', 'กำลังซ่อม', 'รออะไหล่', 'ส่งต่อภายนอก', 'รอตรวจรับงาน', 'ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก'];

        $newStatus = isset($data['status']) && trim((string)$data['status']) !== ''
            ? trim((string)$data['status'])
            : $cur['status'];
        if (!in_array($newStatus, $validStatuses, true)) {
            throw new InvalidArgumentException("สถานะงานซ่อม '{$newStatus}' ไม่ถูกต้อง");
        }

        $assignedUserId = array_key_exists('assigned_user_id', $data)
            ? (!empty($data['assigned_user_id']) ? (int)$data['assigned_user_id'] : null)
            : ($cur['assigned_user_id'] !== null ? (int)$cur['assigned_user_id'] : null);
        $assignedTo = array_key_exists('assigned_to', $data)
            ? (trim((string)$data['assigned_to']) !== '' ? mb_substr(trim((string)$data['assigned_to']), 0, 255) : null)
            : $cur['assigned_to'];

        if ($assignedUserId !== null && (!array_key_exists('assigned_to', $data) || $assignedTo === null)) {
            $uStmt = $pdo->prepare("SELECT fullname FROM `users` WHERE id = ?");
            $uStmt->execute([$assignedUserId]);
            $uName = $uStmt->fetchColumn();
            if ($uName !== false) {
                $assignedTo = (string)$uName;
            }
        }

        $vendorId = array_key_exists('vendor_id', $data)
            ? (!empty($data['vendor_id']) ? (int)$data['vendor_id'] : null)
            : ($cur['vendor_id'] !== null ? (int)$cur['vendor_id'] : null);
        $externalVendor = array_key_exists('external_vendor', $data)
            ? (trim((string)$data['external_vendor']) !== '' ? mb_substr(trim((string)$data['external_vendor']), 0, 255) : null)
            : $cur['external_vendor'];

        if ($vendorId !== null && (!array_key_exists('external_vendor', $data) || $externalVendor === null)) {
            $vStmt = $pdo->prepare("SELECT name FROM `vendors` WHERE id = ?");
            $vStmt->execute([$vendorId]);
            $vName = $vStmt->fetchColumn();
            if ($vName !== false) {
                $externalVendor = (string)$vName;
            }
        }

        $isWarrantyClaim = array_key_exists('is_warranty_claim', $data)
            ? (!empty($data['is_warranty_claim']) ? 1 : 0)
            : (int)$cur['is_warranty_claim'];
        $serviceContractId = array_key_exists('service_contract_id', $data)
            ? (!empty($data['service_contract_id']) ? (int)$data['service_contract_id'] : null)
            : ($cur['service_contract_id'] !== null ? (int)$cur['service_contract_id'] : null);

        $extLabor = array_key_exists('external_labor_cost', $data) && $data['external_labor_cost'] !== '' && $data['external_labor_cost'] !== null
            ? bcadd((string)$data['external_labor_cost'], '0', 2)
            : bcadd((string)($cur['external_labor_cost'] ?? '0'), '0', 2);
        $extParts = array_key_exists('external_parts_cost', $data) && $data['external_parts_cost'] !== '' && $data['external_parts_cost'] !== null
            ? bcadd((string)$data['external_parts_cost'], '0', 2)
            : bcadd((string)($cur['external_parts_cost'] ?? '0'), '0', 2);

        if (bccomp($extLabor, '0.00', 2) < 0 || bccomp($extParts, '0.00', 2) < 0) {
            throw new InvalidArgumentException('ค่าแรงหรือค่าอะไหล่ซ่อมภายนอกต้องไม่ติดลบ');
        }

        $extTotal = bcadd($extLabor, $extParts, 2);

        // Warranty / MA Cost Guard: ป้องกันการเบิกจ่ายค่าซ่อมภายนอกโดยเผลอขณะครุภัณฑ์อยู่ในระยะประกันหรือสัญญา MA
        if ($isWarrantyClaim === 1 && bccomp($extTotal, '0.00', 2) > 0 && empty($data['confirm_override_warranty_cost'])) {
            throw new InvalidArgumentException(
                'ใบงานนี้ระบุเป็นการเคลมในระยะรับประกัน/สัญญา MA หากมีค่าใช้จ่ายส่วนเกินนอกเงื่อนไขประกัน กรุณาปลดติ๊กเคลมประกันหรือยืนยันการเบิกจ่ายนอกประกัน'
            );
        }

        if (array_key_exists('estimated_cost', $data)) {
            $estimatedCost = ($data['estimated_cost'] !== '' && $data['estimated_cost'] !== null)
                ? bcadd((string)$data['estimated_cost'], '0', 2)
                : (bccomp($extTotal, '0.00', 2) > 0 ? $extTotal : null);
        } elseif (bccomp($extTotal, '0.00', 2) > 0) {
            $estimatedCost = $extTotal;
        } else {
            $estimatedCost = $cur['estimated_cost'];
        }

        $repairNotes = array_key_exists('repair_notes', $data) ? trim((string)$data['repair_notes']) : $cur['repair_notes'];
        $rootCause   = array_key_exists('root_cause', $data)
            ? (trim((string)$data['root_cause']) !== '' ? mb_substr(trim((string)$data['root_cause']), 0, 255) : null)
            : $cur['root_cause'];

        $now = date('Y-m-d H:i:s');
        $acknowledgedAt = $cur['acknowledged_at'];
        if ($acknowledgedAt === null && $newStatus !== 'รอดำเนินการ' && $newStatus !== 'ยกเลิก') {
            $acknowledgedAt = $now;
        }

        $startedAt = $cur['started_at'];
        if ($startedAt === null && in_array($newStatus, ['กำลังซ่อม', 'ส่งต่อภายนอก', 'รอตรวจรับงาน', 'ซ่อมเสร็จ'], true)) {
            $startedAt = $now;
        }

        $completedAt = $cur['completed_at'];
        $downtimeEnd = $cur['downtime_end'];
        if (in_array($newStatus, ['รอตรวจรับงาน', 'ซ่อมเสร็จ', 'ซ่อมไม่ได้'], true)) {
            if ($completedAt === null) {
                $completedAt = $now;
            }
            if ($downtimeEnd === null) {
                $downtimeEnd = !empty($data['downtime_end']) ? str_replace('T', ' ', trim((string)$data['downtime_end'])) : $now;
            }
        } elseif (!in_array($newStatus, REPAIR_CLOSED_STATUSES, true)) {
            // กรณีเปิดงานซ่อมกลับมาทำต่อ
            $completedAt = null;
            $downtimeEnd = null;
        }

        $upd = $pdo->prepare(
            "UPDATE `repairs`
             SET status = ?, assigned_to = ?, assigned_user_id = ?, repair_notes = ?, root_cause = ?,
                 estimated_cost = ?, external_labor_cost = ?, external_parts_cost = ?,
                 external_vendor = ?, vendor_id = ?, is_warranty_claim = ?, service_contract_id = ?,
                 acknowledged_at = ?, started_at = ?, completed_at = ?, downtime_end = ?
             WHERE id = ?"
        );
        $upd->execute([
            $newStatus, $assignedTo, $assignedUserId, $repairNotes, $rootCause,
            $estimatedCost, $extLabor, $extParts,
            $externalVendor, $vendorId, $isWarrantyClaim, $serviceContractId,
            $acknowledgedAt, $startedAt, $completedAt, $downtimeEnd,
            $repairId,
        ]);

        $logNote = isset($data['timeline_note']) && trim((string)$data['timeline_note']) !== ''
            ? trim((string)$data['timeline_note'])
            : ($repairNotes !== (string)$cur['repair_notes'] && $repairNotes !== '' ? $repairNotes : null);

        if ($newStatus !== $cur['status'] || (int)$assignedUserId !== (int)$cur['assigned_user_id'] || $logNote !== null) {
            $pdo->prepare(
                "INSERT INTO `repair_status_logs`
                    (repair_id, from_status, to_status, actor_user_id, assigned_user_id, note)
                 VALUES (?, ?, ?, ?, ?, ?)"
            )->execute([
                $repairId,
                $cur['status'],
                $newStatus,
                $actorId,
                $assignedUserId,
                $logNote !== null ? mb_substr($logNote, 0, 500) : null,
            ]);
        }

        if (!empty($cur['asset_id'])) {
            _syncAssetStatusFromRepairs((int)$cur['asset_id'], $newStatus);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            $label = $cur['doc_no'] ?: "#{$repairId}";
            logAudit('update_repair_status', 'repair', $repairId, "อัปเดตงานซ่อม {$label}: {$cur['status']} -> {$newStatus}");
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ผู้แจ้งซ่อม/หัวหน้าหอผู้ป่วยตรวจรับงานซ่อมคืน (Requester Handover Sign-Off & Satisfaction Rating)
 * - decision = 'accept': ปิดใบงานเป็น 'ซ่อมเสร็จ', บันทึกคะแนนความพึงพอใจ 1-5 และคืนสถานะครุภัณฑ์เป็น 'ใช้งานได้'
 * - decision = 'reject': ตีกลับให้ช่างแก้ไขต่อ ('กำลังซ่อม') พร้อมเหตุผล และคงสถานะครุภัณฑ์เป็น 'ส่งซ่อม'
 */
function verifyRepairHandover(
    int $repairId,
    string $decision,
    ?int $satisfactionScore = null,
    ?string $note = null,
    ?int $userId = null
): void {
    global $pdo;

    if (!in_array($decision, ['accept', 'reject'], true)) {
        throw new InvalidArgumentException("ผลการตรวจรับงานซ่อมต้องเป็น 'accept' หรือ 'reject' เท่านั้น");
    }

    if ($satisfactionScore !== null && ($satisfactionScore < 1 || $satisfactionScore > 5)) {
        throw new InvalidArgumentException('คะแนนความพึงพอใจต้องอยู่ระหว่าง 1 ถึง 5');
    }

    $actorId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM `repairs` WHERE id = ? FOR UPDATE");
        $stmt->execute([$repairId]);
        $cur = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($cur === false) {
            throw new InvalidArgumentException("ไม่พบใบแจ้งซ่อมรหัส {$repairId}");
        }
        if (in_array($cur['status'], ['ซ่อมไม่ได้', 'ยกเลิก'], true)) {
            throw new RuntimeException("ใบแจ้งซ่อมสถานะ '{$cur['status']}' ไม่สามารถตรวจรับงานซ่อมได้");
        }

        $cleanNote = ($note !== null && trim($note) !== '') ? mb_substr(trim($note), 0, 500) : null;

        if ($decision === 'accept') {
            $targetStatus = 'ซ่อมเสร็จ';
            $pdo->prepare(
                "UPDATE `repairs`
                 SET status = 'ซ่อมเสร็จ',
                     completed_at = COALESCE(completed_at, NOW()),
                     downtime_end = COALESCE(downtime_end, NOW()),
                     verified_by = ?,
                     verified_at = NOW(),
                     satisfaction_score = COALESCE(?, satisfaction_score)
                 WHERE id = ?"
            )->execute([$actorId, $satisfactionScore, $repairId]);

            $logMsg = 'ผู้แจ้งตรวจรับงานซ่อมเรียบร้อย'
                . ($satisfactionScore !== null ? " (ความพึงพอใจ {$satisfactionScore}/5)" : '')
                . ($cleanNote ? " — {$cleanNote}" : '');
        } else {
            if ($cleanNote === null) {
                throw new InvalidArgumentException('กรณีตีกลับงานซ่อม กรุณาระบุอาการที่ยังไม่เรียบร้อยเพื่อให้ช่างแก้ไขต่อ');
            }
            $targetStatus = 'กำลังซ่อม';
            $pdo->prepare(
                "UPDATE `repairs`
                 SET status = 'กำลังซ่อม',
                     completed_at = NULL,
                     downtime_end = NULL,
                     verified_by = NULL,
                     verified_at = NULL
                 WHERE id = ?"
            )->execute([$repairId]);

            $logMsg = 'ผู้แจ้งตีกลับให้แก้ไขเพิ่มเติม: ' . $cleanNote;
        }

        $pdo->prepare(
            "INSERT INTO `repair_status_logs` (repair_id, from_status, to_status, actor_user_id, assigned_user_id, note)
             VALUES (?, ?, ?, ?, ?, ?)"
        )->execute([
            $repairId,
            $cur['status'],
            $targetStatus,
            $actorId,
            $cur['assigned_user_id'],
            mb_substr($logMsg, 0, 500),
        ]);

        if (!empty($cur['asset_id'])) {
            _syncAssetStatusFromRepairs((int)$cur['asset_id'], $targetStatus);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            $verb = ($decision === 'accept') ? 'ตรวจรับงานซ่อมผ่าน' : 'ตีกลับงานซ่อมให้แก้ไข';
            logAudit('verify_repair_handover', 'repair', $repairId, "{$verb} ใบงาน " . ($cur['doc_no'] ?: "#{$repairId}"));
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ประวัติไทม์ไลน์การเปลี่ยนสถานะของใบแจ้งซ่อม 1 ใบ (เก่าไปใหม่)
 */
function repairTimeline(int $repairId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT l.*,
                au.fullname AS actor_name,
                tu.fullname AS assigned_user_name
         FROM `repair_status_logs` l
         LEFT JOIN `users` au ON au.id = l.actor_user_id
         LEFT JOIN `users` tu ON tu.id = l.assigned_user_id
         WHERE l.repair_id = ?
         ORDER BY l.created_at ASC, l.id ASC"
    );
    $stmt->execute([$repairId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * โหลดใบเบิกอะไหล่และต้นทุนอะไหล่จริงจากคลังวัสดุแบบ Batch สำหรับชุด repair_id (ป้องกัน N+1 Query 100%)
 *
 * @param int[] $repairIds
 * @return array<int, array{parts_cost: string, requisitions: array}>
 */
function _batchLoadRepairPartsData(array $repairIds): array
{
    global $pdo;

    $ids = array_values(array_unique(array_filter(array_map('intval', $repairIds), fn($v) => $v > 0)));
    if (!$ids) {
        return [];
    }

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT req.id AS requisition_id, req.repair_id, req.doc_no, req.status, req.requested_date,
                w.name_th AS warehouse_name,
                COALESCE(SUM(
                    (COALESCE(rqi.qty, 0) - COALESCE((
                        SELECT SUM(sri.qty) FROM `stock_return_items` sri WHERE sri.requisition_issue_id = rqi.id
                    ), 0)) * COALESCE(rqi.unit_cost, 0)
                ), 0) AS req_parts_cost
         FROM `requisitions` req
         LEFT JOIN `warehouses` w ON w.id = req.warehouse_id
         LEFT JOIN `requisition_items` reqi ON reqi.requisition_id = req.id
         LEFT JOIN `requisition_issues` rqi ON rqi.requisition_item_id = reqi.id
         WHERE req.repair_id IN ({$ph})
         GROUP BY req.id
         ORDER BY req.id ASC"
    );
    $stmt->execute($ids);

    $map = [];
    foreach ($ids as $rid) {
        $map[$rid] = ['parts_cost' => '0.00', 'requisitions' => []];
    }

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rid  = (int)$row['repair_id'];
        $cost = bcadd((string)$row['req_parts_cost'], '0', 2);
        $row['req_parts_cost'] = $cost;
        $map[$rid]['requisitions'][] = $row;
        $map[$rid]['parts_cost'] = bcadd($map[$rid]['parts_cost'], $cost, 2);
    }

    return $map;
}

/**
 * ดึงข้อมูลใบแจ้งซ่อม 1 ใบแบบครบวงจร (พร้อมไทม์ไลน์, รูปแนบก่อน-หลังซ่อม, ใบเบิกอะไหล่คลัง, ประกัน/MA และเครื่องสำรอง)
 */
function repairGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT r.*,
                a.asset_code, a.name AS asset_name, a.category AS asset_category, a.price AS asset_price,
                a.warranty_expiry AS asset_warranty_expiry, a.status AS current_asset_status,
                fl.code AS facility_code, fl.building AS facility_building, fl.floor AS facility_floor,
                fl.room_name AS facility_room_name, fl.utility_zone,
                d.name AS department_ref_name,
                tu.fullname AS assigned_user_fullname,
                vu.fullname AS verified_by_fullname,
                v.name AS vendor_ref_name, v.phone AS vendor_ref_phone,
                al.doc_no AS replacement_loan_doc_no, al.asset_id AS replacement_asset_id,
                ra.asset_code AS replacement_asset_code, ra.name AS replacement_asset_name
         FROM `repairs` r
         LEFT JOIN `assets` a ON a.id = r.asset_id
         LEFT JOIN `facility_locations` fl ON fl.id = r.facility_location_id
         LEFT JOIN `departments` d ON d.id = r.department_id
         LEFT JOIN `users` tu ON tu.id = r.assigned_user_id
         LEFT JOIN `users` vu ON vu.id = r.verified_by
         LEFT JOIN `vendors` v ON v.id = r.vendor_id
         LEFT JOIN `asset_loans` al ON al.id = r.replacement_loan_id
         LEFT JOIN `assets` ra ON ra.id = al.asset_id
         WHERE r.id = ?"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    $partsMap = _batchLoadRepairPartsData([$id]);
    $partsCost = $partsMap[$id]['parts_cost'] ?? '0.00';
    $extSum = bcadd(
        bcadd((string)($row['external_labor_cost'] ?? '0'), '0', 2),
        bcadd((string)($row['external_parts_cost'] ?? '0'), '0', 2),
        2
    );
    $estCost = bcadd((string)($row['estimated_cost'] ?? '0'), '0', 2);
    $effExt  = bccomp($extSum, '0.00', 2) > 0
        ? $extSum
        : ((bccomp($partsCost, '0.00', 2) === 0 && bccomp($estCost, '0.00', 2) > 0) ? $estCost : '0.00');

    $row['parts_requisitions']     = $partsMap[$id]['requisitions'] ?? [];
    $row['actual_parts_cost']      = $partsCost;
    $row['effective_external_cost']= $effExt;
    $row['true_repair_cost']       = bcadd($partsCost, $effExt, 2);
    $row['timeline']               = repairTimeline($id);
    $row['attachments']            = listAttachments('repair', $id);
    $row['warranty_coverage']      = !empty($row['asset_id'])
        ? checkAssetWarrantyAndMaCoverage((int)$row['asset_id'])
        : null;

    return $row;
}

/**
 * รายการใบแจ้งซ่อมทั้งหมด โหลดใบเบิกอะไหล่และต้นทุนอะไหล่จริงแบบ Batch ใน 1 Query (Zero N+1)
 */
function repairList(array $filters = []): array
{
    global $pdo;

    $where  = ['1=1'];
    $params = [];

    if (!empty($filters['status'])) {
        if ($filters['status'] === 'open') {
            $where[] = "r.status NOT IN ('ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก')";
        } else {
            $where[]  = 'r.status = ?';
            $params[] = (string)$filters['status'];
        }
    }
    if (!empty($filters['repair_type'])) {
        $where[]  = 'r.repair_type = ?';
        $params[] = (string)$filters['repair_type'];
    }
    if (!empty($filters['urgency'])) {
        $where[]  = 'r.urgency = ?';
        $params[] = (string)$filters['urgency'];
    }
    if (!empty($filters['department_id'])) {
        $where[]  = 'r.department_id = ?';
        $params[] = (int)$filters['department_id'];
    }
    if (!empty($filters['assigned_user_id'])) {
        $where[]  = 'r.assigned_user_id = ?';
        $params[] = (int)$filters['assigned_user_id'];
    }
    if (!empty($filters['user_id'])) {
        $where[]  = 'r.user_id = ?';
        $params[] = (int)$filters['user_id'];
    }
    if (!empty($filters['date_from'])) {
        $where[]  = 'DATE(r.created_at) >= ?';
        $params[] = (string)$filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
        $where[]  = 'DATE(r.created_at) <= ?';
        $params[] = (string)$filters['date_to'];
    }
    if (!empty($filters['search'])) {
        $kw       = '%' . trim((string)$filters['search']) . '%';
        $where[]  = '(r.doc_no LIKE ? OR r.model LIKE ? OR r.serial_number LIKE ? OR r.problem_description LIKE ? OR r.staff_name LIKE ? OR r.repair_location LIKE ? OR a.asset_code LIKE ?)';
        for ($i = 0; $i < 7; $i++) {
            $params[] = $kw;
        }
    }

    $limitSql = '';
    if (!empty($filters['limit'])) {
        $limit    = max(1, min(2000, (int)$filters['limit']));
        $offset   = !empty($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
        $limitSql = " LIMIT {$offset}, {$limit}";
    }

    $stmt = $pdo->prepare(
        "SELECT r.*,
                a.asset_code, a.name AS asset_name, a.warranty_expiry AS asset_warranty_expiry,
                fl.code AS facility_code, fl.room_name AS facility_room_name,
                COALESCE(d.name, r.department) AS effective_department_name,
                COALESCE(tu.fullname, r.assigned_to) AS effective_assigned_to,
                TIMESTAMPDIFF(HOUR, r.created_at, COALESCE(r.completed_at, NOW())) AS age_hours
         FROM `repairs` r
         LEFT JOIN `assets` a ON a.id = r.asset_id
         LEFT JOIN `facility_locations` fl ON fl.id = r.facility_location_id
         LEFT JOIN `departments` d ON d.id = r.department_id
         LEFT JOIN `users` tu ON tu.id = r.assigned_user_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY
            CASE WHEN r.status NOT IN ('ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก') THEN 0 ELSE 1 END ASC,
            FIELD(r.urgency, 'ด่วนมาก', 'ด่วน', 'ปกติ') ASC,
            r.created_at DESC, r.id DESC" . $limitSql
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $partsMap = _batchLoadRepairPartsData(array_map(fn($r) => (int)$r['id'], $rows));

    foreach ($rows as &$r) {
        $rid       = (int)$r['id'];
        $partsCost = $partsMap[$rid]['parts_cost'] ?? '0.00';
        $extSum    = bcadd(
            bcadd((string)($r['external_labor_cost'] ?? '0'), '0', 2),
            bcadd((string)($r['external_parts_cost'] ?? '0'), '0', 2),
            2
        );
        $estCost   = bcadd((string)($r['estimated_cost'] ?? '0'), '0', 2);
        $effExt    = bccomp($extSum, '0.00', 2) > 0
            ? $extSum
            : ((bccomp($partsCost, '0.00', 2) === 0 && bccomp($estCost, '0.00', 2) > 0) ? $estCost : '0.00');

        $r['parts_requisitions']      = $partsMap[$rid]['requisitions'] ?? [];
        $r['actual_parts_cost']       = $partsCost;
        $r['effective_external_cost'] = $effExt;
        $r['true_repair_cost']        = bcadd($partsCost, $effExt, 2);
    }
    unset($r);

    return $rows;
}

/**
 * ตัวชี้วัด SLA, MTTA (เวลารับงานเฉลี่ย) และ MTTR (เวลาซ่อมเสร็จเฉลี่ย) สำหรับศูนย์บัญชาการงานซ่อมและมาตรฐาน HA
 * เกณฑ์ SLA มาตรฐานโรงพยาบาล: ด่วนมาก <= 4 ชม., ด่วน <= 24 ชม., ปกติ <= 72 ชม.
 */
function repairSlaAndMttrMetrics(array $filters = []): array
{
    global $pdo;

    $where  = ["status != 'ยกเลิก'"];
    $params = [];

    if (!empty($filters['date_from'])) {
        $where[]  = 'DATE(created_at) >= ?';
        $params[] = (string)$filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
        $where[]  = 'DATE(created_at) <= ?';
        $params[] = (string)$filters['date_to'];
    }

    $stmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_tickets,
            SUM(CASE WHEN status = 'รอดำเนินการ' THEN 1 ELSE 0 END) AS pending_new_count,
            SUM(CASE WHEN status IN ('รับงานแล้ว','กำลังซ่อม','รออะไหล่','ส่งต่อภายนอก') THEN 1 ELSE 0 END) AS in_progress_count,
            SUM(CASE WHEN status = 'รอตรวจรับงาน' THEN 1 ELSE 0 END) AS waiting_handover_count,
            SUM(CASE WHEN status = 'ซ่อมเสร็จ' THEN 1 ELSE 0 END) AS completed_count,
            SUM(CASE WHEN status = 'ซ่อมไม่ได้' THEN 1 ELSE 0 END) AS unrepairable_count,
            SUM(CASE WHEN status NOT IN ('ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก') AND clinical_impact = 'patient_critical' THEN 1 ELSE 0 END) AS open_critical_count,
            SUM(CASE
                WHEN status NOT IN ('ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก') AND (
                    (urgency = 'ด่วนมาก' AND TIMESTAMPDIFF(HOUR, created_at, NOW()) > 4) OR
                    (urgency = 'ด่วน' AND TIMESTAMPDIFF(HOUR, created_at, NOW()) > 24) OR
                    (urgency = 'ปกติ' AND TIMESTAMPDIFF(HOUR, created_at, NOW()) > 72)
                ) THEN 1 ELSE 0 END) AS open_sla_breached_count,
            ROUND(AVG(CASE WHEN acknowledged_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, created_at, acknowledged_at) / 60.0 END), 2) AS avg_mtta_hours,
            ROUND(AVG(CASE WHEN completed_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, created_at, completed_at) / 60.0 END), 2) AS avg_mttr_hours,
            ROUND(AVG(satisfaction_score), 2) AS avg_satisfaction_score,
            SUM(CASE
                WHEN completed_at IS NOT NULL AND (
                    (urgency = 'ด่วนมาก' AND TIMESTAMPDIFF(HOUR, created_at, completed_at) <= 4) OR
                    (urgency = 'ด่วน' AND TIMESTAMPDIFF(HOUR, created_at, completed_at) <= 24) OR
                    (urgency = 'ปกติ' AND TIMESTAMPDIFF(HOUR, created_at, completed_at) <= 72)
                ) THEN 1 ELSE 0 END) AS closed_within_sla_count,
            SUM(CASE WHEN completed_at IS NOT NULL THEN 1 ELSE 0 END) AS closed_with_time_count
         FROM `repairs`
         WHERE " . implode(' AND ', $where)
    );
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $closedTotal = (int)($row['closed_with_time_count'] ?? 0);
    $withinSla   = (int)($row['closed_within_sla_count'] ?? 0);
    $slaPct      = $closedTotal > 0 ? round(($withinSla * 100.0) / $closedTotal, 1) : 100.0;

    return [
        'total_tickets'           => (int)($row['total_tickets'] ?? 0),
        'pending_new_count'       => (int)($row['pending_new_count'] ?? 0),
        'in_progress_count'       => (int)($row['in_progress_count'] ?? 0),
        'waiting_handover_count'  => (int)($row['waiting_handover_count'] ?? 0),
        'completed_count'         => (int)($row['completed_count'] ?? 0),
        'unrepairable_count'      => (int)($row['unrepairable_count'] ?? 0),
        'open_critical_count'     => (int)($row['open_critical_count'] ?? 0),
        'open_sla_breached_count' => (int)($row['open_sla_breached_count'] ?? 0),
        'avg_mtta_hours'          => $row['avg_mtta_hours'] !== null ? (float)$row['avg_mtta_hours'] : 0.0,
        'avg_mttr_hours'          => $row['avg_mttr_hours'] !== null ? (float)$row['avg_mttr_hours'] : 0.0,
        'avg_satisfaction_score'  => $row['avg_satisfaction_score'] !== null ? (float)$row['avg_satisfaction_score'] : 0.0,
        'sla_pass_percent'        => $slaPct,
    ];
}

/**
 * รายงานต้นทุนงานซ่อมที่แท้จริง (True Total Cost of Ownership — True TCO Report)
 * รวมต้นทุนอะไหล่ที่เบิกจ่ายจากคลังวัสดุจริง (requisition_issues หักรับคืน) + ค่าแรงซ่อมภายนอก + ค่าอะไหล่ภายนอก
 * โดยไม่ตกหล่นงานซ่อมที่เบิกอะไหล่จากคลังอย่างเดียวแต่ไม่ได้กรอก estimated_cost (แก้จุดบอดเดิมของ repair_cost_report.php)
 */
function repairTrueTcoReport(array $filters = []): array
{
    global $pdo;

    $where  = ["r.status != 'ยกเลิก'"];
    $params = [];

    if (!empty($filters['fiscal_year_id'])) {
        $fyStmt = $pdo->prepare("SELECT date_start, date_end FROM `fiscal_years` WHERE id = ?");
        $fyStmt->execute([(int)$filters['fiscal_year_id']]);
        $fyRow = $fyStmt->fetch(PDO::FETCH_ASSOC);
        if ($fyRow !== false) {
            $where[]  = 'DATE(r.created_at) BETWEEN ? AND ?';
            $params[] = $fyRow['date_start'];
            $params[] = $fyRow['date_end'];
        }
    }
    if (!empty($filters['date_from'])) {
        $where[]  = 'DATE(r.created_at) >= ?';
        $params[] = (string)$filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
        $where[]  = 'DATE(r.created_at) <= ?';
        $params[] = (string)$filters['date_to'];
    }
    if (!empty($filters['department_id'])) {
        $where[]  = 'r.department_id = ?';
        $params[] = (int)$filters['department_id'];
    }
    if (!empty($filters['category'])) {
        $where[]  = 'a.category = ?';
        $params[] = (string)$filters['category'];
    }

    $stmt = $pdo->prepare(
        "SELECT r.id, r.doc_no, r.repair_type, r.asset_id, r.status, r.model, r.serial_number,
                r.asset_category_label, r.estimated_cost, r.external_labor_cost, r.external_parts_cost,
                r.external_vendor, r.is_warranty_claim, r.created_at, r.completed_at,
                COALESCE(d.name, r.department, 'ไม่ระบุหน่วยงาน') AS department_name,
                a.asset_code, a.name AS asset_name, a.category AS asset_category, a.price AS asset_price
         FROM `repairs` r
         LEFT JOIN `assets` a ON a.id = r.asset_id
         LEFT JOIN `departments` d ON d.id = r.department_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY r.created_at DESC, r.id DESC"
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $partsMap = _batchLoadRepairPartsData(array_map(fn($r) => (int)$r['id'], $rows));

    $grandWarehouseParts = '0.00';
    $grandExternalLabor  = '0.00';
    $grandExternalParts  = '0.00';
    $grandLegacyEst      = '0.00';
    $grandEstimated      = '0.00';
    $grandTrueTco        = '0.00';
    $warrantyClaimCount  = 0;

    $knownCats    = function_exists('assetCategories') ? assetCategories() : [];
    $byDepartment = [];
    $byCategory   = [];
    $costedRows   = [];

    foreach ($rows as $r) {
        $rid       = (int)$r['id'];
        $whParts   = $partsMap[$rid]['parts_cost'] ?? '0.00';
        $extLabor  = bcadd((string)($r['external_labor_cost'] ?? '0'), '0', 2);
        $extParts  = bcadd((string)($r['external_parts_cost'] ?? '0'), '0', 2);
        $extSplit  = bcadd($extLabor, $extParts, 2);
        $estCost   = bcadd((string)($r['estimated_cost'] ?? '0'), '0', 2);

        $legacyFallback = '0.00';
        if (bccomp($extSplit, '0.00', 2) === 0 && bccomp($whParts, '0.00', 2) === 0 && bccomp($estCost, '0.00', 2) > 0) {
            $legacyFallback = $estCost;
        }

        $trueCost = bcadd($whParts, bcadd($extSplit, $legacyFallback, 2), 2);
        if ((int)$r['is_warranty_claim'] === 1) {
            $warrantyClaimCount++;
        }

        $r['warehouse_parts_cost'] = $whParts;
        $r['legacy_external_cost'] = $legacyFallback;
        $r['true_repair_cost']     = $trueCost;

        if (!empty($filters['costed_only']) && bccomp($trueCost, '0.00', 2) === 0) {
            continue;
        }

        $grandWarehouseParts = bcadd($grandWarehouseParts, $whParts, 2);
        $grandExternalLabor  = bcadd($grandExternalLabor, $extLabor, 2);
        $grandExternalParts  = bcadd($grandExternalParts, $extParts, 2);
        $grandLegacyEst      = bcadd($grandLegacyEst, $legacyFallback, 2);
        $grandEstimated      = bcadd($grandEstimated, $estCost, 2);
        $grandTrueTco        = bcadd($grandTrueTco, $trueCost, 2);

        $deptKey = (string)$r['department_name'];
        if (!isset($byDepartment[$deptKey])) {
            $byDepartment[$deptKey] = [
                'department_name'      => $deptKey,
                'repair_count'         => 0,
                'warehouse_parts_cost' => '0.00',
                'external_cost'        => '0.00',
                'estimated_cost'       => '0.00',
                'true_tco'             => '0.00',
            ];
        }
        $byDepartment[$deptKey]['repair_count']++;
        $byDepartment[$deptKey]['warehouse_parts_cost'] = bcadd($byDepartment[$deptKey]['warehouse_parts_cost'], $whParts, 2);
        $byDepartment[$deptKey]['external_cost']        = bcadd($byDepartment[$deptKey]['external_cost'], bcadd($extSplit, $legacyFallback, 2), 2);
        $byDepartment[$deptKey]['estimated_cost']       = bcadd($byDepartment[$deptKey]['estimated_cost'], $estCost, 2);
        $byDepartment[$deptKey]['true_tco']             = bcadd($byDepartment[$deptKey]['true_tco'], $trueCost, 2);

        // จัดกลุ่มตามหมวดครุภัณฑ์จริง (a.category) หรือประเภทระบบงาน (repair_type) แทนชื่อรุ่นรายเครื่อง
        $rawAssetCat = trim((string)($r['asset_category'] ?? ''));
        $rawCatLabel = trim((string)($r['asset_category_label'] ?? ''));
        $repType     = (string)($r['repair_type'] ?? 'asset');

        if ($rawAssetCat !== '' && function_exists('assetCategoryMeta')) {
            $cm       = assetCategoryMeta($rawAssetCat);
            $catKey   = 'cat:' . $rawAssetCat;
            $catLabel = (string)$cm['label'];
        } elseif ($repType === 'facility') {
            $catKey   = 'type:facility';
            $catLabel = 'อาคารสถานที่ / สาธารณูปโภค';
        } elseif ($repType === 'it_service') {
            $catKey   = 'type:it_service';
            $catLabel = 'บริการระบบ IT / เครือข่าย';
        } elseif ($repType === 'pm_followup') {
            $catKey   = 'type:pm_followup';
            $catLabel = 'งานต่อเนื่อง PM / สอบเทียบ';
        } elseif ($rawCatLabel !== '' && isset($knownCats[$rawCatLabel]) && function_exists('assetCategoryMeta')) {
            $cm       = assetCategoryMeta($rawCatLabel);
            $catKey   = 'cat:' . $rawCatLabel;
            $catLabel = (string)$cm['label'];
        } else {
            $catKey   = 'type:general';
            $catLabel = 'งานซ่อมทั่วไป / ไม่ผูกทะเบียน';
        }

        if (!isset($byCategory[$catKey])) {
            $byCategory[$catKey] = [
                'category_key'   => $catKey,
                'category_label' => $catLabel,
                'repair_count'   => 0,
                'estimated_cost' => '0.00',
                'true_tco'       => '0.00',
            ];
        }
        $byCategory[$catKey]['repair_count']++;
        $byCategory[$catKey]['estimated_cost'] = bcadd($byCategory[$catKey]['estimated_cost'], $estCost, 2);
        $byCategory[$catKey]['true_tco']       = bcadd($byCategory[$catKey]['true_tco'], $trueCost, 2);

        $costedRows[] = $r;
    }

    usort($byDepartment, function (array $a, array $b): int {
        $cmp = bccomp($b['true_tco'], $a['true_tco'], 2);
        return $cmp !== 0 ? $cmp : ($b['repair_count'] <=> $a['repair_count']);
    });
    usort($byCategory, function (array $a, array $b): int {
        $cmp = bccomp($b['true_tco'], $a['true_tco'], 2);
        return $cmp !== 0 ? $cmp : ($b['repair_count'] <=> $a['repair_count']);
    });

    return [
        'repair_count'          => count($costedRows),
        'warranty_claim_count'  => $warrantyClaimCount,
        'warehouse_parts_total' => $grandWarehouseParts,
        'external_labor_total'  => $grandExternalLabor,
        'external_parts_total'  => $grandExternalParts,
        'legacy_external_total' => $grandLegacyEst,
        'grand_estimated_total' => $grandEstimated,
        'grand_true_tco'        => $grandTrueTco,
        'by_department'         => array_values($byDepartment),
        'by_category'           => array_values($byCategory),
        'items'                 => $costedRows,
    ];
}
