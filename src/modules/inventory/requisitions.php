<?php
// src/modules/inventory/requisitions.php — ส่วนสร้างใบเบิก (requisitions / requisition_items)
//
// นี่คือครึ่งแรกของวงจรใบเบิกวัสดุ: สร้างใบเบิกและอ่านกลับ ครึ่งหลัง (อนุมัติ/ไม่อนุมัติ
// ผ่าน approvals + recordDecision(), และจ่ายจริงผ่าน issueFefo() ที่เขียนแถว
// requisition_issues) เป็นงานของแผนถัดไป (ดู .superpowers/sdd/B03-task2-brief.md) — ไฟล์นี้
// จึงยังไม่มีฟังก์ชันเปลี่ยน status ใด ๆ นอกจากตอนสร้าง (pending เท่านั้น)
//
// *** ทำไม createRequisition() ไม่เช็คว่ามีของพอ (ข้อสำคัญที่สุดของไฟล์นี้) ***
// ใบเบิกคือ "คำขอ" ไม่ใช่ "การจอง" — วัสดุที่ตอนนี้ qty_on_hand = 0 อาจมีของเข้าคลังเพิ่ม
// ก่อนใบเบิกนี้จะถูกอนุมัติก็ได้ ถ้า createRequisition() ปฏิเสธใบเบิกที่ของไม่พอ ณ ตอนสร้าง
// จะเป็นการบังคับกฎธุรกิจที่ผิด (สร้างใบเบิกล่วงหน้าไม่ได้เลยถ้าของหมดชั่วคราว) การตรวจว่า
// มีของพอหรือไม่เกิดขึ้นตอนจ่ายจริงเท่านั้น (issueFefo() ใน Task 2) — ดู tools/verify_requisitions.php
// ข้อ 5 ที่พิสูจน์ข้อนี้โดยตรง ห้ามเพิ่มการเช็คสต๊อกเข้ามาในฟังก์ชันนี้โดยเด็ดขาด
//
// *** ลำดับภายในธุรกรรมของ createRequisition() ห้ามสลับ (เหมือน receiveStock() ใน B02) ***
//   1. ตรวจ input ทั้งหมด (header + ทุกรายการใน items) ให้ผ่านหมดก่อน — ยังไม่แตะฐานข้อมูล
//      เลยแม้แต่บรรทัดเดียวในขั้นนี้ (นอกจาก query อ่านเพื่อตรวจสอบ เช่น materialGet())
//   2. เปิด transaction (หรือเข้าร่วม transaction ของผู้เรียกถ้ามีอยู่แล้ว)
//   3. เรียก nextDocNo('req', $fiscalYearId) — ต้องเป็นคำสั่งแรกในธุรกรรมเท่านั้น ด้วยเหตุผล
//      เดียวกับ receiveStock(): nextDocNo() กินเลขจริงทันทีที่เรียก ถ้าเรียกไปแล้วแต่ขั้นตอน
//      หลังจากนี้ล้มเหลวจน rollback เลขที่จ่ายไปจะหายไปจากลำดับถาวร กลายเป็นช่องว่างในเลขที่
//      เอกสารราชการที่ผู้ตรวจสอบบัญชีจะถามหาในภายหลัง — ข้อ 1 ข้างบนคือสิ่งที่สร้างความมั่นใจ
//      ว่าทุกอย่างจะสำเร็จก่อนเรียกฟังก์ชันนี้เสมอ
//   4. สร้างแถวหัวเอกสาร requisitions ด้วย status = 'pending' แล้วสร้างรายการย่อยทั้งหมด
//   5. commit (ถ้าฟังก์ชันนี้เป็นผู้เปิด transaction เอง) แล้วคืน id ของ requisitions

require_once __DIR__ . '/materials.php';
require_once __DIR__ . '/lots.php';
require_once __DIR__ . '/warehouses.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/approval.php';
require_once __DIR__ . '/../shared/permission.php';

function _reqIsValidYmd(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

function _reqIsStrictDecimal($value): bool
{
    if ($value === null) {
        return false;
    }
    $s = trim((string)$value);
    return $s !== '' && (bool)preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $s);
}

/** ตรวจว่า $requisition อยู่ในขอบเขต (scopeFilter) ของสิทธิ์ $permCode สำหรับ $userId หรือไม่ */
function _reqMatchesScope(string $permCode, array $requisition, ?int $userId = null): bool
{
    [$sql, $params] = scopeFilter($permCode, 'department_id', 'created_by', $userId);
    if ($sql === '1=1') {
        return true;
    }
    if ($sql === 'department_id = ?') {
        $reqDeptId = $requisition['department_id'] ?? null;
        return $reqDeptId !== null && (int)$reqDeptId === (int)$params[0];
    }
    if ($sql === 'created_by = ?') {
        $creatorId = $requisition['created_by'] ?? null;
        return $creatorId !== null && (int)$creatorId === (int)$params[0];
    }
    return false;
}

/** ผู้ใช้คนนี้มีสิทธิ์ตัดสินใจ (อนุมัติ/ไม่อนุมัติ) ใบเบิกฉบับนี้หรือไม่ (รวมกฎห้ามอนุมัติตนเอง + ขอบเขตหน่วยงาน) */
function canDecideRequisition(array $requisition, ?int $userId = null): bool
{
    if (!canApprove('inventory.requisition.approve', $requisition['created_by'] ?? null, $userId)) {
        return false;
    }
    return _reqMatchesScope('inventory.requisition.approve', $requisition, $userId);
}

/** ผู้ใช้คนนี้มีสิทธิ์จ่ายของตามใบเบิกฉบับนี้หรือไม่ (รวมขอบเขตของสิทธิ์ inventory.requisition.issue และสิทธิ์ประจำคลัง) */
function canIssueRequisition(array $requisition, ?int $userId = null): bool
{
    $whId = isset($requisition['warehouse_id']) && (int)$requisition['warehouse_id'] > 0
        ? (int)$requisition['warehouse_id'] : 1;
    if (!canOnWarehouse('inventory.requisition.issue', $whId, $userId)) {
        return false;
    }
    return _reqMatchesScope('inventory.requisition.issue', $requisition, $userId);
}

