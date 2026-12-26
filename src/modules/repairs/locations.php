<?php
/**
 * src/modules/repairs/locations.php
 *
 * ทะเบียนจุดติดตั้งและ QR อาคารสถานที่ / ระบบสาธารณูปโภค (Facility, Utility & Building Location QR Registry — Module C)
 * รองรับการสแกน QR หน้าห้องน้ำ หอผู้ป่วย ห้องเครื่อง ระบบไฟฟ้า/ประปา/แอร์/ก๊าซทางการแพทย์ เพื่อแจ้งซ่อมทันทีโดยไม่ต้องมีเลขครุภัณฑ์
 */

const FACILITY_UTILITY_ZONES = [
    'อาคารทั่วไป',
    'ไฟฟ้าและแสงสว่าง',
    'ประปาและสุขาภิบาล',
    'ระบบปรับอากาศและระบายอากาศ',
    'ก๊าซทางการแพทย์',
    'เครือข่ายและไอทีจุดบริการ',
];

/**
 * เพิ่มจุดติดตั้ง/พื้นที่อาคารสถานที่ใหม่ พร้อมสร้าง qr_token อัตโนมัติสำหรับพิมพ์ป้าย QR
 */
function facilityLocationCreate(array $data, ?int $userId = null): int
{
    global $pdo;

    $code = strtoupper(trim((string)($data['code'] ?? '')));
    if ($code === '' || mb_strlen($code) > 40 || !preg_match('/^[A-Z0-9_-]+$/', $code)) {
        throw new InvalidArgumentException('รหัสจุดติดตั้ง (code) ต้องประกอบด้วย A-Z, 0-9, _ หรือ - ความยาวไม่เกิน 40 ตัวอักษร');
    }

    $roomName = trim((string)($data['room_name'] ?? ''));
    if ($roomName === '' || mb_strlen($roomName) > 150) {
        throw new InvalidArgumentException('กรุณาระบุชื่อห้อง/จุดบริการ (room_name) ความยาวไม่เกิน 150 ตัวอักษร');
    }

    $building = mb_substr(trim((string)($data['building'] ?? '')), 0, 120);
    $floor    = isset($data['floor']) && trim((string)$data['floor']) !== ''
        ? mb_substr(trim((string)$data['floor']), 0, 40) : null;
    $deptId   = !empty($data['department_id']) ? (int)$data['department_id'] : null;
    $zone     = isset($data['utility_zone']) && trim((string)$data['utility_zone']) !== ''
        ? mb_substr(trim((string)$data['utility_zone']), 0, 80) : 'อาคารทั่วไป';
    $note     = isset($data['note']) && trim((string)$data['note']) !== ''
        ? mb_substr(trim((string)$data['note']), 0, 255) : null;
    $isActive = !array_key_exists('is_active', $data) || !empty($data['is_active']) ? 1 : 0;

    $dup = $pdo->prepare("SELECT COUNT(*) FROM `facility_locations` WHERE code = ?");
    $dup->execute([$code]);
    if ((int)$dup->fetchColumn() > 0) {
        throw new InvalidArgumentException("รหัสจุดติดตั้ง \"{$code}\" มีอยู่ในระบบแล้ว");
    }

    $qrToken = !empty($data['qr_token'])
        ? mb_substr(trim((string)$data['qr_token']), 0, 64)
        : ('LOC-' . $code . '-' . substr(bin2hex(random_bytes(6)), 0, 10));

    $ins = $pdo->prepare(
        "INSERT INTO `facility_locations`
            (code, building, floor, room_name, department_id, utility_zone, qr_token, note, is_active)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $ins->execute([$code, $building, $floor, $roomName, $deptId, $zone, $qrToken, $note, $isActive]);
    $newId = (int)$pdo->lastInsertId();

    if (function_exists('logAudit')) {
        logAudit('create_facility_location', 'facility_location', $newId, "เพิ่มจุดติดตั้งอาคารสถานที่ {$code} ({$roomName})");
    }

    return $newId;
}

/**
 * แก้ไขจุดติดตั้ง/พื้นที่อาคารสถานที่
 */
function facilityLocationUpdate(int $id, array $data, ?int $userId = null): bool
{
    global $pdo;

    $existing = facilityLocationGet($id);
    if ($existing === null) {
        throw new InvalidArgumentException("ไม่พบจุดติดตั้งรหัส {$id}");
    }

    $code = isset($data['code']) ? strtoupper(trim((string)$data['code'])) : $existing['code'];
    if ($code === '' || mb_strlen($code) > 40 || !preg_match('/^[A-Z0-9_-]+$/', $code)) {
        throw new InvalidArgumentException('รหัสจุดติดตั้ง (code) ไม่ถูกต้อง');
    }

    $dup = $pdo->prepare("SELECT COUNT(*) FROM `facility_locations` WHERE code = ? AND id != ?");
    $dup->execute([$code, $id]);
    if ((int)$dup->fetchColumn() > 0) {
        throw new InvalidArgumentException("รหัสจุดติดตั้ง \"{$code}\" ซ้ำกับรายการอื่นในระบบ");
    }

    $roomName = isset($data['room_name']) ? trim((string)$data['room_name']) : $existing['room_name'];
    if ($roomName === '' || mb_strlen($roomName) > 150) {
        throw new InvalidArgumentException('กรุณาระบุชื่อห้อง/จุดบริการ (room_name)');
    }

    $building = array_key_exists('building', $data) ? mb_substr(trim((string)$data['building']), 0, 120) : $existing['building'];
    $floor    = array_key_exists('floor', $data)
        ? (trim((string)$data['floor']) !== '' ? mb_substr(trim((string)$data['floor']), 0, 40) : null)
        : $existing['floor'];
    $deptId   = array_key_exists('department_id', $data)
        ? (!empty($data['department_id']) ? (int)$data['department_id'] : null)
        : $existing['department_id'];
    $zone     = array_key_exists('utility_zone', $data)
        ? (trim((string)$data['utility_zone']) !== '' ? mb_substr(trim((string)$data['utility_zone']), 0, 80) : null)
        : $existing['utility_zone'];
    $note     = array_key_exists('note', $data)
        ? (trim((string)$data['note']) !== '' ? mb_substr(trim((string)$data['note']), 0, 255) : null)
        : $existing['note'];
    $isActive = array_key_exists('is_active', $data) ? (!empty($data['is_active']) ? 1 : 0) : (int)$existing['is_active'];

    $upd = $pdo->prepare(
        "UPDATE `facility_locations`
         SET code = ?, building = ?, floor = ?, room_name = ?, department_id = ?,
             utility_zone = ?, note = ?, is_active = ?
         WHERE id = ?"
    );
    $ok = $upd->execute([$code, $building, $floor, $roomName, $deptId, $zone, $note, $isActive, $id]);

    if ($ok && function_exists('logAudit')) {
        logAudit('update_facility_location', 'facility_location', $id, "แก้ไขจุดติดตั้งอาคารสถานที่ {$code} ({$roomName})");
    }

    return $ok;
}

/**
 * ดึงข้อมูลจุดติดตั้งอาคารสถานที่ 1 จุดตาม id
 */
function facilityLocationGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT fl.*, d.name AS department_name
         FROM `facility_locations` fl
         LEFT JOIN `departments` d ON d.id = fl.department_id
         WHERE fl.id = ?"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/**
 * ค้นหาจุดติดตั้งด้วย code หรือ qr_token (รองรับสตริง URL ที่สแกนจากป้าย QR โดยตรง)
 */
function facilityLocationGetByCodeOrToken(string $codeOrToken): ?array
{
    global $pdo;

    $needle = trim($codeOrToken);
    if ($needle === '') {
        return null;
    }

    if (preg_match('/[?&](?:loc_token|loc|location_code)=([^&#]+)/', $needle, $m)) {
        $needle = urldecode($m[1]);
    }

    $stmt = $pdo->prepare(
        "SELECT fl.*, d.name AS department_name
         FROM `facility_locations` fl
         LEFT JOIN `departments` d ON d.id = fl.department_id
         WHERE fl.is_active = 1 AND (fl.code = ? OR fl.qr_token = ?)
         LIMIT 1"
    );
    $stmt->execute([$needle, $needle]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/**
 * รายการจุดติดตั้งอาคารสถานที่ทั้งหมด พร้อมจำนวนใบซ่อมค้างของแต่ละจุด
 */
function facilityLocationList(array $filters = []): array
{
    global $pdo;

    $where  = ['1=1'];
    $params = [];

    if (!empty($filters['active_only'])) {
        $where[] = 'fl.is_active = 1';
    }
    if (!empty($filters['department_id'])) {
        $where[]  = 'fl.department_id = ?';
        $params[] = (int)$filters['department_id'];
    }
    if (!empty($filters['utility_zone'])) {
        $where[]  = 'fl.utility_zone = ?';
        $params[] = (string)$filters['utility_zone'];
    }
    if (!empty($filters['search'])) {
        $kw       = '%' . trim((string)$filters['search']) . '%';
        $where[]  = '(fl.code LIKE ? OR fl.building LIKE ? OR fl.room_name LIKE ? OR fl.utility_zone LIKE ?)';
        $params[] = $kw;
        $params[] = $kw;
        $params[] = $kw;
        $params[] = $kw;
    }

    $stmt = $pdo->prepare(
        "SELECT fl.*, d.name AS department_name,
                (SELECT COUNT(*) FROM `repairs` r
                 WHERE r.facility_location_id = fl.id
                   AND r.status NOT IN ('ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก')) AS open_repair_count
         FROM `facility_locations` fl
         LEFT JOIN `departments` d ON d.id = fl.department_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY fl.is_active DESC, fl.building ASC, fl.code ASC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
