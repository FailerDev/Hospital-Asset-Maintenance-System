<?php
/**
 * src/modules/inventory/disposals_autopr.php
 *
 * เติมเต็มคลังวัสดุหลายคลัง 2.0 (Inventory 2.0 Closure — Module E):
 * 1. ตัดจำหน่ายวัสดุหมดอายุ/ชำรุด/ถูกเรียกคืน (Stock Write-Off / Disposal 'mdsp' -> จว.NNN/2569)
 *    พร้อมอนุมัติแยกหน้าที่ (canApprove) แล้วตัดยอดจริงผ่าน postLedger(txn_type='dispose') ประตูเดียวเท่านั้น
 * 2. ยืม-คืนยาและเวชภัณฑ์ระหว่างโรงพยาบาลในเครือข่าย CUP (Inter-Hospital Borrow/Lend 'mln' -> ยค.NNN/2569)
 *    เดินบัญชีผ่าน postLedger() เสมอเพื่อให้ tools/reconcile_stock.php ตรง 100%
 * 3. สร้างใบขอซื้อขอจ้างอัตโนมัติใน 1 คลิกจากวัสดุต่ำกว่าจุดสั่งซื้อ (1-Click Low-Stock Auto-PR -> จจ.NNN/2569)
 */
require_once __DIR__ . '/ledger.php';
require_once __DIR__ . '/warehouses.php';
require_once __DIR__ . '/../procurement/requests.php';
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/approval.php';
require_once __DIR__ . '/../shared/permission.php';

const STOCK_DISPOSAL_REASONS = ['expired', 'damaged', 'recalled', 'obsolete', 'qc_failed'];
const STOCK_LOAN_DIRECTIONS  = ['lend_out', 'borrow_in'];

/**
 * สร้างใบขอตัดจำหน่ายวัสดุหมดอายุ/เสื่อมสภาพประจำคลัง (สถานะเริ่มต้น 'pending' รอหัวหน้าพัสดุอนุมัติ)
 */