/**
 * สร้างใบเบิกวัสดุใหม่ คืน id ของ requisitions ที่สร้าง
 *
 * @param array{
 *   requested_date: string,
 *   department_id?: ?int,
 *   purpose?: ?string,
 *   fiscal_year_id?: ?int
 * } $header
 * @param list<array{material_id: int, qty: float|string}> $items
 *
 * โยน InvalidArgumentException เมื่อ input ไม่ถูกต้อง (ยังไม่แตะฐานข้อมูลเลยตอนโยน ยกเว้น
 * query อ่านเพื่อตรวจสอบ) — ดูลำดับเต็มในคอมเมนต์หัวไฟล์ ห้ามสลับลำดับ
 *
 * *** ไม่เช็คว่ามีของพอหรือไม่ ณ ขั้นนี้โดยเจตนา — ดูคอมเมนต์หัวไฟล์ ***
 */
function createRequisition(array $header, array $items, ?int $userId = null): int
{
    global $pdo;

    // =================================================================
    // ข้อ 1: ตรวจก่อนแตะฐานข้อมูล — ทุกอย่างในหัวข้อนี้ต้องผ่านก่อนเรียก nextDocNo() เลย
    // (ดูคอมเมนต์หัวไฟล์ว่าทำไมลำดับนี้สำคัญที่สุด)
    // =================================================================
    if (!$items) {
        throw new InvalidArgumentException('ใบเบิกต้องมีอย่างน้อยหนึ่งรายการ — ใบเบิกที่ไม่มีรายการไม่ควรมีอยู่');
    }

    $requestedDate = trim((string)($header['requested_date'] ?? ''));
    if (!_reqIsValidYmd($requestedDate)) {
        throw new InvalidArgumentException('กรุณาระบุวันที่ขอเบิก (requested_date) ให้ถูกต้อง (รูปแบบ YYYY-MM-DD)');
    }

    $fiscalYearId = (isset($header['fiscal_year_id']) && $header['fiscal_year_id'] !== null && $header['fiscal_year_id'] !== '')
        ? (int)$header['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException(
            'ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อนสร้างใบเบิก'
        );
    }
    $fyChk = $pdo->prepare("SELECT COUNT(*) FROM `fiscal_years` WHERE id = ?");
    $fyChk->execute([$fiscalYearId]);
    if ((int)$fyChk->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    // department_id ตรวจก่อนเปิด transaction ด้วยเหตุผลเดียวกับ funding_source_id ใน
    // receiveStock() — ถ้าปล่อยให้ FK ของ requisitions เป็นคนปฏิเสธแทน จะเกิด "หลัง"
    // nextDocNo() ถูกเรียกไปแล้ว ทำให้เลขที่เอกสารหายไปฟรี ๆ จากความผิดพลาดที่ตรวจล่วงหน้าได้อยู่แล้ว
    $departmentId = null;
    if (isset($header['department_id']) && $header['department_id'] !== null && $header['department_id'] !== '') {
        $departmentId = (int)$header['department_id'];
        $deptChk = $pdo->prepare("SELECT COUNT(*) FROM `departments` WHERE id = ?");
        $deptChk->execute([$departmentId]);
        if ((int)$deptChk->fetchColumn() === 0) {
            throw new InvalidArgumentException("ไม่พบหน่วยงานรหัส {$departmentId}");
        }
    }

    $warehouseId = (isset($header['warehouse_id']) && $header['warehouse_id'] !== null && $header['warehouse_id'] !== '')
        ? (int)$header['warehouse_id'] : 1;
    if ($warehouseId <= 0 || warehouseGet($warehouseId) === null) {
        throw new InvalidArgumentException("ไม่พบคลังวัสดุปลายทางรหัส {$warehouseId}");
    }

    $repairId = null;
    if (isset($header['repair_id']) && $header['repair_id'] !== null && $header['repair_id'] !== '') {
        $repairId = (int)$header['repair_id'];
        $repChk = $pdo->prepare("SELECT COUNT(*) FROM `repairs` WHERE id = ?");
        $repChk->execute([$repairId]);
        if ((int)$repChk->fetchColumn() === 0) {
            throw new InvalidArgumentException("ไม่พบใบแจ้งซ่อมรหัส {$repairId}");
        }
    }

    $purpose = (isset($header['purpose']) && trim((string)$header['purpose']) !== '') ? trim((string)$header['purpose']) : null;
    if ($purpose !== null && mb_strlen($purpose) > 500) {
        throw new InvalidArgumentException('วัตถุประสงค์ (purpose) ต้องยาวไม่เกิน 500 ตัวอักษร');
    }

    // ตรวจทุกรายการให้ผ่านหมดก่อน — พบข้อผิดพลาดที่รายการใดก็โยนทันที ยังไม่มีรายการใดถูก
    // เขียนลงฐานข้อมูลแม้แต่บรรทัดเดียว (แม้รายการก่อนหน้าจะตรวจผ่านไปแล้วก็ตาม)
    //
    // *** จงใจไม่เช็ค qty_on_hand ของวัสดุที่นี่ — ดูคอมเมนต์หัวไฟล์ ***
    $validated = [];
    foreach ($items as $idx => $item) {
        $lineNo = $idx + 1;

        $materialId = (int)($item['material_id'] ?? 0);
        $material = materialGet($materialId);
        if ($material === null) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: ไม่พบวัสดุรหัส {$materialId}");
        }
        if ((int)$material['is_active'] !== 1 || $material['deleted_at'] !== null) {
            throw new InvalidArgumentException(
                "รายการที่ {$lineNo}: วัสดุ \"{$material['code']}\" ถูกปิดใช้งานอยู่ ขอเบิกไม่ได้"
            );
        }

        $qtyRaw = $item['qty'] ?? null;
        if (!_reqIsStrictDecimal($qtyRaw)) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: qty ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง และไม่เป็นค่าว่าง");
        }
        $qty = bcadd(trim((string)$qtyRaw), '0', 3);
        if (bccomp($qty, '0', 3) <= 0) {
            throw new InvalidArgumentException("รายการที่ {$lineNo}: qty ต้องมากกว่า 0 (ได้รับ {$qty})");
        }

        $validated[] = [
            'material_id' => $materialId,
            'qty'         => $qty,
        ];
    }

    // =================================================================
    // ข้อ 2: ทำทั้งหมดในหนึ่งธุรกรรม — เข้าร่วม transaction ของผู้เรียกถ้ามีอยู่แล้ว เหมือน
    // postLedger()/nextDocNo()/receiveStock() ทุกประการ
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        // ---- ข้อ 3: จ่ายเลขที่เอกสาร — ต้องเป็นคำสั่งแรกในธุรกรรม หลังข้อ 1 ผ่านหมดแล้ว
        // เท่านั้น (ดูคอมเมนต์หัวไฟล์ว่าทำไมลำดับนี้สำคัญที่สุด) ----
        $docNo = nextDocNo('req', $fiscalYearId);

        // ---- ข้อ 4.1: สร้างแถวหัวเอกสาร ด้วย status = 'pending' เสมอ (ค่า default ของคอลัมน์) ----
        $insHeader = $pdo->prepare(
            "INSERT INTO `requisitions` (warehouse_id, doc_no, fiscal_year_id, department_id, repair_id, requested_date, purpose, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $insHeader->execute([$warehouseId, $docNo, $fiscalYearId, $departmentId, $repairId, $requestedDate, $purpose, $userId]);
        $requisitionId = (int)$pdo->lastInsertId();

        // ---- ข้อ 4.2: สร้างรายการย่อยทั้งหมด ----
        $insItem = $pdo->prepare(
            "INSERT INTO `requisition_items` (requisition_id, material_id, qty_requested)
             VALUES (?, ?, ?)"
        );
        foreach ($validated as $item) {
            $insItem->execute([$requisitionId, $item['material_id'], $item['qty']]);
        }

        // ---- ข้อ 5: สำเร็จ ----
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
        logAudit('requisition_create', 'requisitions', $requisitionId, "สร้างใบเบิกวัสดุ {$docNo} (" . count($validated) . " รายการ)");
    }

    // =================================================================
    // ข้อ 6 (B06): แจ้งเตือนแบบ best-effort หลัง commit สำเร็จเท่านั้น — ห้ามอยู่ในธุรกรรมข้างบน
    // และห้ามปล่อยให้ล้มแล้วกระทบใบเบิกที่สร้างสำเร็จไปแล้ว (ดู Global Constraints ของแผน B06)
    // =================================================================
    try {
        require_once __DIR__ . '/../shared/notifications.php';

        $deptName = null;
        if ($departmentId !== null) {
            $deptStmt = $pdo->prepare("SELECT name FROM departments WHERE id = ?");
            $deptStmt->execute([$departmentId]);
            $deptName = $deptStmt->fetchColumn() ?: null;
        }
        $creatorName = null;
        if ($userId !== null) {
            $userStmt = $pdo->prepare("SELECT fullname FROM users WHERE id = ?");
            $userStmt->execute([$userId]);
            $creatorName = $userStmt->fetchColumn() ?: null;
        }

        queueNotification('requisition.pending_approval', [
            'doc_no'          => $docNo,
            'department_name' => $deptName ?? '-',
            'creator_name'    => $creatorName ?? '-',
            'item_count'      => count($validated),
        ], 'requisition', $requisitionId);
    } catch (Throwable $e) {
        error_log('queueNotification(requisition.pending_approval) ล้มเหลว: ' . $e->getMessage());
    }

    return $requisitionId;
}

