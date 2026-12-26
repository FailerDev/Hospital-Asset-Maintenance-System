<?php
/**
 * src/modules/inventory/monthly_summary.php
 *
 * สรุปยอดบัญชีวัสดุรายเดือน (stock_monthly_summary) + การปิด/เปิดงวดบัญชี
 *
 * *** กฎที่สำคัญที่สุดของไฟล์นี้ ***
 * แถวใน stock_monthly_summary เขียนได้ทางเดียวคือผ่าน closeMonthlyPeriod() ที่นี่ "แถวมีอยู่ = งวดนั้น
 * ปิดแล้ว" เสมอ ไม่มีสถานะ draft เก็บในตารางนี้ การ "เปิดงวดคืน" คือการลบแถวออกผ่าน reopenMonthlyPeriod()
 * เท่านั้น ห้าม INSERT/UPDATE/DELETE ตารางนี้จากที่อื่นในระบบ
 *
 * งวดต้องปิดเรียงตามลำดับเดือนโดยไม่มีช่องว่างเสมอ เพราะ opening_qty ของงวด N คำนวณจาก closing_qty
 * ของงวด N-1 โดยตรง — ถ้าปิดข้ามเดือนได้ ยอดยกมาของเดือนที่ข้ามจะไม่มีที่มา และถ้าเปิดงวดกลางลำดับคืนได้
 * ยอดยกมาของทุกเดือนหลังจากนั้นจะค้างอยู่กับค่าเก่าที่ไม่ตรงกับข้อมูลจริงอีกต่อไป reopenMonthlyPeriod()
 * จึงยอมให้เปิดคืนได้เฉพาะงวดล่าสุดที่ปิดอยู่เท่านั้น (ปลดบล็อกจากบนสุดของกองถอยหลังทีละชั้น)
 */

// closeMonthlyPeriod() เรียก fiscalYearFromDate() — require เองที่นี่แทนที่จะฝากให้ผู้เรียกโหลดไว้ก่อน
// เหมือนโมดูล inventory อื่นทุกตัวที่เรียกฟังก์ชันนี้ (stock_counts.php, requisitions.php,
// returns.php, receiving.php ต่าง require_once ไฟล์นี้เองทั้งหมด) พบว่าไฟล์นี้เป็นข้อยกเว้นเดียวที่
// ไม่ทำตามรูปแบบนี้ระหว่างสร้างหน้าจอ ledger.php (B05 Task 4) — ถ้าไม่ require เองไว้ตรงนี้ ผู้เรียก
// รายใหม่ในอนาคต (เช่น cron ปิดงวดอัตโนมัติของ B06) จะพลาดแบบเดียวกันได้อีก
require_once __DIR__ . '/../shared/fiscal_year.php';

/**
 * เดือนของวันที่ที่ระบุ รูปแบบ YYYY-MM
 */
function periodYmFromDate(string $date): string
{
    return substr($date, 0, 7);
}

/**
 * เดือนถัดไปของ $periodYm (ข้ามปีถูกต้อง เช่น 2026-12 -> 2027-01) ผ่าน DateTime แทนคำนวณเลขเดือนเอง
 */
function nextPeriodYm(string $periodYm): string
{
    $d = DateTime::createFromFormat('Y-m-d', $periodYm . '-01');
    $d->modify('+1 month');
    return $d->format('Y-m');
}

/**
 * วันแรกและวันสุดท้ายของงวด รูปแบบ Y-m-d ทั้งคู่
 */
function periodBounds(string $periodYm): array
{
    $start = $periodYm . '-01';
    $end = date('Y-m-t', strtotime($start));
    return [$start, $end];
}

function _validPeriodYmFormat(string $periodYm): bool
{
    return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodYm);
}

/**
 * งวดล่าสุดที่ปิดแล้วของคลังที่ระบุ (ค่าเริ่มต้นคลังพัสดุกลาง = 1) หรือ null ถ้ายังไม่เคยปิดงวดใดเลย
 */
function latestClosedPeriod(int $warehouseId = 1): ?string
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT MAX(`period_ym`) FROM `stock_monthly_summary` WHERE warehouse_id = ?");
    $stmt->execute([$warehouseId]);
    $max = $stmt->fetchColumn();

    return ($max === false || $max === null) ? null : (string)$max;
}

/**
 * งวดนี้ของคลังที่ระบุปิดไปแล้วหรือยัง
 */
