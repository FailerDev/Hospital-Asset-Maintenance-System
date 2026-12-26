<?php
// tools/seed_audit_checklist.php — CLI wrapper สำหรับ seedAuditChecklistItems() (G01 Task 3)
//
// ข้อมูลข้อตรวจจริงทั้ง 22 ข้อย้ายไปอยู่ที่ src/modules/reports/audit_checklist.php
// (_auditChecklistSeedData()/seedAuditChecklistItems()) แล้ว เพื่อให้ dbUpgradeApply()
// (/public/upgrade.php) เรียกใช้ชุดข้อมูลเดียวกันได้โดยไม่ต้องก็อปรายการซ้ำสองที่
// ไฟล์นี้เหลือแค่ห่อเรียกแล้ว echo ผลลัพธ์สำหรับใช้งานผ่าน CLI
//
// รันซ้ำได้อย่างปลอดภัย (idempotent) — ถ้า code มีอยู่แล้วจะข้ามไม่สร้างซ้ำ
//
// Run: /c/xampp/php/php.exe tools/seed_audit_checklist.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/reports/audit_checklist.php';

$result = seedAuditChecklistItems();

foreach ($result['applied'] as $code) {
    echo "สร้าง \"{$code}\" สำเร็จ\n";
}
foreach ($result['skipped'] as $code) {
    echo "ข้าม \"{$code}\" — มีอยู่แล้ว\n";
}

echo "\nสร้างใหม่ " . count($result['applied']) . " ข้อ, ข้าม " . count($result['skipped']) . " ข้อ (รวมทั้งหมด "
    . (count($result['applied']) + count($result['skipped'])) . " ข้อ)\n";