/**
 * หัวใบเบิกหนึ่งฉบับ พร้อมรายการที่ขอ (join ชื่อ/รหัสวัสดุและหน่วยนับมาด้วย ไม่ใช่แค่ id),
 * ชื่อผู้สร้าง, รายการที่จ่ายจริงถ้ามี (join กับ material_lots เพื่อดูเลขล็อต/วันหมดอายุ),
 * และร่องรอยการอนุมัติ (approvalTrail) — คืน null ถ้าไม่พบ
 *
 * โครงสร้างผลลัพธ์:
 *   [...คอลัมน์ของ requisitions..., 'creator_name' => ?string,
 *    'items' => [ [...requisition_items..., material_code, material_name, unit_name,
 *                  'issues' => [ [...requisition_issues..., lot_no, expiry_date] ] ], ... ],
 *    'approvals' => [...ผลจาก approvalTrail('requisition', $id)...] ]
 */
function requisitionGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT r.*, u.fullname AS creator_name,
                w.code AS warehouse_code, w.name_th AS warehouse_name, w.profile_type AS warehouse_profile,
                d.name AS department_name
         FROM `requisitions` r
         LEFT JOIN `users` u ON u.id = r.created_by
         LEFT JOIN `warehouses` w ON w.id = r.warehouse_id
         LEFT JOIN `departments` d ON d.id = r.department_id
         WHERE r.id = ?"
    );
    $stmt->execute([$id]);
    $header = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($header === false) {
        return null;
    }

    $whId = (int)($header['warehouse_id'] ?? 1);
    $itemStmt = $pdo->prepare(
        "SELECT ri.*, m.code AS material_code, m.name AS material_name, un.name_th AS unit_name,
                COALESCE(wm.qty_on_hand, '0.000') AS wh_qty_on_hand,
                COALESCE(wm.bin_location, m.location) AS wh_bin_location
         FROM `requisition_items` ri
         JOIN `materials` m ON m.id = ri.material_id
         LEFT JOIN `units` un ON un.id = m.unit_id
         LEFT JOIN `warehouse_materials` wm ON wm.material_id = ri.material_id AND wm.warehouse_id = ?
         WHERE ri.requisition_id = ?
         ORDER BY ri.id ASC"
    );
    $itemStmt->execute([$whId, $id]);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    // รายการที่จ่ายจริงต่อรายการที่ขอ (requisition_issues) — งานนี้ (Task 1) ยังไม่มีโค้ดใด
    // เขียนแถวในตารางนี้เลย (การจ่ายจริงเป็นงานของ Task 2 ด้วย issueFefo()) แต่ requisitionGet()
    // ต้องอ่านและแนบมาด้วยตั้งแต่ตอนนี้ เพื่อให้หน้าจอที่เรียกใช้ไม่ต้องแก้อีกครั้งตอน Task 2 เสร็จ
    $issueStmt = $pdo->prepare(
        "SELECT ri2.*, l.lot_no, l.expiry_date
         FROM `requisition_issues` ri2
         LEFT JOIN `material_lots` l ON l.id = ri2.lot_id
         WHERE ri2.requisition_item_id = ?
         ORDER BY ri2.id ASC"
    );
    foreach ($items as &$item) {
        $issueStmt->execute([$item['id']]);
        $item['issues'] = $issueStmt->fetchAll(PDO::FETCH_ASSOC);
    }
    unset($item);

    $header['items'] = $items;
    $header['approvals'] = approvalTrail('requisition', $id);

    return $header;
}

