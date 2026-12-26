<?php
// src/modules/inventory/transfers.php — โอนวัสดุระหว่างคลัง (คลังใหญ่ -> คลังย่อย / รพ.สต. / ระหว่างคลัง)
// สืบทอดเลขล็อต (lot_no), วันหมดอายุ (expiry_date / expiry_sort), ต้นทุนต่อหน่วย (unit_cost), และ parent_lot_id
// ตัดจ่ายคลังต้นทางแบบ FEFO (transfer_out) และรับเข้าคลังปลายทาง (transfer_in) ในธุรกรรมเดียวกันอย่างสมบูรณ์

require_once __DIR__ . '/materials.php';
require_once __DIR__ . '/lots.php';
require_once __DIR__ . '/ledger.php';
require_once __DIR__ . '/warehouses.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/fiscal_year.php';

function _trnIsValidYmd(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

function _trnIsStrictDecimal($value): bool
{
    if ($value === null) {
        return false;
    }
    $s = trim((string)$value);
    return $s !== '' && (bool)preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $s);
}

/**
 * สร้างใบโอนวัสดุระหว่างคลัง (status='pending' หรือ 'draft', doc_no=NULL จนกว่าจะ completeStockTransfer)
 * ถ้าระบุ $autoComplete = true จะตัดโอนจริงพร้อมออกเลขที่เอกสาร 'อน.' ในธุรกรรมเดียวทันที
 */
