<?php
/**
 * src/modules/assets/registry.php
 *
 * ศูนย์กลางทะเบียนครุภัณฑ์แบบครบวงจร (Unified Asset Registry, Bulk /001..N Splitter & 360-Degree Lifecycle Passbook)
 * - รวมฟอร์มบันทึกครุภัณฑ์หลัก + ข้อมูลบัญชี ว.804 + สเปกเฉพาะทาง (computer/medical/vehicle) ไว้ในจุดเดียว
 * - รองรับสร้างครุภัณฑ์แบบกลุ่มพร้อมแตกทะเบียนรายชิ้นอัตโนมัติ (createAssetBulkSplit -> /001..N)
 * - รองรับแตกแถวครุภัณฑ์เดิมที่เคยลงเป็นก้อน (quantity > 1) ออกเป็นรายชิ้น (splitGroupedAsset)
 * - สมุดพกครุภัณฑ์ 360 องศา (assetFullProfile) รวมข้อมูลทุกมิติ: สเปก, ค่าเสื่อม, ประวัติซ่อม & TCO/BER,
 *   สอบเทียบ HA, PM, โอนย้าย, ยืม-คืน, ประกัน & MA, และไฟล์แนบ
 * - ค้นหาครุภัณฑ์ความเร็วสูงสำหรับ Combobox หน้าแจ้งซ่อม/ยืม-คืน/โอนย้าย (assetSearchForCombobox)
 */
require_once __DIR__ . '/detail.php';
require_once __DIR__ . '/depreciation.php';
require_once __DIR__ . '/service_contracts.php';
require_once __DIR__ . '/transfers.php';
require_once __DIR__ . '/loans.php';
require_once __DIR__ . '/../shared/attachments.php';

/**
 * สร้างรหัสครุภัณฑ์แนะนำถัดไปตามหมวดหมู่และปีงบประมาณ พ.ศ. เช่น MED-69-0001, COM-69-0015
 */
function generateNextAssetCode(string $category, ?int $fiscalYearBe = null): string
{
    global $pdo;

    $prefixMap = [
        'computer'         => 'COM',
        'office'           => 'OFF',
        'vehicle'          => 'VEH',
        'medical'          => 'MED',
        'durable'          => 'DUR',
        'structure'        => 'STR',
        'construction'     => 'CON',
        'agriculture'      => 'AGR',
        'electrical_radio' => 'ELC',
        'kitchen'          => 'KIT',
        'advertising'      => 'ADV',
        'other'            => 'AST',
    ];
    $catPrefix = $prefixMap[$category] ?? 'AST';

    if ($fiscalYearBe === null || $fiscalYearBe <= 0) {
        $fyId = currentFiscalYearId();
        if ($fyId > 0) {
            $stmt = $pdo->prepare("SELECT year_be FROM `fiscal_years` WHERE id = ?");
            $stmt->execute([$fyId]);
            $fiscalYearBe = (int)$stmt->fetchColumn();
        }
        if (!$fiscalYearBe) {
            $fiscalYearBe = (int)date('Y') + 543;
        }
    }
    $yy   = substr((string)$fiscalYearBe, -2);
    $base = "{$catPrefix}-{$yy}-";

    $stmt = $pdo->prepare(
        "SELECT asset_code FROM `assets`
         WHERE asset_code LIKE ?
         ORDER BY LENGTH(asset_code) DESC, asset_code DESC
         LIMIT 50"
    );
    $stmt->execute([$base . '%']);
    $maxSeq = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $code) {
        if (preg_match('/^' . preg_quote($base, '/') . '(\d+)/', (string)$code, $m)) {
            $n = (int)$m[1];
            if ($n > $maxSeq) {
                $maxSeq = $n;
            }
        }
    }

    $next = $maxSeq + 1;
    do {
        $candidate = $base . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
        $chk = $pdo->prepare("SELECT COUNT(*) FROM `assets` WHERE asset_code = ?");
        $chk->execute([$candidate]);
        $exists = (int)$chk->fetchColumn() > 0;
        $next++;
    } while ($exists);

    return $candidate;
}

/**
 * สร้างหรืออัปเดตคอลัมน์เสริมระดับ Wave 1 ของแถวครุภัณฑ์ (risk_level, custodian_user_id, vendor_id,
 * funding_source_id, acquisition_type, serial_number, warranty_expiry, brand, model, contract_id, unit_seq)
 */