/**
 * รายการใบเบิก เรียงจากวันที่ขอเบิกล่าสุดไปเก่าสุด
 *
 * *** เรื่องขอบเขตการมองเห็น (scope) — สำคัญที่สุดของฟังก์ชันนี้ ***
 * ฟังก์ชันนี้ "ไม่ตัดสินใจ" เองว่าผู้ใช้คนไหนควรเห็นใบเบิกของใครบ้าง (ดูของตัวเอง /
 * ดูของหน่วยงานตน / ดูทั้งหมด) มันแค่รับเงื่อนไข SQL ที่คำนวณไว้แล้วมาต่อ query ตรง ๆ
 * ผู้เรียก (หน้าเว็บ/โมดูลอื่น) ต้องเป็นผู้เรียก scopeFilter() จากโมดูล permission.php เอง
 * ด้วยรหัสสิทธิ์ที่เหมาะกับหน้าจอนั้น (เช่น inventory.requisition.view.own สำหรับหน้า
 * "ใบเบิกของฉัน" หรือ inventory.requisition.view.department สำหรับหน้า "ใบเบิกหน่วยงาน"
 * หรือ inventory.requisition.view.all สำหรับหน้าแอดมิน) แล้วส่งผลลัพธ์ ([sqlFragment, params])
 * เข้ามาทาง $filter['scope_sql'] / $filter['scope_params']
 *
 * เหตุผลที่ต้องแยกแบบนี้: ถ้าฟังก์ชันนี้ไปเรียก scopeFilter() หรือไปอ่าน $_SESSION เองตรง ๆ
 * มันจะผูกติดกับ "บทบาทเดียว" ทันที ใช้ซ้ำข้ามหน้าจอไม่ได้เลย — หน้า "ใบเบิกของฉัน" กับ
 * "รอฉันอนุมัติ" กับ "ทั้งหมด (แอดมิน)" ล้วนต้องเรียก requisitionList() ตัวเดียวกันนี้
 * แต่ด้วยขอบเขตคนละแบบ ถ้าผูก scope ไว้ในนี้จะทำให้ต้องคัดลอกฟังก์ชันนี้สามชุดแทน
 *
 * ตัวกรองที่รองรับใน $filter:
 *   status          string เท่ากับ ENUM ของ requisitions.status ('pending','approved','rejected','issued')
 *   fiscal_year_id  int    ค่าเริ่มต้นคือปีงบที่ผู้ใช้กำลังดูอยู่ (viewingFiscalYearId())
 *   scope_sql       string เงื่อนไข SQL ที่คำนวณไว้แล้วจาก scopeFilter() (ค่าเริ่มต้น '1=1' = ไม่กรอง
 *                          ขอบเขตเลย — ผู้เรียกที่ต้องการจำกัดขอบเขตต้องส่งค่านี้มาเองเสมอ)
 *   scope_params    array  พารามิเตอร์ของ scope_sql เรียงตามลำดับ ? ในนั้น (ค่าเริ่มต้น [])
 */
function requisitionList(array $filter = []): array
{
    global $pdo;

    $fiscalYearId = (array_key_exists('fiscal_year_id', $filter) && $filter['fiscal_year_id'] !== null && $filter['fiscal_year_id'] !== '')
        ? (int)$filter['fiscal_year_id']
        : viewingFiscalYearId();

    $where = ['r.fiscal_year_id = ?'];
    $vals  = [$fiscalYearId];

    if (!empty($filter['warehouse_id']) && (int)$filter['warehouse_id'] > 0) {
        $where[] = 'r.warehouse_id = ?';
        $vals[]  = (int)$filter['warehouse_id'];
    }

    if (!empty($filter['repair_id']) && (int)$filter['repair_id'] > 0) {
        $where[] = 'r.repair_id = ?';
        $vals[]  = (int)$filter['repair_id'];
    }

    if (!empty($filter['status'])) {
        if (is_array($filter['status'])) {
            $stList = array_values(array_filter(array_map('strval', $filter['status'])));
            if ($stList) {
                $ph = implode(',', array_fill(0, count($stList), '?'));
                $where[] = "r.status IN ({$ph})";
                array_push($vals, ...$stList);
            }
        } elseif ($filter['status'] === 'awaiting_issue') {
            $where[] = "r.status IN ('approved','partially_issued')";
        } else {
            $where[] = 'r.status = ?';
            $vals[]  = (string)$filter['status'];
        }
    }

    // เงื่อนไข scope ที่คำนวณไว้แล้วจากภายนอก (ดูคอมเมนต์ข้างบน) — ต่อเข้า WHERE ตรง ๆ
    // เพราะเป็น SQL fragment ที่ scopeFilter() สร้างมาแล้ว (ใช้ ? เสมอ ไม่มีการต่อ string
    // ของค่าจากผู้ใช้เข้าไปตรง ๆ) ส่วนพารามิเตอร์ผูกแยกตามปกติ
    $scopeSql    = isset($filter['scope_sql']) ? (string)$filter['scope_sql'] : '1=1';
    $scopeParams = isset($filter['scope_params']) && is_array($filter['scope_params']) ? array_values($filter['scope_params']) : [];
    $where[] = $scopeSql;
    array_push($vals, ...$scopeParams);

    $sql = "SELECT r.*, u.fullname AS creator_name,
                   w.code AS warehouse_code, w.name_th AS warehouse_name,
                   d.name AS department_name
            FROM `requisitions` r
            LEFT JOIN `users` u ON u.id = r.created_by
            LEFT JOIN `warehouses` w ON w.id = r.warehouse_id
            LEFT JOIN `departments` d ON d.id = r.department_id
            WHERE " . implode(' AND ', $where)
         . " ORDER BY r.requested_date DESC, r.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * โหลดรายการวัสดุของใบเบิกหลายฉบับในคำสั่ง query เดียว (แก้ปัญหา N+1 ในหน้าคิวรออนุมัติ)
 * คืน array keyed by requisition_id => list of items
 */
function requisitionItemsByIds(array $requisitionIds): array
{
    global $pdo;

    $ids = array_values(array_unique(array_filter(array_map('intval', $requisitionIds), fn($v) => $v > 0)));
    if (!$ids) {
        return [];
    }

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT ri.*, r.warehouse_id, m.code AS material_code, m.name AS material_name, un.name_th AS unit_name,
                COALESCE(wm.qty_on_hand, '0.000') AS wh_qty_on_hand,
                COALESCE(wm.bin_location, m.location) AS wh_bin_location
         FROM `requisition_items` ri
         JOIN `requisitions` r ON r.id = ri.requisition_id
         JOIN `materials` m ON m.id = ri.material_id
         LEFT JOIN `units` un ON un.id = m.unit_id
         LEFT JOIN `warehouse_materials` wm ON wm.material_id = ri.material_id AND wm.warehouse_id = r.warehouse_id
         WHERE ri.requisition_id IN ({$ph})
         ORDER BY ri.requisition_id ASC, ri.id ASC"
    );
    $stmt->execute($ids);

    $grouped = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $grouped[(int)$row['requisition_id']][] = $row;
    }
    return $grouped;
}