function createStockDisposal(array $header, array $items, ?int $userId = null): int
{
    global $pdo;

    if (!$items) {
        throw new InvalidArgumentException('ใบขอตัดจำหน่ายวัสดุต้องมีอย่างน้อย 1 รายการล็อตวัสดุ');
    }

    $warehouseId = (int)($header['warehouse_id'] ?? 1);
    if ($warehouseId <= 0 || warehouseGet($warehouseId) === null) {
        throw new InvalidArgumentException("ไม่พบคลังวัสดุรหัส {$warehouseId}");
    }

    $actorId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
    if ($actorId !== null && !canOnWarehouse('inventory.material.manage', $warehouseId, $actorId)) {
        throw new RuntimeException('คุณไม่มีสิทธิ์จัดการหรือตัดจำหน่ายวัสดุในคลังนี้');
    }

    $disposalDate = trim((string)($header['disposal_date'] ?? date('Y-m-d')));
    $dt = DateTime::createFromFormat('Y-m-d', $disposalDate);
    if ($disposalDate === '' || !$dt || $dt->format('Y-m-d') !== $disposalDate) {
        throw new InvalidArgumentException('วันที่ขอตัดจำหน่าย (disposal_date) ไม่ถูกต้อง');
    }

    $reason = (string)($header['disposal_reason'] ?? 'expired');
    if (!in_array($reason, STOCK_DISPOSAL_REASONS, true)) {
        throw new InvalidArgumentException('สาเหตุการตัดจำหน่ายวัสดุ (disposal_reason) ไม่ถูกต้อง');
    }

    $committeeId = !empty($header['committee_id']) ? (int)$header['committee_id'] : null;
    $note        = isset($header['note']) && trim((string)$header['note']) !== ''
        ? mb_substr(trim((string)$header['note']), 0, 500) : null;

    $fiscalYearId = !empty($header['fiscal_year_id']) ? (int)$header['fiscal_year_id'] : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน กรุณากำหนดปีงบประมาณก่อนสร้างใบตัดจำหน่ายวัสดุ');
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockLot = $pdo->prepare(
            "SELECT ml.*, m.code AS material_code, m.name AS material_name
             FROM `material_lots` ml
             JOIN `materials` m ON m.id = ml.material_id
             WHERE ml.id = ? FOR UPDATE"
        );
        $pendingLotQtyStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(sdi.qty), 0)
             FROM `stock_disposal_items` sdi
             JOIN `stock_disposals` sd ON sd.id = sdi.disposal_id
             WHERE sdi.lot_id = ? AND sd.status = 'pending'"
        );

        $validated = [];
        $totalVal  = '0.00';
        $seenLots  = [];

        foreach ($items as $idx => $item) {
            $lineNo = $idx + 1;
            $lotId  = (int)($item['lot_id'] ?? 0);
            if ($lotId <= 0) {
                throw new InvalidArgumentException("รายการที่ {$lineNo}: กรุณาเลือกล็อตวัสดุที่ต้องการตัดจำหน่าย");
            }
            if (isset($seenLots[$lotId])) {
                throw new InvalidArgumentException("รายการที่ {$lineNo}: ล็อตรหัส {$lotId} ถูกเลือกซ้ำในใบเดียวกัน");
            }
            $seenLots[$lotId] = true;

            $qtyRaw = trim((string)($item['qty'] ?? ''));
            if ($qtyRaw === '' || !preg_match('/^\d+(\.\d+)?$/', $qtyRaw)) {
                throw new InvalidArgumentException("รายการที่ {$lineNo}: จำนวนต้องเป็นตัวเลขมากกว่า 0");
            }
            $qty = bcadd($qtyRaw, '0', 3);
            if (bccomp($qty, '0.000', 3) <= 0) {
                throw new InvalidArgumentException("รายการที่ {$lineNo}: จำนวนต้องมากกว่า 0");
            }

            $lockLot->execute([$lotId]);
            $lot = $lockLot->fetch(PDO::FETCH_ASSOC);
            if ($lot === false) {
                throw new InvalidArgumentException("รายการที่ {$lineNo}: ไม่พบล็อตวัสดุรหัส {$lotId}");
            }
            if ((int)$lot['warehouse_id'] !== $warehouseId) {
                throw new InvalidArgumentException("รายการที่ {$lineNo}: ล็อต {$lot['lot_no']} ไม่ได้อยู่ในคลังที่เลือก");
            }

            $pendingLotQtyStmt->execute([$lotId]);
            $alreadyPending = bcadd((string)$pendingLotQtyStmt->fetchColumn(), '0', 3);
            $availQty = bcsub((string)$lot['qty_remaining'], $alreadyPending, 3);
            if (bccomp($qty, $availQty, 3) > 0) {
                throw new RuntimeException(
                    "รายการที่ {$lineNo}: ล็อต {$lot['lot_no']} ของ {$lot['material_name']} มียอดคงเหลือพร้อมตัดจำหน่ายเพียง {$availQty}"
                );
            }

            $unitCost  = bcadd((string)($lot['unit_cost'] ?? '0'), '0', 4);
            $lineValue = bcmul($qty, $unitCost, 2);
            $totalVal  = bcadd($totalVal, $lineValue, 2);

            $validated[] = [
                'material_id' => (int)$lot['material_id'],
                'lot_id'      => $lotId,
                'qty'         => $qty,
                'unit_cost'   => $unitCost,
                'line_value'  => $lineValue,
                'note'        => isset($item['note']) && trim((string)$item['note']) !== ''
                    ? mb_substr(trim((string)$item['note']), 0, 255) : null,
            ];
        }

        $docNo = nextDocNo('mdsp', $fiscalYearId);

        $insH = $pdo->prepare(
            "INSERT INTO `stock_disposals`
                (warehouse_id, doc_no, fiscal_year_id, disposal_date, disposal_reason,
                 committee_id, note, status, total_value, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)"
        );
        $insH->execute([
            $warehouseId, $docNo, $fiscalYearId, $disposalDate, $reason,
            $committeeId, $note, $totalVal, $actorId,
        ]);
        $disposalId = (int)$pdo->lastInsertId();

        $insI = $pdo->prepare(
            "INSERT INTO `stock_disposal_items`
                (disposal_id, material_id, lot_id, qty, unit_cost, line_value, note)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($validated as $vi) {
            $insI->execute([
                $disposalId, $vi['material_id'], $vi['lot_id'], $vi['qty'],
                $vi['unit_cost'], $vi['line_value'], $vi['note'],
            ]);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('create_stock_disposal', 'stock_disposal', $disposalId, "สร้างใบขอตัดจำหน่ายวัสดุ เลขที่ {$docNo} มูลค่ารวม {$totalVal} บาท");
        }

        return $disposalId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * อนุมัติหรือไม่อนุมัติใบตัดจำหน่ายวัสดุ — บังคับแยกผู้สร้างกับผู้อนุมัติ (canApprove)
 * เมื่ออนุมัติ (approve) จะตัดสต็อกจากแต่ละล็อตผ่าน postLedger(txn_type='dispose') ประตูเดียวเท่านั้น
 */
function decideStockDisposal(int $disposalId, string $decision, ?string $comment = null, ?int $userId = null): void
{
    global $pdo;

    if (!in_array($decision, ['approve', 'reject'], true)) {
        throw new InvalidArgumentException("decision ต้องเป็น 'approve' หรือ 'reject' เท่านั้น");
    }
    if ($comment !== null && mb_strlen($comment) > 500) {
        throw new InvalidArgumentException('ความเห็นประกอบการพิจารณาต้องยาวไม่เกิน 500 ตัวอักษร');
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT * FROM `stock_disposals` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$disposalId]);
        $disp = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($disp === false) {
            throw new InvalidArgumentException("ไม่พบใบตัดจำหน่ายวัสดุรหัส {$disposalId}");
        }
        if ($disp['status'] !== 'pending') {
            throw new RuntimeException("ใบตัดจำหน่ายวัสดุนี้มีสถานะ '{$disp['status']}' อยู่แล้ว ตัดสินใจซ้ำไม่ได้");
        }

        $actorId   = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
        $creatorId = $disp['created_by'] !== null ? (int)$disp['created_by'] : null;
        $dispWhId  = (int)($disp['warehouse_id'] ?? 0);
        $hasApprovePerm = canApprove('inventory.period.close', $creatorId, $actorId)
            || canApprove('inventory.requisition.approve', $creatorId, $actorId)
            || canApprove('asset.disposal.approve', $creatorId, $actorId);
        $hasWarehouseScope = hasGlobalWarehouseAccess($actorId)
            || canOnWarehouse('inventory.period.close|inventory.requisition.approve', $dispWhId, $actorId);
        if (!$hasApprovePerm || !$hasWarehouseScope) {
            throw new RuntimeException(
                'ไม่สามารถอนุมัติใบตัดจำหน่ายวัสดุนี้ได้ — คุณไม่มีสิทธิ์อนุมัติในคลังนี้ หรือเป็นผู้สร้างใบขอตัดจำหน่ายฉบับนี้เอง'
            );
        }

        $newStatus = ($decision === 'approve') ? 'approved' : 'rejected';

        $upd = $pdo->prepare(
            "UPDATE `stock_disposals`
             SET status = ?, approved_by = ?, approved_at = NOW()
             WHERE id = ? AND status = 'pending'"
        );
        $upd->execute([$newStatus, $actorId, $disposalId]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException('ใบตัดจำหน่ายวัสดุนี้ถูกพิจารณาไปแล้วโดยคำขออื่น');
        }

        recordDecision('stock_disposal', $disposalId, 1, $decision, $comment, null, $actorId);

        if ($decision === 'approve') {
            $iStmt = $pdo->prepare("SELECT * FROM `stock_disposal_items` WHERE disposal_id = ? ORDER BY id ASC");
            $iStmt->execute([$disposalId]);
            $items = $iStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($items as $it) {
                postLedger([
                    'warehouse_id'   => (int)$disp['warehouse_id'],
                    'material_id'    => (int)$it['material_id'],
                    'lot_id'         => (int)$it['lot_id'],
                    'txn_type'       => 'dispose',
                    'qty_change'     => '-' . $it['qty'],
                    'unit_cost'      => $it['unit_cost'],
                    'txn_date'       => $disp['disposal_date'],
                    'ref_type'       => 'stock_disposal',
                    'ref_id'         => $disposalId,
                    'doc_no'         => $disp['doc_no'],
                    'user_id'        => $actorId,
                    'fiscal_year_id' => (int)$disp['fiscal_year_id'],
                    'note'           => 'ตัดจำหน่ายวัสดุ (' . $disp['disposal_reason'] . ')' . ($it['note'] ? ' — ' . $it['note'] : ''),
                ]);
            }
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            $verb = ($decision === 'approve') ? 'อนุมัติ' : 'ไม่อนุมัติ';
            logAudit('decide_stock_disposal', 'stock_disposal', $disposalId, "{$verb}ใบตัดจำหน่ายวัสดุ เลขที่ {$disp['doc_no']}");
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ดึงใบตัดจำหน่ายวัสดุ 1 ฉบับ พร้อมรายการย่อยและประวัติการอนุมัติ
 */
function stockDisposalGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT sd.*,
                w.code AS warehouse_code, w.name_th AS warehouse_name,
                c.committee_type AS committee_name,
                cu.fullname AS creator_name,
                au.fullname AS approver_name
         FROM `stock_disposals` sd
         JOIN `warehouses` w ON w.id = sd.warehouse_id
         LEFT JOIN `committees` c ON c.id = sd.committee_id
         LEFT JOIN `users` cu ON cu.id = sd.created_by
         LEFT JOIN `users` au ON au.id = sd.approved_by
         WHERE sd.id = ?"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    $iStmt = $pdo->prepare(
        "SELECT sdi.*, m.code AS material_code, m.name AS material_name, u.name_th AS unit_name,
                ml.lot_no, ml.expiry_date
         FROM `stock_disposal_items` sdi
         JOIN `materials` m ON m.id = sdi.material_id
         LEFT JOIN `units` u ON u.id = m.unit_id
         LEFT JOIN `material_lots` ml ON ml.id = sdi.lot_id
         WHERE sdi.disposal_id = ?
         ORDER BY sdi.id ASC"
    );
    $iStmt->execute([$id]);
    $row['items']     = $iStmt->fetchAll(PDO::FETCH_ASSOC);
    $row['approvals'] = approvalTrail('stock_disposal', $id);

    return $row;
}