function _applyUnifiedExtendedColumns(int $assetId, array $data): void
{
    global $pdo;

    $riskLevel = (string)($data['risk_level'] ?? '');
    if (!in_array($riskLevel, ['high', 'medium', 'low', 'non_medical'], true)) {
        $cat = (string)($data['category'] ?? '');
        $riskLevel = ($cat === 'medical') ? 'medium' : 'non_medical';
    }

    $fundingSourceId = !empty($data['funding_source_id']) ? (int)$data['funding_source_id'] : null;
    $acquisitionType = isset($data['acquisition_type']) && trim((string)$data['acquisition_type']) !== ''
        ? mb_substr(trim((string)$data['acquisition_type']), 0, 30) : null;
    $brand = isset($data['brand']) && trim((string)$data['brand']) !== ''
        ? mb_substr(trim((string)$data['brand']), 0, 100) : null;
    $model = isset($data['model']) && trim((string)$data['model']) !== ''
        ? mb_substr(trim((string)$data['model']), 0, 100) : null;
    $serialNumber = isset($data['serial_number']) && trim((string)$data['serial_number']) !== ''
        ? mb_substr(trim((string)$data['serial_number']), 0, 100) : null;

    $warrantyExpiry = null;
    if (isset($data['warranty_expiry']) && trim((string)$data['warranty_expiry']) !== '') {
        $rawW = trim((string)$data['warranty_expiry']);
        if (function_exists('thaiDateToMysql')) {
            $parsedW = thaiDateToMysql($rawW);
            $warrantyExpiry = $parsedW !== null ? $parsedW : $rawW;
        } else {
            $warrantyExpiry = $rawW;
        }
        $wdt = DateTime::createFromFormat('Y-m-d', (string)$warrantyExpiry);
        if (!$wdt || $wdt->format('Y-m-d') !== $warrantyExpiry) {
            throw new InvalidArgumentException('รูปแบบวันหมดประกัน (warranty_expiry) ไม่ถูกต้อง');
        }
    }

    $custodianUserId = !empty($data['custodian_user_id']) ? (int)$data['custodian_user_id'] : null;
    $vendorId        = !empty($data['vendor_id']) ? (int)$data['vendor_id'] : null;
    $contractId      = !empty($data['contract_id']) ? (int)$data['contract_id'] : null;
    $unitSeq         = !empty($data['unit_seq']) ? (int)$data['unit_seq'] : null;

    // ถ้าระบุ life_years หรือ salvage_value มาโดยตรงจากฟอร์มแบบครบวงจร ให้เคารพค่าที่เจ้าหน้าที่พัสดุกำหนด
    $extraSets   = [];
    $extraParams = [];
    if (isset($data['life_years']) && $data['life_years'] !== '' && $data['life_years'] !== null) {
        $ly = max(0, min(100, (int)$data['life_years']));
        $extraSets[]   = 'life_years = ?';
        $extraParams[] = $ly;
    }
    if (isset($data['salvage_value']) && $data['salvage_value'] !== '' && $data['salvage_value'] !== null) {
        $sv = bcadd((string)$data['salvage_value'], '0', 2);
        if (bccomp($sv, '0.00', 2) >= 0) {
            $extraSets[]   = 'salvage_value = ?';
            $extraParams[] = $sv;
        }
    }
    if (isset($data['asset_class']) && in_array($data['asset_class'], ['capital', 'low_value', 'donated_non_dep'], true)) {
        $extraSets[]   = 'asset_class = ?';
        $extraParams[] = $data['asset_class'];
    }

    $sql = "UPDATE `assets` SET
                risk_level = ?,
                funding_source_id = COALESCE(?, funding_source_id),
                acquisition_type = COALESCE(?, acquisition_type),
                brand = COALESCE(?, brand),
                model = COALESCE(?, model),
                serial_number = ?,
                warranty_expiry = ?,
                custodian_user_id = ?,
                vendor_id = ?,
                contract_id = COALESCE(?, contract_id),
                unit_seq = COALESCE(?, unit_seq)"
        . ($extraSets ? ', ' . implode(', ', $extraSets) : '')
        . " WHERE id = ?";

    $params = array_merge([
        $riskLevel,
        $fundingSourceId,
        $acquisitionType,
        $brand,
        $model,
        $serialNumber,
        $warrantyExpiry,
        $custodianUserId,
        $vendorId,
        $contractId,
        $unitSeq,
    ], $extraParams, [$assetId]);

    $pdo->prepare($sql)->execute($params);
}

/**
 * สร้างครุภัณฑ์ใหม่แบบครบวงจรในขั้นตอนเดียว (ข้อมูลหลัก + ข้อมูลบัญชี ว.804 + สเปกเฉพาะหมวด)
 */
