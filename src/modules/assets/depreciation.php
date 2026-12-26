<?php
/**
 * src/modules/assets/depreciation.php
 *
 * คำนวณค่าเสื่อมราคาครุภัณฑ์แบบเส้นตรงรายปีงบประมาณ (asset_depreciation) — C01
 *
 * *** กฎที่สำคัญของไฟล์นี้ ***
 * แถวใน asset_depreciation เขียนได้ทางเดียวคือผ่าน calculateAssetDepreciation() ที่นี่ เขียนครั้ง
 * เดียวไม่แก้ย้อนหลัง (เหมือน stock_monthly_summary ของ B05) ต้องคิดปีงบเรียงตามลำดับภายใน
 * ครุภัณฑ์ชิ้นเดียวกันเท่านั้น (ปีงบ N ก่อน N+1 เสมอ) แต่ "ไม่" บังคับลำดับข้ามครุภัณฑ์คนละชิ้น —
 * ครุภัณฑ์แต่ละชิ้นรับเข้าคนละวันคนละปีงบ การบังคับลำดับข้ามชิ้นไม่มีเหตุผลทางบัญชีรองรับ
 *
 * สูตรเส้นตรง: annual = (price - salvage_value) / life_years · ปีแรกคิดตามสัดส่วนเดือนจาก
 * received_date ถึงสิ้นปีงบ (ก.ย.) · closing_book_value ต้องไม่ต่ำกว่า salvage_value เสมอ (ปีที่
 * ทำให้ต่ำกว่าต้องปรับค่าเสื่อมปีนั้นให้พอดี salvage_value) · life_years = 0 ไม่คิดค่าเสื่อมเลย
 */
require_once __DIR__ . '/../shared/fiscal_year.php';

/**
 * book value ปัจจุบันของครุภัณฑ์ชิ้นหนึ่ง — closing_book_value ของปีงบล่าสุดที่คิดแล้ว หรือ
 * ราคาซื้อ (price) ถ้ายังไม่เคยคิดค่าเสื่อมเลย
 */
function assetBookValue(int $assetId): string
{
    global $pdo;

    // เรียงตาม fy.year_be DESC (ไม่ใช่ fiscal_year_id DESC) เผื่อมีการเพิ่มปีงบย้อนหลัง
    $stmt = $pdo->prepare(
        "SELECT ad.closing_book_value
         FROM asset_depreciation ad
         JOIN fiscal_years fy ON fy.id = ad.fiscal_year_id
         WHERE ad.asset_id = ?
         ORDER BY fy.year_be DESC
         LIMIT 1"
    );
    $stmt->execute([$assetId]);
    $closing = $stmt->fetchColumn();
    if ($closing !== false) {
        return bcadd((string)$closing, '0', 2);
    }

    $priceStmt = $pdo->prepare("SELECT price FROM assets WHERE id = ?");
    $priceStmt->execute([$assetId]);
    $price = $priceStmt->fetchColumn();
    if ($price === false) {
        throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$assetId}");
    }
    if ($price === null || $price === '') {
        return '0.00';
    }

    return bcadd((string)$price, '0', 2);
}

/**
 * ประวัติค่าเสื่อมทั้งหมดของครุภัณฑ์ชิ้นหนึ่ง เรียงปีงบเก่าไปใหม่ (ตาม fy.year_be ASC)
 */