function isPeriodClosed(string $periodYm, int $warehouseId = 1): bool
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `stock_monthly_summary` WHERE warehouse_id = ? AND period_ym = ?");
    $stmt->execute([$warehouseId, $periodYm]);

    return (int)$stmt->fetchColumn() > 0;
}

/**
 * คำนวณยอดยกมา-รับ-จ่าย-ปรับปรุง-คงเหลือของทุกวัสดุที่ "มีความเคลื่อนไหว" สำหรับงวดที่ระบุ โดยยังไม่
 * เขียนอะไรลงฐานข้อมูล ใช้ร่วมกันทั้งจาก monthlySummaryPreview() (แสดงตัวอย่างก่อนปิด) และ
 * closeMonthlyPeriod() (คำนวณค่าจริงก่อนเขียน) เพื่อไม่ให้สูตรคำนวณสองชุดคลาดเคลื่อนจากกัน
 *
 * "มีความเคลื่อนไหว" หมายถึง (ก) มีแถวใน stock_ledger ในช่วงงวดนี้ หรือ (ข) มีแถวสรุปของงวดก่อนหน้า
 * อยู่แล้ว (รักษาความต่อเนื่องของยอดยกมาแม้เดือนนี้จะไม่มีการเคลื่อนไหวเลยก็ตาม)
 *
 * คืนอาเรย์ key เป็น material_id => ['material_id','opening_qty','received_qty','issued_qty',
 * 'adjusted_qty','closing_qty'] ค่าทั้งหมดเป็น string ทศนิยม 3 ตำแหน่ง (bcmath)
 */