/**
 * รายการใบตัดจำหน่ายวัสดุทั้งหมด พร้อมตัวกรอง warehouse_id, status
 */
function stockDisposalList(array $filters = []): array
{
    global $pdo;

    $where  = ['1=1'];
    $params = [];

    if (!empty($filters['warehouse_id'])) {
        $where[]  = 'sd.warehouse_id = ?';
        $params[] = (int)$filters['warehouse_id'];
    }
    if (!empty($filters['status'])) {
        $where[]  = 'sd.status = ?';
        $params[] = (string)$filters['status'];
    }

    $stmt = $pdo->prepare(
        "SELECT sd.*,
                w.code AS warehouse_code, w.name_th AS warehouse_name,
                cu.fullname AS creator_name,
                au.fullname AS approver_name,
                (SELECT COUNT(*) FROM `stock_disposal_items` sdi WHERE sdi.disposal_id = sd.id) AS item_count
         FROM `stock_disposals` sd
         JOIN `warehouses` w ON w.id = sd.warehouse_id
         LEFT JOIN `users` cu ON cu.id = sd.created_by
         LEFT JOIN `users` au ON au.id = sd.approved_by
         WHERE " . implode(' AND ', $where) . "
         ORDER BY sd.created_at DESC, sd.id DESC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * รายการล็อตวัสดุที่หมดอายุแล้ว ใกล้หมดอายุ หรือไม่ผ่าน QC (quarantine_failed / open_vial_expiry)
 * เพื่อให้เภสัชกร/นักเทคนิคการแพทย์/เจ้าหน้าที่คลังกดเลือกตัดจำหน่ายได้ใน 1 คลิก
 */
function disposableLotsForWarehouse(?int $warehouseId = null, int $withinDays = 90): array
{
    global $pdo;

    $withinDays = max(0, min(365, $withinDays));
    $where      = ["ml.qty_remaining > 0", "m.deleted_at IS NULL"];
    $params     = [];

    if ($warehouseId !== null && $warehouseId > 0) {
        $where[]  = 'ml.warehouse_id = ?';
        $params[] = $warehouseId;
    }

    if (!empty($withinDays)) {
        $where[]  = "(
            (ml.expiry_date IS NOT NULL AND ml.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY))
            OR ml.lot_status IN ('hold', 'recalled')
            OR (ml.in_use_expiry_date IS NOT NULL AND ml.in_use_expiry_date <= CURDATE())
        )";
        $params[] = $withinDays;
    }

    $stmt = $pdo->prepare(
        "SELECT ml.*,
                m.code AS material_code, m.name AS material_name,
                u.name_th AS unit_name,
                w.code AS warehouse_code, w.name_th AS warehouse_name,
                DATEDIFF(ml.expiry_date, CURDATE()) AS days_to_expiry
         FROM `material_lots` ml
         JOIN `materials` m ON m.id = ml.material_id
         LEFT JOIN `units` u ON u.id = m.unit_id
         JOIN `warehouses` w ON w.id = ml.warehouse_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY
            CASE WHEN ml.expiry_date IS NOT NULL AND ml.expiry_date < CURDATE() THEN 0 ELSE 1 END ASC,
            ml.expiry_date ASC, ml.id ASC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * บันทึกการยืม-คืนยาและเวชภัณฑ์ระหว่างโรงพยาบาลข้างเคียงในเครือข่าย CUP (Inter-Hospital Borrow/Lend — ยค.NNN/2569)
 * - direction = 'lend_out'  : โรงพยาบาลเราให้ รพ.ข้างเคียงยืมของออกไป -> ตัดล็อตต้นทางผ่าน postLedger(txn_type='issue')
 * - direction = 'borrow_in' : โรงพยาบาลเรายืมของจาก รพ.ข้างเคียงเข้ามาใช้ฉุกเฉิน -> สร้างล็อตรับเข้าผ่าน postLedger(txn_type='receive')
 */
function createStockLoan(array $data, ?int $userId = null): int
{
    global $pdo;

    $warehouseId = (int)($data['warehouse_id'] ?? 1);
    if ($warehouseId <= 0 || warehouseGet($warehouseId) === null) {
        throw new InvalidArgumentException("ไม่พบคลังวัสดุรหัส {$warehouseId}");
    }

    $direction = (string)($data['direction'] ?? 'lend_out');
    if (!in_array($direction, STOCK_LOAN_DIRECTIONS, true)) {
        throw new InvalidArgumentException("ทิศทางการยืมวัสดุต้องเป็น 'lend_out' หรือ 'borrow_in'");
    }

    $partnerHospital = trim((string)($data['partner_hospital'] ?? ''));
    if ($partnerHospital === '' || mb_strlen($partnerHospital) > 200) {
        throw new InvalidArgumentException('กรุณาระบุชื่อโรงพยาบาลคู่สัญญา/เครือข่าย CUP (ความยาวไม่เกิน 200 ตัวอักษร)');
    }

    $materialId = (int)($data['material_id'] ?? 0);
    if ($materialId <= 0 || materialGet($materialId) === null) {
        throw new InvalidArgumentException('กรุณาเลือกวัสดุ/เวชภัณฑ์');
    }

    $qtyRaw = trim((string)($data['qty'] ?? ''));
    if ($qtyRaw === '' || !preg_match('/^\d+(\.\d+)?$/', $qtyRaw)) {
        throw new InvalidArgumentException('จำนวนที่ยืม (qty) ต้องเป็นตัวเลขมากกว่า 0');
    }
    $qty = bcadd($qtyRaw, '0', 3);
    if (bccomp($qty, '0.000', 3) <= 0) {
        throw new InvalidArgumentException('จำนวนที่ยืม (qty) ต้องมากกว่า 0');
    }

    $loanDate = trim((string)($data['loan_date'] ?? date('Y-m-d')));
    $dtLoan   = DateTime::createFromFormat('Y-m-d', $loanDate);
    if ($loanDate === '' || !$dtLoan || $dtLoan->format('Y-m-d') !== $loanDate) {
        throw new InvalidArgumentException('วันที่ยืม (loan_date) ไม่ถูกต้อง');
    }

    $dueDate = null;
    if (!empty($data['due_date'])) {
        $dueRaw = trim((string)$data['due_date']);
        $dtDue  = DateTime::createFromFormat('Y-m-d', $dueRaw);
        if (!$dtDue || $dtDue->format('Y-m-d') !== $dueRaw) {
            throw new InvalidArgumentException('วันครบกำหนดคืน (due_date) ไม่ถูกต้อง');
        }
        $dueDate = $dueRaw;
    }

    $note = isset($data['note']) && trim((string)$data['note']) !== ''
        ? mb_substr(trim((string)$data['note']), 0, 500) : null;

    $fiscalYearId = !empty($data['fiscal_year_id']) ? (int)$data['fiscal_year_id'] : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน');
    }

    $actorId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
    if ($actorId !== null && !canOnWarehouse('inventory.material.manage', $warehouseId, $actorId)) {
        throw new RuntimeException('คุณไม่มีสิทธิ์บันทึกรายการยืม-คืนวัสดุในคลังนี้');
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $docNo       = nextDocNo('mln', $fiscalYearId);
        $sourceLotId = null;
        $unitCost    = '0.0000';

        if ($direction === 'lend_out') {
            $sourceLotId = (int)($data['source_lot_id'] ?? 0);
            if ($sourceLotId <= 0) {
                throw new InvalidArgumentException('การให้ยืมออก (lend_out) ต้องระบุล็อตวัสดุต้นทาง');
            }
            $lot = lotGet($sourceLotId);
            if ($lot === null || (int)$lot['material_id'] !== $materialId || (int)$lot['warehouse_id'] !== $warehouseId) {
                throw new InvalidArgumentException('ล็อตต้นทางไม่ตรงกับวัสดุหรือคลังที่เลือก');
            }
            $unitCost = bcadd((string)$lot['unit_cost'], '0', 4);
        } else {
            $ucRaw = trim((string)($data['unit_cost'] ?? '0'));
            $unitCost = ($ucRaw !== '' && preg_match('/^\d+(\.\d+)?$/', $ucRaw)) ? bcadd($ucRaw, '0', 4) : '0.0000';
            $lotNo = !empty($data['lot_no']) ? trim((string)$data['lot_no']) : ('LOAN-' . $docNo);
            $expDate = !empty($data['expiry_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$data['expiry_date'])
                ? (string)$data['expiry_date'] : null;
            $expSort = $expDate ?: '9999-12-31';

            $insLot = $pdo->prepare(
                "INSERT INTO `material_lots`
                    (warehouse_id, material_id, lot_no, qty_received, qty_remaining, unit_cost, expiry_date,
                     received_date, fiscal_year_id, ref_type, ref_id, lot_status, is_available, expiry_sort)
                 VALUES (?, ?, ?, ?, '0.000', ?, ?, ?, ?, 'stock_loan', NULL, 'available', 0, ?)"
            );
            $insLot->execute([$warehouseId, $materialId, $lotNo, $qty, $unitCost, $expDate, $loanDate, $fiscalYearId, $expSort]);
            $sourceLotId = (int)$pdo->lastInsertId();
        }

        $ins = $pdo->prepare(
            "INSERT INTO `stock_loans`
                (doc_no, fiscal_year_id, warehouse_id, direction, partner_hospital,
                 material_id, source_lot_id, qty, qty_settled, unit_cost, loan_date, due_date, status, note, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, '0.000', ?, ?, ?, 'open', ?, ?)"
        );
        $ins->execute([
            $docNo, $fiscalYearId, $warehouseId, $direction, $partnerHospital,
            $materialId, $sourceLotId, $qty, $unitCost, $loanDate, $dueDate, $note, $actorId,
        ]);
        $loanId = (int)$pdo->lastInsertId();

        if ($direction === 'lend_out') {
            postLedger([
                'warehouse_id'   => $warehouseId,
                'material_id'    => $materialId,
                'lot_id'         => $sourceLotId,
                'txn_type'       => 'issue',
                'qty_change'     => '-' . $qty,
                'unit_cost'      => $unitCost,
                'txn_date'       => $loanDate,
                'ref_type'       => 'stock_loan',
                'ref_id'         => $loanId,
                'doc_no'         => $docNo,
                'user_id'        => $actorId,
                'fiscal_year_id' => $fiscalYearId,
                'note'           => "ให้ยืมวัสดุแก่ {$partnerHospital}",
            ]);
        } else {
            postLedger([
                'warehouse_id'   => $warehouseId,
                'material_id'    => $materialId,
                'lot_id'         => $sourceLotId,
                'txn_type'       => 'receive',
                'qty_change'     => $qty,
                'unit_cost'      => $unitCost,
                'txn_date'       => $loanDate,
                'ref_type'       => 'stock_loan',
                'ref_id'         => $loanId,
                'doc_no'         => $docNo,
                'user_id'        => $actorId,
                'fiscal_year_id' => $fiscalYearId,
                'note'           => "ยืมวัสดุฉุกเฉินจาก {$partnerHospital}",
            ]);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('create_stock_loan', 'stock_loan', $loanId, "บันทึกใบยืม-คืนวัสดุระหว่าง รพ. {$docNo} ({$partnerHospital})");
        }

        return $loanId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ปิดบัญชีรับคืนหรือส่งคืนวัสดุที่ยืมระหว่างโรงพยาบาล (Settle Inter-Hospital Stock Loan)
 * - กรณี lend_out (รับของคืนจาก รพ.ข้างเคียง): สร้างล็อตรับคืนใหม่ (รองรับวันหมดอายุล็อตใหม่ที่ รพ.ข้างเคียงนำมาคืน) แล้ว postLedger(txn_type='return')
 * - กรณี borrow_in (ส่งของคืนให้ รพ.ข้างเคียง): ตัดยอดจาก return_lot_id ในคลังเราผ่าน postLedger(txn_type='issue')
 */
function settleStockLoan(int $loanId, array $settleData = [], ?int $userId = null): void
{
    global $pdo;

    $settledDate = trim((string)($settleData['settled_date'] ?? date('Y-m-d')));
    $dt = DateTime::createFromFormat('Y-m-d', $settledDate);
    if ($settledDate === '' || !$dt || $dt->format('Y-m-d') !== $settledDate) {
        throw new InvalidArgumentException('วันที่ชำระคืนวัสดุ (settled_date) ไม่ถูกต้อง');
    }

    $actorId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM `stock_loans` WHERE id = ? FOR UPDATE");
        $stmt->execute([$loanId]);
        $loan = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($loan === false) {
            throw new InvalidArgumentException("ไม่พบใบยืมวัสดุระหว่าง รพ. รหัส {$loanId}");
        }
        if ($loan['status'] !== 'open') {
            throw new RuntimeException("ใบยืมวัสดุนี้มีสถานะ '{$loan['status']}' อยู่แล้ว ไม่สามารถชำระคืนซ้ำได้");
        }

        $remainingQty = bcsub((string)$loan['qty'], (string)$loan['qty_settled'], 3);
        if (bccomp($remainingQty, '0.000', 3) <= 0) {
            throw new RuntimeException('ใบยืมวัสดุนี้ชำระคืนครบจำนวนไปแล้ว');
        }

        $warehouseId  = (int)$loan['warehouse_id'];
        if ($actorId !== null && !canOnWarehouse('inventory.material.manage', $warehouseId, $actorId)) {
            throw new RuntimeException('คุณไม่มีสิทธิ์ปิดบัญชีคืนวัสดุในคลังนี้');
        }
        $materialId   = (int)$loan['material_id'];
        $fiscalYearId = currentFiscalYearId() ?: (int)$loan['fiscal_year_id'];
        $returnLotId  = null;

        if ($loan['direction'] === 'lend_out') {
            $retLotNo = !empty($settleData['lot_no']) ? trim((string)$settleData['lot_no']) : ('RET-' . $loan['doc_no']);
            $retExp   = !empty($settleData['expiry_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$settleData['expiry_date'])
                ? (string)$settleData['expiry_date'] : null;
            $retSort  = $retExp ?: '9999-12-31';

            $insLot = $pdo->prepare(
                "INSERT INTO `material_lots`
                    (warehouse_id, material_id, lot_no, qty_received, qty_remaining, unit_cost, expiry_date,
                     received_date, fiscal_year_id, ref_type, ref_id, lot_status, is_available, expiry_sort)
                 VALUES (?, ?, ?, ?, '0.000', ?, ?, ?, ?, 'stock_loan_settle', ?, 'available', 0, ?)"
            );
            $insLot->execute([$warehouseId, $materialId, $retLotNo, $remainingQty, $loan['unit_cost'], $retExp, $settledDate, $fiscalYearId, $loanId, $retSort]);
            $returnLotId = (int)$pdo->lastInsertId();

            postLedger([
                'warehouse_id'   => $warehouseId,
                'material_id'    => $materialId,
                'lot_id'         => $returnLotId,
                'txn_type'       => 'return',
                'qty_change'     => $remainingQty,
                'unit_cost'      => $loan['unit_cost'],
                'txn_date'       => $settledDate,
                'ref_type'       => 'stock_loan_settle',
                'ref_id'         => $loanId,
                'doc_no'         => $loan['doc_no'],
                'user_id'        => $actorId,
                'fiscal_year_id' => $fiscalYearId,
                'note'           => "รับคืนวัสดุที่ให้ยืมจาก {$loan['partner_hospital']}",
            ]);
        } else {
            $returnLotId = !empty($settleData['return_lot_id']) ? (int)$settleData['return_lot_id'] : (int)$loan['source_lot_id'];
            if ($returnLotId <= 0) {
                throw new InvalidArgumentException('การส่งคืนวัสดุที่ยืมเข้ามา (borrow_in) ต้องเลือกล็อตวัสดุที่จะส่งคืน');
            }
            $lot = lotGet($returnLotId);
            if ($lot === null || (int)$lot['material_id'] !== $materialId || (int)$lot['warehouse_id'] !== $warehouseId) {
                throw new InvalidArgumentException('ล็อตที่เลือกส่งคืนไม่ตรงกับวัสดุหรือคลังของใบยืมนี้');
            }

            postLedger([
                'warehouse_id'   => $warehouseId,
                'material_id'    => $materialId,
                'lot_id'         => $returnLotId,
                'txn_type'       => 'issue',
                'qty_change'     => '-' . $remainingQty,
                'unit_cost'      => $lot['unit_cost'],
                'txn_date'       => $settledDate,
                'ref_type'       => 'stock_loan_settle',
                'ref_id'         => $loanId,
                'doc_no'         => $loan['doc_no'],
                'user_id'        => $actorId,
                'fiscal_year_id' => $fiscalYearId,
                'note'           => "ส่งคืนวัสดุที่ยืมให้แก่ {$loan['partner_hospital']}",
            ]);
        }

        $pdo->prepare(
            "UPDATE `stock_loans`
             SET status = 'settled', qty_settled = qty, return_lot_id = ?, settled_date = ?
             WHERE id = ? AND status = 'open'"
        )->execute([$returnLotId, $settledDate, $loanId]);

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('settle_stock_loan', 'stock_loan', $loanId, "ปิดบัญชีคืนวัสดุระหว่าง รพ. ใบยืมเลขที่ {$loan['doc_no']}");
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * รายการใบยืม-คืนวัสดุระหว่างโรงพยาบาลทั้งหมด
 */
function stockLoanList(array $filters = []): array
{
    global $pdo;

    $where  = ['1=1'];
    $params = [];

    if (!empty($filters['warehouse_id'])) {
        $where[]  = 'sl.warehouse_id = ?';
        $params[] = (int)$filters['warehouse_id'];
    }
    if (!empty($filters['status'])) {
        $where[]  = 'sl.status = ?';
        $params[] = (string)$filters['status'];
    }
    if (!empty($filters['direction'])) {
        $where[]  = 'sl.direction = ?';
        $params[] = (string)$filters['direction'];
    }

    $stmt = $pdo->prepare(
        "SELECT sl.*,
                w.code AS warehouse_code, w.name_th AS warehouse_name,
                m.code AS material_code, m.name AS material_name,
                u.name_th AS unit_name,
                cu.fullname AS creator_name
         FROM `stock_loans` sl
         JOIN `warehouses` w ON w.id = sl.warehouse_id
         JOIN `materials` m ON m.id = sl.material_id
         LEFT JOIN `units` u ON u.id = m.unit_id
         LEFT JOIN `users` cu ON cu.id = sl.created_by
         WHERE " . implode(' AND ', $where) . "
         ORDER BY FIELD(sl.status, 'open', 'settled', 'cancelled'), sl.loan_date DESC, sl.id DESC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ดึงรายการวัสดุที่ยอดคงเหลือต่ำกว่าจุดสั่งซื้อ (min_qty) พร้อมคำนวณจำนวนสั่งซื้อแนะนำ (max_qty - qty_on_hand)
 * และราคาต่อหน่วยล่าสุด เพื่อส่งเข้าสร้างใบขอซื้อขอจ้างอัตโนมัติ (1-Click Auto-PR)
 */
function lowStockAutoPrCandidates(?int $warehouseId = null): array
{
    global $pdo;

    if ($warehouseId !== null && $warehouseId > 0) {
        $stmt = $pdo->prepare(
            "SELECT m.id AS material_id, m.code, m.name AS name_th, m.name AS material_name, u.name_th AS unit_name,
                    wm.warehouse_id, w.name_th AS warehouse_name,
                    wm.qty_on_hand,
                    COALESCE(NULLIF(wm.min_qty, 0), m.min_qty) AS effective_min_qty,
                    COALESCE(NULLIF(wm.max_qty, 0), m.max_qty) AS effective_max_qty,
                    COALESCE((
                        SELECT ml.unit_cost FROM `material_lots` ml
                        WHERE ml.material_id = m.id AND ml.unit_cost > 0
                        ORDER BY ml.id DESC LIMIT 1
                    ), m.default_price, 0) AS latest_unit_cost
             FROM `warehouse_materials` wm
             JOIN `materials` m ON m.id = wm.material_id
             JOIN `warehouses` w ON w.id = wm.warehouse_id
             LEFT JOIN `units` u ON u.id = m.unit_id
             WHERE wm.warehouse_id = ?
               AND m.deleted_at IS NULL AND m.is_active = 1
               AND COALESCE(NULLIF(wm.min_qty, 0), m.min_qty) > 0
               AND wm.qty_on_hand <= COALESCE(NULLIF(wm.min_qty, 0), m.min_qty)
             ORDER BY wm.qty_on_hand ASC, m.code ASC"
        );
        $stmt->execute([$warehouseId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmt = $pdo->query(
            "SELECT m.id AS material_id, m.code, m.name AS name_th, m.name AS material_name, u.name_th AS unit_name,
                    m.primary_warehouse_id AS warehouse_id, w.name_th AS warehouse_name,
                    m.qty_on_hand,
                    m.min_qty AS effective_min_qty,
                    m.max_qty AS effective_max_qty,
                    COALESCE((
                        SELECT ml.unit_cost FROM `material_lots` ml
                        WHERE ml.material_id = m.id AND ml.unit_cost > 0
                        ORDER BY ml.id DESC LIMIT 1
                    ), m.default_price, 0) AS latest_unit_cost
             FROM `materials` m
             LEFT JOIN `warehouses` w ON w.id = m.primary_warehouse_id
             LEFT JOIN `units` u ON u.id = m.unit_id
             WHERE m.deleted_at IS NULL AND m.is_active = 1
               AND m.min_qty > 0
               AND m.qty_on_hand <= m.min_qty
             ORDER BY m.qty_on_hand ASC, m.code ASC"
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    foreach ($rows as &$r) {
        $onHand = bcadd((string)$r['qty_on_hand'], '0', 3);
        $minQ   = bcadd((string)$r['effective_min_qty'], '0', 3);
        $maxQ   = bcadd((string)($r['effective_max_qty'] ?? '0'), '0', 3);
        $target = bccomp($maxQ, $minQ, 3) > 0 ? $maxQ : bcmul($minQ, '2', 3);
        $orderQ = bcsub($target, $onHand, 3);
        if (bccomp($orderQ, '0.000', 3) <= 0) {
            $orderQ = bccomp($minQ, '0.000', 3) > 0 ? $minQ : '1.000';
        }
        $r['suggested_order_qty']  = $orderQ;
        $r['estimated_unit_price'] = bcadd((string)$r['latest_unit_cost'], '0', 2);
    }
    unset($r);

    return $rows;
}

/**
 * สร้างใบขอซื้อขอจ้างอัตโนมัติใน 1 คลิก (1-Click Low-Stock / Repair Waiting-Parts Auto-PR -> จจ.NNN/2569)
 * คืน request_id ของตาราง procurement_requests ที่สร้างขึ้นใหม่
 */
function generateAutoPrFromLowStock(
    ?int $warehouseId = null,
    array $selectedMaterialIds = [],
    ?int $userId = null,
    ?int $repairId = null
): int {
    global $pdo;

    $actorId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
    if ($actorId !== null) {
        if (!can('procurement.request.create', $actorId)) {
            throw new RuntimeException('คุณไม่มีสิทธิ์สร้างรายงานขอซื้อขอจ้าง (procurement.request.create)');
        }
        if ($warehouseId !== null && $warehouseId > 0) {
            if (!canOnWarehouse('inventory.material.view|inventory.material.manage', $warehouseId, $actorId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์สร้างรายงานขอซื้อขอจ้างสำหรับคลังวัสดุนี้');
            }
        } elseif (!hasGlobalWarehouseAccess($actorId)) {
            throw new RuntimeException('กรุณาระบุคลังวัสดุที่คุณมีสิทธิ์เข้าถึงสำหรับสร้างรายงานขอซื้อขอจ้างอัตโนมัติ');
        }
    }

    $candidates = lowStockAutoPrCandidates($warehouseId);
    $filterIds  = array_values(array_unique(array_filter(array_map('intval', $selectedMaterialIds), fn($v) => $v > 0)));

    if ($filterIds) {
        $idSet = array_flip($filterIds);
        $candidates = array_values(array_filter($candidates, fn($c) => isset($idSet[(int)$c['material_id']])));

        // ถ้าระบุ material_ids มาโดยตรง (เช่น อะไหล่ที่ขาดสำหรับใบซ่อม) แต่ยังไม่ได้ตั้ง min_qty ให้ดึงเพิ่มได้ทันที
        $foundSet = array_flip(array_map(fn($c) => (int)$c['material_id'], $candidates));
        foreach ($filterIds as $mid) {
            if (!isset($foundSet[$mid])) {
                $m = materialGet($mid);
                if ($m !== null && $m['deleted_at'] === null) {
                    $uStmt = $pdo->prepare("SELECT name_th FROM `units` WHERE id = ?");
                    $uStmt->execute([$m['unit_id']]);
                    $uName = $uStmt->fetchColumn() ?: null;
                    $cStmt = $pdo->prepare("SELECT unit_cost FROM `material_lots` WHERE material_id = ? AND unit_cost > 0 ORDER BY id DESC LIMIT 1");
                    $cStmt->execute([$mid]);
                    $lastCost = $cStmt->fetchColumn() ?: '0';

                    $candidates[] = [
                        'material_id'          => $mid,
                        'code'                 => $m['code'],
                        'name_th'              => $m['name'],
                        'unit_name'            => $uName,
                        'suggested_order_qty'  => '1.000',
                        'estimated_unit_price' => bcadd((string)$lastCost, '0', 2),
                    ];
                }
            }
        }
    }

    if (!$candidates) {
        throw new InvalidArgumentException('ไม่พบรายการวัสดุที่ต่ำกว่าจุดสั่งซื้อสำหรับสร้างรายงานขอซื้อขอจ้าง');
    }

    $whName = 'ทุกคลังวัสดุ';
    if ($warehouseId !== null && $warehouseId > 0) {
        $wh = warehouseGet($warehouseId);
        if ($wh !== null) {
            $whName = $wh['name_th'];
        }
    }

    $repairNote = '';
    if ($repairId !== null && $repairId > 0) {
        $rStmt = $pdo->prepare("SELECT doc_no, model FROM `repairs` WHERE id = ?");
        $rStmt->execute([$repairId]);
        $rRow = $rStmt->fetch(PDO::FETCH_ASSOC);
        if ($rRow !== false) {
            $rLabel = $rRow['doc_no'] ?: "#{$repairId}";
            $repairNote = " (รองรับอะไหล่งานซ่อม {$rLabel} — {$rRow['model']})";
        }
    }

    $prItems = [];
    foreach ($candidates as $c) {
        $prItems[] = [
            'item_name'            => "[{$c['code']}] {$c['name_th']}",
            'quantity'             => $c['suggested_order_qty'],
            'unit'                 => $c['unit_name'] ?? null,
            'estimated_unit_price' => $c['estimated_unit_price'],
        ];
    }

    $title  = "ขอซื้อวัสดุทดแทนคงคลังต่ำกว่าจุดสั่งซื้อ — {$whName}" . $repairNote;
    $reason = "สร้างอัตโนมัติจากระบบแจ้งเตือนจุดสั่งซื้อขั้นต่ำ (Min/Max Stock Replenishment) จำนวน " . count($prItems) . " รายการ" . $repairNote;

    return createProcurementRequest(
        [
            'title'              => mb_substr($title, 0, 255),
            'procurement_method' => 'วิธีเฉพาะเจาะจง',
            'reason'             => mb_substr($reason, 0, 500),
        ],
        $prItems,
        $userId
    );
}