function assetDepreciationHistory(int $assetId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT ad.*, fy.year_be
         FROM asset_depreciation ad
         JOIN fiscal_years fy ON fy.id = ad.fiscal_year_id
         WHERE ad.asset_id = ?
         ORDER BY fy.year_be ASC"
    );
    $stmt->execute([$assetId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * คำนวณและบันทึกค่าเสื่อมราคาของครุภัณฑ์ชิ้นหนึ่งสำหรับปีงบที่ระบุ
 * ล็อกแถว asset ด้วย FOR UPDATE ภายในธุรกรรมเดียวเพื่อกัน race condition
 */
function calculateAssetDepreciation(int $assetId, int $fiscalYearId, ?int $userId = null): array
{
    global $pdo;

    $fyStmt = $pdo->prepare("SELECT id, year_be FROM fiscal_years WHERE id = ?");
    $fyStmt->execute([$fiscalYearId]);
    $fy = $fyStmt->fetch(PDO::FETCH_ASSOC);
    if ($fy === false) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $assetStmt = $pdo->prepare(
            "SELECT id, price, life_years, salvage_value, received_date, status, deleted_at
             FROM assets WHERE id = ? FOR UPDATE"
        );
        $assetStmt->execute([$assetId]);
        $asset = $assetStmt->fetch(PDO::FETCH_ASSOC);
        if ($asset === false) {
            throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$assetId}");
        }
        if ($asset['deleted_at'] !== null) {
            throw new InvalidArgumentException("ครุภัณฑ์รหัส {$assetId} ถูกลบไปแล้ว คิดค่าเสื่อมไม่ได้");
        }
        if ($asset['status'] === 'จำหน่าย') {
            throw new InvalidArgumentException("ครุภัณฑ์รหัส {$assetId} จำหน่ายไปแล้ว คิดค่าเสื่อมเพิ่มไม่ได้");
        }

        $lifeYears = (int)$asset['life_years'];
        if ($lifeYears <= 0) {
            throw new InvalidArgumentException(
                "ครุภัณฑ์รหัส {$assetId} ตั้งค่า life_years = 0 (ไม่คิดค่าเสื่อมราคา) ตามนโยบายของชิ้นนี้"
            );
        }

        if ($asset['price'] === null || $asset['price'] === '') {
            throw new InvalidArgumentException("ครุภัณฑ์รหัส {$assetId} ยังไม่ได้ระบุราคาซื้อ (price) จึงคำนวณค่าเสื่อมไม่ได้");
        }
        $receivedDate = trim((string)($asset['received_date'] ?? ''));
        $rdt = DateTime::createFromFormat('Y-m-d', $receivedDate);
        if ($receivedDate === '' || !$rdt || $rdt->format('Y-m-d') !== $receivedDate) {
            throw new InvalidArgumentException("ครุภัณฑ์รหัส {$assetId} ยังไม่ได้ระบุวันที่รับเข้า (received_date) ให้ถูกต้อง จึงคำนวณค่าเสื่อมไม่ได้");
        }

        $existsStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM asset_depreciation WHERE asset_id = ? AND fiscal_year_id = ?"
        );
        $existsStmt->execute([$assetId, $fiscalYearId]);
        if ((int)$existsStmt->fetchColumn() > 0) {
            throw new RuntimeException("ครุภัณฑ์รหัส {$assetId} คิดค่าเสื่อมของปีงบนี้ไปแล้ว คิดซ้ำไม่ได้");
        }

        // ปีงบต้องเรียงตามลำดับ fy.year_be ภายในครุภัณฑ์ชิ้นเดียวกันเท่านั้น
        $latestStmt = $pdo->prepare(
            "SELECT ad.fiscal_year_id, fy.year_be
             FROM asset_depreciation ad
             JOIN fiscal_years fy ON fy.id = ad.fiscal_year_id
             WHERE ad.asset_id = ?
             ORDER BY fy.year_be DESC
             LIMIT 1"
        );
        $latestStmt->execute([$assetId]);
        $latestRow = $latestStmt->fetch(PDO::FETCH_ASSOC);

        $receivedFyYearBe = fiscalYearFromDate($receivedDate);
        $firstEligibleFyStmt = $pdo->prepare("SELECT id FROM fiscal_years WHERE year_be = ?");
        $firstEligibleFyStmt->execute([$receivedFyYearBe]);
        $firstEligibleFyId = $firstEligibleFyStmt->fetchColumn();

        if ($latestRow === false) {
            if ($firstEligibleFyId === false || (int)$firstEligibleFyId !== $fiscalYearId) {
                throw new RuntimeException(
                    "ต้องคิดค่าเสื่อมปีงบที่รับเข้าครุภัณฑ์ก่อนเสมอ (ปีงบ พ.ศ. {$receivedFyYearBe})"
                );
            }
        } else {
            $expectedYearBe = (int)$latestRow['year_be'] + 1;
            if ((int)$fy['year_be'] !== $expectedYearBe) {
                throw new RuntimeException(
                    "ต้องคิดค่าเสื่อมเรียงตามลำดับปีงบของครุภัณฑ์ชิ้นนี้ (ปีงบล่าสุดคือ พ.ศ. {$latestRow['year_be']} — ปีถัดไปต้องเป็น พ.ศ. {$expectedYearBe})"
                );
            }
        }

        // =================================================================
        // 2. คำนวณ
        // =================================================================
        $price = bcadd((string)$asset['price'], '0', 2);
        $salvage = ($asset['salvage_value'] === null || $asset['salvage_value'] === '')
            ? '0.00'
            : bcadd((string)$asset['salvage_value'], '0', 2);
        $depreciableBase = bcsub($price, $salvage, 2);
        if (bccomp($depreciableBase, '0', 2) < 0) {
            $depreciableBase = '0.00';
        }
        $annualAmount = bcdiv($depreciableBase, (string)$lifeYears, 2);

        $isFirstYear = ($latestRow === false);
        if ($isFirstYear) {
            $receivedMonth = (int)date('n', strtotime($receivedDate));
            $fyMonthIndex = ($receivedMonth >= 10) ? ($receivedMonth - 9) : ($receivedMonth + 3);
            $monthsRemaining = 12 - $fyMonthIndex + 1;
            $depreciationAmount = bcdiv(bcmul($annualAmount, (string)$monthsRemaining, 4), '12', 2);
            $openingBookValue = $price;
        } else {
            $depreciationAmount = $annualAmount;
            $openingBookValue = assetBookValue($assetId);
        }

        // กันค่าเสื่อมติดลบ (เช่น salvage_value สูงกว่า openingBookValue): หยุดคิดค่าเสื่อม (0.00) และคง book value เดิม
        if (bccomp($openingBookValue, $salvage, 2) <= 0) {
            $depreciationAmount = '0.00';
            $closingBookValue = $openingBookValue;
        } else {
            $closingBookValue = bcsub($openingBookValue, $depreciationAmount, 2);
            if (bccomp($closingBookValue, $salvage, 2) < 0) {
                $depreciationAmount = bcsub($openingBookValue, $salvage, 2);
                $closingBookValue = $salvage;
            }
        }

        // =================================================================
        // 3. เขียนในธุรกรรมเดียวกัน
        // =================================================================
        $ins = $pdo->prepare(
            "INSERT INTO asset_depreciation
                (asset_id, fiscal_year_id, opening_book_value, depreciation_amount, closing_book_value, calculated_at, calculated_by)
             VALUES (?, ?, ?, ?, ?, NOW(), ?)"
        );
        $ins->execute([$assetId, $fiscalYearId, $openingBookValue, $depreciationAmount, $closingBookValue, $userId]);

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
        logAudit('calculate_depreciation', 'asset', $assetId, "คำนวณค่าเสื่อมปีงบ พ.ศ. {$fy['year_be']} = {$depreciationAmount} บาท (คงเหลือ {$closingBookValue})");
    }

    return [
        'asset_id'            => $assetId,
        'fiscal_year_id'      => $fiscalYearId,
        'opening_book_value'  => $openingBookValue,
        'depreciation_amount' => $depreciationAmount,
        'closing_book_value'  => $closingBookValue,
    ];
}