function createAssetUnified(array $data, ?int $userId = null): int
{
    global $pdo;

    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อครุภัณฑ์');
    }

    $category = trim((string)($data['category'] ?? 'computer'));
    $specs    = isset($data['specs']) && is_array($data['specs']) ? $data['specs'] : [];

    $receivedDate = null;
    if (!empty($data['received_date'])) {
        $rawRec = trim((string)$data['received_date']);
        $receivedDate = function_exists('thaiDateToMysql') ? (thaiDateToMysql($rawRec) ?? $rawRec) : $rawRec;
    }

    $assetCode = isset($data['asset_code']) && trim((string)$data['asset_code']) !== ''
        ? trim((string)$data['asset_code'])
        : (!empty($data['auto_generate_code']) ? generateNextAssetCode($category, !empty($data['fiscal_year']) ? (int)$data['fiscal_year'] : null) : null);

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        if ($assetCode !== null) {
            $dup = $pdo->prepare("SELECT COUNT(*) FROM `assets` WHERE asset_code = ?");
            $dup->execute([$assetCode]);
            if ((int)$dup->fetchColumn() > 0) {
                throw new InvalidArgumentException("เลขครุภัณฑ์ \"{$assetCode}\" มีอยู่ในระบบแล้ว");
            }
        }

        $payload = $data;
        $payload['asset_code']    = $assetCode;
        $payload['category']      = $category;
        $payload['received_date'] = $receivedDate;
        $payload['quantity']      = isset($data['quantity']) ? max(1, (int)$data['quantity']) : 1;

        $newId = (int)saveAssetWithSpecs($pdo, $payload, $specs, null);
        if ($newId <= 0) {
            throw new RuntimeException('ไม่สามารถบันทึกทะเบียนครุภัณฑ์ได้');
        }

        _applyUnifiedExtendedColumns($newId, $payload);

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('create_asset_unified', 'asset', $newId, "ลงทะเบียนครุภัณฑ์ {$name}" . ($assetCode ? " ({$assetCode})" : ''));
        }

        return $newId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * สร้างครุภัณฑ์แบบกลุ่มพร้อมแตกทะเบียนรายชิ้นอัตโนมัติ (1 แถวต่อ 1 ชิ้น รันเลข /001..N หรือรหัสต่อเนื่อง)
 * รองรับระบุ serial_number, location, department_id, responsible_person แยกรายชิ้นใน $perUnitOverrides
 *
 * @return int[] รายการ asset_id ที่สร้างทั้งหมด
 */
