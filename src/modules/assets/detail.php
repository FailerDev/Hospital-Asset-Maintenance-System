<?php
/**
 * src/modules/assets/detail.php
 *
 * แก้ไขคอลัมน์ที่ C01 เพิ่มเข้า assets (category_id, life_years, salvage_value, ...) และสรุป
 * ต้นทุนซ่อมสะสมต่อชิ้นจากตาราง repairs ที่มีอยู่แล้ว (ไม่มีตารางใหม่ในไฟล์นี้เลย) — C04
 *
 * *** ข้อสำคัญของไฟล์นี้ ***
 * updateAssetExtendedInfo() เขียนได้เฉพาะ 10 คอลัมน์ที่ C01 เพิ่มเข้ามาเท่านั้น ห้ามแตะคอลัมน์เดิม
 * ของระบบแจ้งซ่อม (name/location/status/price/received_date ฯลฯ) แม้แต่คอลัมน์เดียว
 */
require_once __DIR__ . '/../shared/master_data.php';

/**
 * แก้ไขข้อมูลเพิ่มเติมของครุภัณฑ์หนึ่งชิ้น (คอลัมน์ที่ C01 เพิ่มเข้า assets เท่านั้น)
 *
 * @param array{
 *   category_id?: int|string|null, life_years?: int|string, salvage_value?: string,
 *   depreciation_method?: string, funding_source_id?: int|string|null,
 *   acquisition_type?: string|null, brand?: string|null, model?: string|null,
 *   serial_number?: string|null, warranty_expiry?: string|null
 * } $data
 */
function updateAssetExtendedInfo(int $assetId, array $data, ?int $userId = null): void
{
    global $pdo;

    $chk = $pdo->prepare("SELECT status, deleted_at FROM `assets` WHERE id = ?");
    $chk->execute([$assetId]);
    $asset = $chk->fetch(PDO::FETCH_ASSOC);
    if ($asset === false) {
        throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$assetId}");
    }
    if ($asset['deleted_at'] !== null) {
        throw new InvalidArgumentException("ครุภัณฑ์รหัส {$assetId} ถูกลบไปแล้ว แก้ไขข้อมูลไม่ได้");
    }
    if ($asset['status'] === 'จำหน่าย') {
        throw new InvalidArgumentException("ครุภัณฑ์รหัส {$assetId} จำหน่ายไปแล้ว แก้ไขข้อมูลเพิ่มเติมไม่ได้อีก");
    }

    $categoryId = null;
    if (isset($data['category_id']) && $data['category_id'] !== null && $data['category_id'] !== '') {
        $categoryId = (int)$data['category_id'];
        if (masterGet('asset_categories', $categoryId) === null) {
            throw new InvalidArgumentException("ไม่พบหมวดครุภัณฑ์รหัส {$categoryId}");
        }
    }

    $fundingSourceId = null;
    if (isset($data['funding_source_id']) && $data['funding_source_id'] !== null && $data['funding_source_id'] !== '') {
        $fundingSourceId = (int)$data['funding_source_id'];
        if (masterGet('funding_sources', $fundingSourceId) === null) {
            throw new InvalidArgumentException("ไม่พบแหล่งเงินรหัส {$fundingSourceId}");
        }
    }

    $lifeYearsRaw = $data['life_years'] ?? 0;
    if ($lifeYearsRaw === '' || $lifeYearsRaw === null) {
        $lifeYearsRaw = 0;
    }
    if (!is_numeric($lifeYearsRaw) || (int)$lifeYearsRaw < 0 || (int)$lifeYearsRaw > 100) {
        throw new InvalidArgumentException('life_years ต้องเป็นตัวเลขระหว่าง 0 ถึง 100 ปี');
    }
    $lifeYears = (int)$lifeYearsRaw;

    $salvageValueRaw = trim((string)($data['salvage_value'] ?? '0'));
    if ($salvageValueRaw === '') {
        $salvageValueRaw = '0';
    }
    if (!preg_match('/^-?\d+(\.\d+)?$/', $salvageValueRaw)) {
        throw new InvalidArgumentException('salvage_value ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง');
    }
    $salvageValue = bcadd($salvageValueRaw, '0', 2);
    if (bccomp($salvageValue, '0', 2) < 0) {
        throw new InvalidArgumentException('salvage_value ต้องไม่ติดลบ');
    }

    $depreciationMethod = (string)($data['depreciation_method'] ?? 'straight_line');
    if ($depreciationMethod !== 'straight_line') {
        throw new InvalidArgumentException("depreciation_method รองรับแค่ 'straight_line' ในเฟสนี้");
    }

    $acquisitionType = (isset($data['acquisition_type']) && trim((string)$data['acquisition_type']) !== '')
        ? trim((string)$data['acquisition_type']) : null;
    if ($acquisitionType !== null && mb_strlen($acquisitionType) > 30) {
        throw new InvalidArgumentException('ลักษณะการได้มา (acquisition_type) ต้องยาวไม่เกิน 30 ตัวอักษร');
    }
    $brand = (isset($data['brand']) && trim((string)$data['brand']) !== '') ? trim((string)$data['brand']) : null;
    if ($brand !== null && mb_strlen($brand) > 100) {
        throw new InvalidArgumentException('ยี่ห้อ (brand) ต้องยาวไม่เกิน 100 ตัวอักษร');
    }
    $model = (isset($data['model']) && trim((string)$data['model']) !== '') ? trim((string)$data['model']) : null;
    if ($model !== null && mb_strlen($model) > 100) {
        throw new InvalidArgumentException('รุ่น (model) ต้องยาวไม่เกิน 100 ตัวอักษร');
    }
    $serialNumber = (isset($data['serial_number']) && trim((string)$data['serial_number']) !== '')
        ? trim((string)$data['serial_number']) : null;
    if ($serialNumber !== null && mb_strlen($serialNumber) > 100) {
        throw new InvalidArgumentException('เลขเครื่อง (serial_number) ต้องยาวไม่เกิน 100 ตัวอักษร');
    }

    $warrantyExpiry = null;
    if (isset($data['warranty_expiry']) && trim((string)$data['warranty_expiry']) !== '') {
        $warrantyExpiry = trim((string)$data['warranty_expiry']);
        $wdt = DateTime::createFromFormat('Y-m-d', $warrantyExpiry);
        if (!$wdt || $wdt->format('Y-m-d') !== $warrantyExpiry) {
            throw new InvalidArgumentException('warranty_expiry รูปแบบวันที่ไม่ถูกต้อง (ต้องเป็น YYYY-MM-DD)');
        }
    }

    $upd = $pdo->prepare(
        "UPDATE `assets` SET
            category_id = ?, life_years = ?, salvage_value = ?, depreciation_method = ?,
            funding_source_id = ?, acquisition_type = ?, brand = ?, model = ?,
            serial_number = ?, warranty_expiry = ?
         WHERE id = ? AND deleted_at IS NULL AND status != 'จำหน่าย'"
    );
    $upd->execute([
        $categoryId, $lifeYears, $salvageValue, $depreciationMethod,
        $fundingSourceId, $acquisitionType, $brand, $model,
        $serialNumber, $warrantyExpiry, $assetId,
    ]);

    if (function_exists('logAudit')) {
        logAudit('update_asset_extended', 'asset', $assetId, "อัปเดตข้อมูลเพิ่มเติมครุภัณฑ์ (อายุใช้งาน {$lifeYears} ปี, ราคาซาก {$salvageValue})");
    }
}