function _computeMonthlySummaryRows(string $periodYm, int $warehouseId = 1): array
{
    global $pdo;

    [$start, $end] = periodBounds($periodYm);

    $d = DateTime::createFromFormat('Y-m-d', $start);
    $d->modify('-1 month');
    $prevYm = $d->format('Y-m');

    $stmt = $pdo->prepare("SELECT DISTINCT material_id FROM stock_ledger WHERE warehouse_id = ? AND txn_date BETWEEN ? AND ?");
    $stmt->execute([$warehouseId, $start, $end]);
    $idsThisMonth = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $stmt = $pdo->prepare("SELECT material_id FROM stock_monthly_summary WHERE warehouse_id = ? AND period_ym = ?");
    $stmt->execute([$warehouseId, $prevYm]);
    $idsPrevMonth = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $hasPrevSummary = !empty($idsPrevMonth);
    $idsPriorLedger = [];
    if (!$hasPrevSummary) {
        $priorStmt = $pdo->prepare(
            "SELECT material_id
             FROM stock_ledger
             WHERE warehouse_id = ? AND txn_date < ?
             GROUP BY material_id
             HAVING SUM(qty_change) <> 0"
        );
        $priorStmt->execute([$warehouseId, $start]);
        $idsPriorLedger = array_map('intval', $priorStmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $materialIds = array_values(array_unique(array_merge($idsThisMonth, $idsPrevMonth, $idsPriorLedger)));
    sort($materialIds);

    $openingStmt = $pdo->prepare(
        "SELECT closing_qty, closing_value FROM stock_monthly_summary WHERE warehouse_id = ? AND period_ym = ? AND material_id = ?"
    );
    $priorOpeningStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(qty_change), 0) AS qty, COALESCE(SUM(qty_change * unit_cost), 0) AS val
         FROM stock_ledger WHERE warehouse_id = ? AND material_id = ? AND txn_date < ?"
    );
    $receivedStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(qty_change), 0) AS qty, COALESCE(SUM(qty_change * unit_cost), 0) AS val
         FROM stock_ledger
         WHERE warehouse_id = ? AND material_id = ? AND txn_type = 'receive' AND txn_date BETWEEN ? AND ?"
    );
    $issuedStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(qty_change), 0) AS qty, COALESCE(SUM(ABS(qty_change) * unit_cost), 0) AS val
         FROM stock_ledger
         WHERE warehouse_id = ? AND material_id = ? AND txn_type = 'issue' AND txn_date BETWEEN ? AND ?"
    );
    $adjustedStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(qty_change), 0) AS qty, COALESCE(SUM(qty_change * unit_cost), 0) AS val
         FROM stock_ledger
         WHERE warehouse_id = ? AND material_id = ?
           AND txn_type IN ('return','adjust','dispose','count','transfer_in','transfer_out')
           AND txn_date BETWEEN ? AND ?"
    );

    $rows = [];
    foreach ($materialIds as $materialId) {
        if ($hasPrevSummary) {
            $openingStmt->execute([$warehouseId, $prevYm, $materialId]);
            $opRow = $openingStmt->fetch(PDO::FETCH_ASSOC);
            if ($opRow !== false) {
                $opening    = bcadd((string)$opRow['closing_qty'], '0', 3);
                $openingVal = bcadd((string)$opRow['closing_value'], '0', 2);
            } else {
                $priorOpeningStmt->execute([$warehouseId, $materialId, $start]);
                $prRow = $priorOpeningStmt->fetch(PDO::FETCH_ASSOC);
                $opening    = bcadd((string)($prRow['qty'] ?? '0'), '0', 3);
                $openingVal = bcadd((string)($prRow['val'] ?? '0'), '0', 2);
            }
        } else {
            $priorOpeningStmt->execute([$warehouseId, $materialId, $start]);
            $prRow = $priorOpeningStmt->fetch(PDO::FETCH_ASSOC);
            $opening    = bcadd((string)($prRow['qty'] ?? '0'), '0', 3);
            $openingVal = bcadd((string)($prRow['val'] ?? '0'), '0', 2);
        }

        $receivedStmt->execute([$warehouseId, $materialId, $start, $end]);
        $rcRow = $receivedStmt->fetch(PDO::FETCH_ASSOC);
        $received    = bcadd((string)($rcRow['qty'] ?? '0'), '0', 3);
        $receivedVal = bcadd((string)($rcRow['val'] ?? '0'), '0', 2);

        $issuedStmt->execute([$warehouseId, $materialId, $start, $end]);
        $isRow = $issuedStmt->fetch(PDO::FETCH_ASSOC);
        $issuedSigned = bcadd((string)($isRow['qty'] ?? '0'), '0', 3);
        $issued    = ltrim($issuedSigned, '-');
        $issuedVal = bcadd((string)($isRow['val'] ?? '0'), '0', 2);

        $adjustedStmt->execute([$warehouseId, $materialId, $start, $end]);
        $ajRow = $adjustedStmt->fetch(PDO::FETCH_ASSOC);
        $adjusted    = bcadd((string)($ajRow['qty'] ?? '0'), '0', 3);
        $adjustedVal = bcadd((string)($ajRow['val'] ?? '0'), '0', 2);

        $closing = bcadd(bcsub(bcadd($opening, $received, 3), $issued, 3), $adjusted, 3);
        $closingVal = bcadd(bcsub(bcadd($openingVal, $receivedVal, 2), $issuedVal, 2), $adjustedVal, 2);

        $rows[$materialId] = [
            'warehouse_id'   => $warehouseId,
            'material_id'    => $materialId,
            'opening_qty'    => $opening,
            'received_qty'   => $received,
            'issued_qty'     => $issued,
            'adjusted_qty'   => $adjusted,
            'closing_qty'    => $closing,
            'opening_value'  => $openingVal,
            'received_value' => $receivedVal,
            'issued_value'   => $issuedVal,
            'adjusted_value' => $adjustedVal,
            'closing_value'  => $closingVal,
        ];
    }

    return $rows;
}

function monthlySummaryPreview(string $periodYm, int $warehouseId = 1): array
{
    if (!_validPeriodYmFormat($periodYm)) {
        throw new InvalidArgumentException("รูปแบบงวดไม่ถูกต้อง: \"{$periodYm}\" ต้องเป็น YYYY-MM");
    }

    return array_values(_computeMonthlySummaryRows($periodYm, $warehouseId));
}