function createAssetBulkSplit(array $baseData, int $qty, array $perUnitOverrides = [], ?int $userId = null): array
{
    global $pdo;

    if ($qty < 1 || $qty > 200) {
        throw new InvalidArgumentException('จำนวนแตกทะเบียนครุภัณฑ์รายชิ้นต้องอยู่ระหว่าง 1 ถึง 200 ชิ้นต่อครั้ง');
    }

    $baseCode = isset($baseData['asset_code']) && trim((string)$baseData['asset_code']) !== ''
        ? rtrim(trim((string)$baseData['asset_code']), '/')
        : null;

    // คำนวณราคาทุนต่อ 1 ชิ้น (ถ้าระบุ unit_price ให้ใช้ unit_price มิฉะนั้นถือว่า price ในฟอร์มสร้างรายชิ้นคือราคาต่อชิ้น)
    $unitPriceRaw = $baseData['unit_price'] ?? ($baseData['price'] ?? null);
    $unitPrice = ($unitPriceRaw !== null && $unitPriceRaw !== '')
        ? bcadd((string)$unitPriceRaw, '0', 2)
        : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $padLen = $qty >= 100 ? 3 : ($qty >= 10 ? 2 : 3);
        $createdIds = [];

        for ($seq = 1; $seq <= $qty; $seq++) {
            $ovr = $perUnitOverrides[$seq - 1] ?? ($perUnitOverrides[$seq] ?? []);
            $unitData = $baseData;
            $unitData['quantity']   = 1;
            $unitData['price']      = $unitPrice;
            $unitData['unit_price'] = $unitPrice;
            $unitData['unit_seq']   = $seq;

            // ถ้าระบุ asset_code รายชิ้นใน override ให้ใช้ก่อน มิฉะนั้นต่อท้าย /001..N จากรหัสฐาน
            if (!empty($ovr['asset_code'])) {
                $unitData['asset_code'] = trim((string)$ovr['asset_code']);
            } elseif ($baseCode !== null) {
                $unitData['asset_code'] = $qty === 1
                    ? $baseCode
                    : ($baseCode . '/' . str_pad((string)$seq, $padLen, '0', STR_PAD_LEFT));
            } elseif (!empty($baseData['auto_generate_code'])) {
                $unitData['auto_generate_code'] = true;
                $unitData['asset_code']         = null;
            }

            foreach (['serial_number', 'location', 'department_id', 'responsible_person', 'custodian_user_id', 'notes'] as $f) {
                if (array_key_exists($f, $ovr) && $ovr[$f] !== '' && $ovr[$f] !== null) {
                    $unitData[$f] = $ovr[$f];
                }
            }

            $createdIds[] = createAssetUnified($unitData, $userId);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('bulk_split_create_asset', 'asset', $createdIds[0] ?? 0, "ลงทะเบียนครุภัณฑ์แบบแตกรายชิ้น จำนวน {$qty} ชิ้น");
        }

        return $createdIds;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * แตกแถวครุภัณฑ์เดิมที่ลงทะเบียนรวมก้อนไว้ (quantity > 1 เช่นจากการตรวจรับสัญญา) ออกเป็นรายชิ้น 1 แถวต่อ 1 ชิ้น
 * - แถวเดิมจะถูกปรับเป็นชิ้นที่ 1 (quantity = 1, price = unit_price, asset_code ต่อท้าย /001 ถ้ามีรหัสเดิม)
 * - สร้างแถวใหม่สำหรับชิ้นที่ 2..N โดยคัดลอกสเปกและผูก contract_id / inspection_item_id เดิมครบถ้วน
 *
 * @return int[] รายการ asset_id ทั้งหมดหลังแตก (รวมแถวแรกเดิม + แถวใหม่ทั้งหมด)
 */
function splitGroupedAsset(int $assetId, array $perUnitOverrides = [], ?int $userId = null): array
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM `assets` WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $stmt->execute([$assetId]);
        $orig = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($orig === false) {
            throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$assetId}");
        }
        $qty = (int)$orig['quantity'];
        if ($qty <= 1) {
            throw new InvalidArgumentException('ครุภัณฑ์รายการนี้มีจำนวน 1 ชิ้นอยู่แล้ว ไม่ต้องแตกรายการซ้ำ');
        }
        if ($orig['status'] === 'จำหน่าย') {
            throw new RuntimeException('ครุภัณฑ์ที่จำหน่ายไปแล้วไม่สามารถแตกรายการได้');
        }

        $depCntStmt = $pdo->prepare("SELECT COUNT(*) FROM `asset_depreciation` WHERE asset_id = ?");
        $depCntStmt->execute([$assetId]);
        if ((int)$depCntStmt->fetchColumn() > 0) {
            throw new RuntimeException('ครุภัณฑ์รายการนี้เคยคำนวณค่าเสื่อมราคาแบบรวมยอดไปแล้ว ไม่สามารถแตกรายการย้อนหลังได้');
        }

        $totalPrice = ($orig['price'] !== null && $orig['price'] !== '') ? bcadd((string)$orig['price'], '0', 2) : '0.00';
        $unitPrice  = ($orig['unit_price'] !== null && bccomp((string)$orig['unit_price'], '0.00', 2) > 0)
            ? bcadd((string)$orig['unit_price'], '0', 2)
            : (bccomp($totalPrice, '0.00', 2) > 0 ? bcdiv($totalPrice, (string)$qty, 2) : '0.00');

        $assetClass = (bccomp($unitPrice, '0.00', 2) > 0 && bccomp($unitPrice, '10000.00', 2) < 0)
            ? 'low_value'
            : 'capital';

        $catRateStmt = $pdo->prepare("SELECT default_life_years, default_salvage_rate FROM `asset_categories` WHERE id = ?");
        $catRateStmt->execute([$orig['category_id']]);
        $catInfo = $catRateStmt->fetch(PDO::FETCH_ASSOC) ?: ['default_life_years' => (int)$orig['life_years'], 'default_salvage_rate' => '0.00'];

        if ($assetClass === 'low_value') {
            $unitLife    = 0;
            $unitSalvage = '0.00';
        } else {
            $unitLife    = (int)$orig['life_years'] > 0 ? (int)$orig['life_years'] : (int)$catInfo['default_life_years'];
            $unitSalvage = bcdiv(bcmul($unitPrice, (string)$catInfo['default_salvage_rate'], 4), '100', 2);
            if (bccomp($unitSalvage, '0.00', 2) <= 0 && bccomp($unitPrice, '1.00', 2) > 0) {
                $unitSalvage = '1.00';
            }
        }

        $baseCode = ($orig['asset_code'] !== null && trim((string)$orig['asset_code']) !== '')
            ? rtrim(trim((string)$orig['asset_code']), '/')
            : null;
        $padLen = 3;

        // โหลดสเปกเดิม (ถ้ามี) เพื่อคัดลอกไปยังชิ้นที่ 2..N
        $compSpec = $pdo->query("SELECT * FROM `computer_specs` WHERE asset_id = " . (int)$assetId)->fetch(PDO::FETCH_ASSOC) ?: null;
        $medSpec  = $pdo->query("SELECT * FROM `medical_specs` WHERE asset_id = " . (int)$assetId)->fetch(PDO::FETCH_ASSOC) ?: null;
        $vehSpec  = $pdo->query("SELECT * FROM `vehicle_specs` WHERE asset_id = " . (int)$assetId)->fetch(PDO::FETCH_ASSOC) ?: null;

        // 1. อัปเดตแถวเดิมให้เป็นชิ้นที่ 1
        $ovr1  = $perUnitOverrides[0] ?? ($perUnitOverrides[1] ?? []);
        $code1 = !empty($ovr1['asset_code'])
            ? trim((string)$ovr1['asset_code'])
            : ($baseCode !== null ? $baseCode . '/' . str_pad('1', $padLen, '0', STR_PAD_LEFT) : null);
        $sn1   = array_key_exists('serial_number', $ovr1) ? trim((string)$ovr1['serial_number']) : $orig['serial_number'];
        $loc1  = !empty($ovr1['location']) ? trim((string)$ovr1['location']) : $orig['location'];
        $dept1 = !empty($ovr1['department_id']) ? (int)$ovr1['department_id'] : $orig['department_id'];
        $resp1 = !empty($ovr1['responsible_person']) ? trim((string)$ovr1['responsible_person']) : $orig['responsible_person'];

        $upd1 = $pdo->prepare(
            "UPDATE `assets`
             SET asset_code = ?, quantity = 1, price = ?, unit_price = ?, asset_class = ?,
                 life_years = ?, salvage_value = ?, serial_number = ?, location = ?,
                 department_id = ?, responsible_person = ?, unit_seq = 1
             WHERE id = ?"
        );
        $upd1->execute([
            $code1, $unitPrice, $unitPrice, $assetClass,
            $unitLife, $unitSalvage, ($sn1 !== '' ? $sn1 : null), $loc1,
            $dept1, $resp1, $assetId,
        ]);

        $allIds = [$assetId];

        // 2. สร้างแถวใหม่สำหรับชิ้นที่ 2..$qty
        $insClone = $pdo->prepare(
            "INSERT INTO `assets`
                (asset_code, name, category, category_id, location, responsible_person, department_id, status,
                 fiscal_year, fiscal_year_id, received_date, quantity, price, unit_price,
                 asset_class, risk_level, life_years, salvage_value, depreciation_method,
                 funding_source_id, acquisition_type, brand, model, serial_number, warranty_expiry,
                 custodian_user_id, vendor_id, ma_contract_id, contract_id, inspection_item_id, unit_seq, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );

        for ($seq = 2; $seq <= $qty; $seq++) {
            $ovrN  = $perUnitOverrides[$seq - 1] ?? ($perUnitOverrides[$seq] ?? []);
            $codeN = !empty($ovrN['asset_code'])
                ? trim((string)$ovrN['asset_code'])
                : ($baseCode !== null ? $baseCode . '/' . str_pad((string)$seq, $padLen, '0', STR_PAD_LEFT) : null);
            $snN   = !empty($ovrN['serial_number']) ? trim((string)$ovrN['serial_number']) : null;
            $locN  = !empty($ovrN['location']) ? trim((string)$ovrN['location']) : $orig['location'];
            $deptN = !empty($ovrN['department_id']) ? (int)$ovrN['department_id'] : $orig['department_id'];
            $respN = !empty($ovrN['responsible_person']) ? trim((string)$ovrN['responsible_person']) : $orig['responsible_person'];

            $insClone->execute([
                $codeN, $orig['name'], $orig['category'], $orig['category_id'], $locN, $respN, $deptN, $orig['status'],
                $orig['fiscal_year'], $orig['fiscal_year_id'], $orig['received_date'], $unitPrice, $unitPrice,
                $assetClass, $orig['risk_level'], $unitLife, $unitSalvage, $orig['depreciation_method'],
                $orig['funding_source_id'], $orig['acquisition_type'], $orig['brand'], $orig['model'], $snN, $orig['warranty_expiry'],
                $orig['custodian_user_id'], $orig['vendor_id'], $orig['ma_contract_id'], $orig['contract_id'], $orig['inspection_item_id'],
                $seq, $orig['notes'],
            ]);
            $newCloneId = (int)$pdo->lastInsertId();
            $allIds[]   = $newCloneId;

            if ($compSpec) {
                $pdo->prepare(
                    "INSERT INTO `computer_specs` (asset_id, computer_type, cpu, ram, hdd, os, vga, peripheral, monitor)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                )->execute([
                    $newCloneId, $compSpec['computer_type'], $compSpec['cpu'], $compSpec['ram'],
                    $compSpec['hdd'], $compSpec['os'], $compSpec['vga'], $compSpec['peripheral'], $compSpec['monitor'],
                ]);
            }
            if ($medSpec) {
                $pdo->prepare(
                    "INSERT INTO `medical_specs` (asset_id, device_type, brand, model_number, manufacturer, calibration_date, next_calibration)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                )->execute([
                    $newCloneId, $medSpec['device_type'], $medSpec['brand'], $medSpec['model_number'],
                    $medSpec['manufacturer'], $medSpec['calibration_date'], $medSpec['next_calibration'],
                ]);
            }
            if ($vehSpec) {
                $pdo->prepare(
                    "INSERT INTO `vehicle_specs` (asset_id, vehicle_type, license_plate, brand, model, year, fuel_type, mileage, last_service_date)
                     VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?)"
                )->execute([
                    $newCloneId, $vehSpec['vehicle_type'], $vehSpec['brand'], $vehSpec['model'],
                    $vehSpec['year'], $vehSpec['fuel_type'], $vehSpec['mileage'], $vehSpec['last_service_date'],
                ]);
            }
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('split_grouped_asset', 'asset', $assetId, "แตกทะเบียนครุภัณฑ์รวมก้อน ({$orig['name']}) ออกเป็นรายชิ้น {$qty} รายการ");
        }

        return $allIds;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * แก้ไขข้อมูลครุภัณฑ์แบบครบวงจรในจุดเดียว (ข้อมูลหลัก + ข้อมูลบัญชี ว.804 + สเปกเฉพาะหมวด)
 * หมายเหตุ: ไม่แทนที่ updateAssetExtendedInfo() เดิมใน detail.php เพื่อรักษาสัญญาของ C04
 */