/**
 * สรุปต้นทุนซ่อมสะสมของครุภัณฑ์หนึ่งชิ้น — นับรวมเฉพาะงานที่ status='ซ่อมเสร็จ' เข้ายอดเงิน
 * (งานที่ยังไม่เสร็จมี estimated_cost เป็นแค่ตัวเลขประมาณการ ไม่ใช่ต้นทุนที่เกิดขึ้นจริงแล้ว)
 */
function assetRepairCostSummary(int $assetId): array
{
    global $pdo;

    $totalStmt = $pdo->prepare(
        "SELECT COUNT(*) AS completed_count, COALESCE(SUM(estimated_cost), 0) AS completed_total_cost
         FROM `repairs` WHERE asset_id = ? AND status = 'ซ่อมเสร็จ'"
    );
    $totalStmt->execute([$assetId]);
    $totals = $totalStmt->fetch(PDO::FETCH_ASSOC);

    $pendingStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM `repairs` WHERE asset_id = ? AND status != 'ซ่อมเสร็จ'"
    );
    $pendingStmt->execute([$assetId]);
    $pendingCount = (int)$pendingStmt->fetchColumn();

    $listStmt = $pdo->prepare(
        "SELECT r.id, r.status, r.problem_description, r.estimated_cost, r.created_at, r.completed_at,
                COALESCE((
                    SELECT SUM((rqi.qty - COALESCE((SELECT SUM(sri.qty) FROM `stock_return_items` sri WHERE sri.requisition_issue_id = rqi.id), 0)) * rqi.unit_cost)
                    FROM `requisitions` req
                    JOIN `requisition_items` reqi ON reqi.requisition_id = req.id
                    JOIN `requisition_issues` rqi ON rqi.requisition_item_id = reqi.id
                    WHERE req.repair_id = r.id
                ), 0) AS actual_parts_cost
         FROM `repairs` r WHERE r.asset_id = ? ORDER BY r.created_at DESC"
    );
    $listStmt->execute([$assetId]);
    $repairs = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    $totalPartsCost = '0.00';
    foreach ($repairs as &$rp) {
        $rp['actual_parts_cost'] = bcadd((string)($rp['actual_parts_cost'] ?? '0'), '0', 2);
        $totalPartsCost = bcadd($totalPartsCost, $rp['actual_parts_cost'], 2);
    }
    unset($rp);

    return [
        'completed_count'      => (int)$totals['completed_count'],
        'completed_total_cost' => bcadd((string)$totals['completed_total_cost'], '0', 2),
        'actual_parts_cost'    => $totalPartsCost,
        'pending_count'        => $pendingCount,
        'repairs'              => $repairs,
    ];
}

/**
 * ครุภัณฑ์หนึ่งชิ้นพร้อมชื่อหมวด/แหล่งเงิน/หน่วยงาน (join เพื่อแสดงผล) หรือ null ถ้าไม่พบ/ถูกลบแล้ว
 */
function assetGetFull(int $assetId): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT a.*, ac.name_th AS category_name, fs.name_th AS funding_source_name, d.name AS department_name
         FROM `assets` a
         LEFT JOIN `asset_categories` ac ON ac.id = a.category_id
         LEFT JOIN `funding_sources` fs ON fs.id = a.funding_source_id
         LEFT JOIN `departments` d ON d.id = a.department_id
         WHERE a.id = ? AND a.deleted_at IS NULL"
    );
    $stmt->execute([$assetId]);
    $asset = $stmt->fetch(PDO::FETCH_ASSOC);

    return $asset === false ? null : $asset;
}
