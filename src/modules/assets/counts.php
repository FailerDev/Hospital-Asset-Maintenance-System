<?php
/**
 * src/modules/assets/counts.php
 *
 * ตรวจนับครุภัณฑ์ประจำปี (asset_counts / asset_count_items) — C02
 *
 * *** ข้อสำคัญของไฟล์นี้ ***
 * นี่คือรายงานสถานภาพ (audit finding) ไม่ใช่การปรับยอดคงคลังแบบวัสดุ — ไม่มีจุดใดในไฟล์นี้ที่
 * UPDATE ตาราง `assets` (location/department_id/responsible_person/status) เลย การเปลี่ยน
 * ทะเบียนจริงจากผลตรวจนับเป็นการตัดสินใจเชิงบริหารที่ทำแยกต่างหาก
 */
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';

const ASSET_COUNT_FOUND_STATUSES = ['found', 'not_found', 'moved', 'damaged'];

/**
 * เริ่มรอบตรวจนับครุภัณฑ์ใหม่ สแนปช็อต location/department_id/responsible_person ของแต่ละชิ้น
 * ณ ตอนเริ่มรอบ (ไม่ใช่ค่าที่จะเปลี่ยนไปตามข้อมูลจริงระหว่างที่รอบยังเปิดอยู่)
 */