// =====================================================================
// B03 Task 2: อนุมัติ/ไม่อนุมัติ (decideRequisition) และจ่ายของจริง (issueRequisition)
// — ดู .superpowers/sdd/B03-task2-brief.md สำหรับข้อกำหนดฉบับเต็ม
// =====================================================================

/**
 * อนุมัติหรือไม่อนุมัติใบเบิกหนึ่งฉบับ — ตัดสินใจได้ครั้งเดียว (สถานะต้องเป็น 'pending' เท่านั้น)
 *
 * *** กฎห้ามอนุมัติเอกสารของตัวเอง — ต้องผ่าน canApprove() เท่านั้น (ข้อสำคัญที่สุดของฟังก์ชันนี้) ***
 * ฟังก์ชันนี้ไม่เขียนเงื่อนไข "$requisition['created_by'] !== $userId" เองที่ใดเลย — เรียก
 * canApprove('inventory.requisition.approve', $requisition['created_by'], $userId) เพียงจุดเดียว
 * ให้ตรวจทั้งสิทธิ์ inventory.requisition.approve และกฎห้ามอนุมัติตนเองพร้อมกัน มิเช่นนั้นจะเกิด
 * ตรรกะแยกหน้าที่ซ้ำสองที่ (permission.php กับที่นี่) ซึ่งเสี่ยงเพี้ยนไม่ตรงกันในอนาคต — ดู
 * .superpowers/sdd/B03-task2-brief.md ข้อ 3 และ Global Constraints
 *
 * @param string  $decision 'approve' หรือ 'reject' เท่านั้น (recordDecision() เป็นผู้ตรวจค่านี้
 *                           และโยน InvalidArgumentException ถ้าไม่ตรง — ไม่ตรวจซ้ำที่นี่)
 * @param ?string $comment  หมายเหตุประกอบการตัดสินใจ (ถ้ามี)
 *
 * โยน InvalidArgumentException เมื่อไม่พบใบเบิก หรือ decision ไม่ถูกต้อง
 * โยน RuntimeException เมื่อสถานะไม่ใช่ 'pending' หรือไม่มีสิทธิ์ตัดสินใจ (รวมถึงเป็นผู้สร้างเอง)
 */
function decideRequisition(
    int $id,
    string $decision,
    ?string $comment,
    ?int $userId = null,
    ?array $approvedQtys = null
): void {
    global $pdo;

    if ($comment !== null && mb_strlen($comment) > 500) {
        throw new InvalidArgumentException('ความเห็นประกอบการพิจารณาต้องยาวไม่เกิน 500 ตัวอักษร');
    }

    // ---- ข้อ 1: โหลดใบเบิกเพื่อตรวจล่วงหน้าก่อนเปิดธุรกรรม ----
    $requisition = requisitionGet($id);
    if ($requisition === null) {
        throw new InvalidArgumentException("ไม่พบใบเบิกรหัส {$id}");
    }

    // ---- ข้อ 2: สถานะต้องเป็น pending เท่านั้นถึงจะตัดสินใจได้ ----
    if ($requisition['status'] !== 'pending') {
        throw new RuntimeException(
            "ใบเบิกนี้มีสถานะ '{$requisition['status']}' อยู่แล้ว ตัดสินใจซ้ำไม่ได้ "
            . "(ตัดสินใจได้เฉพาะใบที่สถานะ 'pending' เท่านั้น)"
        );
    }

    // ---- ข้อ 3: ตรวจสิทธิ์ผ่าน canApprove() + ขอบเขตหน่วยงาน (scopeFilter) ----
    if (!canApprove('inventory.requisition.approve', $requisition['created_by'], $userId)) {
        throw new RuntimeException(
            'ไม่สามารถตัดสินใจใบเบิกนี้ได้ — คุณอาจไม่มีสิทธิ์อนุมัติใบเบิกวัสดุ '
            . '(inventory.requisition.approve) หรือเป็นผู้สร้างใบเบิกฉบับนี้เอง '
            . '(ห้ามอนุมัติหรือไม่อนุมัติเอกสารที่ตนเองสร้าง)'
        );
    }
    if (!_reqMatchesScope('inventory.requisition.approve', $requisition, $userId)) {
        throw new RuntimeException(
            'ไม่สามารถตัดสินใจใบเบิกนี้ได้ — ใบเบิกฉบับนี้อยู่นอกขอบเขตหน่วยงานที่คุณมีสิทธิ์อนุมัติ'
        );
    }

    $normalizedApproved = null;
    if ($decision === 'approve' && $approvedQtys !== null && is_array($approvedQtys)) {
        $normalizedApproved = [];
        $anyPositive = false;
        foreach ($requisition['items'] as $item) {
            $itemId = (int)$item['id'];
            $rawVal = $approvedQtys[$itemId] ?? ($approvedQtys['mat_' . $item['material_id']] ?? $item['qty_requested']);
            if (!_reqIsStrictDecimal($rawVal)) {
                throw new InvalidArgumentException("จำนวนอนุมัติของวัสดุ \"{$item['material_code']}\" ต้องเป็นตัวเลขที่ถูกต้อง");
            }
            $decVal = bcadd(trim((string)$rawVal), '0', 3);
            if (bccomp($decVal, '0', 3) < 0) {
                throw new InvalidArgumentException("จำนวนอนุมัติของวัสดุ \"{$item['material_code']}\" ต้องไม่ติดลบ");
            }
            if (bccomp($decVal, '0', 3) > 0) {
                $anyPositive = true;
            }
            $normalizedApproved[$itemId] = $decVal;
        }
        if (!$anyPositive) {
            throw new InvalidArgumentException('การอนุมัติใบเบิกต้องมีจำนวนที่อนุมัติมากกว่า 0 อย่างน้อย 1 รายการ (หากไม่ให้เบิกเลยกรุณากดไม่อนุมัติ)');
        }
    }

    // ---- ข้อ 4: ทำในธุรกรรมเดียวพร้อมล็อกแถวด้วย FOR UPDATE กันการตัดสินใจซ้อนพร้อมกัน ----
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT id, status, doc_no, created_by, department_id FROM `requisitions` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$id]);
        $locked = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($locked === false) {
            throw new InvalidArgumentException("ไม่พบใบเบิกรหัส {$id}");
        }
        if ($locked['status'] !== 'pending') {
            throw new RuntimeException(
                "ใบเบิกนี้มีสถานะ '{$locked['status']}' อยู่แล้ว ตัดสินใจซ้ำไม่ได้ "
                . "(ตัดสินใจได้เฉพาะใบที่สถานะ 'pending' เท่านั้น)"
            );
        }

        recordDecision('requisition', $id, 1, $decision, $comment, null, $userId);

        $newStatus = ($decision === 'approve') ? 'approved' : 'rejected';
        $upd = $pdo->prepare("UPDATE `requisitions` SET status = ? WHERE id = ? AND status = 'pending'");
        $upd->execute([$newStatus, $id]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException('ไม่สามารถเปลี่ยนสถานะใบเบิกได้ — อาจมีผู้อื่นดำเนินการไปแล้ว');
        }

        if ($decision === 'approve') {
            if ($normalizedApproved !== null) {
                $updOne = $pdo->prepare("UPDATE `requisition_items` SET qty_approved = ? WHERE id = ? AND requisition_id = ?");
                foreach ($normalizedApproved as $itemId => $apvQty) {
                    $updOne->execute([$apvQty, $itemId, $id]);
                }
            } else {
                $updItems = $pdo->prepare(
                    "UPDATE `requisition_items` SET qty_approved = qty_requested WHERE requisition_id = ?"
                );
                $updItems->execute([$id]);
            }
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
        logAudit('requisition_' . $decision, 'requisitions', $id, "พิจารณาใบเบิก {$requisition['doc_no']}: {$decision}");
    }

    // ---- ข้อ (B06): แจ้งเตือนแบบ best-effort หลัง commit สำเร็จเท่านั้น (เหตุผลเดียวกับ
    // createRequisition() ข้างบน) ----
    try {
        require_once __DIR__ . '/../shared/notifications.php';

        queueNotification('requisition.decided', [
            'doc_no'         => $requisition['doc_no'],
            'decision_label' => ($decision === 'approve') ? 'อนุมัติ' : 'ไม่อนุมัติ',
            'comment'        => $comment ?? '-',
        ], 'requisition', $id);
    } catch (Throwable $e) {
        error_log('queueNotification(requisition.decided) ล้มเหลว: ' . $e->getMessage());
    }
}