function updateAssetUnified(int $assetId, array $data, ?int $userId = null): void
{
    global $pdo;

    $chk = $pdo->prepare("SELECT id, status, deleted_at FROM `assets` WHERE id = ?");
    $chk->execute([$assetId]);
    $existing = $chk->fetch(PDO::FETCH_ASSOC);
    if ($existing === false || $existing['deleted_at'] !== null) {
        throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$assetId}");
    }
    if ($existing['status'] === 'จำหน่าย') {
        throw new InvalidArgumentException('ครุภัณฑ์ที่จำหน่ายไปแล้วไม่สามารถแก้ไขข้อมูลได้');
    }

    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อครุภัณฑ์');
    }

    $assetCode = isset($data['asset_code']) && trim((string)$data['asset_code']) !== ''
        ? trim((string)$data['asset_code'])
        : null;
    if ($assetCode !== null) {
        $dup = $pdo->prepare("SELECT COUNT(*) FROM `assets` WHERE asset_code = ? AND id != ?");
        $dup->execute([$assetCode, $assetId]);
        if ((int)$dup->fetchColumn() > 0) {
            throw new InvalidArgumentException("เลขครุภัณฑ์ \"{$assetCode}\" ซ้ำกับครุภัณฑ์รายการอื่นในระบบ");
        }
    }

    $receivedDate = null;
    if (!empty($data['received_date'])) {
        $rawRec = trim((string)$data['received_date']);
        $receivedDate = function_exists('thaiDateToMysql') ? (thaiDateToMysql($rawRec) ?? $rawRec) : $rawRec;
    }

    $specs = isset($data['specs']) && is_array($data['specs']) ? $data['specs'] : [];

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $payload = $data;
        $payload['asset_code']    = $assetCode;
        $payload['received_date'] = $receivedDate;

        $ok = saveAssetWithSpecs($pdo, $payload, $specs, $assetId);
        if ($ok === false) {
            throw new RuntimeException("ไม่สามารถบันทึกการแก้ไขครุภัณฑ์รหัส {$assetId} ได้");
        }

        _applyUnifiedExtendedColumns($assetId, $payload);

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('update_asset_unified', 'asset', $assetId, "แก้ไขข้อมูลครุภัณฑ์แบบครบวงจร ({$name})");
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * สมุดพกครุภัณฑ์ 360 องศา (360-Degree Asset Lifecycle Passbook)
 * รวบรวมข้อมูลทุกมิติของครุภัณฑ์ 1 ชิ้นในโครงสร้างเดียวพร้อมแสดงผลใน asset_detail.php
 */
