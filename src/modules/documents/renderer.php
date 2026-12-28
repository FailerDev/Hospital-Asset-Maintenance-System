<?php
/**
 * src/modules/documents/renderer.php — ประกอบแม่แบบ+ข้อมูลต้นทาง แล้วบันทึกเป็นเอกสารที่พิมพ์จริง
 * (F02, เฟส 5 ส่วนที่ 1)
 *
 * generateDocument() คือจุดเดียวที่สร้างแถว generated_documents/generated_document_bodies —
 * เนื้อหาที่ render แล้วเป็น snapshot ตายตัว ไม่เปลี่ยนตามข้อมูลต้นทางหรือแม่แบบที่แก้ทีหลัง
 * (ดู Doc/superpowers/specs/2026-09-18-document-template-engine-design.md หัวข้อ 6)
 */
require_once __DIR__ . '/template_engine.php';
require_once __DIR__ . '/templates.php';
require_once __DIR__ . '/../procurement/requests.php';
require_once __DIR__ . '/../procurement/committees.php';
require_once __DIR__ . '/../procurement/tor.php';
require_once __DIR__ . '/../contract/contracts.php';

/**
 * แผนผัง source_type -> ชื่อฟังก์ชัน data provider (แต่ละอันอยู่ในไฟล์โมดูลของเรื่องนั้นเอง
 * ไม่ใช่ในไฟล์นี้ — เพื่อให้โค้ดที่เปลี่ยนด้วยกันอยู่ด้วยกัน ถ้าคอลัมน์ของ procurement_requests
 * เปลี่ยน คนแก้ก็แก้ไฟล์เดียวกับที่ data provider อยู่)
 */
function _sourceDataProviderName(string $sourceType): string
{
    $providers = [
        'procurement_request' => 'prDocumentData',
        'committee'            => 'committeeDocumentData',
        'tor_document'         => 'torDocumentData',
        'contract'             => 'contractDocumentData',
    ];

    if (!isset($providers[$sourceType])) {
        throw new InvalidArgumentException(
            "ไม่รู้จัก source_type \"{$sourceType}\" ต้องเป็นหนึ่งใน " . implode(', ', array_keys($providers))
        );
    }

    return $providers[$sourceType];
}

/**
 * ตรวจว่าผู้ใช้ปัจจุบันมีสิทธิ์เข้าถึงเอกสารต้นทางชนิดนี้หรือไม่ (ใช้ใน generate.php และ print.php)
 */
function canAccessDocumentSource(string $sourceType, ?int $userId = null): bool
{
    if (!function_exists('can')) {
        return false;
    }

    switch ($sourceType) {
        case 'procurement_request':
            return can('procurement.request.create', $userId)
                || can('procurement.request.approve', $userId)
                || can('procurement.plan.view', $userId);
        case 'committee':
            return can('procurement.committee.manage', $userId);
        case 'tor_document':
            return can('document.generate', $userId);
        case 'contract':
            return can('contract.contract.manage', $userId);
        default:
            return false;
    }
}

/**
 * สร้างเอกสารที่พิมพ์จริงหนึ่งฉบับจากแม่แบบ + ข้อมูลต้นทาง คืน id ของ generated_documents ที่สร้าง
 */