/**
 * จ่ายวัสดุจริงตามใบเบิกที่อนุมัติแล้ว — จุดที่ issueFefo() (B01) มาบรรจบกับใบเบิก (B03)
 *
 * ตรวจสิทธิ์ด้วย can('inventory.requisition.issue') ธรรมดา (คนละสิทธิ์กับการอนุมัติ) — ระบบนี้
 * ไม่บังคับว่าคนจ่ายต้องต่างจากคนอนุมัติ (ออกแบบไว้ตั้งแต่เฟส 0) จึงไม่เพิ่มกฎ "ห้ามจ่ายเอกสาร
 * ที่ตนอนุมัติเอง" เข้ามาเองที่นี่ — ดู .superpowers/sdd/B03-task2-brief.md ข้อ 2
 *
 * *** ทั้งใบต้อง all-or-nothing เสมอ (ข้อจำกัดที่ตั้งใจของเฟสนี้ ไม่ใช่ลืมทำ) ***
 * ทุกรายการของใบเบิกถูกจ่ายในธุรกรรมเดียวกัน ถ้าวัสดุตัวใดตัวหนึ่งของไม่พอ (issueFefo() โยน
 * RuntimeException) ทั้งใบต้อง rollback หมด รวมถึงรายการก่อนหน้าที่ "จ่ายสำเร็จ" ไปแล้วในลูป
 * เดียวกันด้วย — ไม่ใช่จ่ายบางรายการแล้วปล่อยรายการที่ของไม่พอค้างไว้ (จะทำให้ผู้ใช้สับสนว่าทำไม
 * จ่ายไม่ครบ) การจ่ายบางส่วน (partial issue) เป็นเรื่องของแผนถัดไปที่ออกแบบ UI รองรับกรณีนั้น
 * โดยเฉพาะ ดูการพิสูจน์ข้อนี้ใน tools/verify_requisitions.php ข้อ 16
 *
 * @return array<int, array{
 *   requisition_item_id: int, material_id: int, lot_id: int, qty: string,
 *   unit_cost: string, ledger_id: int
 * }> รายการที่จ่ายไปจริงทั้งหมด (รวมทุกรายการ ทุกล็อต)
 *
 * โยน InvalidArgumentException เมื่อไม่พบใบเบิก
 * โยน RuntimeException เมื่อสถานะไม่ใช่ 'approved', ไม่มีสิทธิ์จ่ายของ, หรือของไม่พอ (จาก issueFefo())
 */