function assetFullProfile(int $assetId): ?array
{
    global $pdo;

    $asset = assetGetFull($assetId);
    if ($asset === null) {
        return null;
    }

    $compStmt = $pdo->prepare("SELECT * FROM `computer_specs` WHERE asset_id = ?");
    $compStmt->execute([$assetId]);
    $medStmt = $pdo->prepare("SELECT * FROM `medical_specs` WHERE asset_id = ?");
    $medStmt->execute([$assetId]);
    $vehStmt = $pdo->prepare("SELECT * FROM `vehicle_specs` WHERE asset_id = ?");
    $vehStmt->execute([$assetId]);

    $calStmt = $pdo->prepare(
        "SELECT ac.*, COALESCE(v.name, ac.agency_name) AS effective_agency_name, u.fullname AS recorder_name
         FROM `asset_calibrations` ac
         LEFT JOIN `vendors` v ON v.id = ac.vendor_id
         LEFT JOIN `users` u ON u.id = ac.recorded_by
         WHERE ac.asset_id = ?
         ORDER BY ac.calibration_date DESC, ac.id DESC"
    );
    $calStmt->execute([$assetId]);

    $pmStmt = $pdo->prepare(
        "SELECT pl.*, ps.title AS schedule_title, COALESCE(u.fullname, pl.performer_name) AS effective_performer
         FROM `pm_logs` pl
         LEFT JOIN `pm_schedules` ps ON ps.id = pl.schedule_id
         LEFT JOIN `users` u ON u.id = pl.performed_by
         WHERE pl.asset_id = ?
         ORDER BY pl.performed_date DESC, pl.id DESC"
    );
    $pmStmt->execute([$assetId]);

    return [
        'asset'                => $asset,
        'specs'                => [
            'computer' => $compStmt->fetch(PDO::FETCH_ASSOC) ?: null,
            'medical'  => $medStmt->fetch(PDO::FETCH_ASSOC) ?: null,
            'vehicle'  => $vehStmt->fetch(PDO::FETCH_ASSOC) ?: null,
        ],
        'book_value'           => assetBookValue($assetId),
        'depreciation_history' => assetDepreciationHistory($assetId),
        'repair_summary'       => assetRepairCostSummary($assetId),
        'warranty_coverage'    => checkAssetWarrantyAndMaCoverage($assetId),
        'calibrations'         => $calStmt->fetchAll(PDO::FETCH_ASSOC),
        'pm_logs'              => $pmStmt->fetchAll(PDO::FETCH_ASSOC),
        'transfers'            => assetTransferHistoryForAsset($assetId),
        'loans'                => assetLoanHistoryForAsset($assetId),
        'attachments'          => listAttachments('asset', $assetId),
    ];
}

