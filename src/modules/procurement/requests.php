<?php
/**
 * src/modules/procurement/requests.php
 *
 * รายงานขอซื้อขอจ้าง (procurement_requests / procurement_request_items) — D04
 *
 * รูปแบบหัวเอกสาร+รายการย่อย+อนุมัติ ยึดตาม createRequisition()/decideRequisition() ของ B03 เป๊ะ
 * total_amount คำนวณจากผลรวมรายการย่อยเสมอ ไม่รับค่าจากผู้ใช้ตรง ๆ (เหมือนกฎของ requisitions)
 */
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/approval.php';
require_once __DIR__ . '/../shared/permission.php';
require_once __DIR__ . '/../shared/signatories.php';

function createProcurementRequest(array $header, array $items, ?int $userId = null): int
{
    global $pdo;

    // =================================================================
    // 1. ตรวจก่อนแตะฐานข้อมูล — ทุกอย่างต้องผ่านก่อนเรียก nextDocNo() เลย
    // =================================================================
    if (!$items) {
        throw new InvalidArgumentException('รายงานขอซื้อขอจ้างต้องมีอย่างน้อยหนึ่งรายการ');
    }

    $title = trim((string)($header['title'] ?? ''));
    if ($title === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อเรื่อง (title)');
    }

    $fiscalYearId = (isset($header['fiscal_year_id']) && $header['fiscal_year_id'] !== null && $header['fiscal_year_id'] !== '')
        ? (int)$header['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อน');
    }
    $fyChk = $pdo->prepare("SELECT COUNT(*) FROM `fiscal_years` WHERE id = ?");
    $fyChk->execute([$fiscalYearId]);
    if ((int)$fyChk->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    $procurementPlanId = null;
    if (isset($header['procurement_plan_id']) && $header['procurement_plan_id'] !== null && $header['procurement_plan_id'] !== '') {
        $procurementPlanId = (int)$header['procurement_plan_id'];
        $chk = $pdo->prepare("SELECT status FROM `procurement_plans` WHERE id = ?");
        $chk->execute([$procurementPlanId]);
        $planStatus = $chk->fetchColumn();
        if ($planStatus === false) {
            throw new InvalidArgumentException("ไม่พบแผนจัดซื้อจัดจ้างรหัส {$procurementPlanId}");
        }
        if ($planStatus !== 'approved') {
            throw new InvalidArgumentException("แผนจัดซื้อจัดจ้างรหัส {$procurementPlanId} ยังไม่ได้รับอนุมัติ (สถานะ: {$planStatus})");
        }
    }

    $vendorId = null;
    if (isset($header['vendor_id']) && $header['vendor_id'] !== null && $header['vendor_id'] !== '') {
        $vendorId = (int)$header['vendor_id'];
        $chk = $pdo->prepare("SELECT is_active, deleted_at FROM `vendors` WHERE id = ?");
        $chk->execute([$vendorId]);
        $vendorRow = $chk->fetch(PDO::FETCH_ASSOC);
        if ($vendorRow === false) {
            throw new InvalidArgumentException("ไม่พบผู้ขายรหัส {$vendorId}");
        }
        if ($vendorRow['deleted_at'] !== null || (int)$vendorRow['is_active'] !== 1) {
            throw new InvalidArgumentException("ผู้ขายรหัส {$vendorId} ถูกปิดใช้งานอยู่ ไม่สามารถอ้างอิงในรายงานขอซื้อขอจ้างใหม่ได้");
        }
    }

    $procurementMethod = (isset($header['procurement_method']) && trim((string)$header['procurement_method']) !== '')
        ? trim((string)$header['procurement_method']) : null;
    $reason = (isset($header['reason']) && trim((string)$header['reason']) !== '') ? trim((string)$header['reason']) : null;

    // ตรวจทุกรายการให้ผ่านหมดก่อน — คำนวณ estimated_total และผลรวมทั้งหมดไปพร้อมกัน
    $validatedItems = [];
    $totalAmount = '0.00';
    foreach ($items as $idx => $item) {
        $lineNo = $idx + 1;

        $itemName = trim((string)($item['item_name'] ?? ''));
        if ($itemName === '') {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: กรุณาระบุชื่อรายการ (item_name)");
        }

        $qtyRaw = $item['quantity'] ?? null;
        $qtyStr = is_scalar($qtyRaw) ? trim((string)$qtyRaw) : '';
        if ($qtyStr === '' || !preg_match('/^-?\d+(\.\d+)?$/', $qtyStr)) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: quantity ต้องเป็นตัวเลข และไม่เป็นค่าว่าง");
        }
        $qty = bcadd($qtyStr, '0', 3);
        if (bccomp($qty, '0', 3) <= 0) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: quantity ต้องมากกว่า 0 (ได้รับ {$qty})");
        }

        $priceRaw = $item['estimated_unit_price'] ?? null;
        $priceStr = is_scalar($priceRaw) ? trim((string)$priceRaw) : '';
        if ($priceStr === '' || !preg_match('/^-?\d+(\.\d+)?$/', $priceStr)) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: estimated_unit_price ต้องเป็นตัวเลข และไม่เป็นค่าว่าง");
        }
        $price = bcadd($priceStr, '0', 2);
        if (bccomp($price, '0', 2) < 0) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: estimated_unit_price ต้องไม่ติดลบ");
        }

        $unit = (isset($item['unit']) && trim((string)$item['unit']) !== '') ? trim((string)$item['unit']) : null;

        $lineTotal = bcmul($qty, $price, 2);
        $totalAmount = bcadd($totalAmount, $lineTotal, 2);

        $validatedItems[] = [
            'item_name' => $itemName,
            'quantity' => $qty,
            'unit' => $unit,
            'estimated_unit_price' => $price,
            'estimated_total' => $lineTotal,
        ];
    }

    // =================================================================
    // 2. ทำทั้งหมดในหนึ่งธุรกรรม — เข้าร่วม transaction ของผู้เรียกถ้ามีอยู่แล้ว
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        // ---- จ่ายเลขที่เอกสาร — ต้องเป็นคำสั่งแรกในธุรกรรม หลังข้อ 1 ผ่านหมดแล้วเท่านั้น ----
        $docNo = nextDocNo('proc', $fiscalYearId);

        $insHeader = $pdo->prepare(
            "INSERT INTO `procurement_requests`
                (doc_no, fiscal_year_id, procurement_plan_id, vendor_id, title,
                 procurement_method, total_amount, reason, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        $insHeader->execute([
            $docNo, $fiscalYearId, $procurementPlanId, $vendorId, $title,
            $procurementMethod, $totalAmount, $reason, $userId,
        ]);
        $requestId = (int)$pdo->lastInsertId();

        $insItem = $pdo->prepare(
            "INSERT INTO `procurement_request_items`
                (request_id, item_name, quantity, unit, estimated_unit_price, estimated_total)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        foreach ($validatedItems as $item) {
            $insItem->execute([
                $requestId, $item['item_name'], $item['quantity'], $item['unit'],
                $item['estimated_unit_price'], $item['estimated_total'],
            ]);
        }

        if ($owns) {
            $pdo->commit();
        }

        return $requestId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function decideProcurementRequest(int $id, string $decision, ?string $comment, ?int $userId = null): void
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT id, status, created_by FROM `procurement_requests` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$id]);
        $request = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($request === false) {
            throw new InvalidArgumentException("ไม่พบรายงานขอซื้อขอจ้างรหัส {$id}");
        }
        if ($request['status'] !== 'pending') {
            throw new RuntimeException("รายงานขอซื้อขอจ้างนี้มีสถานะ '{$request['status']}' อยู่แล้ว ตัดสินใจซ้ำไม่ได้");
        }
        if (!canApprove('procurement.request.approve', $request['created_by'] !== null ? (int)$request['created_by'] : null, $userId)) {
            throw new RuntimeException(
                'ไม่สามารถตัดสินใจรายงานขอซื้อขอจ้างนี้ได้ — คุณอาจไม่มีสิทธิ์อนุมัติรายงานขอซื้อขอจ้าง '
                . '(procurement.request.approve) หรือเป็นผู้สร้างรายงานฉบับนี้เอง'
            );
        }

        recordDecision('procurement_request', $id, 1, $decision, $comment, null, $userId);

        $newStatus = ($decision === 'approve') ? 'approved' : 'rejected';
        $stmt = $pdo->prepare("UPDATE `procurement_requests` SET status = ? WHERE id = ? AND status = 'pending'");
        $stmt->execute([$newStatus, $id]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException("รายงานขอซื้อขอจ้างรหัส {$id} ถูกเปลี่ยนสถานะไปก่อนหน้าแล้ว");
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
}

function procurementRequestGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT pr.*, pp.doc_no AS plan_doc_no, v.name AS vendor_name
         FROM `procurement_requests` pr
         LEFT JOIN `procurement_plans` pp ON pp.id = pr.procurement_plan_id
         LEFT JOIN `vendors` v ON v.id = pr.vendor_id
         WHERE pr.id = ?"
    );
    $stmt->execute([$id]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($request === false) {
        return null;
    }

    $itemStmt = $pdo->prepare("SELECT * FROM `procurement_request_items` WHERE request_id = ? ORDER BY id");
    $itemStmt->execute([$id]);
    $request['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    $request['approvals'] = approvalTrail('procurement_request', $id);

    return $request;
}

function procurementRequestList(array $filter = []): array
{
    global $pdo;

    $where = ['1=1'];
    $vals  = [];

    if (!empty($filter['fiscal_year_id'])) {
        $where[] = 'fiscal_year_id = ?';
        $vals[]  = (int)$filter['fiscal_year_id'];
    }
    if (!empty($filter['status'])) {
        $where[] = 'status = ?';
        $vals[]  = (string)$filter['status'];
    }

    $sql = "SELECT * FROM `procurement_requests` WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ข้อมูลสำหรับพิมพ์ "รายงานขอซื้อขอจ้าง" (doc_templates.code = 'pr_form') — F02
 * คีย์ทั้งหมดเป็น string ที่ format พร้อมแสดงผลแล้ว (renderTemplate() ไม่มี format directive เอง)
 */
function prDocumentData(int $sourceId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT pr.*, v.name AS vendor_name
         FROM `procurement_requests` pr
         LEFT JOIN `vendors` v ON v.id = pr.vendor_id
         WHERE pr.id = ?"
    );
    $stmt->execute([$sourceId]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($request === false) {
        throw new InvalidArgumentException("ไม่พบรายงานขอซื้อขอจ้างรหัส {$sourceId}");
    }

    $itemStmt = $pdo->prepare(
        "SELECT item_name, quantity, unit, estimated_unit_price, estimated_total
         FROM `procurement_request_items` WHERE request_id = ? ORDER BY id ASC"
    );
    $itemStmt->execute([$sourceId]);
    $items = [];
    $rowNo = 0;
    foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rowNo++;
        $items[] = [
            'row_no'               => (string)$rowNo,
            'item_name'            => (string)$row['item_name'],
            'quantity'             => number_format((float)$row['quantity'], 2),
            'unit'                 => (string)($row['unit'] ?? ''),
            'estimated_unit_price' => number_format((float)$row['estimated_unit_price'], 2),
            'estimated_total'      => number_format((float)$row['estimated_total'], 2),
        ];
    }

    return array_merge(
        [
            'doc_no'             => (string)$request['doc_no'],
            'title'              => (string)$request['title'],
            'procurement_method' => (string)($request['procurement_method'] ?? '-'),
            'total_amount'       => number_format((float)$request['total_amount'], 2),
            'reason'             => (string)($request['reason'] ?? '-'),
            'request_date'       => thaiDate($request['created_at'], false),
            'vendor_name'        => (string)($request['vendor_name'] ?? '-'),
            'status'             => (string)$request['status'],
            'items'              => $items,
        ],
        signatoryFields('officer', 'signer_officer'),
        signatoryFields('head_supply', 'signer_head_supply')
    );
}