function startAssetCount(array $header, array $assetIds, ?int $userId = null): int
{
    global $pdo;

    // =================================================================
    // 1. ตรวจก่อนแตะฐานข้อมูล
    // =================================================================
    if (!$assetIds) {
        throw new InvalidArgumentException('รอบตรวจนับต้องมีอย่างน้อยหนึ่งครุภัณฑ์ — รอบที่ไม่มีรายการไม่ควรมีอยู่');
    }

    $countDate = trim((string)($header['count_date'] ?? ''));
    $dt = DateTime::createFromFormat('Y-m-d', $countDate);
    if ($countDate === '' || !$dt || $dt->format('Y-m-d') !== $countDate) {
        throw new InvalidArgumentException('กรุณาระบุวันที่ตรวจนับ (count_date) ในรูปแบบ YYYY-MM-DD ให้ถูกต้อง');
    }

    $fiscalYearId = (isset($header['fiscal_year_id']) && $header['fiscal_year_id'] !== null && $header['fiscal_year_id'] !== '')
        ? (int)$header['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException(
            'ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อนเริ่มตรวจนับ'
        );
    }
    $fyChk = $pdo->prepare("SELECT COUNT(*) FROM `fiscal_years` WHERE id = ?");
    $fyChk->execute([$fiscalYearId]);
    if ((int)$fyChk->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    $note = (isset($header['note']) && trim((string)$header['note']) !== '') ? trim((string)$header['note']) : null;
    if ($note !== null && mb_strlen($note) > 500) {
        throw new InvalidArgumentException('หมายเหตุต้องยาวไม่เกิน 500 ตัวอักษร');
    }

    $uniqueAssetIds = array_values(array_unique(array_filter(array_map('intval', $assetIds), fn($v) => $v > 0)));
    if (!$uniqueAssetIds) {
        throw new InvalidArgumentException('รอบตรวจนับต้องมีอย่างน้อยหนึ่งครุภัณฑ์ — รอบที่ไม่มีรายการไม่ควรมีอยู่');
    }

    // =================================================================
    // 2. ทำทั้งหมดในหนึ่งธุรกรรม (ล็อกแถว assets ด้วย FOR UPDATE ก่อนเขียน)
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        // ตรวจและล็อกครุภัณฑ์ทุกชิ้นก่อนสร้างหัวรอบ — ห้ามรวมครุภัณฑ์ที่ถูกลบหรือจำหน่ายแล้ว
        $lockAsset = $pdo->prepare("SELECT location, department_id, responsible_person, status, deleted_at FROM `assets` WHERE id = ? FOR UPDATE");
        $snapshots = [];
        foreach ($uniqueAssetIds as $assetId) {
            $lockAsset->execute([$assetId]);
            $row = $lockAsset->fetch(PDO::FETCH_ASSOC);
            if ($row === false || $row['deleted_at'] !== null) {
                throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$assetId} (หรือถูกลบไปแล้ว)");
            }
            if ($row['status'] === 'จำหน่าย') {
                throw new InvalidArgumentException("ครุภัณฑ์รหัส {$assetId} จำหน่ายไปแล้ว ไม่ต้องนำมาตรวจนับ");
            }
            $snapshots[$assetId] = $row;
        }

        $insHeader = $pdo->prepare(
            "INSERT INTO `asset_counts` (fiscal_year_id, count_date, status, note, created_by)
             VALUES (?, ?, 'draft', ?, ?)"
        );
        $insHeader->execute([$fiscalYearId, $countDate, $note, $userId]);
        $countId = (int)$pdo->lastInsertId();

        $insItem = $pdo->prepare(
            "INSERT INTO `asset_count_items`
                (count_id, asset_id, expected_location, expected_department_id, expected_responsible_person)
             VALUES (?, ?, ?, ?, ?)"
        );
        foreach ($snapshots as $assetId => $row) {
            $insItem->execute([$countId, $assetId, $row['location'], $row['department_id'], $row['responsible_person']]);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('start_asset_count', 'asset_count', $countId, 'เริ่มรอบตรวจนับครุภัณฑ์จำนวน ' . count($snapshots) . ' รายการ');
        }

        return $countId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function _assetCountItemRow(int $itemId): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT aci.*, ac.status AS count_status
         FROM `asset_count_items` aci
         JOIN `asset_counts` ac ON ac.id = aci.count_id
         WHERE aci.id = ?"
    );
    $stmt->execute([$itemId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/**
 * บันทึกผลตรวจนับทีละครุภัณฑ์ แก้ซ้ำได้ตราบใดที่รอบยังเป็น draft
 */
function recordAssetCountResult(int $countId, int $itemId, string $foundStatus, ?string $actualLocation = null, ?string $note = null): void
{
    global $pdo;

    $item = _assetCountItemRow($itemId);
    if ($item === null) {
        throw new InvalidArgumentException("ไม่พบรายการตรวจนับรหัส {$itemId}");
    }
    if ((int)$item['count_id'] !== $countId) {
        throw new InvalidArgumentException("รายการตรวจนับรหัส {$itemId} ไม่ใช่ของรอบตรวจนับรหัส {$countId}");
    }
    if ($item['count_status'] !== 'draft') {
        throw new RuntimeException("รอบตรวจนับรหัส {$countId} ปิดไปแล้ว (finalized) แก้ไขผลนับเพิ่มไม่ได้");
    }
    if (!in_array($foundStatus, ASSET_COUNT_FOUND_STATUSES, true)) {
        throw new InvalidArgumentException(
            "found_status ไม่ถูกต้อง: \"{$foundStatus}\" ต้องเป็นหนึ่งใน " . implode(', ', ASSET_COUNT_FOUND_STATUSES)
        );
    }

    $actualLocation = ($actualLocation !== null && trim($actualLocation) !== '') ? trim($actualLocation) : null;
    if ($actualLocation !== null && mb_strlen($actualLocation) > 255) {
        throw new InvalidArgumentException('ที่ตั้งจริง (actual_location) ต้องยาวไม่เกิน 255 ตัวอักษร');
    }
    $note = ($note !== null && trim($note) !== '') ? trim($note) : null;
    if ($note !== null && mb_strlen($note) > 500) {
        throw new InvalidArgumentException('หมายเหตุต้องยาวไม่เกิน 500 ตัวอักษร');
    }

    $upd = $pdo->prepare(
        "UPDATE `asset_count_items` SET found_status = ?, actual_location = ?, note = ? WHERE id = ?"
    );
    $upd->execute([$foundStatus, $actualLocation, $note, $itemId]);
}

/**
 * ปิดรอบตรวจนับ — ล็อกหัวรอบและรายการด้วย FOR UPDATE ในธุรกรรมเดียวก่อนจ่ายเลขที่เอกสาร (annu)
 * ป้องกัน race condition กินเลขเอกสารซ้ำ
 */
function finalizeAssetCount(int $countId, ?int $userId = null): array
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT * FROM `asset_counts` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$countId]);
        $count = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($count === false) {
            throw new InvalidArgumentException("ไม่พบรอบตรวจนับรหัส {$countId}");
        }
        if ($count['status'] !== 'draft') {
            throw new RuntimeException("รอบตรวจนับรหัส {$countId} ปิดไปแล้ว (finalized) ปิดซ้ำไม่ได้");
        }

        $itemsStmt = $pdo->prepare("SELECT found_status FROM `asset_count_items` WHERE count_id = ? FOR UPDATE");
        $itemsStmt->execute([$countId]);
        $statuses = $itemsStmt->fetchAll(PDO::FETCH_COLUMN);
        $itemCount = count($statuses);
        $pendingCount = count(array_filter($statuses, fn($s) => $s === 'pending'));
        if ($pendingCount > 0) {
            throw new RuntimeException("ปิดรอบตรวจนับไม่ได้ ยังเหลือ {$pendingCount} ครุภัณฑ์ที่ยังไม่ได้กรอกผลตรวจนับ");
        }

        $fiscalYearId = (int)$count['fiscal_year_id'];
        $docNo = nextDocNo('annu', $fiscalYearId);

        $upd = $pdo->prepare("UPDATE `asset_counts` SET status = 'finalized', doc_no = ?, finalized_at = NOW() WHERE id = ? AND status = 'draft'");
        $upd->execute([$docNo, $countId]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException("รอบตรวจนับรหัส {$countId} ถูกปิดไปแล้วโดยคำขออื่น");
        }

        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if (function_exists('logAudit')) {
        logAudit('finalize_asset_count', 'asset_count', $countId, "ปิดรอบตรวจนับครุภัณฑ์ เลขที่ {$docNo} ({$itemCount} รายการ)");
    }

    return ['count_id' => $countId, 'doc_no' => $docNo, 'item_count' => $itemCount];
}