/**
 * รายการทะเบียนครุภัณฑ์แบบครบมิติ พร้อมตัวกรอง search, category, department_id, status, asset_class,
 * risk_level, warranty_expiring_days, grouped_only (quantity > 1)
 */
function assetListEnhanced(array $filters = []): array
{
    global $pdo;

    $where  = ['a.deleted_at IS NULL'];
    $params = [];

    if (!empty($filters['category'])) {
        $where[]  = 'a.category = ?';
        $params[] = (string)$filters['category'];
    }
    if (!empty($filters['category_id'])) {
        $where[]  = 'a.category_id = ?';
        $params[] = (int)$filters['category_id'];
    }
    if (!empty($filters['department_id'])) {
        $where[]  = 'a.department_id = ?';
        $params[] = (int)$filters['department_id'];
    }
    if (!empty($filters['status'])) {
        $where[]  = 'a.status = ?';
        $params[] = (string)$filters['status'];
    }
    if (!empty($filters['asset_class'])) {
        $where[]  = 'a.asset_class = ?';
        $params[] = (string)$filters['asset_class'];
    }
    if (!empty($filters['risk_level'])) {
        $where[]  = 'a.risk_level = ?';
        $params[] = (string)$filters['risk_level'];
    }
    if (!empty($filters['loan_status'])) {
        $where[]  = 'a.loan_status = ?';
        $params[] = (string)$filters['loan_status'];
    }
    if (!empty($filters['grouped_only'])) {
        $where[] = 'a.quantity > 1';
    }
    if (!empty($filters['warranty_expiring_days'])) {
        $days     = max(1, (int)$filters['warranty_expiring_days']);
        $where[]  = 'a.warranty_expiry IS NOT NULL AND a.warranty_expiry BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY)';
        $params[] = $days;
    }
    if (!empty($filters['search'])) {
        $kw       = '%' . trim((string)$filters['search']) . '%';
        $where[]  = '(a.asset_code LIKE ? OR a.name LIKE ? OR a.serial_number LIKE ? OR a.brand LIKE ? OR a.model LIKE ? OR a.location LIKE ? OR a.responsible_person LIKE ?)';
        for ($i = 0; $i < 7; $i++) {
            $params[] = $kw;
        }
    }

    $limitSql = '';
    if (!empty($filters['limit'])) {
        $limit  = max(1, min(2000, (int)$filters['limit']));
        $offset = !empty($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
        $limitSql = " LIMIT {$offset}, {$limit}";
    }

    $stmt = $pdo->prepare(
        "SELECT a.*,
                ac.name_th AS category_name,
                d.name AS department_name,
                ms.next_calibration,
                vs.license_plate,
                (SELECT ad.closing_book_value
                 FROM `asset_depreciation` ad
                 JOIN `fiscal_years` fy ON fy.id = ad.fiscal_year_id
                 WHERE ad.asset_id = a.id
                 ORDER BY fy.year_be DESC LIMIT 1) AS latest_book_value
         FROM `assets` a
         LEFT JOIN `asset_categories` ac ON ac.id = a.category_id
         LEFT JOIN `departments` d ON d.id = a.department_id
         LEFT JOIN `medical_specs` ms ON ms.asset_id = a.id
         LEFT JOIN `vehicle_specs` vs ON vs.asset_id = a.id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY a.id DESC" . $limitSql
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$r) {
        $r['current_book_value'] = ($r['latest_book_value'] !== null)
            ? bcadd((string)$r['latest_book_value'], '0', 2)
            : bcadd((string)($r['price'] ?? '0'), '0', 2);
    }
    unset($r);

    return $rows;
}

/**
 * ค้นหาครุภัณฑ์ความเร็วสูงสำหรับ Combobox (หน้าแจ้งซ่อม, ยืม-คืน, โอนย้าย, สัญญา MA)
 * จัดลำดับครุภัณฑ์ในแผนกของผู้ใช้ขึ้นก่อนอัตโนมัติเมื่อระบุ $deptId
 */
function assetSearchForCombobox(string $query = '', ?int $deptId = null, bool $includeAllDepts = true, int $limit = 30): array
{
    global $pdo;

    $limit  = max(1, min(100, $limit));
    $where  = ["a.deleted_at IS NULL", "a.status != 'จำหน่าย'"];
    $params = [];

    if ($deptId !== null && $deptId > 0 && !$includeAllDepts) {
        $where[]  = 'a.department_id = ?';
        $params[] = $deptId;
    }

    $q = trim($query);
    if ($q !== '') {
        $kw      = '%' . $q . '%';
        $where[] = '(a.asset_code LIKE ? OR a.name LIKE ? OR a.serial_number LIKE ? OR a.brand LIKE ? OR a.model LIKE ? OR a.location LIKE ? OR vs.license_plate LIKE ?)';
        for ($i = 0; $i < 7; $i++) {
            $params[] = $kw;
        }
    }

    $orderSql = 'a.id DESC';
    if ($deptId !== null && $deptId > 0) {
        $orderSql = 'CASE WHEN a.department_id = ' . (int)$deptId . ' THEN 0 ELSE 1 END ASC, a.asset_code ASC, a.id DESC';
    }

    $stmt = $pdo->prepare(
        "SELECT a.id, a.asset_code, a.name, a.category, a.status, a.loan_status,
                a.department_id, a.location, a.serial_number, a.brand, a.model,
                a.warranty_expiry, a.risk_level,
                d.name AS department_name,
                vs.license_plate
         FROM `assets` a
         LEFT JOIN `departments` d ON d.id = a.department_id
         LEFT JOIN `vehicle_specs` vs ON vs.asset_id = a.id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY {$orderSql}
         LIMIT {$limit}"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
