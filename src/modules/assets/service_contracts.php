<?php
/**
 * src/modules/assets/service_contracts.php
 *
 * ทะเบียนรับประกันและสัญญาบำรุงรักษา (Warranty & MA Service Contract Registry + Cost Guard — Module D)
 * - จัดการสัญญา MA / ประกันศูนย์ (asset_service_contracts + asset_service_contract_items)
 * - ตรวจสอบสิทธิ์ความคุ้มครองประกันและ MA ของครุภัณฑ์แต่ละชิ้น (checkAssetWarrantyAndMaCoverage)
 *   เพื่อแจ้งเตือนป้องกันการเบิกจ่ายค่าซ่อมซ้ำซ้อนขณะยังอยู่ในระยะรับประกันหรือสัญญา MA (Cost Guard)
 * - ดึงรายการครุภัณฑ์และสัญญา MA ที่กำลังจะหมดอายุภายใน N วัน (expiringWarrantyAndMaList)
 */
require_once __DIR__ . '/../shared/fiscal_year.php';

const SERVICE_CONTRACT_COVERAGE_TYPES = ['warranty', 'full_ma', 'preventive_only', 'labor_only'];
const SERVICE_CONTRACT_STATUSES       = ['active', 'expired', 'cancelled'];

/**
 * สร้างหรือแก้ไขสัญญาบำรุงรักษา (MA / Warranty Contract) พร้อมผูกชุดครุภัณฑ์ในธุรกรรมเดียว
 */