/**
 * รายการรอบตรวจนับครุภัณฑ์ทั้งหมด (ล่าสุดก่อน) พร้อมจำนวนครุภัณฑ์/ค้างกรอก/ปีงบ/ชื่อผู้สร้าง
 */
function assetCountList(): array
{
    global $pdo;

    $stmt = $pdo->query(
        "SELECT ac.*,
                fy.year_be,
                u.fullname AS creator_name,
                COALESCE(agg.item_count, 0) AS item_count,
                COALESCE(agg.pending_count, 0) AS pending_count
         FROM `asset_counts` ac
         LEFT JOIN `fiscal_years` fy ON fy.id = ac.fiscal_year_id
         LEFT JOIN `users` u ON u.id = ac.created_by
         LEFT JOIN (
             SELECT count_id,
                    COUNT(*) AS item_count,
                    SUM(CASE WHEN found_status = 'pending' THEN 1 ELSE 0 END) AS pending_count
             FROM `asset_count_items`
             GROUP BY count_id
         ) agg ON agg.count_id = ac.id
         ORDER BY ac.created_at DESC, ac.id DESC"
    );
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * รอบตรวจนับหนึ่งรอบพร้อมรายการทั้งหมด (join รหัส/ชื่อครุภัณฑ์มาด้วย) หรือ null ถ้าไม่พบ
 */
function assetCountGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT * FROM `asset_counts` WHERE id = ?");
    $stmt->execute([$id]);
    $count = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($count === false) {
        return null;
    }

    $itemStmt = $pdo->prepare(
        "SELECT aci.*, a.asset_code, a.name AS asset_name, d.name AS expected_department_name
         FROM `asset_count_items` aci
         JOIN `assets` a ON a.id = aci.asset_id
         LEFT JOIN `departments` d ON d.id = aci.expected_department_id
         WHERE aci.count_id = ?
         ORDER BY a.asset_code"
    );
    $itemStmt->execute([$id]);
    $count['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    return $count;
}

/**
 * ค้นหารายการตรวจนับภายในรอบด้วยเลขครุภัณฑ์ (asset_code), เลขเครื่อง (serial_number) หรือรหัส asset_id จาก QR Scan
 */
function findAssetCountItemByScan(int $countId, string $codeOrId): ?array
{
    global $pdo;

    $needle = trim($codeOrId);
    if ($needle === '') {
        return null;
    }

    // รองรับ URL จากสติกเกอร์ QR เช่น .../asset_qr.php?id=123 หรือ .../repair_form.php?asset_id=123
    if (preg_match('/[?&](?:asset_id|id)=(\d+)/', $needle, $m)) {
        $needle = $m[1];
    }

    $stmt = $pdo->prepare(
        "SELECT aci.*, a.asset_code, a.name AS asset_name, a.serial_number, d.name AS expected_department_name
         FROM `asset_count_items` aci
         JOIN `assets` a ON a.id = aci.asset_id
         LEFT JOIN `departments` d ON d.id = aci.expected_department_id
         WHERE aci.count_id = ?
           AND (a.asset_code = ? OR a.serial_number = ? OR (a.id = ? AND ? REGEXP '^[0-9]+$'))
         LIMIT 1"
    );
    $stmt->execute([$countId, $needle, $needle, ctype_digit($needle) ? (int)$needle : 0, $needle]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/**
 * ดึงรายการครุภัณฑ์ที่ตรวจนับพบว่า 'moved' (ย้ายที่ตั้ง) หรือ 'damaged' (ชำรุด) ในรอบตรวจนับ
 * เพื่อส่งต่อไปสร้างใบโอนย้ายครุภัณฑ์ (อค.) หรือใบขอจำหน่ายพัสดุได้ทันทีใน 1 คลิก
 */
function assetCountMovedVarianceItems(int $countId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT aci.*, a.asset_code, a.name AS asset_name, a.department_id AS current_department_id,
                a.location AS current_location, a.responsible_person AS current_responsible_person,
                d.name AS expected_department_name
         FROM `asset_count_items` aci
         JOIN `assets` a ON a.id = aci.asset_id
         LEFT JOIN `departments` d ON d.id = aci.expected_department_id
         WHERE aci.count_id = ? AND aci.found_status IN ('moved', 'damaged', 'not_found')
         ORDER BY aci.found_status ASC, a.asset_code ASC"
    );
    $stmt->execute([$countId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
