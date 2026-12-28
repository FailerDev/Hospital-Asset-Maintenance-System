<?php
/**
 * src/modules/procurement/committees.php
 *
 * คำสั่งแต่งตั้งคณะกรรมการจัดซื้อจัดจ้าง (committees / committee_members) — D02
 *
 * *** ข้อสำคัญของไฟล์นี้ ***
 * สมาชิกกำหนดตอนสร้างคำสั่งเท่านั้น ไม่มีฟังก์ชันเพิ่ม/ถอดสมาชิกภายหลัง — คำสั่งราชการที่ออกแล้ว
 * แก้ไขตัวเองไม่ได้ ต้องยุบคณะกรรมการเดิม (committeeDissolve()) แล้วออกคำสั่งแต่งตั้งชุดใหม่แทน
 */
require_once __DIR__ . '/../shared/fiscal_year.php';
require_once __DIR__ . '/../shared/doc_number.php';
require_once __DIR__ . '/../shared/signatories.php';

/**
 * สร้างคำสั่งแต่งตั้งคณะกรรมการ พร้อมสมาชิกทั้งหมดในธุรกรรมเดียว — ต้องมีสมาชิกอย่างน้อย 1 คน
 * และ user_id ทุกคนต้องไม่ซ้ำกัน
 */
function committeeCreate(array $header, array $members, ?int $userId = null): int
{
    global $pdo;

    // =================================================================
    // 1. ตรวจก่อนแตะฐานข้อมูล — ทุกอย่างต้องผ่านก่อนเรียก nextDocNo() เลย
    // =================================================================
    if (!$members) {
        throw new InvalidArgumentException('คำสั่งแต่งตั้งต้องมีสมาชิกอย่างน้อยหนึ่งคน');
    }

    $committeeType = trim((string)($header['committee_type'] ?? ''));
    if ($committeeType === '') {
        throw new InvalidArgumentException('กรุณาระบุประเภทคณะกรรมการ (committee_type)');
    }

    $purpose = trim((string)($header['purpose'] ?? ''));
    if ($purpose === '') {
        throw new InvalidArgumentException('กรุณาระบุวัตถุประสงค์การแต่งตั้ง (purpose)');
    }

    $appointedDate = trim((string)($header['appointed_date'] ?? ''));
    if ($appointedDate === '' || strtotime($appointedDate) === false) {
        throw new InvalidArgumentException('กรุณาระบุวันที่แต่งตั้ง (appointed_date) ให้ถูกต้อง');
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

    // ตรวจสมาชิกทุกคนให้ผ่านหมดก่อน — user_id ต้องมีอยู่จริงและไม่ซ้ำกันเอง
    $seenUserIds = [];
    $validatedMembers = [];
    foreach ($members as $idx => $member) {
        $lineNo = $idx + 1;
        $memberUserId = (int)($member['user_id'] ?? 0);
        $role = trim((string)($member['role_in_committee'] ?? ''));

        if ($role === '') {
            throw new InvalidArgumentException("สมาชิกลำดับที่ {$lineNo}: กรุณาระบุตำแหน่งในคณะกรรมการ (role_in_committee)");
        }
        if (in_array($memberUserId, $seenUserIds, true)) {
            throw new InvalidArgumentException("สมาชิกลำดับที่ {$lineNo}: ผู้ใช้รหัส {$memberUserId} ถูกเพิ่มซ้ำในคำสั่งเดียวกัน");
        }
        $seenUserIds[] = $memberUserId;

        $userChk = $pdo->prepare("SELECT COUNT(*) FROM `users` WHERE id = ?");
        $userChk->execute([$memberUserId]);
        if ((int)$userChk->fetchColumn() === 0) {
            throw new InvalidArgumentException("สมาชิกลำดับที่ {$lineNo}: ไม่พบผู้ใช้รหัส {$memberUserId}");
        }

        $validatedMembers[] = ['user_id' => $memberUserId, 'role_in_committee' => $role];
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
        $docNo = nextDocNo('cmd', $fiscalYearId);

        $insHeader = $pdo->prepare(
            "INSERT INTO `committees` (doc_no, fiscal_year_id, committee_type, purpose, appointed_date, status, created_by)
             VALUES (?, ?, ?, ?, ?, 'active', ?)"
        );
        $insHeader->execute([$docNo, $fiscalYearId, $committeeType, $purpose, $appointedDate, $userId]);
        $committeeId = (int)$pdo->lastInsertId();

        $insMember = $pdo->prepare(
            "INSERT INTO `committee_members` (committee_id, user_id, role_in_committee) VALUES (?, ?, ?)"
        );
        foreach ($validatedMembers as $m) {
            $insMember->execute([$committeeId, $m['user_id'], $m['role_in_committee']]);
        }

        if ($owns) {
            $pdo->commit();
        }

        return $committeeId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * คณะกรรมการหนึ่งชุดพร้อมรายชื่อสมาชิก (join ชื่อ/ตำแหน่งจาก users) หรือ null ถ้าไม่พบ
 */
function committeeGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT * FROM `committees` WHERE id = ?");
    $stmt->execute([$id]);
    $committee = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($committee === false) {
        return null;
    }

    $memberStmt = $pdo->prepare(
        "SELECT cm.*, u.fullname, u.position
         FROM `committee_members` cm
         JOIN `users` u ON u.id = cm.user_id
         WHERE cm.committee_id = ?
         ORDER BY cm.id"
    );
    $memberStmt->execute([$id]);
    $committee['members'] = $memberStmt->fetchAll(PDO::FETCH_ASSOC);

    return $committee;
}

/**
 * รายการคณะกรรมการทั้งหมด — filter: status('active'|'dissolved')
 */
function committeeList(array $filter = []): array
{
    global $pdo;

    $where = ['1=1'];
    $vals  = [];

    if (!empty($filter['status'])) {
        $where[] = 'status = ?';
        $vals[]  = (string)$filter['status'];
    }

    $sql = "SELECT * FROM `committees` WHERE " . implode(' AND ', $where) . " ORDER BY appointed_date DESC, id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ยุบคณะกรรมการ (status = dissolved) — ไม่ลบแถวจริงเพราะเป็นหลักฐานคำสั่งที่ออกไปแล้ว
 * คืน false ถ้าไม่พบ หรือยุบไปแล้ว
 */
function committeeDissolve(int $id, ?int $userId = null): bool
{
    global $pdo;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $lockStmt = $pdo->prepare("SELECT status FROM `committees` WHERE id = ? FOR UPDATE");
        $lockStmt->execute([$id]);
        $status = $lockStmt->fetchColumn();
        if ($status === false || (string)$status === 'dissolved') {
            if ($owns) {
                $pdo->commit();
            }
            return false;
        }

        $stmt = $pdo->prepare("UPDATE `committees` SET status = 'dissolved' WHERE id = ? AND status = 'active'");
        $stmt->execute([$id]);
        $changed = $stmt->rowCount() > 0;

        if ($owns) {
            $pdo->commit();
        }
        return $changed;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ข้อมูลสำหรับพิมพ์ "คำสั่งแต่งตั้งคณะกรรมการ" (doc_templates.code = 'committee_order') — F02
 */
function committeeDocumentData(int $sourceId): array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT * FROM `committees` WHERE id = ?");
    $stmt->execute([$sourceId]);
    $committee = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($committee === false) {
        throw new InvalidArgumentException("ไม่พบคณะกรรมการรหัส {$sourceId}");
    }

    $memberStmt = $pdo->prepare(
        "SELECT cm.role_in_committee, u.fullname
         FROM `committee_members` cm
         JOIN `users` u ON u.id = cm.user_id
         WHERE cm.committee_id = ? ORDER BY cm.id ASC"
    );
    $memberStmt->execute([$sourceId]);
    $members = [];
    $rowNo = 0;
    foreach ($memberStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rowNo++;
        $members[] = [
            'row_no'            => (string)$rowNo,
            'fullname'          => (string)$row['fullname'],
            'role_in_committee' => (string)$row['role_in_committee'],
        ];
    }

    return array_merge(
        [
            'hospital_name'  => function_exists('getSetting') ? getSetting('hospital_name', defaultHospitalName()) : ($GLOBALS['hospitalName'] ?? defaultHospitalName()),
            'doc_no'         => (string)$committee['doc_no'],
            'committee_type' => (string)$committee['committee_type'],
            'purpose'        => (string)$committee['purpose'],
            'appointed_date' => thaiDate($committee['appointed_date'], false),
            'members'        => $members,
        ],
        signatoryFields('director', 'signer_director')
    );
}