function createStockTransfer(array $header, array $items, ?int $userId = null, bool $autoComplete = false): int
{
    global $pdo;

    if (!$items) {
        throw new InvalidArgumentException('ใบโอนวัสดุต้องมีอย่างน้อยหนึ่งรายการ');
    }

    $fromWhId = (int)($header['from_warehouse_id'] ?? 0);
    $toWhId   = (int)($header['to_warehouse_id'] ?? 0);
    if ($fromWhId <= 0 || $toWhId <= 0) {
        throw new InvalidArgumentException('กรุณาระบุคลังต้นทางและคลังปลายทาง');
    }
    if ($fromWhId === $toWhId) {
        throw new InvalidArgumentException('คลังต้นทางและคลังปลายทางต้องไม่ใช่คลังเดียวกัน');
    }

    $fromWh = warehouseGet($fromWhId);
    $toWh   = warehouseGet($toWhId);
    if ($fromWh === null || (int)$fromWh['is_active'] !== 1) {
        throw new InvalidArgumentException("ไม่พบคลังต้นทางรหัส {$fromWhId} หรือคลังถูกปิดใช้งาน");
    }
    if ($toWh === null || (int)$toWh['is_active'] !== 1) {
        throw new InvalidArgumentException("ไม่พบคลังปลายทางรหัส {$toWhId} หรือคลังถูกปิดใช้งาน");
    }

    $transferDate = trim((string)($header['transfer_date'] ?? date('Y-m-d')));
    if (!_trnIsValidYmd($transferDate)) {
        throw new InvalidArgumentException('กรุณาระบุวันที่โอน (transfer_date) รูปแบบ YYYY-MM-DD ให้ถูกต้อง');
    }

    $fiscalYearId = (isset($header['fiscal_year_id']) && $header['fiscal_year_id'] !== null && $header['fiscal_year_id'] !== '')
        ? (int)$header['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน');
    }

    $status = (isset($header['status']) && in_array($header['status'], ['draft', 'pending'], true))
        ? $header['status'] : 'pending';
    $note = (isset($header['note']) && trim((string)$header['note']) !== '')
        ? mb_substr(trim((string)$header['note']), 0, 500) : null;

    $validated = [];
    foreach ($items as $idx => $item) {
        $lineNo = $idx + 1;
        $materialId = (int)($item['material_id'] ?? 0);
        $mat = materialGet($materialId);
        if ($mat === null || $mat['deleted_at'] !== null || (int)$mat['is_active'] !== 1) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: ไม่พบวัสดุรหัส {$materialId} หรือวัสดุปิดใช้งานอยู่");
        }

        $baseUnitId = $mat['unit_id'] !== null ? (int)$mat['unit_id'] : null;
        $inputUnitId = (!empty($item['input_unit_id'])) ? (int)$item['input_unit_id'] : $baseUnitId;
        $factor = '1.0000';
        if (!empty($item['conversion_factor']) && _trnIsStrictDecimal($item['conversion_factor'])) {
            $factor = bcadd(trim((string)$item['conversion_factor']), '0', 4);
        } elseif ($inputUnitId !== null && $baseUnitId !== null && $inputUnitId !== $baseUnitId) {
            $muStmt = $pdo->prepare("SELECT conversion_factor FROM `material_units` WHERE material_id = ? AND unit_id = ?");
            $muStmt->execute([$materialId, $inputUnitId]);
            $f = $muStmt->fetchColumn();
            if ($f !== false) {
                $factor = bcadd((string)$f, '0', 4);
            }
        }

        if (isset($item['input_qty']) && trim((string)$item['input_qty']) !== '') {
            if (!_trnIsStrictDecimal($item['input_qty'])) {
                throw new InvalidArgumentException("รายการที่ {$lineNo}: จำนวนที่โอนต้องเป็นตัวเลข");
            }
            $inputQty = bcadd(trim((string)$item['input_qty']), '0', 3);
            $qtyBase  = bcmul($inputQty, $factor, 3);
        } else {
            if (!_trnIsStrictDecimal($item['qty'] ?? null)) {
                throw new InvalidArgumentException("รายการที่ {$lineNo}: จำนวนที่โอน (qty) ต้องเป็นตัวเลข");
            }
            $qtyBase  = bcadd(trim((string)$item['qty']), '0', 3);
            $inputQty = (bccomp($factor, '1.0000', 4) === 0) ? $qtyBase : bcdiv($qtyBase, $factor, 3);
        }

        if (bccomp($qtyBase, '0', 3) <= 0) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: จำนวนที่โอนต้องมากกว่า 0");
        }

        $itemNote = (isset($item['note']) && trim((string)$item['note']) !== '')
            ? mb_substr(trim((string)$item['note']), 0, 255) : null;

        $validated[] = [
            'material_id'       => $materialId,
            'input_unit_id'     => $inputUnitId,
            'input_qty'         => $inputQty,
            'conversion_factor' => $factor,
            'qty'               => $qtyBase,
            'note'              => $itemNote,
        ];
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $ins = $pdo->prepare(
            "INSERT INTO `stock_transfers`
                (doc_no, fiscal_year_id, from_warehouse_id, to_warehouse_id, transfer_date, status, note, created_by)
             VALUES (NULL, ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([$fiscalYearId, $fromWhId, $toWhId, $transferDate, $status, $note, $userId]);
        $transferId = (int)$pdo->lastInsertId();

        $insItem = $pdo->prepare(
            "INSERT INTO `stock_transfer_items`
                (transfer_id, material_id, input_unit_id, input_qty, conversion_factor, qty, qty_transferred, note)
             VALUES (?, ?, ?, ?, ?, ?, '0.000', ?)"
        );
        foreach ($validated as $it) {
            $insItem->execute([
                $transferId, $it['material_id'], $it['input_unit_id'], $it['input_qty'],
                $it['conversion_factor'], $it['qty'], $it['note'],
            ]);
        }

        if ($autoComplete) {
            completeStockTransfer($transferId, $userId);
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

    if (!$autoComplete && function_exists('logAudit')) {
        logAudit('stock_transfer_create', 'stock_transfers', $transferId, "สร้างคำขอโอนวัสดุ #{$transferId} ({$fromWh['code']} -> {$toWh['code']})");
    }
    return $transferId;
}

/**
 * ดำเนินการโอนย้ายสต็อกจริง: ตัดจ่าย FEFO จากคลังต้นทาง (transfer_out) + สร้างล็อตลูกในคลังปลายทาง
 * สืบทอด lot_no / expiry_date / unit_cost / parent_lot_id + โพสต์รับเข้าคลังปลายทาง (transfer_in)
 */
function completeStockTransfer(int $transferId, ?int $userId = null): array
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lock = $pdo->prepare("SELECT * FROM `stock_transfers` WHERE id = ? FOR UPDATE");
        $lock->execute([$transferId]);
        $trn = $lock->fetch(PDO::FETCH_ASSOC);
        if ($trn === false) {
            throw new InvalidArgumentException("ไม่พบใบโอนวัสดุรหัส {$transferId}");
        }
        if (!in_array($trn['status'], ['draft', 'pending'], true)) {
            throw new RuntimeException("ใบโอนวัสดุรหัส {$transferId} มีสถานะ '{$trn['status']}' ไม่สามารถดำเนินการโอนซ้ำได้");
        }

        $itemStmt = $pdo->prepare("SELECT * FROM `stock_transfer_items` WHERE transfer_id = ? ORDER BY id ASC FOR UPDATE");
        $itemStmt->execute([$transferId]);
        $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$items) {
            throw new InvalidArgumentException('ใบโอนวัสดุไม่มีรายการย่อย');
        }

        $fromWhId     = (int)$trn['from_warehouse_id'];
        $toWhId       = (int)$trn['to_warehouse_id'];
        $fiscalYearId = (int)$trn['fiscal_year_id'];
        $transferDate = (string)$trn['transfer_date'];

        // ตรวจล่วงหน้าว่าคลังต้นทางมีของพร้อมโอนแบบ FEFO ครบทุกรายการก่อนกินเลขที่เอกสาร 'trn'
        foreach ($items as $it) {
            allocateFefo((int)$it['material_id'], $it['qty'], $fromWhId, $transferDate);
        }

        $docNo = nextDocNo('trn', $fiscalYearId);

        $insDestLot = $pdo->prepare(
            "INSERT INTO `material_lots`
                (warehouse_id, material_id, lot_no, qty_received, qty_remaining, unit_cost, expiry_date,
                 received_date, fiscal_year_id, ref_type, ref_id, lot_status, parent_lot_id, is_available, expiry_sort)
             VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, 'stock_transfer', ?, 'available', ?, 0, ?)"
        );
        $insTrnLot = $pdo->prepare(
            "INSERT INTO `stock_transfer_lots` (transfer_item_id, source_lot_id, dest_lot_id, qty, unit_cost)
             VALUES (?, ?, ?, ?, ?)"
        );
        $updItem = $pdo->prepare("UPDATE `stock_transfer_items` SET qty_transferred = ? WHERE id = ?");

        $transferredLots = [];
        foreach ($items as $it) {
            $matId = (int)$it['material_id'];
            $deducted = issueFefo([
                'warehouse_id'   => $fromWhId,
                'material_id'    => $matId,
                'qty'            => $it['qty'],
                'txn_type'       => 'transfer_out',
                'ref_type'       => 'stock_transfer',
                'ref_id'         => $transferId,
                'txn_date'       => $transferDate,
                'doc_no'         => $docNo,
                'user_id'        => $userId,
                'fiscal_year_id' => $fiscalYearId,
                'note'           => "โอนไปยังคลัง #{$toWhId}",
            ]);

            $sumItem = '0.000';
            foreach ($deducted as $dLot) {
                $srcLot = lotGet((int)$dLot['lot_id']);
                $expiryDate = $srcLot['expiry_date'] ?? null;
                $expirySort = ($expiryDate !== null && $expiryDate !== '') ? $expiryDate : '9999-12-31';

                $insDestLot->execute([
                    $toWhId, $matId, $srcLot['lot_no'] ?? null, $dLot['qty'], $dLot['unit_cost'],
                    $expiryDate, $transferDate, $fiscalYearId, $transferId, (int)$dLot['lot_id'], $expirySort,
                ]);
                $destLotId = (int)$pdo->lastInsertId();

                postLedger([
                    'warehouse_id'   => $toWhId,
                    'material_id'    => $matId,
                    'lot_id'         => $destLotId,
                    'txn_type'       => 'transfer_in',
                    'qty_change'     => $dLot['qty'],
                    'unit_cost'      => $dLot['unit_cost'],
                    'ref_type'       => 'stock_transfer',
                    'ref_id'         => $transferId,
                    'txn_date'       => $transferDate,
                    'doc_no'         => $docNo,
                    'user_id'        => $userId,
                    'fiscal_year_id' => $fiscalYearId,
                    'note'           => "รับโอนจากคลัง #{$fromWhId}",
                ]);

                $insTrnLot->execute([(int)$it['id'], (int)$dLot['lot_id'], $destLotId, $dLot['qty'], $dLot['unit_cost']]);
                $sumItem = bcadd($sumItem, $dLot['qty'], 3);

                $transferredLots[] = [
                    'transfer_item_id' => (int)$it['id'],
                    'material_id'      => $matId,
                    'source_lot_id'    => (int)$dLot['lot_id'],
                    'dest_lot_id'      => $destLotId,
                    'qty'              => $dLot['qty'],
                    'unit_cost'        => $dLot['unit_cost'],
                ];
            }

            $updItem->execute([$sumItem, (int)$it['id']]);
        }

        $updHead = $pdo->prepare(
            "UPDATE `stock_transfers`
             SET status = 'completed', doc_no = ?, completed_by = ?, completed_at = NOW()
             WHERE id = ? AND status IN ('draft','pending')"
        );
        $updHead->execute([$docNo, $userId, $transferId]);
        if ($updHead->rowCount() !== 1) {
            throw new RuntimeException('ไม่สามารถปิดใบโอนวัสดุได้');
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('stock_transfer_complete', 'stock_transfers', $transferId, "โอนวัสดุสำเร็จ {$docNo} (" . count($transferredLots) . " ล็อต)");
        }

        return ['doc_no' => $docNo, 'lots' => $transferredLots];
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function cancelStockTransfer(int $transferId, ?int $userId = null): bool
{
    global $pdo;
    $stmt = $pdo->prepare("UPDATE `stock_transfers` SET status = 'cancelled' WHERE id = ? AND status IN ('draft','pending')");
    $stmt->execute([$transferId]);
    $ok = $stmt->rowCount() > 0;
    if ($ok && function_exists('logAudit')) {
        logAudit('stock_transfer_cancel', 'stock_transfers', $transferId, "ยกเลิกใบโอนวัสดุ #{$transferId}");
    }
    return $ok;
}

function transferGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT st.*, fw.code AS from_warehouse_code, fw.name_th AS from_warehouse_name,
                tw.code AS to_warehouse_code, tw.name_th AS to_warehouse_name,
                cu.fullname AS creator_name, pu.fullname AS completer_name
         FROM `stock_transfers` st
         JOIN `warehouses` fw ON fw.id = st.from_warehouse_id
         JOIN `warehouses` tw ON tw.id = st.to_warehouse_id
         LEFT JOIN `users` cu ON cu.id = st.created_by
         LEFT JOIN `users` pu ON pu.id = st.completed_by
         WHERE st.id = ?"
    );
    $stmt->execute([$id]);
    $header = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($header === false) {
        return null;
    }

    $itemStmt = $pdo->prepare(
        "SELECT sti.*, m.code AS material_code, m.name AS material_name,
                bu.name_th AS base_unit_name, iu.name_th AS input_unit_name
         FROM `stock_transfer_items` sti
         JOIN `materials` m ON m.id = sti.material_id
         LEFT JOIN `units` bu ON bu.id = m.unit_id
         LEFT JOIN `units` iu ON iu.id = sti.input_unit_id
         WHERE sti.transfer_id = ?
         ORDER BY sti.id ASC"
    );
    $itemStmt->execute([$id]);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    $lotStmt = $pdo->prepare(
        "SELECT stl.*, sl.lot_no, sl.expiry_date
         FROM `stock_transfer_lots` stl
         LEFT JOIN `material_lots` sl ON sl.id = stl.source_lot_id
         WHERE stl.transfer_item_id = ?
         ORDER BY stl.id ASC"
    );
    foreach ($items as &$it) {
        $lotStmt->execute([(int)$it['id']]);
        $it['lots'] = $lotStmt->fetchAll(PDO::FETCH_ASSOC);
    }
    unset($it);

    $header['items'] = $items;
    return $header;
}

