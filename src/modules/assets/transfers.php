<?php
/**
 * src/modules/assets/transfers.php
 *
 * โอนย้ายครุภัณฑ์ระหว่างหน่วยงานและเปลี่ยนผู้รับผิดชอบ (Inter-Department Custody Transfer — Module A1)
 * - จ่ายเลขที่เอกสารราชการ 'atr' (อค.NNN/2569) ตอนสร้างใบขอโอนย้าย
 * - ใช้ตารางอนุมัติกลาง approvals + canApprove('asset.asset.manage') (แยกผู้สร้างกับผู้อนุมัติ)
 * - เมื่ออนุมัติ (approve) จึงอัปเดต assets.department_id, location, responsible_person, custodian_user_id จริง
 * - รองรับสร้างใบโอนย้ายอัตโนมัติใน 1 คลิกจากผลตรวจนับครุภัณฑ์ประจำปีที่พบสถานะ 'moved'
 */
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/approval.php';
require_once __DIR__ . '/../shared/permission.php';

/**
 * สร้างใบขอโอนย้ายครุภัณฑ์ (สถานะเริ่มต้น 'pending')
 */
function createAssetTransfer(array $header, array $assetIds, ?int $userId = null): int
{
    global $pdo;

    if (!$assetIds) {
        throw new InvalidArgumentException('ใบโอนย้ายครุภัณฑ์ต้องมีอย่างน้อย 1 รายการ');
    }

    $transferDate = trim((string)($header['transfer_date'] ?? date('Y-m-d')));
    $dt = DateTime::createFromFormat('Y-m-d', $transferDate);
    if ($transferDate === '' || !$dt || $dt->format('Y-m-d') !== $transferDate) {
        throw new InvalidArgumentException('กรุณาระบุวันที่โอนย้าย (transfer_date) ในรูปแบบ YYYY-MM-DD ให้ถูกต้อง');
    }

    $toDepartmentId = (int)($header['to_department_id'] ?? 0);
    if ($toDepartmentId <= 0) {
        throw new InvalidArgumentException('กรุณาเลือกหน่วยงานปลายทางที่รับโอน (to_department_id)');
    }
    $deptChk = $pdo->prepare("SELECT name FROM `departments` WHERE id = ?");
    $deptChk->execute([$toDepartmentId]);
    $toDeptName = $deptChk->fetchColumn();
    if ($toDeptName === false) {
        throw new InvalidArgumentException("ไม่พบหน่วยงานปลายทางรหัส {$toDepartmentId}");
    }

    $toCustodianUserId = !empty($header['to_custodian_user_id']) ? (int)$header['to_custodian_user_id'] : null;
    $toResponsiblePerson = trim((string)($header['to_responsible_person'] ?? ''));
    if ($toCustodianUserId !== null) {
        $uStmt = $pdo->prepare("SELECT fullname FROM `users` WHERE id = ?");
        $uStmt->execute([$toCustodianUserId]);
        $uName = $uStmt->fetchColumn();
        if ($uName === false) {
            throw new InvalidArgumentException("ไม่พบผู้รับมอบครุภัณฑ์รหัส {$toCustodianUserId}");
        }
        if ($toResponsiblePerson === '') {
            $toResponsiblePerson = (string)$uName;
        }
    }
    if ($toResponsiblePerson === '' || mb_strlen($toResponsiblePerson) > 255) {
        throw new InvalidArgumentException('กรุณาระบุชื่อผู้รับผิดชอบครุภัณฑ์ปลายทาง (ความยาวไม่เกิน 255 ตัวอักษร)');
    }

    $toLocation = isset($header['to_location']) && trim((string)$header['to_location']) !== ''
        ? mb_substr(trim((string)$header['to_location']), 0, 255)
        : null;

    $reason = trim((string)($header['reason'] ?? ''));
    if ($reason === '' || mb_strlen($reason) > 500) {
        throw new InvalidArgumentException('กรุณาระบุเหตุผลการโอนย้าย (ความยาวไม่เกิน 500 ตัวอักษร)');
    }

    $fromDepartmentId = !empty($header['from_department_id']) ? (int)$header['from_department_id'] : null;
    $sourceCountId    = !empty($header['source_count_id']) ? (int)$header['source_count_id'] : null;

    $fiscalYearId = !empty($header['fiscal_year_id'])
        ? (int)$header['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException('ไม่พบปีงบประมาณปัจจุบัน กรุณากำหนดปีงบประมาณก่อนสร้างใบโอนย้าย');
    }

    $uniqueAssetIds = array_values(array_unique(array_filter(array_map('intval', $assetIds), fn($v) => $v > 0)));
    if (!$uniqueAssetIds) {
        throw new InvalidArgumentException('ใบโอนย้ายครุภัณฑ์ต้องมีอย่างน้อย 1 รายการ');
    }

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare(
            "SELECT id, asset_code, department_id, location, responsible_person, status, loan_status, deleted_at
             FROM `assets` WHERE id = ? FOR UPDATE"
        );
        $pendingChk = $pdo->prepare(
            "SELECT COUNT(*) FROM `asset_transfer_items` ati
             JOIN `asset_transfers` atrn ON atrn.id = ati.transfer_id
             WHERE ati.asset_id = ? AND atrn.status = 'pending'"
        );

        $snapshots = [];
        foreach ($uniqueAssetIds as $aid) {
            $lockStmt->execute([$aid]);
            $row = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false || $row['deleted_at'] !== null) {
                throw new InvalidArgumentException("ไม่พบครุภัณฑ์รหัส {$aid} (หรือถูกลบไปแล้ว)");
            }
            if ($row['status'] === 'จำหน่าย') {
                throw new InvalidArgumentException("ครุภัณฑ์รหัส {$aid} จำหน่ายไปแล้ว โอนย้ายไม่ได้");
            }
            if (($row['loan_status'] ?? 'none') !== 'none') {
                throw new InvalidArgumentException("ครุภัณฑ์รหัส {$aid} อยู่ระหว่างถูกยืมใช้งาน กรุณารับคืนก่อนโอนย้ายหน่วยงานถาวร");
            }
            $pendingChk->execute([$aid]);
            if ((int)$pendingChk->fetchColumn() > 0) {
                throw new InvalidArgumentException("ครุภัณฑ์รหัส {$aid} มีใบโอนย้ายที่รออนุมัติค้างอยู่แล้ว");
            }
            $snapshots[$aid] = $row;
            if ($fromDepartmentId === null && !empty($row['department_id'])) {
                $fromDepartmentId = (int)$row['department_id'];
            }
        }

        $docNo = nextDocNo('atr', $fiscalYearId);

        $insHeader = $pdo->prepare(
            "INSERT INTO `asset_transfers`
                (doc_no, fiscal_year_id, transfer_date, from_department_id, to_department_id,
                 to_location, to_custodian_user_id, to_responsible_person, source_count_id,
                 reason, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        $insHeader->execute([
            $docNo, $fiscalYearId, $transferDate, $fromDepartmentId, $toDepartmentId,
            $toLocation, $toCustodianUserId, $toResponsiblePerson, $sourceCountId,
            $reason, $userId,
        ]);
        $transferId = (int)$pdo->lastInsertId();

        $insItem = $pdo->prepare(
            "INSERT INTO `asset_transfer_items`
                (transfer_id, asset_id, from_department_id, from_location, from_responsible_person, note)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $itemNotes = $header['item_notes'] ?? [];
        foreach ($snapshots as $aid => $snap) {
            $iNote = isset($itemNotes[$aid]) && trim((string)$itemNotes[$aid]) !== ''
                ? mb_substr(trim((string)$itemNotes[$aid]), 0, 255)
                : null;
            $insItem->execute([
                $transferId,
                $aid,
                $snap['department_id'] !== null ? (int)$snap['department_id'] : null,
                $snap['location'],
                $snap['responsible_person'],
                $iNote,
            ]);
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            logAudit('create_asset_transfer', 'asset_transfer', $transferId, "สร้างใบโอนย้ายครุภัณฑ์ เลขที่ {$docNo} ไปยัง {$toDeptName} (" . count($snapshots) . " รายการ)");
        }

        return $transferId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * สร้างใบโอนย้ายครุภัณฑ์อัตโนมัติจากรายการตรวจนับประจำปีที่ตรวจพบสถานะ 'moved'
 */
function createTransferFromCountVariances(
    int $countId,
    int $toDepartmentId,
    string $toResponsiblePerson,
    ?string $toLocation = null,
    ?int $userId = null
): int {
    global $pdo;

    $cStmt = $pdo->prepare("SELECT id, doc_no, count_date FROM `asset_counts` WHERE id = ?");
    $cStmt->execute([$countId]);
    $countRow = $cStmt->fetch(PDO::FETCH_ASSOC);
    if ($countRow === false) {
        throw new InvalidArgumentException("ไม่พบรอบตรวจนับครุภัณฑ์รหัส {$countId}");
    }

    $iStmt = $pdo->prepare(
        "SELECT asset_id, actual_location, note FROM `asset_count_items`
         WHERE count_id = ? AND found_status = 'moved'"
    );
    $iStmt->execute([$countId]);
    $movedItems = $iStmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$movedItems) {
        throw new InvalidArgumentException('ไม่พบรายการครุภัณฑ์ที่ย้ายที่ตั้ง (moved) ในรอบตรวจนับนี้');
    }

    $assetIds  = [];
    $itemNotes = [];
    $firstLoc  = $toLocation;
    foreach ($movedItems as $mi) {
        $aid        = (int)$mi['asset_id'];
        $assetIds[] = $aid;
        if ($firstLoc === null && !empty($mi['actual_location'])) {
            $firstLoc = $mi['actual_location'];
        }
        $noteParts = [];
        if (!empty($mi['actual_location'])) {
            $noteParts[] = 'ตรวจพบที่: ' . $mi['actual_location'];
        }
        if (!empty($mi['note'])) {
            $noteParts[] = $mi['note'];
        }
        if ($noteParts) {
            $itemNotes[$aid] = implode(' | ', $noteParts);
        }
    }

    $refLabel = !empty($countRow['doc_no']) ? $countRow['doc_no'] : "#{$countId}";
    return createAssetTransfer(
        [
            'transfer_date'         => date('Y-m-d'),
            'to_department_id'      => $toDepartmentId,
            'to_location'           => $firstLoc,
            'to_responsible_person' => $toResponsiblePerson,
            'source_count_id'       => $countId,
            'reason'                => "ปรับปรุงหน่วยงาน/ที่ตั้งตามผลตรวจนับครุภัณฑ์ รอบ {$refLabel}",
            'item_notes'            => $itemNotes,
        ],
        $assetIds,
        $userId
    );
}

/**
 * อนุมัติหรือไม่อนุมัติใบโอนย้ายครุภัณฑ์ — แยกผู้สร้างกับผู้อนุมัติผ่าน canApprove()
 * เมื่อ approve จะอัปเดตหน่วยงาน ที่ตั้ง และผู้รับผิดชอบของครุภัณฑ์ทุกชิ้นในใบโอนย้ายทันที
 */
function decideAssetTransfer(int $transferId, string $decision, ?string $comment = null, ?int $userId = null): void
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
        $lockStmt = $pdo->prepare("SELECT * FROM `asset_transfers` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$transferId]);
        $trn = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if ($trn === false) {
            throw new InvalidArgumentException("ไม่พบใบโอนย้ายครุภัณฑ์รหัส {$transferId}");
        }
        if ($trn['status'] !== 'pending') {
            throw new RuntimeException("ใบโอนย้ายครุภัณฑ์นี้มีสถานะ '{$trn['status']}' อยู่แล้ว ตัดสินใจซ้ำไม่ได้");
        }

        $creatorId = $trn['created_by'] !== null ? (int)$trn['created_by'] : null;
        $allowed = canApprove('asset.disposal.approve', $creatorId, $userId)
            || canApprove('asset.asset.manage', $creatorId, $userId);
        if (!$allowed) {
            throw new RuntimeException(
                'ไม่สามารถอนุมัติใบโอนย้ายครุภัณฑ์นี้ได้ — คุณไม่มีสิทธิ์อนุมัติ หรือเป็นผู้สร้างใบโอนย้ายฉบับนี้เอง'
            );
        }

        $actorId = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
        $newStatus = ($decision === 'approve') ? 'approved' : 'rejected';

        $upd = $pdo->prepare(
            "UPDATE `asset_transfers`
             SET status = ?, decided_by = ?, decided_at = NOW()
             WHERE id = ? AND status = 'pending'"
        );
        $upd->execute([$newStatus, $actorId, $transferId]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException('ใบโอนย้ายครุภัณฑ์นี้ถูกพิจารณาไปแล้วโดยคำขออื่น');
        }

        recordDecision('asset_transfer', $transferId, 1, $decision, $comment, null, $actorId);

        if ($decision === 'approve') {
            $itemStmt = $pdo->prepare("SELECT asset_id FROM `asset_transfer_items` WHERE transfer_id = ?");
            $itemStmt->execute([$transferId]);
            $assetIds = $itemStmt->fetchAll(PDO::FETCH_COLUMN);

            $updAsset = $pdo->prepare(
                "UPDATE `assets`
                 SET department_id = ?,
                     location = COALESCE(?, location),
                     responsible_person = ?,
                     custodian_user_id = ?
                 WHERE id = ? AND deleted_at IS NULL"
            );
            foreach ($assetIds as $aid) {
                $updAsset->execute([
                    (int)$trn['to_department_id'],
                    $trn['to_location'],
                    $trn['to_responsible_person'],
                    $trn['to_custodian_user_id'] !== null ? (int)$trn['to_custodian_user_id'] : null,
                    (int)$aid,
                ]);
            }
        }

        if ($owns) {
            $pdo->commit();
        }

        if (function_exists('logAudit')) {
            $verb = ($decision === 'approve') ? 'อนุมัติ' : 'ไม่อนุมัติ';
            logAudit('decide_asset_transfer', 'asset_transfer', $transferId, "{$verb}ใบโอนย้ายครุภัณฑ์ เลขที่ {$trn['doc_no']}");
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ดึงใบโอนย้ายครุภัณฑ์ 1 ฉบับ พร้อมรายการครุภัณฑ์และประวัติการอนุมัติ
 */
function assetTransferGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT atrn.*,
                fd.name AS from_department_name,
                td.name AS to_department_name,
                cu.fullname AS creator_name,
                du.fullname AS decider_name
         FROM `asset_transfers` atrn
         LEFT JOIN `departments` fd ON fd.id = atrn.from_department_id
         LEFT JOIN `departments` td ON td.id = atrn.to_department_id
         LEFT JOIN `users` cu ON cu.id = atrn.created_by
         LEFT JOIN `users` du ON du.id = atrn.decided_by
         WHERE atrn.id = ?"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }

    $iStmt = $pdo->prepare(
        "SELECT ati.*, a.asset_code, a.name AS asset_name, a.serial_number, fd.name AS from_department_name
         FROM `asset_transfer_items` ati
         JOIN `assets` a ON a.id = ati.asset_id
         LEFT JOIN `departments` fd ON fd.id = ati.from_department_id
         WHERE ati.transfer_id = ?
         ORDER BY a.asset_code ASC, a.id ASC"
    );
    $iStmt->execute([$id]);
    $row['items']     = $iStmt->fetchAll(PDO::FETCH_ASSOC);
    $row['approvals'] = approvalTrail('asset_transfer', $id);

    return $row;
}

/**
 * รายการใบโอนย้ายครุภัณฑ์ทั้งหมด พร้อมตัวกรอง status, department_id
 */
function assetTransferList(array $filters = []): array
{
    global $pdo;

    $where  = ['1=1'];
    $params = [];

    if (!empty($filters['status'])) {
        $where[]  = 'atrn.status = ?';
        $params[] = (string)$filters['status'];
    }
    if (!empty($filters['department_id'])) {
        $deptId   = (int)$filters['department_id'];
        $where[]  = '(atrn.from_department_id = ? OR atrn.to_department_id = ?)';
        $params[] = $deptId;
        $params[] = $deptId;
    }

    $stmt = $pdo->prepare(
        "SELECT atrn.*,
                fd.name AS from_department_name,
                td.name AS to_department_name,
                cu.fullname AS creator_name,
                du.fullname AS decider_name,
                COALESCE(agg.item_count, 0) AS item_count
         FROM `asset_transfers` atrn
         LEFT JOIN `departments` fd ON fd.id = atrn.from_department_id
         LEFT JOIN `departments` td ON td.id = atrn.to_department_id
         LEFT JOIN `users` cu ON cu.id = atrn.created_by
         LEFT JOIN `users` du ON du.id = atrn.decided_by
         LEFT JOIN (
             SELECT transfer_id, COUNT(*) AS item_count
             FROM `asset_transfer_items`
             GROUP BY transfer_id
         ) agg ON agg.transfer_id = atrn.id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY atrn.created_at DESC, atrn.id DESC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ประวัติการโอนย้ายทั้งหมดของครุภัณฑ์ 1 ชิ้น (ใช้แสดงในสมุดพกครุภัณฑ์ 360 องศา)
 */
function assetTransferHistoryForAsset(int $assetId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT atrn.id, atrn.doc_no, atrn.transfer_date, atrn.status, atrn.reason,
                atrn.to_location, atrn.to_responsible_person, atrn.decided_at,
                ati.from_location, ati.from_responsible_person, ati.note AS item_note,
                fd.name AS from_department_name,
                td.name AS to_department_name,
                cu.fullname AS creator_name,
                du.fullname AS decider_name
         FROM `asset_transfer_items` ati
         JOIN `asset_transfers` atrn ON atrn.id = ati.transfer_id
         LEFT JOIN `departments` fd ON fd.id = ati.from_department_id
         LEFT JOIN `departments` td ON td.id = atrn.to_department_id
         LEFT JOIN `users` cu ON cu.id = atrn.created_by
         LEFT JOIN `users` du ON du.id = atrn.decided_by
         WHERE ati.asset_id = ?
         ORDER BY atrn.transfer_date DESC, atrn.id DESC"
    );
    $stmt->execute([$assetId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