function generateDocument(string $templateCode, string $sourceType, int $sourceId, ?int $userId = null): int
{
    global $pdo;

    // =================================================================
    // 1. ตรวจก่อนแตะฐานข้อมูล (นอกจาก query อ่านเพื่อตรวจสอบ) — โหลดแม่แบบ ดึงข้อมูลต้นทาง
    //    render ให้เสร็จก่อนเปิด transaction เสมอ (เหมือนทุกโมดูลในโครงการ)
    // =================================================================
    $template = templateGetByCode($templateCode);
    if ($template === null) {
        throw new InvalidArgumentException("ไม่พบแม่แบบที่ใช้งานได้รหัส \"{$templateCode}\"");
    }

    $providerFn = _sourceDataProviderName($sourceType);
    $data = $providerFn($sourceId);

    // เติมชื่อโรงพยาบาลจากระบบตั้งค่าเสมอให้แม่แบบทุกฉบับใช้ {{hospital_name}} ได้
    if (!array_key_exists('hospital_name', $data)) {
        $data['hospital_name'] = function_exists('getSetting')
            ? getSetting('hospital_name', defaultHospitalName())
            : ($GLOBALS['hospitalName'] ?? defaultHospitalName());
    }

    // ถ้า placeholder ในแม่แบบไม่ตรงกับข้อมูลที่ provider ให้มา renderTemplate() จะ throw
    // InvalidArgumentException ทันที ยังไม่แตะฐานข้อมูลเลย
    $renderedHtml = sanitizeTemplateHtml(renderTemplate($template['body_html'], $data));

    // หากพิมพ์รายงานขอซื้อขอจ้างที่ยังไม่ได้รับอนุมัติ ให้แสดงป้ายเตือนฉบับร่างชัดเจนบนเอกสาร
    if ($sourceType === 'procurement_request' && isset($data['status']) && $data['status'] !== 'approved') {
        $statusLabel = $data['status'] === 'rejected' ? 'ไม่อนุมัติ' : 'รอพิจารณาอนุมัติ';
        $draftBanner = '<div style="border: 2px dashed #b91c1c; color: #b91c1c; background-color: #fef2f2; '
            . 'padding: 8px 12px; margin-bottom: 16px; text-align: center; font-weight: bold;">'
            . 'เอกสารฉบับร่าง — รายงานขอซื้อขอจ้างนี้ยังไม่ได้รับอนุมัติ (สถานะปัจจุบัน: '
            . htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') . ')</div>';
        $renderedHtml = $draftBanner . $renderedHtml;
    }

    $contentHash = hash('sha256', $renderedHtml);

    // =================================================================
    // 2. ทำทั้งหมดในหนึ่งธุรกรรม — เข้าร่วม transaction ของผู้เรียกถ้ามีอยู่แล้ว
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $ins = $pdo->prepare(
            "INSERT INTO `generated_documents`
                (template_id, template_version, source_type, source_id, content_hash, generated_by)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([$template['id'], $template['version'], $sourceType, $sourceId, $contentHash, $userId]);
        $id = (int)$pdo->lastInsertId();

        $insBody = $pdo->prepare("INSERT INTO `generated_document_bodies` (id, body_html) VALUES (?, ?)");
        $insBody->execute([$id, $renderedHtml]);

        if ($owns) {
            $pdo->commit();
        }

        return $id;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * เอกสารที่พิมพ์แล้วหนึ่งฉบับ พร้อมเนื้อหา HTML และ metadata การพิมพ์ คืน null ถ้าไม่พบ
 */
function generatedDocumentGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT gd.*, gdb.body_html, dt.name_th AS template_name, dt.paper_size,
                u.fullname AS generated_by_name
         FROM `generated_documents` gd
         JOIN `generated_document_bodies` gdb ON gdb.id = gd.id
         LEFT JOIN `doc_templates` dt ON dt.id = gd.template_id
         LEFT JOIN `users` u ON u.id = gd.generated_by
         WHERE gd.id = ?"
    );
    $stmt->execute([$id]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    return $doc === false ? null : $doc;
}

/**
 * เลขที่เอกสารของต้นทาง (ไม่ใช่ของ generated_documents) — ใช้แสดงในหน้า verify.php (F03 Task 2)
 * คืน null ถ้า source_type ไม่รู้จักหรือไม่พบแถวต้นทาง — ไม่ throw เพราะเป็นแค่ข้อมูลแสดงผลเสริม
 */
function sourceRecordDocNo(string $sourceType, int $sourceId): ?string
{
    global $pdo;

    $tableMap = [
        'procurement_request' => 'procurement_requests',
        'committee'            => 'committees',
        'tor_document'         => 'tor_documents',
        'contract'             => 'contracts',
    ];

    if (!isset($tableMap[$sourceType])) {
        return null;
    }

    $stmt = $pdo->prepare("SELECT doc_no FROM `{$tableMap[$sourceType]}` WHERE id = ?");
    $stmt->execute([$sourceId]);
    $docNo = $stmt->fetchColumn();

    return ($docNo === false || $docNo === null) ? null : (string)$docNo;
}