function issueRequisition(int $id, ?int $userId = null, array $issueOptions = []): array
{
    global $pdo;

    // ---- ข้อ 1: โหลดใบเบิก — สถานะต้องเป็น approved หรือ partially_issued เท่านั้น ----
    $requisition = requisitionGet($id);
    if ($requisition === null) {
        throw new InvalidArgumentException("ไม่พบใบเบิกรหัส {$id}");
    }
    if (!in_array($requisition['status'], ['approved', 'partially_issued'], true)) {
        throw new RuntimeException(
            "ใบเบิกนี้มีสถานะ '{$requisition['status']}' จ่ายของได้เฉพาะใบที่สถานะ 'approved' หรือ 'partially_issued' เท่านั้น"
        );
    }

    // ---- ข้อ 2: ตรวจสิทธิ์การจ่ายของและขอบเขต (รวมสิทธิ์ประจำคลัง) ----
    if (!can('inventory.requisition.issue', $userId)) {
        throw new RuntimeException('คุณไม่มีสิทธิ์จ่ายวัสดุตามใบเบิก (inventory.requisition.issue)');
    }
    if (!canIssueRequisition($requisition, $userId)) {
        throw new RuntimeException('ใบเบิกฉบับนี้อยู่นอกขอบเขตหน่วยงานหรือคลังที่คุณมีสิทธิ์จ่ายวัสดุ');
    }

    $txnDate = date('Y-m-d');
    $issueFiscalYearId = (int)$requisition['fiscal_year_id'];
    try {
        $yearBe = fiscalYearFromDate($txnDate);
        $fyStmt = $pdo->prepare("SELECT id FROM `fiscal_years` WHERE year_be = ? LIMIT 1");
        $fyStmt->execute([$yearBe]);
        $foundFyId = $fyStmt->fetchColumn();
        if ($foundFyId !== false) {
            $issueFiscalYearId = (int)$foundFyId;
        }
    } catch (Throwable $e) {
        // fallback ใช้ fiscal_year_id ของใบเบิกเดิม
    }

    $itemOptionsMap = (isset($issueOptions['items']) && is_array($issueOptions['items'])) ? $issueOptions['items'] : null;

    // ---- ข้อ 3-4: ธุรกรรมเดียวครอบทุกรายการพร้อม FOR UPDATE บนหัวใบเบิก กันจ่ายซ้ำพร้อมกัน ----
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT id, warehouse_id, status, doc_no, department_id, fiscal_year_id FROM `requisitions` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$id]);
        $lockedReq = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($lockedReq === false) {
            throw new InvalidArgumentException("ไม่พบใบเบิกรหัส {$id}");
        }
        if (!in_array($lockedReq['status'], ['approved', 'partially_issued'], true)) {
            throw new RuntimeException(
                "ใบเบิกนี้มีสถานะ '{$lockedReq['status']}' จ่ายของได้เฉพาะใบที่สถานะ 'approved' หรือ 'partially_issued' เท่านั้น"
            );
        }

        $whId = (int)($lockedReq['warehouse_id'] ?? 1);
        $insIssue = $pdo->prepare(
            "INSERT INTO `requisition_issues` (requisition_item_id, lot_id, qty, unit_cost, fefo_override_reason) VALUES (?, ?, ?, ?, ?)"
        );
        $updItem = $pdo->prepare("UPDATE `requisition_items` SET qty_issued = ? WHERE id = ?");

        // อ่านรายการย่อยล่าสุดภายใต้ lock
        $liveItemStmt = $pdo->prepare(
            "SELECT ri.*, m.code AS material_code
             FROM `requisition_items` ri
             JOIN `materials` m ON m.id = ri.material_id
             WHERE ri.requisition_id = ?
             ORDER BY ri.id ASC FOR UPDATE"
        );
        $liveItemStmt->execute([$id]);
        $liveItems = $liveItemStmt->fetchAll(PDO::FETCH_ASSOC);

        $allIssued = [];
        $allCompleted = true;

        foreach ($liveItems as $item) {
            $itemId = (int)$item['id'];
            $qtyApproved = $item['qty_approved'];
            if ($qtyApproved === null) {
                throw new RuntimeException("รายการวัสดุ \"{$item['material_code']}\" ไม่มีจำนวนที่อนุมัติ (qty_approved)");
            }
            $apvDec = bcadd((string)$qtyApproved, '0', 3);
            $prevIssuedDec = bcadd((string)$item['qty_issued'], '0', 3);
            $remainingToIssue = bcsub($apvDec, $prevIssuedDec, 3);

            if (bccomp($remainingToIssue, '0', 3) <= 0) {
                continue; // รายการนี้อนุมัติ 0 หรือจ่ายครบแล้วในรอบก่อน
            }

            $qtyThisRound = $remainingToIssue;
            $customLots = null;
            $overrideReason = null;

            if ($itemOptionsMap !== null) {
                if (!array_key_exists($itemId, $itemOptionsMap)) {
                    $allCompleted = false;
                    continue;
                }
                $opt = $itemOptionsMap[$itemId];
                if (isset($opt['qty'])) {
                    if (!_reqIsStrictDecimal($opt['qty'])) {
                        throw new InvalidArgumentException("จำนวนจ่ายของวัสดุ \"{$item['material_code']}\" ไม่ถูกต้อง");
                    }
                    $qtyThisRound = bcadd(trim((string)$opt['qty']), '0', 3);
                }
                if (bccomp($qtyThisRound, '0', 3) <= 0) {
                    $allCompleted = false;
                    continue;
                }
                if (bccomp($qtyThisRound, $remainingToIssue, 3) > 0) {
                    throw new InvalidArgumentException(
                        "จ่ายเกินจำนวนที่ค้างจ่ายของวัสดุ \"{$item['material_code']}\" (ค้างจ่าย {$remainingToIssue} แต่ระบุ {$qtyThisRound})"
                    );
                }
                if (!empty($opt['lots']) && is_array($opt['lots'])) {
                    $customLots = $opt['lots'];
                    $overrideReason = isset($opt['fefo_override_reason']) && trim((string)$opt['fefo_override_reason']) !== ''
                        ? mb_substr(trim((string)$opt['fefo_override_reason']), 0, 255) : null;
                    if ($overrideReason === null) {
                        throw new InvalidArgumentException("กรุณาระบุเหตุผลการเลือกล็อตเอง (FEFO Override) สำหรับวัสดุ \"{$item['material_code']}\"");
                    }
                }
            }

            $entryBase = [
                'warehouse_id'   => $whId,
                'material_id'    => (int)$item['material_id'],
                'qty'            => $qtyThisRound,
                'ref_type'       => 'requisition',
                'ref_id'         => $id,
                'txn_date'       => $txnDate,
                'doc_no'         => $lockedReq['doc_no'],
                'department_id'  => $lockedReq['department_id'],
                'user_id'        => $userId,
                'fiscal_year_id' => $issueFiscalYearId,
            ];

            if ($customLots !== null) {
                $lotSum = '0.000';
                foreach ($customLots as $cl) {
                    $lotSum = bcadd($lotSum, bcadd(trim((string)($cl['qty'] ?? '0')), '0', 3), 3);
                }
                if (bccomp($lotSum, $qtyThisRound, 3) !== 0) {
                    throw new InvalidArgumentException("ผลรวมจำนวนแต่ละล็อต ({$lotSum}) ไม่ตรงกับจำนวนที่จะจ่าย ({$qtyThisRound})");
                }
                $issuedLots = issueSpecificLots($entryBase, $customLots);
            } else {
                $issuedLots = issueFefo($entryBase);
            }

            $sumIssuedRound = '0.000';
            foreach ($issuedLots as $lot) {
                $insIssue->execute([$itemId, $lot['lot_id'], $lot['qty'], $lot['unit_cost'], $overrideReason]);
                $sumIssuedRound = bcadd($sumIssuedRound, $lot['qty'], 3);

                $allIssued[] = [
                    'requisition_item_id' => $itemId,
                    'material_id'         => (int)$item['material_id'],
                    'lot_id'              => $lot['lot_id'],
                    'qty'                 => $lot['qty'],
                    'unit_cost'           => $lot['unit_cost'],
                    'ledger_id'           => $lot['ledger_id'],
                ];
            }

            $newTotalIssued = bcadd($prevIssuedDec, $sumIssuedRound, 3);
            $updItem->execute([$newTotalIssued, $itemId]);

            if (bccomp($newTotalIssued, $apvDec, 3) < 0) {
                $allCompleted = false;
            }
        }

        if ($itemOptionsMap !== null && empty($allIssued)) {
            throw new InvalidArgumentException('กรุณาระบุจำนวนจ่ายมากกว่า 0 อย่างน้อย 1 รายการ');
        }

        $nextReqStatus = $allCompleted ? 'issued' : 'partially_issued';
        $updReq = $pdo->prepare("UPDATE `requisitions` SET status = ? WHERE id = ? AND status IN ('approved','partially_issued')");
        $updReq->execute([$nextReqStatus, $id]);
        if ($updReq->rowCount() !== 1 && $lockedReq['status'] !== $nextReqStatus) {
            throw new RuntimeException('ไม่สามารถเปลี่ยนสถานะใบเบิกได้ — อาจมีผู้อื่นจ่ายไปแล้ว');
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('requisition_issue', 'requisitions', $id, "จ่ายวัสดุตามใบเบิก {$lockedReq['doc_no']} ({$nextReqStatus}, " . count($allIssued) . " รายการล็อต)");
        }

        return $allIssued;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * รายการใบเบิกอะไหล่ที่ผูกกับใบแจ้งซ่อม (repair_id)
 */