/**
 * คำนวณค่าเสื่อมราคาประจำปีงบประมาณแบบกลุ่ม (1-Click Batch) สำหรับครุภัณฑ์ทุกชิ้นที่มีสิทธิ์คิดค่าเสื่อม
 * - รองรับ auto_catchup_prior_years (ค่าเริ่มต้น true): ถ้าครุภัณฑ์รับเข้าในปีงบก่อนหน้าที่มีอยู่ในตาราง fiscal_years
 *   และยังไม่ได้คิดค่าเสื่อมปีก่อนหน้า ระบบจะคำนวณไล่เรียงตามปีงบตั้งแต่ปีที่รับเข้าจนถึงปีงบเป้าหมายให้อัตโนมัติ
 * - ถ้าครุภัณฑ์มี received_date เก่ากว่าปีงบแรกสุดในตาราง fiscal_years สามารถเลือก auto_create_missing_fy = true
 *   เพื่อสร้างแถวปีงบย้อนหลังอัตโนมัติ หรือข้ามพร้อมรายงานเหตุผลอย่างชัดเจน
 */
function calculateFiscalYearDepreciationBatch(int $fiscalYearId, ?int $userId = null, array $options = []): array
{
    global $pdo;

    $targetFyStmt = $pdo->prepare("SELECT id, year_be, date_end FROM `fiscal_years` WHERE id = ?");
    $targetFyStmt->execute([$fiscalYearId]);
    $targetFy = $targetFyStmt->fetch(PDO::FETCH_ASSOC);
    if ($targetFy === false) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }
    $targetYearBe = (int)$targetFy['year_be'];
    $autoCatchup  = !array_key_exists('auto_catchup_prior_years', $options) || !empty($options['auto_catchup_prior_years']);
    $autoCreateFy = !array_key_exists('auto_create_missing_fy', $options) || !empty($options['auto_create_missing_fy']);

    $where = [
        "a.deleted_at IS NULL",
        "a.status != 'จำหน่าย'",
        "a.life_years > 0",
        "a.price IS NOT NULL",
        "a.price > 0",
        "a.received_date IS NOT NULL",
        "a.received_date <= ?",
    ];
    $params = [$targetFy['date_end']];

    if (!empty($options['category_id'])) {
        $where[]  = "a.category_id = ?";
        $params[] = (int)$options['category_id'];
    }
    if (!empty($options['department_id'])) {
        $where[]  = "a.department_id = ?";
        $params[] = (int)$options['department_id'];
    }

    $stmt = $pdo->prepare(
        "SELECT a.id, a.asset_code, a.name, a.received_date
         FROM `assets` a
         WHERE " . implode(' AND ', $where) . "
         ORDER BY a.id ASC"
    );
    $stmt->execute($params);
    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // โหลดแผนที่ปีงบประมาณ year_be => id
    $fyMap = [];
    foreach ($pdo->query("SELECT id, year_be FROM `fiscal_years` ORDER BY year_be ASC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $fyMap[(int)$r['year_be']] = (int)$r['id'];
    }

    $calculatedCount   = 0;
    $alreadyDoneCount  = 0;
    $catchupRowsPosted = 0;
    $skipped           = [];
    $totalDepreciation = '0.00';

    foreach ($candidates as $cand) {
        $aid = (int)$cand['id'];

        $doneChk = $pdo->prepare("SELECT depreciation_amount FROM `asset_depreciation` WHERE asset_id = ? AND fiscal_year_id = ?");
        $doneChk->execute([$aid, $fiscalYearId]);
        $existingAmt = $doneChk->fetchColumn();
        if ($existingAmt !== false) {
            $alreadyDoneCount++;
            continue;
        }

        try {
            $recYearBe = fiscalYearFromDate((string)$cand['received_date']);
            if ($recYearBe > $targetYearBe) {
                continue;
            }

            if ($autoCatchup) {
                for ($y = $recYearBe; $y <= $targetYearBe; $y++) {
                    if (!isset($fyMap[$y])) {
                        if ($autoCreateFy && $y >= 2540 && $y <= $targetYearBe) {
                            $ceEnd   = $y - 543;
                            $ceStart = $ceEnd - 1;
                            $insFy = $pdo->prepare(
                                "INSERT IGNORE INTO `fiscal_years` (year_be, date_start, date_end, status, is_current, note)
                                 VALUES (?, ?, ?, 'closed', 0, 'สร้างอัตโนมัติสำหรับคำนวณค่าเสื่อมย้อนหลัง')"
                            );
                            $insFy->execute([$y, "{$ceStart}-10-01", "{$ceEnd}-09-30"]);
                            $newFyId = (int)$pdo->query("SELECT id FROM `fiscal_years` WHERE year_be = " . (int)$y)->fetchColumn();
                            if ($newFyId > 0) {
                                $fyMap[$y] = $newFyId;
                            }
                        }
                        if (!isset($fyMap[$y])) {
                            throw new RuntimeException("ไม่มีข้อมูลปีงบประมาณ พ.ศ. {$y} ในระบบ");
                        }
                    }

                    $stepFyId = $fyMap[$y];
                    $stepDone = $pdo->prepare("SELECT COUNT(*) FROM `asset_depreciation` WHERE asset_id = ? AND fiscal_year_id = ?");
                    $stepDone->execute([$aid, $stepFyId]);
                    if ((int)$stepDone->fetchColumn() > 0) {
                        continue;
                    }

                    $res = calculateAssetDepreciation($aid, $stepFyId, $userId);
                    if ($stepFyId === $fiscalYearId) {
                        $calculatedCount++;
                        $totalDepreciation = bcadd($totalDepreciation, $res['depreciation_amount'], 2);
                    } else {
                        $catchupRowsPosted++;
                    }
                }
            } else {
                $res = calculateAssetDepreciation($aid, $fiscalYearId, $userId);
                $calculatedCount++;
                $totalDepreciation = bcadd($totalDepreciation, $res['depreciation_amount'], 2);
            }
        } catch (Throwable $e) {
            $skipped[] = [
                'asset_id'   => $aid,
                'asset_code' => $cand['asset_code'],
                'name'       => $cand['name'],
                'reason'     => $e->getMessage(),
            ];
        }
    }

    return [
        'fiscal_year_id'        => $fiscalYearId,
        'year_be'               => $targetYearBe,
        'eligible_total'        => count($candidates),
        'calculated_count'      => $calculatedCount,
        'already_done_count'    => $alreadyDoneCount,
        'catchup_prior_posted'  => $catchupRowsPosted,
        'skipped_count'         => count($skipped),
        'skipped'               => $skipped,
        'total_depreciation'    => $totalDepreciation,
    ];
}

