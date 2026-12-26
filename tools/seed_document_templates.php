<?php
// tools/seed_document_templates.php — CLI wrapper สำหรับ seedDocumentTemplates() (F03 Task 3)
//
// เนื้อหาแม่แบบจริงทั้ง 4 แบบย้ายไปอยู่ที่ src/modules/documents/templates.php
// (_documentTemplateSeedData()/seedDocumentTemplates()) แล้ว เพื่อให้ dbUpgradeApply()
// (/public/upgrade.php) เรียกใช้ชุดข้อมูลเดียวกันได้โดยไม่ต้องก็อปเนื้อหา HTML ซ้ำสองที่
// ไฟล์นี้เหลือแค่ห่อเรียกแล้ว echo ผลลัพธ์สำหรับใช้งานผ่าน CLI
//
// รันซ้ำได้อย่างปลอดภัย (idempotent) — ถ้า code มีอยู่แล้วจะข้ามไม่สร้างซ้ำ
//
// Run: /c/xampp/php/php.exe tools/seed_document_templates.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';
require_once __DIR__ . '/../src/modules/documents/templates.php';

$result = seedDocumentTemplates();

foreach ($result['applied'] as $code) {
    echo "สร้าง \"{$code}\" สำเร็จ\n";
}
foreach ($result['skipped'] as $code) {
    echo "ข้าม \"{$code}\" — มีอยู่แล้ว\n";
}

echo "\nสร้างใหม่ " . count($result['applied']) . " แบบ, ข้าม " . count($result['skipped']) . " แบบ\n";
