<?php
/**
 * src/modules/repairs/pm_calibrations.php
 *
 * ระบบสอบเทียบเครื่องมือแพทย์ตามมาตรฐาน HA และบำรุงรักษาเชิงป้องกัน (HA Medical Calibration & PM Engine — Module B)
 * - ตารางแผนบำรุงรักษาเชิงป้องกัน (pm_schedules) รองรับทั้งครุภัณฑ์และจุดติดตั้งอาคารสถานที่/ระบบสาธารณูปโภค
 * - บันทึกใบงานทำ PM จริง (pm_logs) จ่ายเลขที่เอกสาร 'pwo' (บร.NNN/2569) พร้อมเลื่อนวันครบกำหนดรอบถัดไปอัตโนมัติ
 *   และเปิดใบแจ้งซ่อมต่อเนื่อง (pm_followup) ทันทีเมื่อตรวจพบความผิดปกติ (fail_needs_repair)
 * - บันทึกผลสอบเทียบเครื่องมือแพทย์ (asset_calibrations) จ่ายเลขที่เอกสาร 'cal' (สท.NNN/2569)
 *   ซิงค์วันสอบเทียบลง medical_specs อัตโนมัติ และกักเครื่องเป็น 'ชำรุด' ทันทีเมื่อสอบเทียบไม่ผ่านเกณฑ์ความปลอดภัย (fail_out_of_service)
 */
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/repairs.php';

const PM_RESPONSIBLE_TEAMS = ['biomed', 'it', 'facility', 'vehicle'];
const PM_EXECUTION_RESULTS = ['pass', 'conditional', 'fail_needs_repair'];
const CALIBRATION_BY_TYPES = ['moph_me', 'external_agency', 'in_house'];
const CALIBRATION_RESULTS  = ['pass', 'adjusted_pass', 'fail_out_of_service'];

/**
 * สร้างหรือแก้ไขแผนบำรุงรักษาเชิงป้องกัน (PM Schedule)
 */