function transferList(array $filter = []): array
{
    global $pdo;

    $fiscalYearId = (array_key_exists('fiscal_year_id', $filter) && $filter['fiscal_year_id'] !== null && $filter['fiscal_year_id'] !== '')
        ? (int)$filter['fiscal_year_id']
        : viewingFiscalYearId();

    $where = ['st.fiscal_year_id = ?'];
    $vals  = [$fiscalYearId];

    if (!empty($filter['warehouse_id']) && (int)$filter['warehouse_id'] > 0) {
        $wid = (int)$filter['warehouse_id'];
        $where[] = '(st.from_warehouse_id = ? OR st.to_warehouse_id = ?)';
        $vals[] = $wid;
        $vals[] = $wid;
    }
    if (!empty($filter['from_warehouse_id'])) {
        $where[] = 'st.from_warehouse_id = ?';
        $vals[]  = (int)$filter['from_warehouse_id'];
    }
    if (!empty($filter['to_warehouse_id'])) {
        $where[] = 'st.to_warehouse_id = ?';
        $vals[]  = (int)$filter['to_warehouse_id'];
    }
    if (!empty($filter['status'])) {
        $where[] = 'st.status = ?';
        $vals[]  = (string)$filter['status'];
    }

    $limit = isset($filter['limit']) ? max(1, (int)$filter['limit']) : 50;
    $sql = "SELECT st.*, fw.code AS from_warehouse_code, fw.name_th AS from_warehouse_name,
                   tw.code AS to_warehouse_code, tw.name_th AS to_warehouse_name,
                   cu.fullname AS creator_name, pu.fullname AS completer_name,
                   (SELECT COUNT(*) FROM `stock_transfer_items` sti WHERE sti.transfer_id = st.id) AS item_count
            FROM `stock_transfers` st
            JOIN `warehouses` fw ON fw.id = st.from_warehouse_id
            JOIN `warehouses` tw ON tw.id = st.to_warehouse_id
            LEFT JOIN `users` cu ON cu.id = st.created_by
            LEFT JOIN `users` pu ON pu.id = st.completed_by
            WHERE " . implode(' AND ', $where) . "
            ORDER BY FIELD(st.status, 'pending','draft','completed','cancelled'), st.transfer_date DESC, st.id DESC
            LIMIT {$limit}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