/**
 * สรุปภาพรวมค่าเสื่อมราคาครุภัณฑ์ประจำปีงบประมาณ แยกตามหมวดครุภัณฑ์และรายการรายชิ้น
 */
function fiscalYearDepreciationSummary(int $fiscalYearId, array $filters = []): array
{
    global $pdo;

    $where  = ["ad.fiscal_year_id = ?"];
    $params = [$fiscalYearId];

    if (!empty($filters['category_id'])) {
        $where[]  = "a.category_id = ?";
        $params[] = (int)$filters['category_id'];
    }
    if (!empty($filters['department_id'])) {
        $where[]  = "a.department_id = ?";
        $params[] = (int)$filters['department_id'];
    }

    $stmt = $pdo->prepare(
        "SELECT ad.*,
                a.asset_code, a.name AS asset_name, a.price, a.salvage_value, a.life_years, a.received_date,
                ac.name_th AS category_name,
                d.name AS department_name
         FROM `asset_depreciation` ad
         JOIN `assets` a ON a.id = ad.asset_id
         LEFT JOIN `asset_categories` ac ON ac.id = a.category_id
         LEFT JOIN `departments` d ON d.id = a.department_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY ac.sort_order ASC, a.asset_code ASC, a.id ASC"
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalCost    = '0.00';
    $totalOpening = '0.00';
    $totalDep     = '0.00';
    $totalClosing = '0.00';
    $byCategory   = [];

    foreach ($rows as $r) {
        $cost = bcadd((string)($r['price'] ?? '0'), '0', 2);
        $open = bcadd((string)$r['opening_book_value'], '0', 2);
        $dep  = bcadd((string)$r['depreciation_amount'], '0', 2);
        $clos = bcadd((string)$r['closing_book_value'], '0', 2);

        $totalCost    = bcadd($totalCost, $cost, 2);
        $totalOpening = bcadd($totalOpening, $open, 2);
        $totalDep     = bcadd($totalDep, $dep, 2);
        $totalClosing = bcadd($totalClosing, $clos, 2);

        $catKey = (string)($r['category_name'] ?? 'ไม่ระบุหมวด');
        if (!isset($byCategory[$catKey])) {
            $byCategory[$catKey] = [
                'category_name'       => $catKey,
                'item_count'          => 0,
                'cost_total'          => '0.00',
                'depreciation_amount' => '0.00',
                'closing_book_value'  => '0.00',
            ];
        }
        $byCategory[$catKey]['item_count']++;
        $byCategory[$catKey]['cost_total']          = bcadd($byCategory[$catKey]['cost_total'], $cost, 2);
        $byCategory[$catKey]['depreciation_amount'] = bcadd($byCategory[$catKey]['depreciation_amount'], $dep, 2);
        $byCategory[$catKey]['closing_book_value']  = bcadd($byCategory[$catKey]['closing_book_value'], $clos, 2);
    }

    return [
        'fiscal_year_id'      => $fiscalYearId,
        'item_count'          => count($rows),
        'total_cost'          => $totalCost,
        'total_opening'       => $totalOpening,
        'total_depreciation'  => $totalDep,
        'total_closing'       => $totalClosing,
        'by_category'         => array_values($byCategory),
        'items'               => $rows,
    ];
}