function saveServiceContract(array $header, array $assetIds, ?int $userId = null, ?int $id = null): int
{
    global $pdo;

    $contractCode = trim((string)($header['contract_code'] ?? ''));
    if ($contractCode === '' || mb_strlen($contractCode) > 40) {
        throw new InvalidArgumentException('กรุณาระบุรหัสสัญญา MA (contract_code) ความยาวไม่เกิน 40 ตัวอักษร');
    }

    $title = trim((string)($header['title'] ?? ''));
    if ($title === '' || mb_strlen($title) > 255) {
        throw new InvalidArgumentException('กรุณาระบุชื่อสัญญาบำรุงรักษา (title) ความยาวไม่เกิน 255 ตัวอักษร');
    }

    $coverageType = (string)($header['coverage_type'] ?? 'full_ma');
    if (!in_array($coverageType, SERVICE_CONTRACT_COVERAGE_TYPES, true)) {
        throw new InvalidArgumentException('ประเภทความคุ้มครอง (coverage_type) ไม่ถูกต้อง');
    }

    $startDate = trim((string)($header['start_date'] ?? ''));
    $endDate   = trim((string)($header['end_date'] ?? ''));
    $dtStart   = DateTime::createFromFormat('Y-m-d', $startDate);
    $dtEnd     = DateTime::createFromFormat('Y-m-d', $endDate);
    if (!$dtStart || $dtStart->format('Y-m-d') !== $startDate || !$dtEnd || $dtEnd->format('Y-m-d') !== $endDate) {
        throw new InvalidArgumentException('กรุณาระบุวันที่เริ่มต้นและสิ้นสุดสัญญาในรูปแบบ YYYY-MM-DD ให้ถูกต้อง');
    }
    if ($endDate < $startDate) {
        throw new InvalidArgumentException('วันสิ้นสุดสัญญาต้องไม่น้อยกว่าวันเริ่มต้นสัญญา');
    }

    $amountRaw = trim((string)($header['contract_amount'] ?? '0'));
    if ($amountRaw === '') {
        $amountRaw = '0';
    }
    if (!preg_match('/^-?\d+(\.\d+)?$/', $amountRaw)) {
        throw new InvalidArgumentException('มูลค่าสัญญา (contract_amount) ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง');
    }
    $contractAmount = bcadd($amountRaw, '0', 2);
    if (bccomp($contractAmount, '0.00', 2) < 0) {
        throw new InvalidArgumentException('มูลค่าสัญญาต้องไม่ติดลบ');
    }

    $pmVisitsPerYear  = max(0, min(52, (int)($header['pm_visits_per_year'] ?? 2)));
    $responseSlaHours = max(1, min(720, (int)($header['response_sla_hours'] ?? 24)));

    $status = (string)($header['status'] ?? 'active');
    if (!in_array($status, SERVICE_CONTRACT_STATUSES, true)) {
        throw new InvalidArgumentException('สถานะสัญญาไม่ถูกต้อง');
    }

    $contractId = !empty($header['contract_id']) ? (int)$header['contract_id'] : null;
    $vendorId   = !empty($header['vendor_id']) ? (int)$header['vendor_id'] : null;
    $vendorName = isset($header['vendor_name']) && trim((string)$header['vendor_name']) !== ''
        ? mb_substr(trim((string)$header['vendor_name']), 0, 200)
        : null;
    $vendorPhone = isset($header['vendor_phone']) && trim((string)$header['vendor_phone']) !== ''
        ? mb_substr(trim((string)$header['vendor_phone']), 0, 50)
        : null;
    $note = isset($header['note']) && trim((string)$header['note']) !== ''
        ? mb_substr(trim((string)$header['note']), 0, 500)
        : null;

    if ($vendorId !== null) {
        $vStmt = $pdo->prepare("SELECT name, phone FROM `vendors` WHERE id = ?");
        $vStmt->execute([$vendorId]);
        $vRow = $vStmt->fetch(PDO::FETCH_ASSOC);
        if ($vRow === false) {
            throw new InvalidArgumentException("ไม่พบผู้ขายรหัส {$vendorId}");
        }
        if ($vendorName === null) {
            $vendorName = $vRow['name'];
        }
        if ($vendorPhone === null && !empty($vRow['phone'])) {
            $vendorPhone = $vRow['phone'];
        }
    }

    $uniqueAssetIds = array_values(array_unique(array_filter(array_map('intval', $assetIds), fn($v) => $v > 0)));
    if (!$uniqueAssetIds) {
        throw new InvalidArgumentException('สัญญาบำรุงรักษาต้องผูกครุภัณฑ์อย่างน้อย 1 รายการ');
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $dupStmt = $pdo->prepare(
            $id !== null
                ? "SELECT COUNT(*) FROM `asset_service_contracts` WHERE contract_code = ? AND id != ?"
                : "SELECT COUNT(*) FROM `asset_service_contracts` WHERE contract_code = ?"
        );
        $dupStmt->execute($id !== null ? [$contractCode, $id] : [$contractCode]);
        if ((int)$dupStmt->fetchColumn() > 0) {
            throw new InvalidArgumentException("รหัสสัญญา MA \"{$contractCode}\" มีอยู่ในระบบแล้ว");
        }

        $chkAsset = $pdo->prepare("SELECT id FROM `assets` WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        foreach ($uniqueAssetIds as $aid) {
            $chkAsset->execute([$aid]);
            if (!$chkAsset->fetchColumn()) {
                throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$aid} ในทะเบียน");
            }
        }

        if ($id !== null && $id > 0) {
            $upd = $pdo->prepare(
                "UPDATE `asset_service_contracts`
                 SET contract_code = ?, title = ?, coverage_type = ?, contract_id = ?,
                     vendor_id = ?, vendor_name = ?, vendor_phone = ?,
                     start_date = ?, end_date = ?, contract_amount = ?,
                     pm_visits_per_year = ?, response_sla_hours = ?, status = ?, note = ?
                 WHERE id = ?"
            );
            $upd->execute([
                $contractCode, $title, $coverageType, $contractId,
                $vendorId, $vendorName, $vendorPhone,
                $startDate, $endDate, $contractAmount,
                $pmVisitsPerYear, $responseSlaHours, $status, $note,
                $id,
            ]);
            $scId = $id;

            // เคลียร์ pointer ma_contract_id ของครุภัณฑ์เดิมที่เคยผูกกับสัญญานี้ก่อนผูกใหม่
            $pdo->prepare("UPDATE `assets` SET ma_contract_id = NULL WHERE ma_contract_id = ?")->execute([$scId]);
            $pdo->prepare("DELETE FROM `asset_service_contract_items` WHERE service_contract_id = ?")->execute([$scId]);
        } else {
            $ins = $pdo->prepare(
                "INSERT INTO `asset_service_contracts`
                    (contract_code, title, coverage_type, contract_id, vendor_id, vendor_name, vendor_phone,
                     start_date, end_date, contract_amount, pm_visits_per_year, response_sla_hours, status, note, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $ins->execute([
                $contractCode, $title, $coverageType, $contractId, $vendorId, $vendorName, $vendorPhone,
                $startDate, $endDate, $contractAmount, $pmVisitsPerYear, $responseSlaHours, $status, $note, $userId,
            ]);
            $scId = (int)$pdo->lastInsertId();
        }

        $insItem = $pdo->prepare(
            "INSERT INTO `asset_service_contract_items` (service_contract_id, asset_id, note) VALUES (?, ?, NULL)"
        );
        $updAssetMa = $pdo->prepare("UPDATE `assets` SET ma_contract_id = ? WHERE id = ?");
        foreach ($uniqueAssetIds as $aid) {
            $insItem->execute([$scId, $aid]);
            if ($status === 'active') {
                $updAssetMa->execute([$scId, $aid]);
            }
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            $act = ($id !== null && $id > 0) ? 'update_service_contract' : 'create_service_contract';
            logAudit($act, 'service_contract', $scId, "บันทึกสัญญาบำรุงรักษา {$contractCode} ({$title}) จำนวน " . count($uniqueAssetIds) . " รายการ");
        }

        return $scId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ดึงข้อมูลสัญญาบำรุงรักษา 1 ฉบับ พร้อมรายการครุภัณฑ์ที่ผูกอยู่
 */
function serviceContractGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT sc.*,
                COALESCE(v.name, sc.vendor_name) AS effective_vendor_name,
                COALESCE(v.phone, sc.vendor_phone) AS effective_vendor_phone,
                c.doc_no AS linked_contract_doc_no,
                u.fullname AS creator_name
         FROM `asset_service_contracts` sc
         LEFT JOIN `vendors` v ON v.id = sc.vendor_id
         LEFT JOIN `contracts` c ON c.id = sc.contract_id
         LEFT JOIN `users` u ON u.id = sc.created_by
         WHERE sc.id = ?"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    $itemStmt = $pdo->prepare(
        "SELECT sci.*, a.asset_code, a.name AS asset_name, a.serial_number, a.location,
                a.status AS asset_status, d.name AS department_name
         FROM `asset_service_contract_items` sci
         JOIN `assets` a ON a.id = sci.asset_id
         LEFT JOIN `departments` d ON d.id = a.department_id
         WHERE sci.service_contract_id = ?
         ORDER BY a.asset_code ASC, a.id ASC"
    );
    $itemStmt->execute([$id]);
    $row['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    return $row;
}

/**
 * รายการสัญญาบำรุงรักษาทั้งหมด พร้อมตัวกรอง status, coverage_type, search
 */
function serviceContractList(array $filters = []): array
{
    global $pdo;

    $where  = ['1=1'];
    $params = [];

    if (!empty($filters['status'])) {
        $where[]  = 'sc.status = ?';
        $params[] = (string)$filters['status'];
    }
    if (!empty($filters['coverage_type'])) {
        $where[]  = 'sc.coverage_type = ?';
        $params[] = (string)$filters['coverage_type'];
    }
    if (!empty($filters['search'])) {
        $kw       = '%' . trim((string)$filters['search']) . '%';
        $where[]  = '(sc.contract_code LIKE ? OR sc.title LIKE ? OR sc.vendor_name LIKE ? OR v.name LIKE ?)';
        $params[] = $kw;
        $params[] = $kw;
        $params[] = $kw;
        $params[] = $kw;
    }

    $stmt = $pdo->prepare(
        "SELECT sc.*,
                COALESCE(v.name, sc.vendor_name) AS effective_vendor_name,
                COALESCE(v.phone, sc.vendor_phone) AS effective_vendor_phone,
                COALESCE(agg.asset_count, 0) AS asset_count,
                DATEDIFF(sc.end_date, CURDATE()) AS days_remaining
         FROM `asset_service_contracts` sc
         LEFT JOIN `vendors` v ON v.id = sc.vendor_id
         LEFT JOIN (
             SELECT service_contract_id, COUNT(*) AS asset_count
             FROM `asset_service_contract_items`
             GROUP BY service_contract_id
         ) agg ON agg.service_contract_id = sc.id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY sc.status ASC, sc.end_date ASC, sc.id DESC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ตรวจสอบความคุ้มครองประกันและสัญญา MA ของครุภัณฑ์ 1 ชิ้น ณ วันที่ระบุ (Warranty & MA Cost Guard)
 * คืนข้อมูลความคุ้มครองครบชุดเพื่อให้หน้าแจ้งซ่อม/รับงานซ่อมแจ้งเตือนห้ามจ่ายเงินซ้ำซ้อน
 */
function checkAssetWarrantyAndMaCoverage(int $assetId, ?string $asOfDate = null): array
{
    global $pdo;

    $date = ($asOfDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOfDate))
        ? $asOfDate
        : date('Y-m-d');

    $aStmt = $pdo->prepare(
        "SELECT a.id, a.asset_code, a.name, a.warranty_expiry, a.vendor_id, a.contract_id,
                v.name AS vendor_name, v.phone AS vendor_phone,
                c.doc_no AS contract_doc_no
         FROM `assets` a
         LEFT JOIN `vendors` v ON v.id = a.vendor_id
         LEFT JOIN `contracts` c ON c.id = a.contract_id
         WHERE a.id = ?"
    );
    $aStmt->execute([$assetId]);
    $asset = $aStmt->fetch(PDO::FETCH_ASSOC);
    if ($asset === false) {
        return [
            'is_covered'        => false,
            'under_warranty'    => false,
            'under_ma'          => false,
            'cost_guard_alert'  => false,
            'coverage_summary'  => null,
            'warranty_expiry'   => null,
            'warranty_days_left'=> null,
            'active_ma'         => null,
        ];
    }

    $underWarranty    = false;
    $warrantyDaysLeft = null;
    if (!empty($asset['warranty_expiry'])) {
        $dRef = new DateTime($date);
        $dExp = new DateTime($asset['warranty_expiry']);
        $diff = (int)$dRef->diff($dExp)->format('%r%a');
        $warrantyDaysLeft = $diff;
        if ($asset['warranty_expiry'] >= $date) {
            $underWarranty = true;
        }
    }

    $maStmt = $pdo->prepare(
        "SELECT sc.*,
                COALESCE(v.name, sc.vendor_name) AS effective_vendor_name,
                COALESCE(v.phone, sc.vendor_phone) AS effective_vendor_phone
         FROM `asset_service_contracts` sc
         JOIN `asset_service_contract_items` sci ON sci.service_contract_id = sc.id
         LEFT JOIN `vendors` v ON v.id = sc.vendor_id
         WHERE sci.asset_id = ?
           AND sc.status = 'active'
           AND sc.start_date <= ?
           AND sc.end_date >= ?
         ORDER BY FIELD(sc.coverage_type, 'full_ma', 'warranty', 'labor_only', 'preventive_only'), sc.end_date DESC
         LIMIT 1"
    );
    $maStmt->execute([$assetId, $date, $date]);
    $activeMa = $maStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $underMa  = ($activeMa !== null);

    $isCovered = ($underWarranty || $underMa);
    $parts     = [];
    if ($underWarranty) {
        $parts[] = "อยู่ในระยะรับประกันถึง {$asset['warranty_expiry']} (เหลือ {$warrantyDaysLeft} วัน)";
    }
    if ($underMa) {
        $covLabel = [
            'warranty'        => 'ประกันศูนย์',
            'full_ma'         => 'MA รวมอะไหล่และค่าแรง',
            'labor_only'      => 'MA เฉพาะค่าแรง',
            'preventive_only' => 'MA เฉพาะตรวจเช็คตามรอบ (PM)',
        ][$activeMa['coverage_type']] ?? $activeMa['coverage_type'];
        $parts[] = "มีสัญญา {$activeMa['contract_code']} ({$covLabel}) ถึง {$activeMa['end_date']} "
            . "ติดต่อ: " . ($activeMa['effective_vendor_name'] ?: '-')
            . (!empty($activeMa['effective_vendor_phone']) ? " โทร {$activeMa['effective_vendor_phone']}" : '')
            . " (SLA {$activeMa['response_sla_hours']} ชม.)";
    }

    // แจ้งเตือน Cost Guard เมื่ออยู่ในประกัน หรือ MA ที่ครอบคลุมค่าแรง/อะไหล่
    $costGuardAlert = $underWarranty || ($underMa && in_array($activeMa['coverage_type'], ['warranty', 'full_ma', 'labor_only'], true));

    return [
        'is_covered'         => $isCovered,
        'under_warranty'     => $underWarranty,
        'under_ma'           => $underMa,
        'cost_guard_alert'   => $costGuardAlert,
        'coverage_summary'   => $parts ? implode(' | ', $parts) : null,
        'warranty_expiry'    => $asset['warranty_expiry'] ?: null,
        'warranty_days_left' => $warrantyDaysLeft,
        'asset_vendor_id'    => $asset['vendor_id'] ? (int)$asset['vendor_id'] : null,
        'asset_vendor_name'  => $asset['vendor_name'] ?: null,
        'asset_vendor_phone' => $asset['vendor_phone'] ?: null,
        'active_ma'          => $activeMa,
    ];
}

/**
 * รายการครุภัณฑ์ที่ประกันกำลังจะหมดอายุ และสัญญา MA ที่กำลังจะหมดอายุภายใน $withinDays วัน
 */
function expiringWarrantyAndMaList(int $withinDays = 60): array
{
    global $pdo;

    $withinDays = max(1, min(365, $withinDays));

    $wStmt = $pdo->prepare(
        "SELECT a.id, a.asset_code, a.name, a.warranty_expiry, a.price, a.location,
                d.name AS department_name, v.name AS vendor_name, v.phone AS vendor_phone,
                DATEDIFF(a.warranty_expiry, CURDATE()) AS days_remaining
         FROM `assets` a
         LEFT JOIN `departments` d ON d.id = a.department_id
         LEFT JOIN `vendors` v ON v.id = a.vendor_id
         WHERE a.deleted_at IS NULL
           AND a.status != 'จำหน่าย'
           AND a.warranty_expiry IS NOT NULL
           AND a.warranty_expiry BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY)
         ORDER BY a.warranty_expiry ASC, a.id ASC"
    );
    $wStmt->execute([$withinDays]);
    $expiringWarranties = $wStmt->fetchAll(PDO::FETCH_ASSOC);

    $mStmt = $pdo->prepare(
        "SELECT sc.*,
                COALESCE(v.name, sc.vendor_name) AS effective_vendor_name,
                COALESCE(v.phone, sc.vendor_phone) AS effective_vendor_phone,
                DATEDIFF(sc.end_date, CURDATE()) AS days_remaining,
                (SELECT COUNT(*) FROM `asset_service_contract_items` sci WHERE sci.service_contract_id = sc.id) AS asset_count
         FROM `asset_service_contracts` sc
         LEFT JOIN `vendors` v ON v.id = sc.vendor_id
         WHERE sc.status = 'active'
           AND sc.end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY)
         ORDER BY sc.end_date ASC, sc.id ASC"
    );
    $mStmt->execute([$withinDays]);
    $expiringMaContracts = $mStmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'within_days'           => $withinDays,
        'expiring_warranties'   => $expiringWarranties,
        'expiring_ma_contracts' => $expiringMaContracts,
    ];
}