function monthlySummaryGet(string $periodYm, int $warehouseId = 1): array
{
    global $pdo;

    if (!_validPeriodYmFormat($periodYm)) {
        throw new InvalidArgumentException("รูปแบบงวดไม่ถูกต้อง: \"{$periodYm}\" ต้องเป็น YYYY-MM");
    }

    $stmt = $pdo->prepare("SELECT * FROM stock_monthly_summary WHERE warehouse_id = ? AND period_ym = ? ORDER BY material_id");
    $stmt->execute([$warehouseId, $periodYm]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function closeMonthlyPeriod(string $periodYm, ?int $userId = null, int $warehouseId = 1): array
{
    global $pdo;

    if (!_validPeriodYmFormat($periodYm)) {
        throw new InvalidArgumentException("รูปแบบงวดไม่ถูกต้อง: \"{$periodYm}\" ต้องเป็น YYYY-MM");
    }
    if ($warehouseId <= 0) {
        throw new InvalidArgumentException('รหัสคลังวัสดุไม่ถูกต้อง');
    }

    [, $periodEnd] = periodBounds($periodYm);
    $today = date('Y-m-d');
    if ($today <= $periodEnd) {
        throw new InvalidArgumentException(
            "ปิดงวด {$periodYm} ยังไม่ได้ เพราะเดือนนี้ยังไม่สิ้นสุด (สิ้นสุดวันที่ {$periodEnd})"
        );
    }

    if (isPeriodClosed($periodYm, $warehouseId)) {
        throw new RuntimeException("งวด {$periodYm} ของคลังนี้ปิดไปแล้ว ปิดซ้ำไม่ได้");
    }

    $latest = latestClosedPeriod($warehouseId);
    if ($latest !== null) {
        $expectedNext = nextPeriodYm($latest);
        if ($periodYm !== $expectedNext) {
            throw new RuntimeException(
                "ต้องปิดงวดเรียงตามลำดับเดือน งวดล่าสุดที่ปิดแล้วคือ {$latest} กรุณาปิดงวด {$expectedNext} ก่อน"
            );
        }
    }

    $yearBe = fiscalYearFromDate($periodEnd);
    $fyChk = $pdo->prepare("SELECT id FROM fiscal_years WHERE year_be = ?");
    $fyChk->execute([$yearBe]);
    $fiscalYearId = $fyChk->fetchColumn();
    if ($fiscalYearId === false) {
        throw new InvalidArgumentException(
            "ไม่พบปีงบประมาณที่ครอบคลุมงวด {$periodYm} กรุณาสร้างปีงบประมาณให้ครอบคลุมก่อน"
        );
    }
    $fiscalYearId = (int)$fiscalYearId;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockFy = $pdo->prepare("SELECT id FROM fiscal_years WHERE id = ? FOR UPDATE");
        $lockFy->execute([$fiscalYearId]);

        if (isPeriodClosed($periodYm, $warehouseId)) {
            throw new RuntimeException("งวด {$periodYm} ของคลังนี้ปิดไปแล้ว ปิดซ้ำไม่ได้");
        }
        $latestLocked = latestClosedPeriod($warehouseId);
        if ($latestLocked !== null) {
            $expectedNext = nextPeriodYm($latestLocked);
            if ($periodYm !== $expectedNext) {
                throw new RuntimeException(
                    "ต้องปิดงวดเรียงตามลำดับเดือน งวดล่าสุดที่ปิดแล้วคือ {$latestLocked} กรุณาปิดงวด {$expectedNext} ก่อน"
                );
            }
        }

        $rows = _computeMonthlySummaryRows($periodYm, $warehouseId);
        if (empty($rows)) {
            throw new RuntimeException(
                "ปิดงวด {$periodYm} ไม่ได้ เนื่องจากไม่มีรายการเคลื่อนไหวหรือยอดคงเหลือยกมาของวัสดุใดเลยในงวดนี้ของคลังนี้"
            );
        }

        $ins = $pdo->prepare(
            "INSERT INTO stock_monthly_summary
                (warehouse_id, period_ym, material_id, fiscal_year_id, opening_qty, received_qty,
                 issued_qty, adjusted_qty, closing_qty, opening_value, received_value,
                 issued_value, adjusted_value, closing_value, closed_at, closed_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)"
        );
        foreach ($rows as $row) {
            $ins->execute([
                $warehouseId, $periodYm, $row['material_id'], $fiscalYearId,
                $row['opening_qty'], $row['received_qty'], $row['issued_qty'],
                $row['adjusted_qty'], $row['closing_qty'],
                $row['opening_value'], $row['received_value'], $row['issued_value'],
                $row['adjusted_value'], $row['closing_value'], $userId,
            ]);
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
        logAudit('monthly_period_close', 'stock_monthly_summary', null, "ปิดงวดบัญชีวัสดุคลัง #{$warehouseId} งวด {$periodYm} (" . count($rows) . " รายการ)");
    }

    return ['warehouse_id' => $warehouseId, 'period_ym' => $periodYm, 'material_count' => count($rows)];
}

function reopenMonthlyPeriod(string $periodYm, int $warehouseId = 1): void
{
    global $pdo;

    if (!_validPeriodYmFormat($periodYm)) {
        throw new InvalidArgumentException("รูปแบบงวดไม่ถูกต้อง: \"{$periodYm}\" ต้องเป็น YYYY-MM");
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT period_ym FROM stock_monthly_summary WHERE warehouse_id = ? AND period_ym = ? FOR UPDATE");
        $lockStmt->execute([$warehouseId, $periodYm]);

        $latest = latestClosedPeriod($warehouseId);
        if ($latest === null) {
            throw new RuntimeException('ยังไม่มีงวดใดปิดอยู่ ไม่มีอะไรให้เปิดคืน');
        }
        if ($periodYm !== $latest) {
            throw new RuntimeException(
                "เปิดงวด {$periodYm} คืนไม่ได้ เพราะไม่ใช่งวดล่าสุดที่ปิดอยู่ (งวดล่าสุดคือ {$latest}) "
                . "ต้องเปิดงวดล่าสุดคืนก่อนเสมอ เพื่อไม่ให้ยอดยกมาของงวดถัด ๆ ไปค้างผิดพลาด"
            );
        }

        $del = $pdo->prepare("DELETE FROM stock_monthly_summary WHERE warehouse_id = ? AND period_ym = ?");
        $del->execute([$warehouseId, $periodYm]);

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
        logAudit('monthly_period_reopen', 'stock_monthly_summary', null, "เปิดงวดบัญชีวัสดุคลัง #{$warehouseId} งวด {$periodYm} กลับคืน");
    }
}

function monthlySummaryWithValue(string $periodYm, bool $closed, int $warehouseId = 1): array
{
    global $pdo;

    if (!_validPeriodYmFormat($periodYm)) {
        throw new InvalidArgumentException("รูปแบบงวดไม่ถูกต้อง: \"{$periodYm}\" ต้องเป็น YYYY-MM");
    }

    $baseRows = $closed ? monthlySummaryGet($periodYm, $warehouseId) : monthlySummaryPreview($periodYm, $warehouseId);

    [$periodStart, $periodEnd] = periodBounds($periodYm);

    $valueStmt = $pdo->prepare(
        "SELECT
            SUM(CASE WHEN txn_type = 'receive' THEN qty_change * unit_cost ELSE 0 END) AS received_value,
            SUM(CASE WHEN txn_type = 'issue' THEN ABS(qty_change) * unit_cost ELSE 0 END) AS issued_value
         FROM `stock_ledger`
         WHERE warehouse_id = ? AND material_id = ? AND txn_date BETWEEN ? AND ?"
    );

    $matStmt = $pdo->prepare(
        "SELECT m.code, m.name, u.name_th AS unit_name
         FROM `materials` m
         LEFT JOIN `units` u ON u.id = m.unit_id
         WHERE m.id = ?"
    );

    $rows = [];
    $totalReceivedValue = '0.00';
    $totalIssuedValue   = '0.00';

    foreach ($baseRows as $row) {
        $materialId = (int)$row['material_id'];

        $matStmt->execute([$materialId]);
        $material = $matStmt->fetch(PDO::FETCH_ASSOC);

        $valueStmt->execute([$warehouseId, $materialId, $periodStart, $periodEnd]);
        $valueRow = $valueStmt->fetch(PDO::FETCH_ASSOC);

        $receivedValue = bcadd((string)($valueRow['received_value'] ?? '0'), '0', 2);
        $issuedValue   = bcadd((string)($valueRow['issued_value'] ?? '0'), '0', 2);

        $row['material_code']  = $material['code'] ?? '';
        $row['material_name']  = $material['name'] ?? '';
        $row['unit_name']      = $material['unit_name'] ?? '';
        $row['received_value'] = $receivedValue;
        $row['issued_value']   = $issuedValue;

        $totalReceivedValue = bcadd($totalReceivedValue, $receivedValue, 2);
        $totalIssuedValue   = bcadd($totalIssuedValue, $issuedValue, 2);

        $rows[] = $row;
    }

    return [
        'rows'                 => $rows,
        'total_received_value' => $totalReceivedValue,
        'total_issued_value'   => $totalIssuedValue,
    ];
}
