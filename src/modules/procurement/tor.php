<?php
/**
 * src/modules/procurement/tor.php
 *
 * ขอบเขตของงาน TOR (tor_documents / tor_specs) — D05, แผนสุดท้ายของเฟส 3
 *
 * *** ข้อสำคัญของไฟล์นี้ ***
 * เพิ่มสเปกได้เฉพาะตอนยังเป็น draft เท่านั้น จ่ายเลขที่เอกสารตอนปิดร่าง (finalizeTorDocument())
 * เท่านั้น ไม่ใช่ตอนสร้าง — เหมือนรูปแบบ startStockCount()/recordCountResult()/
 * finalizeStockCount() ของ B04 เป๊ะ ไม่ใช่รูปแบบสร้าง+อนุมัติแบบ D03/D04
 */
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/signatories.php';

/**
 * สร้างร่าง TOR ใหม่ (status='draft', doc_no=NULL) ผูกกับรายงานขอซื้อขอจ้างที่มีอยู่จริง
 */
function createTorDocument(array $header, ?int $userId = null): int
{
    global $pdo;

    $procurementRequestId = (int)($header['procurement_request_id'] ?? 0);
    $reqChk = $pdo->prepare("SELECT status FROM `procurement_requests` WHERE id = ?");
    $reqChk->execute([$procurementRequestId]);
    $reqStatus = $reqChk->fetchColumn();
    if ($reqStatus === false) {
        throw new InvalidArgumentException("ไม่พบรายงานขอซื้อขอจ้างรหัส {$procurementRequestId}");
    }
    if ($reqStatus !== 'approved') {
        throw new InvalidArgumentException("รายงานขอซื้อขอจ้างรหัส {$procurementRequestId} ยังไม่ได้รับอนุมัติ (สถานะ: {$reqStatus})");
    }

    $title = trim((string)($header['title'] ?? ''));
    if ($title === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อเรื่อง TOR (title)');
    }

    $preparedDate = trim((string)($header['prepared_date'] ?? ''));
    if ($preparedDate === '' || strtotime($preparedDate) === false) {
        throw new InvalidArgumentException('กรุณาระบุวันที่จัดทำ (prepared_date) ให้ถูกต้อง');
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

    $committeeId = null;
    if (isset($header['committee_id']) && $header['committee_id'] !== null && $header['committee_id'] !== '') {
        $committeeId = (int)$header['committee_id'];
        $chk = $pdo->prepare("SELECT status FROM `committees` WHERE id = ?");
        $chk->execute([$committeeId]);
        $committeeStatus = $chk->fetchColumn();
        if ($committeeStatus === false) {
            throw new InvalidArgumentException("ไม่พบคณะกรรมการรหัส {$committeeId}");
        }
        if ($committeeStatus !== 'active') {
            throw new InvalidArgumentException("คณะกรรมการรหัส {$committeeId} ถูกยุบไปแล้ว ไม่สามารถผูกกับ TOR ใหม่ได้");
        }
    }

    $stmt = $pdo->prepare(
        "INSERT INTO `tor_documents`
            (procurement_request_id, fiscal_year_id, committee_id, title, prepared_date, status, created_by)
         VALUES (?, ?, ?, ?, ?, 'draft', ?)"
    );
    $stmt->execute([$procurementRequestId, $fiscalYearId, $committeeId, $title, $preparedDate, $userId]);

    return (int)$pdo->lastInsertId();
}

function _torDocumentStatus(int $torDocumentId): ?string
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT status FROM `tor_documents` WHERE id = ?");
    $stmt->execute([$torDocumentId]);
    $status = $stmt->fetchColumn();

    return $status === false ? null : (string)$status;
}

/**
 * เพิ่มข้อสเปกหนึ่งข้อ — ทำได้เฉพาะตอนเอกสารยังเป็น draft เท่านั้น spec_no กำหนดอัตโนมัติ
 * เรียงจาก 1 (MAX เดิม + 1) คืน spec_no ที่กำหนดให้
 */