function pmScheduleSave(array $data, ?int $userId = null, ?int $id = null): int
{
    global $pdo;

    $targetType = (string)($data['target_type'] ?? 'asset');
    if (!in_array($targetType, ['asset', 'facility'], true)) {
        throw new InvalidArgumentException("target_type ต้องเป็น 'asset' หรือ 'facility'");
    }

    $assetId            = !empty($data['asset_id']) ? (int)$data['asset_id'] : null;
    $facilityLocationId = !empty($data['facility_location_id']) ? (int)$data['facility_location_id'] : null;
    if ($targetType === 'asset' && $assetId === null) {
        throw new InvalidArgumentException('แผน PM ครุภัณฑ์ต้องระบุครุภัณฑ์');
    }
    if ($targetType === 'facility' && $facilityLocationId === null) {
        throw new InvalidArgumentException('แผน PM อาคารสถานที่ต้องระบุจุดติดตั้ง');
    }

    $title = trim((string)($data['title'] ?? ''));
    if ($title === '' || mb_strlen($title) > 200) {
        throw new InvalidArgumentException('กรุณาระบุหัวข้อแผนบำรุงรักษา (ความยาวไม่เกิน 200 ตัวอักษร)');
    }

    $intervalMonths = max(1, min(60, (int)($data['interval_months'] ?? 6)));

    $team = (string)($data['responsible_team'] ?? 'biomed');
    if (!in_array($team, PM_RESPONSIBLE_TEAMS, true)) {
        throw new InvalidArgumentException('ทีมผู้รับผิดชอบ (responsible_team) ไม่ถูกต้อง');
    }

    $nextDueDate = trim((string)($data['next_due_date'] ?? ''));
    $dtDue = DateTime::createFromFormat('Y-m-d', $nextDueDate);
    if ($nextDueDate === '' || !$dtDue || $dtDue->format('Y-m-d') !== $nextDueDate) {
        throw new InvalidArgumentException('กรุณาระบุวันครบกำหนด PM ครั้งถัดไป (next_due_date) ในรูปแบบ YYYY-MM-DD');
    }

    $lastDoneDate = null;
    if (!empty($data['last_done_date'])) {
        $ldRaw = trim((string)$data['last_done_date']);
        $dtLast = DateTime::createFromFormat('Y-m-d', $ldRaw);
        if (!$dtLast || $dtLast->format('Y-m-d') !== $ldRaw) {
            throw new InvalidArgumentException('รูปแบบวันที่ทำ PM ล่าสุด (last_done_date) ไม่ถูกต้อง');
        }
        $lastDoneDate = $ldRaw;
    }

    $assignedUserId = !empty($data['assigned_user_id']) ? (int)$data['assigned_user_id'] : null;
    $checklistText  = isset($data['checklist_text']) && trim((string)$data['checklist_text']) !== ''
        ? trim((string)$data['checklist_text']) : null;
    $isActive       = !array_key_exists('is_active', $data) || !empty($data['is_active']) ? 1 : 0;

    if ($id !== null && $id > 0) {
        $upd = $pdo->prepare(
            "UPDATE `pm_schedules`
             SET target_type = ?, asset_id = ?, facility_location_id = ?, title = ?,
                 interval_months = ?, responsible_team = ?, assigned_user_id = ?,
                 checklist_text = ?, last_done_date = COALESCE(?, last_done_date),
                 next_due_date = ?, is_active = ?
             WHERE id = ?"
        );
        $upd->execute([
            $targetType, $assetId, $facilityLocationId, $title,
            $intervalMonths, $team, $assignedUserId,
            $checklistText, $lastDoneDate,
            $nextDueDate, $isActive, $id,
        ]);
        if (function_exists('logAudit')) {
            logAudit('update_pm_schedule', 'pm_log', $id, "แก้ไขแผน PM: {$title}");
        }
        return $id;
    }

    $ins = $pdo->prepare(
        "INSERT INTO `pm_schedules`
            (target_type, asset_id, facility_location_id, title, interval_months,
             responsible_team, assigned_user_id, checklist_text, last_done_date, next_due_date, is_active, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $ins->execute([
        $targetType, $assetId, $facilityLocationId, $title, $intervalMonths,
        $team, $assignedUserId, $checklistText, $lastDoneDate, $nextDueDate, $isActive, $userId,
    ]);
    $newId = (int)$pdo->lastInsertId();

    if (function_exists('logAudit')) {
        logAudit('create_pm_schedule', 'pm_log', $newId, "สร้างแผน PM ใหม่: {$title} (ทุก {$intervalMonths} เดือน)");
    }

    return $newId;
}

/**
 * ดึงข้อมูลแผน PM 1 รายการ
 */
function pmScheduleGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT ps.*,
                a.asset_code, a.name AS asset_name, a.category AS asset_category, a.risk_level,
                fl.code AS facility_code, fl.room_name AS facility_room_name, fl.building AS facility_building,
                d.name AS department_name,
                u.fullname AS assigned_user_name,
                DATEDIFF(ps.next_due_date, CURDATE()) AS days_until_due
         FROM `pm_schedules` ps
         LEFT JOIN `assets` a ON a.id = ps.asset_id
         LEFT JOIN `facility_locations` fl ON fl.id = ps.facility_location_id
         LEFT JOIN `departments` d ON d.id = COALESCE(a.department_id, fl.department_id)
         LEFT JOIN `users` u ON u.id = ps.assigned_user_id
         WHERE ps.id = ?"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/**
 * รายการแผน PM ทั้งหมด พร้อมตัวกรอง responsible_team, due_state (overdue | due_30d | upcoming), active_only
 */
function pmScheduleList(array $filters = []): array
{
    global $pdo;

    $where  = ['1=1'];
    $params = [];

    if (!array_key_exists('active_only', $filters) || !empty($filters['active_only'])) {
        $where[] = 'ps.is_active = 1';
    }
    if (!empty($filters['responsible_team'])) {
        $where[]  = 'ps.responsible_team = ?';
        $params[] = (string)$filters['responsible_team'];
    }
    if (!empty($filters['due_state'])) {
        if ($filters['due_state'] === 'overdue') {
            $where[] = 'ps.next_due_date < CURDATE()';
        } elseif ($filters['due_state'] === 'due_30d') {
            $where[] = 'ps.next_due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)';
        }
    }
    if (!empty($filters['search'])) {
        $kw       = '%' . trim((string)$filters['search']) . '%';
        $where[]  = '(ps.title LIKE ? OR a.asset_code LIKE ? OR a.name LIKE ? OR fl.room_name LIKE ? OR fl.code LIKE ?)';
        for ($i = 0; $i < 5; $i++) {
            $params[] = $kw;
        }
    }

    $stmt = $pdo->prepare(
        "SELECT ps.*,
                a.asset_code, a.name AS asset_name, a.category AS asset_category, a.risk_level,
                fl.code AS facility_code, fl.room_name AS facility_room_name, fl.building AS facility_building,
                d.name AS department_name,
                u.fullname AS assigned_user_name,
                DATEDIFF(ps.next_due_date, CURDATE()) AS days_until_due
         FROM `pm_schedules` ps
         LEFT JOIN `assets` a ON a.id = ps.asset_id
         LEFT JOIN `facility_locations` fl ON fl.id = ps.facility_location_id
         LEFT JOIN `departments` d ON d.id = COALESCE(a.department_id, fl.department_id)
         LEFT JOIN `users` u ON u.id = ps.assigned_user_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY ps.next_due_date ASC, ps.id ASC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * บันทึกผลการปฏิบัติงานบำรุงรักษาเชิงป้องกันจริง (PM Work Order Execution — จ่ายเลขที่เอกสาร บร.NNN/2569)
 * - เลื่อน next_due_date ของแผน PM ไปอีกรอบอัตโนมัติ
 * - หากผลตรวจเช็คเป็น 'fail_needs_repair' จะเปิดใบแจ้งซ่อมต่อเนื่อง (pm_followup) ให้อัตโนมัติทันที
 */
function recordPmExecution(array $data, ?int $userId = null): int
{
    global $pdo;

    $scheduleId         = !empty($data['schedule_id']) ? (int)$data['schedule_id'] : null;
    $assetId            = !empty($data['asset_id']) ? (int)$data['asset_id'] : null;
    $facilityLocationId = !empty($data['facility_location_id']) ? (int)$data['facility_location_id'] : null;

    $performedDate = trim((string)($data['performed_date'] ?? date('Y-m-d')));
    $dtPerf = DateTime::createFromFormat('Y-m-d', $performedDate);
    if ($performedDate === '' || !$dtPerf || $dtPerf->format('Y-m-d') !== $performedDate) {
        throw new InvalidArgumentException('วันที่ปฏิบัติงาน PM (performed_date) ไม่ถูกต้อง');
    }

    $result = (string)($data['result'] ?? 'pass');
    if (!in_array($result, PM_EXECUTION_RESULTS, true)) {
        throw new InvalidArgumentException('ผลการตรวจเช็ค PM (result) ไม่ถูกต้อง');
    }

    $costRaw = trim((string)($data['cost'] ?? '0'));
    if ($costRaw === '') {
        $costRaw = '0';
    }
    if (!preg_match('/^\d+(\.\d+)?$/', $costRaw)) {
        throw new InvalidArgumentException('ค่าใช้จ่าย PM (cost) ต้องเป็นตัวเลขไม่ติดลบ');
    }
    $cost = bcadd($costRaw, '0', 2);

    $fiscalYearId = !empty($data['fiscal_year_id']) ? (int)$data['fiscal_year_id'] : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน กรุณากำหนดปีงบประมาณก่อนบันทึกผล PM');
    }

    $actorId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
    $performerName = isset($data['performer_name']) && trim((string)$data['performer_name']) !== ''
        ? mb_substr(trim((string)$data['performer_name']), 0, 150) : null;
    $vendorId = !empty($data['vendor_id']) ? (int)$data['vendor_id'] : null;
    $checklistResult = isset($data['checklist_result_text']) && trim((string)$data['checklist_result_text']) !== ''
        ? trim((string)$data['checklist_result_text']) : null;
    $note = isset($data['note']) && trim((string)$data['note']) !== ''
        ? mb_substr(trim((string)$data['note']), 0, 500) : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $intervalMonths = max(1, (int)($data['interval_months'] ?? 6));
        $scheduleTitle  = 'บำรุงรักษาเชิงป้องกัน (PM)';

        if ($scheduleId !== null) {
            $sStmt = $pdo->prepare("SELECT * FROM `pm_schedules` WHERE id = ? FOR UPDATE");
            $sStmt->execute([$scheduleId]);
            $sched = $sStmt->fetch(PDO::FETCH_ASSOC);
            if ($sched === false) {
                throw new InvalidArgumentException("ไม่พบแผน PM รหัส {$scheduleId}");
            }
            $intervalMonths = max(1, (int)$sched['interval_months']);
            $scheduleTitle  = $sched['title'];
            if ($assetId === null && !empty($sched['asset_id'])) {
                $assetId = (int)$sched['asset_id'];
            }
            if ($facilityLocationId === null && !empty($sched['facility_location_id'])) {
                $facilityLocationId = (int)$sched['facility_location_id'];
            }
        }

        if ($assetId === null && $facilityLocationId === null) {
            throw new InvalidArgumentException('การบันทึกผล PM ต้องระบุครุภัณฑ์ แผน PM หรือจุดติดตั้งอาคารสถานที่');
        }

        if (!empty($data['next_due_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$data['next_due_date'])) {
            $nextDueDate = (string)$data['next_due_date'];
        } else {
            $nextDt = clone $dtPerf;
            $nextDt->modify("+{$intervalMonths} months");
            $nextDueDate = $nextDt->format('Y-m-d');
        }

        $docNo = nextDocNo('pwo', $fiscalYearId);

        $followupRepairId = null;
        if ($result === 'fail_needs_repair' && (!array_key_exists('auto_create_repair', $data) || !empty($data['auto_create_repair']))) {
            $prob = "ตรวจพบความผิดปกติจากการทำ PM ({$docNo} — {$scheduleTitle})"
                . ($note ? ": {$note}" : '');
            $followupRepairId = createRepairTicket(
                [
                    'repair_type'          => ($assetId !== null) ? 'pm_followup' : 'facility',
                    'asset_id'             => $assetId,
                    'facility_location_id' => $facilityLocationId,
                    'urgency'              => 'ด่วน',
                    'problem_description'  => $prob,
                    'allow_duplicate'      => true,
                ],
                $actorId
            );
        }

        $ins = $pdo->prepare(
            "INSERT INTO `pm_logs`
                (doc_no, fiscal_year_id, schedule_id, asset_id, facility_location_id,
                 performed_date, performed_by, performer_name, vendor_id, checklist_result_text,
                 result, followup_repair_id, cost, next_due_date, note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([
            $docNo, $fiscalYearId, $scheduleId, $assetId, $facilityLocationId,
            $performedDate, $actorId, $performerName, $vendorId, $checklistResult,
            $result, $followupRepairId, $cost, $nextDueDate, $note,
        ]);
        $pmLogId = (int)$pdo->lastInsertId();

        if ($scheduleId !== null) {
            $pdo->prepare("UPDATE `pm_schedules` SET last_done_date = ?, next_due_date = ? WHERE id = ?")
                ->execute([$performedDate, $nextDueDate, $scheduleId]);
        }

        if ($assetId !== null) {
            $catChk = $pdo->prepare("SELECT category FROM `assets` WHERE id = ?");
            $catChk->execute([$assetId]);
            if ($catChk->fetchColumn() === 'vehicle') {
                $pdo->prepare(
                    "INSERT INTO `vehicle_specs` (asset_id, last_service_date) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE last_service_date = VALUES(last_service_date)"
                )->execute([$assetId, $performedDate]);
            }
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('record_pm_execution', 'pm_log', $pmLogId, "บันทึกผลทำ PM เลขที่ {$docNo} (ผลลัพธ์: {$result})");
        }

        return $pmLogId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * รายการประวัติการปฏิบัติงาน PM (pm_logs)
 */
function pmLogList(array $filters = []): array
{
    global $pdo;

    $where  = ['1=1'];
    $params = [];

    if (!empty($filters['asset_id'])) {
        $where[]  = 'pl.asset_id = ?';
        $params[] = (int)$filters['asset_id'];
    }
    if (!empty($filters['result'])) {
        $where[]  = 'pl.result = ?';
        $params[] = (string)$filters['result'];
    }

    $stmt = $pdo->prepare(
        "SELECT pl.*,
                ps.title AS schedule_title,
                a.asset_code, a.name AS asset_name,
                fl.code AS facility_code, fl.room_name AS facility_room_name,
                COALESCE(u.fullname, pl.performer_name) AS effective_performer,
                v.name AS vendor_name,
                r.doc_no AS followup_repair_doc_no
         FROM `pm_logs` pl
         LEFT JOIN `pm_schedules` ps ON ps.id = pl.schedule_id
         LEFT JOIN `assets` a ON a.id = pl.asset_id
         LEFT JOIN `facility_locations` fl ON fl.id = pl.facility_location_id
         LEFT JOIN `users` u ON u.id = pl.performed_by
         LEFT JOIN `vendors` v ON v.id = pl.vendor_id
         LEFT JOIN `repairs` r ON r.id = pl.followup_repair_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY pl.performed_date DESC, pl.id DESC LIMIT 100"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * บันทึกผลการสอบเทียบเครื่องมือแพทย์ตามมาตรฐาน HA (HA Medical Equipment Calibration — จ่ายเลขที่ สท.NNN/2569)
 * - อัปเดต medical_specs.calibration_date และ next_calibration ให้เป็นปัจจุบันเสมอ
 * - หากผลสอบเทียบไม่ผ่านเกณฑ์ความปลอดภัย (fail_out_of_service) จะปรับสถานะครุภัณฑ์เป็น 'ชำรุด' ทันที
 *   เพื่อป้องกันการนำไปใช้กับผู้ป่วย และสามารถเปิดใบแจ้งซ่อมต่อเนื่องอัตโนมัติได้ทันที
 */
function recordAssetCalibration(array $data, ?int $userId = null): int
{
    global $pdo;

    $assetId = (int)($data['asset_id'] ?? 0);
    if ($assetId <= 0) {
        throw new InvalidArgumentException('กรุณาเลือกเครื่องมือแพทย์/ครุภัณฑ์ที่สอบเทียบ');
    }

    $calDate     = trim((string)($data['calibration_date'] ?? date('Y-m-d')));
    $nextCalDate = trim((string)($data['next_calibration_date'] ?? ''));
    $dtCal       = DateTime::createFromFormat('Y-m-d', $calDate);
    if ($calDate === '' || !$dtCal || $dtCal->format('Y-m-d') !== $calDate) {
        throw new InvalidArgumentException('วันที่สอบเทียบ (calibration_date) ไม่ถูกต้อง');
    }
    if ($nextCalDate === '') {
        $nextDt = clone $dtCal;
        $nextDt->modify('+12 months');
        $nextCalDate = $nextDt->format('Y-m-d');
    } else {
        $dtNext = DateTime::createFromFormat('Y-m-d', $nextCalDate);
        if (!$dtNext || $dtNext->format('Y-m-d') !== $nextCalDate) {
            throw new InvalidArgumentException('วันครบกำหนดสอบเทียบครั้งถัดไป (next_calibration_date) ไม่ถูกต้อง');
        }
    }

    $byType = (string)($data['performed_by_type'] ?? 'moph_me');
    if (!in_array($byType, CALIBRATION_BY_TYPES, true)) {
        throw new InvalidArgumentException('ประเภทหน่วยงานผู้สอบเทียบ (performed_by_type) ไม่ถูกต้อง');
    }

    $result = (string)($data['result'] ?? 'pass');
    if (!in_array($result, CALIBRATION_RESULTS, true)) {
        throw new InvalidArgumentException('ผลการสอบเทียบ (result) ไม่ถูกต้อง');
    }

    $elecSafety = !array_key_exists('electrical_safety_pass', $data) || !empty($data['electrical_safety_pass']) ? 1 : 0;

    $costRaw = trim((string)($data['cost'] ?? '0'));
    if ($costRaw === '') {
        $costRaw = '0';
    }
    if (!preg_match('/^\d+(\.\d+)?$/', $costRaw)) {
        throw new InvalidArgumentException('ค่าใช้จ่ายสอบเทียบ (cost) ต้องเป็นตัวเลขไม่ติดลบ');
    }
    $cost = bcadd($costRaw, '0', 2);

    $fiscalYearId = !empty($data['fiscal_year_id']) ? (int)$data['fiscal_year_id'] : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน กรุณากำหนดปีงบประมาณก่อนบันทึกผลสอบเทียบ');
    }

    $vendorId         = !empty($data['vendor_id']) ? (int)$data['vendor_id'] : null;
    $agencyName       = isset($data['agency_name']) && trim((string)$data['agency_name']) !== ''
        ? mb_substr(trim((string)$data['agency_name']), 0, 200)
        : ($byType === 'moph_me' ? 'ศูนย์สนับสนุนบริการสุขภาพ (สบส.) กระทรวงสาธารณสุข' : null);
    $certificateNo    = isset($data['certificate_no']) && trim((string)$data['certificate_no']) !== ''
        ? mb_substr(trim((string)$data['certificate_no']), 0, 100) : null;
    $stickerCode      = isset($data['sticker_code']) && trim((string)$data['sticker_code']) !== ''
        ? mb_substr(trim((string)$data['sticker_code']), 0, 60) : null;
    $toleranceSummary = isset($data['tolerance_summary']) && trim((string)$data['tolerance_summary']) !== ''
        ? mb_substr(trim((string)$data['tolerance_summary']), 0, 255) : null;
    $note             = isset($data['note']) && trim((string)$data['note']) !== ''
        ? mb_substr(trim((string)$data['note']), 0, 500) : null;

    $actorId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $aStmt = $pdo->prepare("SELECT id, name, status, department_id, location FROM `assets` WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $aStmt->execute([$assetId]);
        $asset = $aStmt->fetch(PDO::FETCH_ASSOC);
        if ($asset === false) {
            throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$assetId}");
        }

        $docNo = nextDocNo('cal', $fiscalYearId);

        $followupRepairId = null;
        if ($result === 'fail_out_of_service') {
            if ($asset['status'] !== 'จำหน่าย') {
                $pdo->prepare("UPDATE `assets` SET status = 'ชำรุด' WHERE id = ?")->execute([$assetId]);
            }
            if (!empty($data['auto_create_repair'])) {
                $prob = "สอบเทียบเครื่องมือแพทย์ไม่ผ่านเกณฑ์ความปลอดภัย ({$docNo})"
                    . ($toleranceSummary ? " ค่าคลาดเคลื่อน: {$toleranceSummary}" : '')
                    . ($note ? " ({$note})" : '');
                $followupRepairId = createRepairTicket(
                    [
                        'repair_type'         => 'pm_followup',
                        'asset_id'            => $assetId,
                        'department_id'       => $asset['department_id'],
                        'repair_location'     => $asset['location'] ?: '',
                        'urgency'             => 'ด่วนมาก',
                        'clinical_impact'     => 'patient_critical',
                        'problem_description' => $prob,
                        'allow_duplicate'     => true,
                    ],
                    $actorId
                );
            }
        }

        $ins = $pdo->prepare(
            "INSERT INTO `asset_calibrations`
                (doc_no, fiscal_year_id, asset_id, calibration_date, next_calibration_date,
                 performed_by_type, vendor_id, agency_name, certificate_no, sticker_code,
                 tolerance_summary, electrical_safety_pass, result, followup_repair_id,
                 cost, note, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([
            $docNo, $fiscalYearId, $assetId, $calDate, $nextCalDate,
            $byType, $vendorId, $agencyName, $certificateNo, $stickerCode,
            $toleranceSummary, $elecSafety, $result, $followupRepairId,
            $cost, $note, $actorId,
        ]);
        $calId = (int)$pdo->lastInsertId();

        // ซิงค์วันสอบเทียบลง medical_specs เสมอเพื่อให้หน้ารายการครุภัณฑ์แสดงสถานะล่าสุดตรงกัน
        $pdo->prepare(
            "INSERT INTO `medical_specs` (asset_id, calibration_date, next_calibration)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE calibration_date = VALUES(calibration_date), next_calibration = VALUES(next_calibration)"
        )->execute([$assetId, $calDate, $nextCalDate]);

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('record_asset_calibration', 'asset_calibration', $calId, "บันทึกผลสอบเทียบ {$docNo} ({$asset['name']}) ผลลัพธ์: {$result}");
        }

        return $calId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * รายการประวัติการสอบเทียบเครื่องมือแพทย์ทั้งหมด พร้อมตัวกรอง asset_id, result, due_state, search
 */
function assetCalibrationList(array $filters = []): array
{
    global $pdo;

    $where  = ['1=1'];
    $params = [];

    if (!empty($filters['asset_id'])) {
        $where[]  = 'ac.asset_id = ?';
        $params[] = (int)$filters['asset_id'];
    }
    if (!empty($filters['result'])) {
        $where[]  = 'ac.result = ?';
        $params[] = (string)$filters['result'];
    }
    if (!empty($filters['due_state'])) {
        if ($filters['due_state'] === 'overdue') {
            $where[] = 'ac.next_calibration_date < CURDATE()';
        } elseif ($filters['due_state'] === 'due_30d') {
            $where[] = 'ac.next_calibration_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)';
        }
    }
    if (!empty($filters['search'])) {
        $kw       = '%' . trim((string)$filters['search']) . '%';
        $where[]  = '(ac.doc_no LIKE ? OR ac.certificate_no LIKE ? OR ac.sticker_code LIKE ? OR a.asset_code LIKE ? OR a.name LIKE ?)';
        for ($i = 0; $i < 5; $i++) {
            $params[] = $kw;
        }
    }

    $stmt = $pdo->prepare(
        "SELECT ac.*,
                a.asset_code, a.name AS asset_name, a.risk_level, a.location,
                d.name AS department_name,
                COALESCE(v.name, ac.agency_name) AS effective_agency_name,
                u.fullname AS recorder_name,
                r.doc_no AS followup_repair_doc_no,
                DATEDIFF(ac.next_calibration_date, CURDATE()) AS days_until_due
         FROM `asset_calibrations` ac
         JOIN `assets` a ON a.id = ac.asset_id
         LEFT JOIN `departments` d ON d.id = a.department_id
         LEFT JOIN `vendors` v ON v.id = ac.vendor_id
         LEFT JOIN `users` u ON u.id = ac.recorded_by
         LEFT JOIN `repairs` r ON r.id = ac.followup_repair_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY ac.calibration_date DESC, ac.id DESC LIMIT 200"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ตัวชี้วัดศูนย์รวมงานสอบเทียบเครื่องมือแพทย์ HA และแผน PM (สำหรับ pm_schedule.php และ Dashboard)
 */
function pmAndCalibrationHubMetrics(): array
{
    global $pdo;

    $pmRow = $pdo->query(
        "SELECT
            COUNT(*) AS active_schedules,
            SUM(CASE WHEN next_due_date < CURDATE() THEN 1 ELSE 0 END) AS overdue_pm,
            SUM(CASE WHEN next_due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS due_30d_pm
         FROM `pm_schedules` WHERE is_active = 1"
    )->fetch(PDO::FETCH_ASSOC) ?: [];

    $calRow = $pdo->query(
        "SELECT
            COUNT(*) AS tracked_medical_assets,
            SUM(CASE WHEN ms.next_calibration IS NOT NULL AND ms.next_calibration < CURDATE() THEN 1 ELSE 0 END) AS overdue_calibrations,
            SUM(CASE WHEN ms.next_calibration BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS due_30d_calibrations,
            SUM(CASE WHEN ms.next_calibration IS NOT NULL AND ms.next_calibration >= CURDATE() THEN 1 ELSE 0 END) AS compliant_calibrations
         FROM `assets` a
         LEFT JOIN `medical_specs` ms ON ms.asset_id = a.id
         WHERE a.deleted_at IS NULL AND a.status != 'จำหน่าย' AND a.category = 'medical'"
    )->fetch(PDO::FETCH_ASSOC) ?: [];

    $failCalCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM `asset_calibrations` WHERE result = 'fail_out_of_service'"
    )->fetchColumn();

    $trackedMed   = (int)($calRow['tracked_medical_assets'] ?? 0);
    $compliantMed = (int)($calRow['compliant_calibrations'] ?? 0);
    $calRate      = $trackedMed > 0 ? round(($compliantMed * 100.0) / $trackedMed, 1) : 100.0;

    return [
        'active_pm_schedules'       => (int)($pmRow['active_schedules'] ?? 0),
        'overdue_pm_count'          => (int)($pmRow['overdue_pm'] ?? 0),
        'due_30d_pm_count'          => (int)($pmRow['due_30d_pm'] ?? 0),
        'tracked_medical_assets'    => $trackedMed,
        'overdue_calibration_count' => (int)($calRow['overdue_calibrations'] ?? 0),
        'due_30d_calibration_count' => (int)($calRow['due_30d_calibrations'] ?? 0),
        'failed_calibration_count'  => $failCalCount,
        'ha_calibration_compliance' => $calRate,
    ];
}
