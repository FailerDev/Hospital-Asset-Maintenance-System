<?php
/**
 * src/modules/reports/audit_checklist.php
 *
 * ชุดตรวจสอบตนเองตามหลักเกณฑ์ สตง./ว.804 — G01, เฟส 5 ส่วนที่สอง
 *
 * ข้อตรวจ (audit_checklist) เป็นข้อมูลอ้างอิงกึ่งคงที่ จัดการได้ผ่าน createAuditChecklistItem()/
 * setAuditChecklistItemActive() แต่ในทางปฏิบัติ seed ไว้ครั้งเดียวจากหลักเกณฑ์จริง (ดู
 * tools/seed_audit_checklist.php — Task 3) ผลตรวจ (audit_checklist_results) หนึ่งแถวต่อหนึ่งข้อ
 * ต่อหนึ่งปีงบเท่านั้น — บันทึกซ้ำ = เขียนทับผลเดิม (เก็บผลล่าสุด ไม่เก็บประวัติทุกเวอร์ชัน)
 * single-action ไม่มีขั้นตอนอนุมัติแยก
 */

function auditChecklistList(array $filter = []): array
{
    global $pdo;

    $where = ['1=1'];
    $vals  = [];

    if (!empty($filter['category'])) {
        $where[] = 'category = ?';
        $vals[]  = (string)$filter['category'];
    }
    if (array_key_exists('is_active', $filter) && $filter['is_active'] !== null && $filter['is_active'] !== '') {
        $where[] = 'is_active = ?';
        $vals[]  = (int)$filter['is_active'];
    }

    $sql = "SELECT * FROM `audit_checklist` WHERE " . implode(' AND ', $where) . " ORDER BY sort_order ASC, code ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function createAuditChecklistItem(array $data, ?int $userId = null): int
{
    global $pdo;

    $category = trim((string)($data['category'] ?? ''));
    if ($category === '') {
        throw new InvalidArgumentException('กรุณาระบุหมวดหมู่ (category)');
    }

    $code = trim((string)($data['code'] ?? ''));
    if ($code === '') {
        throw new InvalidArgumentException('กรุณาระบุรหัสข้อตรวจ (code)');
    }

    $questionTh = trim((string)($data['question_th'] ?? ''));
    if ($questionTh === '') {
        throw new InvalidArgumentException('กรุณาระบุคำถาม (question_th)');
    }

    $dupStmt = $pdo->prepare("SELECT id FROM `audit_checklist` WHERE code = ?");
    $dupStmt->execute([$code]);
    if ($dupStmt->fetchColumn() !== false) {
        throw new InvalidArgumentException("รหัสข้อตรวจ \"{$code}\" มีอยู่แล้ว ใช้ซ้ำไม่ได้");
    }

    $sortOrder = $data['sort_order'] ?? null;
    if ($sortOrder === null || $sortOrder === '') {
        $sortStmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM `audit_checklist`");
        $sortStmt->execute();
        $sortOrder = (int)$sortStmt->fetchColumn();
    } else {
        $sortOrder = (int)$sortOrder;
    }

    $ins = $pdo->prepare(
        "INSERT INTO `audit_checklist` (category, code, question_th, sort_order, is_active)
         VALUES (?, ?, ?, ?, 1)"
    );
    $ins->execute([$category, $code, $questionTh, $sortOrder]);

    return (int)$pdo->lastInsertId();
}

function setAuditChecklistItemActive(int $id, bool $active): void
{
    global $pdo;

    $chk = $pdo->prepare("SELECT id FROM `audit_checklist` WHERE id = ?");
    $chk->execute([$id]);
    if ($chk->fetchColumn() === false) {
        throw new InvalidArgumentException("ไม่พบข้อตรวจรหัส {$id}");
    }

    $upd = $pdo->prepare("UPDATE `audit_checklist` SET is_active = ? WHERE id = ?");
    $upd->execute([$active ? 1 : 0, $id]);
}

/**
 * บันทึกผลตรวจของข้อตรวจหนึ่งข้อสำหรับปีงบหนึ่งปี — UPSERT บน UNIQUE(checklist_id, fiscal_year_id)
 * คืน id ของแถวผลตรวจ (ใหม่หรือเดิม) ให้ผู้เรียกใช้แนบไฟล์หลักฐานต่อผ่าน attachFile() ของโมดูล
 * attachments.php (entity_type='audit_checklist_result') — ไฟล์นี้ (G01) ไม่เรียก attachFile() เอง
 */
function recordAuditResult(int $checklistId, int $fiscalYearId, array $data, ?int $userId = null): int
{
    global $pdo;

    $chkStmt = $pdo->prepare("SELECT id FROM `audit_checklist` WHERE id = ?");
    $chkStmt->execute([$checklistId]);
    if ($chkStmt->fetchColumn() === false) {
        throw new InvalidArgumentException("ไม่พบข้อตรวจรหัส {$checklistId}");
    }

    $fyStmt = $pdo->prepare("SELECT id FROM `fiscal_years` WHERE id = ?");
    $fyStmt->execute([$fiscalYearId]);
    if ($fyStmt->fetchColumn() === false) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    $result = (string)($data['result'] ?? '');
    if (!in_array($result, ['ผ่าน', 'ไม่ผ่าน', 'ไม่เกี่ยวข้อง'], true)) {
        throw new InvalidArgumentException(
            "result ไม่ถูกต้อง: \"{$result}\" ต้องเป็นหนึ่งใน ผ่าน, ไม่ผ่าน, ไม่เกี่ยวข้อง"
        );
    }

    $note = (isset($data['note']) && trim((string)$data['note']) !== '') ? trim((string)$data['note']) : null;

    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $existingStmt = $pdo->prepare(
            "SELECT id FROM `audit_checklist_results` WHERE checklist_id = ? AND fiscal_year_id = ? FOR UPDATE"
        );
        $existingStmt->execute([$checklistId, $fiscalYearId]);
        $existingId = $existingStmt->fetchColumn();

        if ($existingId !== false) {
            $upd = $pdo->prepare(
                "UPDATE `audit_checklist_results` SET result = ?, note = ?, checked_by = ?, checked_at = NOW()
                 WHERE id = ?"
            );
            $upd->execute([$result, $note, $userId, $existingId]);
            $resultId = (int)$existingId;
        } else {
            $ins = $pdo->prepare(
                "INSERT INTO `audit_checklist_results` (checklist_id, fiscal_year_id, result, note, checked_by)
                 VALUES (?, ?, ?, ?, ?)"
            );
            $ins->execute([$checklistId, $fiscalYearId, $result, $note, $userId]);
            $resultId = (int)$pdo->lastInsertId();
        }

        if ($owns) {
            $pdo->commit();
        }

        return $resultId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * สรุปผลตรวจของปีงบหนึ่งปี จัดกลุ่มตาม category — ข้อที่ยังไม่มีผลตรวจจะมี result เป็น null
 * (เฉพาะข้อตรวจที่ is_active=1 เท่านั้น)
 *
 * @return array<string, array{items: array, pass_count: int, fail_count: int, na_count: int, unchecked_count: int}>
 */
function auditSummaryForYear(int $fiscalYearId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT ac.*, r.id AS result_id, r.result, r.note, r.checked_by, r.checked_at,
                u.fullname AS checked_by_name
         FROM `audit_checklist` ac
         LEFT JOIN `audit_checklist_results` r ON r.checklist_id = ac.id AND r.fiscal_year_id = ?
         LEFT JOIN `users` u ON u.id = r.checked_by
         WHERE ac.is_active = 1
         ORDER BY ac.sort_order ASC, ac.code ASC"
    );
    $stmt->execute([$fiscalYearId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $summary = [];
    foreach ($rows as $row) {
        $category = $row['category'];
        if (!isset($summary[$category])) {
            $summary[$category] = [
                'items'           => [],
                'pass_count'      => 0,
                'fail_count'      => 0,
                'na_count'        => 0,
                'unchecked_count' => 0,
            ];
        }

        $summary[$category]['items'][] = $row;

        if ($row['result'] === 'ผ่าน') {
            $summary[$category]['pass_count']++;
        } elseif ($row['result'] === 'ไม่ผ่าน') {
            $summary[$category]['fail_count']++;
        } elseif ($row['result'] === 'ไม่เกี่ยวข้อง') {
            $summary[$category]['na_count']++;
        } else {
            $summary[$category]['unchecked_count']++;
        }
    }

    return $summary;
}

/**
 * ข้อตรวจ สตง./ว.804 จริง 22 ข้อ / 8 หมวด (G01 Task 3) — เก็บไว้ที่นี่ที่เดียว (DRY) ใช้ร่วมกันทั้ง
 * tools/seed_audit_checklist.php (CLI) และ dbUpgradeApply() (/public/upgrade.php)
 */
function _auditChecklistSeedData(): array
{
    return [
        ['category' => 'แผนจัดซื้อจัดจ้าง', 'code' => '1.1', 'question_th' => 'มีการจัดทำแผนจัดซื้อจัดจ้างประจำปีงบประมาณและได้รับอนุมัติก่อนดำเนินการหรือไม่'],
        ['category' => 'แผนจัดซื้อจัดจ้าง', 'code' => '1.2', 'question_th' => 'การจัดซื้อจัดจ้างเป็นไปตามแผนที่อนุมัติไว้หรือไม่ (กรณีนอกแผนมีเหตุผลและได้รับอนุมัติหรือไม่)'],
        ['category' => 'การแต่งตั้งคณะกรรมการ', 'code' => '2.1', 'question_th' => 'มีคำสั่งแต่งตั้งคณะกรรมการจัดซื้อจัดจ้าง/ตรวจรับพัสดุถูกต้องครบถ้วนตามระเบียบหรือไม่'],
        ['category' => 'การแต่งตั้งคณะกรรมการ', 'code' => '2.2', 'question_th' => 'องค์ประกอบคณะกรรมการเป็นไปตามที่ระเบียบกำหนด (จำนวนและคุณสมบัติ) หรือไม่'],
        ['category' => 'เอกสารจัดซื้อจัดจ้าง', 'code' => '3.1', 'question_th' => 'มีรายงานขอซื้อขอจ้างที่ได้รับอนุมัติก่อนดำเนินการจัดซื้อจัดจ้างทุกครั้งหรือไม่'],
        ['category' => 'เอกสารจัดซื้อจัดจ้าง', 'code' => '3.2', 'question_th' => 'มีการจัดทำขอบเขตของงาน (TOR) หรือรายละเอียดคุณลักษณะเฉพาะก่อนจัดซื้อจัดจ้างหรือไม่'],
        ['category' => 'เอกสารจัดซื้อจัดจ้าง', 'code' => '3.3', 'question_th' => 'วิธีการจัดซื้อจัดจ้างที่เลือกใช้สอดคล้องกับวงเงินตามระเบียบกระทรวงการคลังหรือไม่'],
        ['category' => 'การบริหารสัญญา', 'code' => '4.1', 'question_th' => 'มีการจัดทำสัญญาถูกต้องครบถ้วนตามแบบที่กำหนดหรือไม่'],
        ['category' => 'การบริหารสัญญา', 'code' => '4.2', 'question_th' => 'มีการกำหนดหลักประกันสัญญา/หลักประกันซองถูกต้องตามระเบียบหรือไม่'],
        ['category' => 'การบริหารสัญญา', 'code' => '4.3', 'question_th' => 'มีการติดตามกำหนดส่งมอบงานและคำนวณค่าปรับกรณีส่งมอบล่าช้าหรือไม่'],
        ['category' => 'การบริหารสัญญา', 'code' => '4.4', 'question_th' => 'มีการคืนหลักประกันสัญญาตามกำหนดเวลาหลังพ้นภาระผูกพันหรือไม่'],
        ['category' => 'การตรวจรับพัสดุ', 'code' => '5.1', 'question_th' => 'มีการแต่งตั้งคณะกรรมการตรวจรับพัสดุครบองค์ประชุมตามระเบียบหรือไม่'],
        ['category' => 'การตรวจรับพัสดุ', 'code' => '5.2', 'question_th' => 'มีการบันทึกผลการตรวจรับพัสดุเป็นลายลักษณ์อักษรครบถ้วนหรือไม่'],
        ['category' => 'การตรวจรับพัสดุ', 'code' => '5.3', 'question_th' => 'พัสดุที่ตรวจรับแล้วได้ขึ้นทะเบียนควบคุม (ครุภัณฑ์/คลังวัสดุ) ถูกต้องครบถ้วนหรือไม่'],
        ['category' => 'การควบคุมคลังพัสดุ', 'code' => '6.1', 'question_th' => 'มีทะเบียนคุมวัสดุและบัญชีเดินสะพัดครบถ้วนเป็นปัจจุบันหรือไม่'],
        ['category' => 'การควบคุมคลังพัสดุ', 'code' => '6.2', 'question_th' => 'มีการตรวจนับพัสดุคงคลังประจำปีและผลตรงกับบัญชีหรือไม่'],
        ['category' => 'การควบคุมคลังพัสดุ', 'code' => '6.3', 'question_th' => 'มีการปิดงวดบัญชีวัสดุประจำเดือนตามกำหนดเวลาหรือไม่'],
        ['category' => 'การบริหารครุภัณฑ์', 'code' => '7.1', 'question_th' => 'มีทะเบียนครุภัณฑ์ครบถ้วนถูกต้องเป็นปัจจุบันหรือไม่'],
        ['category' => 'การบริหารครุภัณฑ์', 'code' => '7.2', 'question_th' => 'มีการคำนวณค่าเสื่อมราคาครุภัณฑ์ตามหลักเกณฑ์ที่กำหนดหรือไม่'],
        ['category' => 'การบริหารครุภัณฑ์', 'code' => '7.3', 'question_th' => 'มีการตรวจนับครุภัณฑ์ประจำปีและผลตรงกับทะเบียนหรือไม่'],
        ['category' => 'การจำหน่ายพัสดุ', 'code' => '8.1', 'question_th' => 'การจำหน่ายพัสดุที่ชำรุด/เสื่อมสภาพ/หมดความจำเป็นเป็นไปตามขั้นตอนที่ระเบียบกำหนดหรือไม่'],
        ['category' => 'การจำหน่ายพัสดุ', 'code' => '8.2', 'question_th' => 'มีเอกสารอนุมัติจำหน่ายพัสดุและปรับปรุงทะเบียนหลังจำหน่ายแล้วหรือไม่'],
    ];
}

/**
 * สร้างข้อตรวจ สตง./ว.804 จริง 22 ข้อถ้ายังไม่มี (idempotent, ตรวจด้วย code ทีละข้อ) — ใช้ร่วมกันทั้ง
 * tools/seed_audit_checklist.php (CLI) และ dbUpgradeApply() (/public/upgrade.php)
 *
 * @return array{applied: string[], skipped: string[]} รหัสข้อตรวจที่สร้างใหม่ / ที่ข้ามเพราะมีอยู่แล้ว
 */
function seedAuditChecklistItems(): array
{
    $items = _auditChecklistSeedData();

    $existing = auditChecklistList();
    $existingCodes = array_column($existing, 'code');

    $applied = [];
    $skipped = [];

    foreach ($items as $i => $item) {
        if (in_array($item['code'], $existingCodes, true)) {
            $skipped[] = $item['code'];
            continue;
        }

        createAuditChecklistItem([
            'category'    => $item['category'],
            'code'        => $item['code'],
            'question_th' => $item['question_th'],
            'sort_order'  => $i + 1,
        ]);
        $applied[] = $item['code'];
    }

    return ['applied' => $applied, 'skipped' => $skipped];
}