function addTorSpec(int $torDocumentId, array $spec): int
{
    global $pdo;

    $description = trim((string)($spec['description'] ?? ''));
    if ($description === '') {
        throw new InvalidArgumentException('กรุณาระบุรายละเอียดสเปก (description)');
    }

    $quantity = null;
    if (isset($spec['quantity']) && $spec['quantity'] !== null && trim((string)$spec['quantity']) !== '') {
        $qtyStr = is_scalar($spec['quantity']) ? trim((string)$spec['quantity']) : '';
        if (!preg_match('/^-?\d+(\.\d+)?$/', $qtyStr)) {
            throw new InvalidArgumentException('quantity ต้องเป็นตัวเลข');
        }
        $quantity = bcadd($qtyStr, '0', 3);
        if (bccomp($quantity, '0', 3) <= 0) {
            throw new InvalidArgumentException("quantity ต้องมากกว่า 0 (ได้รับ {$quantity})");
        }
    }
    $unit = (isset($spec['unit']) && trim((string)$spec['unit']) !== '') ? trim((string)$spec['unit']) : null;
    $note = (isset($spec['note']) && trim((string)$spec['note']) !== '') ? trim((string)$spec['note']) : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT status FROM `tor_documents` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$torDocumentId]);
        $status = $lockStmt->fetchColumn();
        if ($status === false) {
            throw new InvalidArgumentException("ไม่พบเอกสาร TOR รหัส {$torDocumentId}");
        }
        if ((string)$status !== 'draft') {
            throw new RuntimeException("เอกสาร TOR รหัส {$torDocumentId} ปิดร่างไปแล้ว (finalized) เพิ่มสเปกไม่ได้");
        }

        $maxStmt = $pdo->prepare("SELECT COALESCE(MAX(spec_no), 0) FROM `tor_specs` WHERE tor_document_id = ?");
        $maxStmt->execute([$torDocumentId]);
        $nextSpecNo = (int)$maxStmt->fetchColumn() + 1;

        $stmt = $pdo->prepare(
            "INSERT INTO `tor_specs` (tor_document_id, spec_no, description, quantity, unit, note)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$torDocumentId, $nextSpecNo, $description, $quantity, $unit, $note]);

        if ($owns) {
            $pdo->commit();
        }

        return $nextSpecNo;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ปิดร่าง TOR — ต้องมีสเปกอย่างน้อย 1 ข้อ จ่ายเลขที่เอกสารเป็นคำสั่งแรกในธุรกรรม หลังผ่านการ
 * ตรวจสอบทั้งหมดแล้วเท่านั้น (เหมือนทุกจุดที่เรียก nextDocNo() ในโครงการ)
 */
function finalizeTorDocument(int $id, ?int $userId = null): array
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT id, status, fiscal_year_id FROM `tor_documents` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$id]);
        $tor = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($tor === false) {
            throw new InvalidArgumentException("ไม่พบเอกสาร TOR รหัส {$id}");
        }
        if ($tor['status'] !== 'draft') {
            throw new RuntimeException("เอกสาร TOR รหัส {$id} ปิดร่างไปแล้ว (finalized) ปิดซ้ำไม่ได้");
        }

        $specCountStmt = $pdo->prepare("SELECT COUNT(*) FROM `tor_specs` WHERE tor_document_id = ?");
        $specCountStmt->execute([$id]);
        $specCount = (int)$specCountStmt->fetchColumn();
        if ($specCount === 0) {
            throw new RuntimeException("ปิดร่าง TOR ไม่ได้ ยังไม่มีสเปกแม้แต่ข้อเดียว");
        }

        $fiscalYearId = (int)$tor['fiscal_year_id'];
        $docNo = nextDocNo('tor', $fiscalYearId);

        $upd = $pdo->prepare(
            "UPDATE `tor_documents` SET status = 'finalized', doc_no = ?, finalized_at = NOW() WHERE id = ? AND status = 'draft'"
        );
        $upd->execute([$docNo, $id]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException("เอกสาร TOR รหัส {$id} ถูกปิดร่างไปก่อนหน้าแล้ว");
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

    return ['tor_document_id' => $id, 'doc_no' => $docNo, 'spec_count' => $specCount];
}

/**
 * เอกสาร TOR หนึ่งฉบับพร้อมสเปกทั้งหมด (เรียงตาม spec_no) หรือ null ถ้าไม่พบ
 */
function torDocumentGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT td.*, pr.title AS request_title, c.committee_type
         FROM `tor_documents` td
         LEFT JOIN `procurement_requests` pr ON pr.id = td.procurement_request_id
         LEFT JOIN `committees` c ON c.id = td.committee_id
         WHERE td.id = ?"
    );
    $stmt->execute([$id]);
    $tor = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($tor === false) {
        return null;
    }

    $specStmt = $pdo->prepare("SELECT * FROM `tor_specs` WHERE tor_document_id = ? ORDER BY spec_no");
    $specStmt->execute([$id]);
    $tor['specs'] = $specStmt->fetchAll(PDO::FETCH_ASSOC);

    return $tor;
}

function torDocumentList(array $filter = []): array
{
    global $pdo;

    $where = ['1=1'];
    $vals  = [];

    if (!empty($filter['status'])) {
        $where[] = 'status = ?';
        $vals[]  = (string)$filter['status'];
    }
    if (!empty($filter['procurement_request_id'])) {
        $where[] = 'procurement_request_id = ?';
        $vals[]  = (int)$filter['procurement_request_id'];
    }

    $sql = "SELECT * FROM `tor_documents` WHERE " . implode(' AND ', $where) . " ORDER BY created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ข้อมูลสำหรับพิมพ์ "ขอบเขตของงาน TOR" (doc_templates.code = 'tor_form') — F02
 *
 * พิมพ์ได้เฉพาะ TOR ที่ finalize แล้วเท่านั้น (doc_no ไม่เป็น NULL) — เอกสาร TOR ฉบับร่างที่ยัง
 * ไม่ปิดร่างไม่ควรถูกพิมพ์เป็นทางการ
 */
function torDocumentData(int $sourceId): array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT * FROM `tor_documents` WHERE id = ?");
    $stmt->execute([$sourceId]);
    $tor = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($tor === false) {
        throw new InvalidArgumentException("ไม่พบเอกสาร TOR รหัส {$sourceId}");
    }
    if ($tor['doc_no'] === null) {
        throw new InvalidArgumentException(
            "เอกสาร TOR รหัส {$sourceId} ยังไม่ปิดร่าง (finalize) พิมพ์เป็นทางการยังไม่ได้"
        );
    }

    $specStmt = $pdo->prepare(
        "SELECT spec_no, description, quantity, unit FROM `tor_specs` WHERE tor_document_id = ? ORDER BY spec_no ASC"
    );
    $specStmt->execute([$sourceId]);
    $specs = [];
    foreach ($specStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $specs[] = [
            'spec_no'     => (string)$row['spec_no'],
            'description' => (string)$row['description'],
            'quantity'    => $row['quantity'] !== null ? number_format((float)$row['quantity'], 2) : '-',
            'unit'        => (string)($row['unit'] ?? '-'),
        ];
    }

    return array_merge(
        [
            'doc_no'        => (string)$tor['doc_no'],
            'title'         => (string)$tor['title'],
            'prepared_date' => thaiDate($tor['prepared_date'], false),
            'specs'         => $specs,
        ],
        signatoryFields('officer', 'signer_officer'),
        signatoryFields('head_supply', 'signer_head_supply')
    );
}
