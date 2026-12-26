<?php
/**
 * src/modules/shared/signatories.php — ดึงชื่อ/ตำแหน่งผู้ลงนามตามบทบาท ใช้ประกอบ placeholder
 * ของแม่แบบเอกสาร (F03)
 *
 * คืนสตริงว่างเสมอเมื่อไม่พบหรือยังไม่ได้กรอกชื่อจริง — ไม่ throw error เพราะแม่แบบต้อง render
 * ได้เสมอแม้ยังไม่ตั้งชื่อผู้ลงนามในระบบ (org_signatories.fullname อาจว่างได้ตามปกติ)
 */
function signatoryFields(string $roleCode, string $prefix): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT fullname, position_title FROM `org_signatories` WHERE role_code = ? AND is_active = 1"
    );
    $stmt->execute([$roleCode]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return [
        "{$prefix}_name"     => (string)($row['fullname'] ?? ''),
        "{$prefix}_position" => (string)($row['position_title'] ?? ''),
    ];
}