function repairRequisitionsList(int $repairId): array
{
    return requisitionList([
        'repair_id' => $repairId,
    ]);
}

/**
 * ต้นทุนอะไหล่ที่ตัดจ่ายจริงสะสมของใบแจ้งซ่อมหนึ่งใบ (คำนวณจาก requisition_issues.qty * unit_cost หักยอดคืนวัสดุ)
 */
function repairActualPartsCost(int $repairId): string
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM((rqi.qty - COALESCE((SELECT SUM(sri.qty) FROM `stock_return_items` sri WHERE sri.requisition_issue_id = rqi.id), 0)) * rqi.unit_cost), 0)
         FROM `requisitions` r
         JOIN `requisition_items` ri ON ri.requisition_id = r.id
         JOIN `requisition_issues` rqi ON rqi.requisition_item_id = ri.id
         WHERE r.repair_id = ?"
    );
    $stmt->execute([$repairId]);
    return bcadd((string)$stmt->fetchColumn(), '0', 2);
}

// =====================================================================
// B03 Task 3: ตรวจสิทธิ์การดูใบเบิกหนึ่งฉบับ — ใช้โดย requisition_view.php
// =====================================================================

/**
 * ผู้ใช้คนนี้ดูใบเบิกฉบับนี้ได้หรือไม่
 *
 * กฎ (ตามลำดับที่ตรวจ):
 *   1. เจ้าของใบเบิก (ผู้สร้าง) ดูได้เสมอ ไม่ว่าจะมีสิทธิ์อื่นใดหรือไม่
 *   2. ผู้มีสิทธิ์ inventory.requisition.approve หรือ inventory.requisition.issue ที่ขอบเขต
 *      (scope) เป็น 'all' ดูได้ทุกฉบับ
 *   3. ผู้มีสิทธิ์เดียวกันนั้นที่ขอบเขตเป็น 'department' ดูได้เฉพาะใบที่ department_id
 *      ตรงกับหน่วยงานของตนเอง (ตามที่บันทึกไว้ในตาราง users ณ เวลาที่ตรวจ)
 *   4. นอกเหนือจากนั้นถูกปฏิเสธ
 *
 * *** เหตุผลที่ใช้ scopeFilter() แทนการเขียนเงื่อนไข all/department/own เอง ***
 * scopeFilter() (permission.php) เป็นจุดเดียวที่รู้วิธีอ่านขอบเขตของสิทธิ์ผู้ใช้และหน่วยงาน
 * ของผู้ใช้จากตาราง users — เรียกซ้ำจุดเดิมกับที่ requisitionList() ใช้สร้าง WHERE ของรายการ
 * ทำให้กฎ "ใครเห็นอะไร" มีนิยามอยู่ที่เดียวในระบบ ไม่ต้อง query department_id ของผู้ใช้ซ้ำเองที่นี่
 * — sql fragment ที่คืนมามีอยู่แค่สามรูปแบบเท่านั้น ('1=1' / '1=0' / '<column> = ?')
 * จึงเทียบด้วย string ตรง ๆ ได้อย่างปลอดภัย ไม่ต้อง parse SQL จริง
 *
 * ใช้สิทธิ์ approve และ issue สองตัว (ไม่ใช้ create) เพราะฟังก์ชันนี้ตอบคำถามว่า "คนอื่นที่ต้อง
 * ดำเนินการกับใบเบิกนี้ (อนุมัติ/จ่ายของ) ดูได้ไหม" ไม่ใช่คำถามว่า "ใครมีสิทธิ์สร้างใบเบิกได้บ้าง"
 */
function canViewRequisition(array $requisition, ?int $userId = null): bool
{
    $userId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0);

    // ---- ข้อ 1: เจ้าของเอกสารดูได้เสมอ ----
    if ($userId > 0 && (int)($requisition['created_by'] ?? 0) === $userId) {
        return true;
    }

    // ---- ข้อ 2-3: ผู้มีสิทธิ์อนุมัติ จ่ายของ รับเข้า/คืนวัสดุ หรือดูคลัง ตามขอบเขต all/department ----
    foreach ([
        'inventory.requisition.approve',
        'inventory.requisition.issue',
        'inventory.receipt.create',
        'inventory.material.view',
    ] as $code) {
        [$sql, $params] = scopeFilter($code, 'department_id', 'created_by', $userId);

        if ($sql === '1=1') {
            return true;   // scope = all
        }
        if ($sql === 'department_id = ?') {
            $reqDeptId = $requisition['department_id'] ?? null;
            if ($reqDeptId !== null && (int)$reqDeptId === (int)$params[0]) {
                return true;
            }
        }
    }

    // ---- ข้อ 4: นอกเหนือจากนั้นปฏิเสธ ----
    return false;
}
