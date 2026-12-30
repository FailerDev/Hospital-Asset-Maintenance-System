-- DB/seeds/pm_nav.sql — เมนูฝั่งซ้ายของระบบพัสดุ (A07 Task 2)
-- Run: mysql -u root knhre < DB/seeds/pm_nav.sql
-- ทุกคำสั่งใช้ INSERT IGNORE — รันซ้ำได้ปลอดภัย ไม่ทับแถวที่แก้ไขผ่านหน้าจัดการแล้ว
--
-- ในเฟสนี้มีหน้าจริงแค่สองหน้า: pm/attachment.php และ pm/settings/master.php
-- รายการอื่นทั้งหมดเป็นโครงสำหรับเฟสถัดไป ตั้ง is_active = 0 ไว้ก่อน เพื่อให้เปิดใช้งานได้
-- ในอนาคตด้วยการ UPDATE เดียว ไม่ต้องแก้โครงสร้างตาราง
--
-- ทุก permission_code ต้องมีอยู่จริงในตาราง permissions — ตรวจแล้วด้วยคำสั่งนี้ก่อนเขียนไฟล์นี้:
--   SELECT code FROM permissions ORDER BY module, sort_order
-- (asset.*, contract.*, core.*, document.*, inventory.*, procurement.*, repair.*, report.*, system.*)
--
-- กลุ่มหัวข้อ = แถวที่ url และ permission_code เป็น NULL ทั้งคู่ — การมองเห็นของกลุ่ม
-- ตัดสินจากลูกที่เหลือหลังกรองใน navTree() เท่านั้น ไม่ใช่จากสิทธิ์ของตัวกลุ่มเอง
-- จึงตั้ง is_active = 1 ให้กลุ่มเสมอ

-- ===== 1. ระบบพัสดุ (เมนูบนสุด) =====
-- แถว id=2 เดิมชี้ไป pm/attachment.php (หน้าดาวน์โหลดไฟล์แนบ) ไว้เป็นตัวยึดตำแหน่งชั่วคราว
-- ตั้งแต่ก่อนที่ A07 Task 4 จะสร้างหน้าแรกจริง (public/pm/index.php) — INSERT IGNORE ด้านล่าง
-- จึงไม่พอสำหรับฐานข้อมูลที่เคยรัน seed ชุดก่อนมาแล้ว ต้อง UPDATE url ให้ตรงของจริงด้วยเสมอ
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(1, NULL, 'core', 'ระบบพัสดุ', 'fa-solid fa-boxes-packing', NULL, NULL, 10, 1),
(2, 1, 'core', 'หน้าแรกพัสดุ', 'fa-solid fa-house', 'pm/index.php', 'core.index.view', 10, 1);

UPDATE `nav_items` SET `url` = 'pm/index.php' WHERE `id` = 2 AND `url` = 'pm/attachment.php';

-- ===== 2. คลังวัสดุ (เฟส 1) =====
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(10, NULL, 'inventory', 'คลังวัสดุ', 'fa-solid fa-boxes-stacked', NULL, NULL, 20, 1),
(11, 10, 'inventory', 'ทะเบียนวัสดุ', 'fa-solid fa-clipboard-list', 'pm/inventory/materials.php', 'inventory.material.view', 10, 0),
(12, 10, 'inventory', 'รับเข้าคลัง', 'fa-solid fa-truck-ramp-box', 'pm/inventory/receive.php', 'inventory.receipt.create', 20, 0),
(13, 10, 'inventory', 'ใบเบิก', 'fa-solid fa-file-export', 'pm/inventory/requisition.php', 'inventory.requisition.create', 30, 0),
(14, 10, 'inventory', 'บัญชีวัสดุ', 'fa-solid fa-book', 'pm/inventory/ledger.php', 'inventory.material.view', 40, 0);

-- ===== 3. ครุภัณฑ์ (เฟส 2) =====
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(20, NULL, 'asset', 'ครุภัณฑ์', 'fa-solid fa-desktop', NULL, NULL, 30, 1),
(21, 20, 'asset', 'ค่าเสื่อมราคา', 'fa-solid fa-chart-line', 'pm/asset/depreciation.php', 'asset.depreciation.run', 10, 0),
(22, 20, 'asset', 'ตรวจนับประจำปี', 'fa-solid fa-clipboard-check', 'pm/asset/count.php', 'asset.count.manage', 20, 0),
(23, 20, 'asset', 'จำหน่ายพัสดุ', 'fa-solid fa-box-archive', 'pm/asset/disposal.php', 'asset.disposal.approve', 30, 0);

-- ---------- C02 Task 3: เปิดใช้งานเมนู "ตรวจนับประจำปี" ----------
-- id 22 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/asset/count.php
-- C02 Task 3 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน — INSERT IGNORE ด้านบนจะไม่ทับแถวที่มีอยู่แล้ว
-- (is_active=0 จากตอนสร้างครั้งแรก) จึงต้อง UPDATE แยกต่างหาก
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 22 AND `url` = 'pm/asset/count.php';

-- ---------- C03 Task 3: เปิดใช้งานเมนู "จำหน่ายพัสดุ" ----------
-- id 23 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/asset/disposal.php
-- C03 Task 3 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน (permission_code ของเมนูนี้ยังเป็น
-- asset.disposal.approve ตามที่ A07 seed ไว้ — แค่ผู้มีสิทธิ์อนุมัติเท่านั้นที่เห็นลิงก์ในเมนู
-- ผู้ถือ asset.asset.manage อย่างเดียวยังเข้าหน้านี้ได้ผ่าน URL ตรงเพื่อยื่นขอ ดูคอมเมนต์ในแผน C03)
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 23 AND `url` = 'pm/asset/disposal.php';

-- ===== 4. จัดซื้อจัดจ้าง (เฟส 3) =====
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(30, NULL, 'procurement', 'จัดซื้อจัดจ้าง', 'fa-solid fa-cart-shopping', NULL, NULL, 40, 1),
(31, 30, 'procurement', 'แผนจัดซื้อ', 'fa-solid fa-list-check', 'pm/procurement/plan.php', 'procurement.plan.view', 10, 0),
(32, 30, 'procurement', 'ขอซื้อขอจ้าง', 'fa-solid fa-file-circle-plus', 'pm/procurement/request.php', 'procurement.request.create', 20, 0),
(33, 30, 'document', 'TOR', 'fa-solid fa-file-contract', 'pm/procurement/tor.php', 'document.generate', 30, 0),
(34, 30, 'procurement', 'ผู้ขาย', 'fa-solid fa-truck-field', 'pm/procurement/vendor.php', 'procurement.vendor.manage', 40, 0),
(35, 30, 'procurement', 'คณะกรรมการ', 'fa-solid fa-users', 'pm/procurement/committee.php', 'procurement.committee.manage', 50, 0);

-- id 21 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/asset/depreciation.php
-- C01 Task 3 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 21 AND `url` = 'pm/asset/depreciation.php';

-- ===== 5. สัญญาและตรวจรับ (เฟส 4) =====
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(40, NULL, 'contract', 'สัญญาและตรวจรับ', 'fa-solid fa-file-signature', NULL, NULL, 50, 1),
(41, 40, 'contract', 'สัญญา', 'fa-solid fa-file-signature', 'pm/contract/contract.php', 'contract.contract.manage', 10, 0),
(42, 40, 'contract', 'หลักประกัน', 'fa-solid fa-shield-halved', 'pm/contract/guarantee.php', 'contract.guarantee.manage', 20, 0),
(43, 40, 'contract', 'ตรวจรับ', 'fa-solid fa-square-check', 'pm/contract/inspection.php', 'contract.inspection.perform', 30, 0),
(44, 40, 'contract', 'ตั้งเบิก', 'fa-solid fa-money-check-dollar', 'pm/contract/disbursement.php', 'contract.disbursement.submit', 40, 0);

-- E01-E04: เปิดใช้งานเมนูกลุ่มสัญญาและตรวจรับ (ต้องรันหลัง INSERT IGNORE เสมอ)
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 41 AND `url` = 'pm/contract/contract.php';
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 42 AND `url` = 'pm/contract/guarantee.php';
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 43 AND `url` = 'pm/contract/inspection.php';
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 44 AND `url` = 'pm/contract/disbursement.php';

-- ===== 6. เอกสารและรายงาน (เฟส 5) =====
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(50, NULL, 'document', 'เอกสารและรายงาน', 'fa-solid fa-file-lines', NULL, NULL, 60, 1),
(51, 50, 'document', 'แบบฟอร์ม', 'fa-solid fa-file-lines', 'pm/document/form.php', 'document.template.manage', 10, 1),
(52, 50, 'report', 'รายงานรายเดือน', 'fa-solid fa-chart-column', 'pm/report/monthly.php', 'report.cost.view', 20, 0),
(53, 50, 'report', 'ชุดตรวจ สตง.', 'fa-solid fa-magnifying-glass-chart', 'pm/report/audit.php', 'report.audit.view', 30, 0);

-- ===== 7. ตั้งค่าพัสดุ (เฟส 0B — "ข้อมูลหลัก" เปิดแล้ว) =====
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(60, NULL, 'system', 'ตั้งค่าพัสดุ', 'fa-solid fa-sliders', NULL, NULL, 70, 1),
(61, 60, 'system', 'ข้อมูลหลัก', 'fa-solid fa-database', 'pm/settings/master.php', 'system.settings.manage', 10, 1),
(62, 60, 'system', 'ชนิดเอกสาร', 'fa-solid fa-file-shield', 'pm/settings/doctype.php', 'system.settings.manage', 20, 0),
(63, 60, 'system', 'ผู้ลงนาม', 'fa-solid fa-signature', 'pm/settings/signatory.php', 'system.settings.manage', 30, 0),
(64, 60, 'system', 'ปีงบประมาณ', 'fa-solid fa-calendar-days', 'pm/settings/fiscal_year.php', 'system.settings.manage', 40, 0),
(65, 60, 'system', 'สุขภาพระบบ', 'fa-solid fa-heart-pulse', 'pm/settings/health.php', 'system.settings.manage', 15, 1);

-- A08 Task 3: หน้าปีงบประมาณ (id=64) มีอยู่แล้วเป็นโครงตั้งแต่ A07 Task 2 (is_active=0
-- เพราะตอนนั้นยังไม่มีหน้าจริง) — INSERT IGNORE ด้านบนจึงไม่พอสำหรับฐานข้อมูลที่เคยรัน
-- seed ชุดก่อนมาแล้ว ต้อง UPDATE เปิดใช้งานตรง ๆ เหมือนรูปแบบของแถว id=2
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 64 AND `url` = 'pm/settings/fiscal_year.php';

-- ===== B02 Task 4: หน้าแรกคลังวัสดุ =====
-- id 11 "ทะเบียนวัสดุ" และ id 12 "รับเข้าคลัง" เป็นโครงที่ A07 Task 2 สร้างไว้ (is_active=0)
-- ตั้งแต่ตอนที่ยังไม่มีหน้าจริงรองรับ — ตอนนี้มีหน้าจริงแล้ว (ทะเบียนวัสดุ = B02 Task 2,
-- รับเข้าคลัง = B02 Task 3) จึงเปิดใช้งานตรง ๆ เหมือนรูปแบบของแถว id=2/id=64 ข้างบน
-- id 13 "ใบเบิก" และ id 14 "บัญชีวัสดุ" ยังไม่มีหน้าจริง (รอ B03/B05) จึงคงปิดไว้ตามเดิม ไม่แตะ
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` IN (11, 12);

-- ===== B03 Task 5: หน้าจอจ่ายของ — เปิดเมนู "ใบเบิก" (id 13) =====
-- id 13 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/inventory/requisition.php
-- อยู่แล้ว ซึ่งตรงกับหน้าขอเบิกวัสดุจริงที่ B03 Task 3 สร้างพอดี (ยืนยันด้วยการ query ตาราง
-- nav_items จริงก่อนเขียนคำสั่งนี้ — url ตรงกันเป๊ะ ไม่ต้อง UPDATE url) จึงเปิดใช้งานตรง ๆ
-- เหมือนรูปแบบของแถว id=2/id=64/id=11/id=12 ข้างบน — id 14 "บัญชีวัสดุ" ยังไม่มีหน้าจริง
-- (รอ B05) จึงคงปิดไว้ตามเดิม ไม่แตะ
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 13 AND `url` = 'pm/inventory/requisition.php';

-- รายการ "หน้าแรกคลังวัสดุ" — จุดแรกที่เมนูกลุ่ม "คลังวัสดุ" พาไปจริง สรุปข้อมูลจากทั้งสอง
-- หน้าข้างต้น ตั้ง sort_order = 5 ให้ขึ้นก่อนทะเบียนวัสดุ/รับเข้าคลัง (sort_order 10/20) เสมอ
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(15, 10, 'inventory', 'หน้าแรกคลังวัสดุ', 'fa-solid fa-boxes-stacked', 'pm/inventory/index.php', 'inventory.material.view', 5, 1);

-- ===== B04 Task 4: เปิดเมนู "คืนวัสดุ" และ "ตรวจนับสต็อก" =====
-- ทั้งสองหน้ามีอยู่จริงแล้ว (return.php = B04 Task 3, count.php = B04 Task 4 ปัจจุบัน) แต่ยังไม่มี
-- แถวเมนูของตัวเองมาก่อน (ต่างจาก id 11-14 ที่เป็นโครงเก่าจาก A07 Task 2 รอเปิดทีหลัง) จึงต้อง
-- INSERT ใหม่ทั้งคู่ — ใช้ id ถัดจากที่มีอยู่ในกลุ่มคลังวัสดุ (สูงสุดปัจจุบันคือ 15) คือ 16 และ 17
-- ลำดับ sort_order วางให้ตรงกับลำดับงานจริง: รับเข้า(20) -> คืนวัสดุ(25) -> ใบเบิก(30) ->
-- ตรวจนับสต็อก(35) -> บัญชีวัสดุ(40) — ทั้งสอง is_active = 1 ทันทีเพราะมีหน้าจริงรองรับแล้ว
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(16, 10, 'inventory', 'คืนวัสดุ', 'fa-solid fa-rotate-left', 'pm/inventory/return.php', 'inventory.receipt.create', 25, 1),
(17, 10, 'inventory', 'ตรวจนับสต็อก', 'fa-solid fa-clipboard-check', 'pm/inventory/count.php', 'inventory.material.manage', 35, 1);

-- ===== B05 Task 4: เปิดเมนู "บัญชีวัสดุ" (id 14) =====
-- id 14 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/inventory/ledger.php
-- B05 Task 4 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 14 AND `url` = 'pm/inventory/ledger.php';

-- ===== C04 Task 2: เปิดเมนู "รายละเอียดครุภัณฑ์" =====
-- ต่างจากทุกแถวของเฟส 2 ก่อนหน้า (id 21-23) ที่ A07 วางโครงไว้ล่วงหน้าแล้ว — แถวนี้ไม่มีโครงเดิม
-- ต้อง INSERT ใหม่ทั้งหมด ใช้ id 66 (ถัดจาก MAX(id)=65 ปัจจุบันของตาราง ตรวจสอบแล้วว่าไม่มีไฟล์ seed
-- อื่นเขียนตาราง nav_items เลยนอกจากไฟล์นี้) วางเป็นลูกของกลุ่มครุภัณฑ์ (parent_id=20) sort_order=5
-- มาก่อน "ค่าเสื่อมราคา" (sort_order=10) เพราะเป็นจุดเริ่มต้นตามธรรมชาติก่อนไปหน้าที่เฉพาะเจาะจงกว่า
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(66, 20, 'asset', 'รายละเอียดครุภัณฑ์', 'fa-solid fa-circle-info', 'pm/asset/detail.php', 'asset.asset.view', 5, 1);

-- ===== D01 Task 3: เปิดเมนู "ผู้ขาย" =====
-- id 34 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/procurement/vendor.php
-- D01 Task 3 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 34 AND `url` = 'pm/procurement/vendor.php';

-- ===== D02 Task 3: เปิดเมนู "คณะกรรมการ" =====
-- id 35 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/procurement/committee.php
-- D02 Task 3 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 35 AND `url` = 'pm/procurement/committee.php';

-- ===== D03 Task 3: เปิดเมนู "แผนจัดซื้อ" =====
-- id 31 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/procurement/plan.php
-- D03 Task 3 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 31 AND `url` = 'pm/procurement/plan.php';

-- ===== D04 Task 3: เปิดเมนู "ขอซื้อขอจ้าง" =====
-- id 32 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/procurement/request.php
-- D04 Task 3 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 32 AND `url` = 'pm/procurement/request.php';

-- ===== D05 Task 3: เปิดเมนู "TOR" (แผนสุดท้ายของเฟส 3) =====
-- id 33 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/procurement/tor.php
-- D05 Task 3 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน — permission_code ของเมนูนี้คือ document.generate
-- (module='document' ตามที่ A07 seed ไว้ตั้งใจ ไม่ใช่ความผิดพลาด ดูคอมเมนต์หัวแผน D05)
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 33 AND `url` = 'pm/procurement/tor.php';

-- ===== F01 Task 4: เปิดเมนู "แบบฟอร์ม" (แผนสุดท้ายของ F01) =====
-- id 51 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/document/form.php
-- F01 Task 4 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน — INSERT IGNORE ด้านบนจะไม่ทับแถวที่มีอยู่แล้วในฐานข้อมูล
-- ที่เคยรัน seed ชุดก่อนมาแล้ว จึงต้อง UPDATE แยกต่างหากเหมือนรูปแบบของแถวอื่นทั้งหมดข้างบน
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 51 AND `url` = 'pm/document/form.php';

-- ===== G02 Task 1: เปิดเมนู "ชุดตรวจ สตง." (แผนสุดท้ายของระบบชุดตรวจ สตง./ว.804 — G01-G02) =====
-- id 53 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/report/audit.php
-- G02 Task 1 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 53 AND `url` = 'pm/report/audit.php';

-- ===== แก้ซ้ำซ้อนระบบครุภัณฑ์: ปิดเมนู "รายละเอียดครุภัณฑ์" (id 66) =====
-- pm/asset/detail.php เดิมมีตารางเลือกครุภัณฑ์ของตัวเองเมื่อไม่มี asset_id ซึ่งซ้ำกับ
-- asset_list.php (ทะเบียนครุภัณฑ์หลักของระบบแจ้งซ่อมเดิม) ตอนนี้ไฟล์นั้นถูกแก้ให้ redirect ไปที่
-- asset_list.php เสมอเมื่อไม่มี asset_id แทน — เมนูแยกที่ id 66 นี้จึงเหลือแค่พาไป redirect เฉย ๆ
-- ปิดเมนูนี้ (is_active=0) เพราะทางเข้าจริงตอนนี้คือไอคอน "รายละเอียดครุภัณฑ์" ต่อแถวใน asset_list.php
-- แทน — ไม่ลบแถวทิ้งเผื่อย้อนกลับ และ URL ตรง (?asset_id=) ยังใช้งานได้ปกติ ไม่กระทบ
UPDATE `nav_items` SET `is_active` = 0 WHERE `id` = 66 AND `url` = 'pm/asset/detail.php';

-- ===== รื้อ sidebar: รวม "ระบบพัสดุ" เป็นกลุ่มเดียว 4 กลุ่มหลักทั้งระบบ (Dashboard/ระบบแจ้งซ่อม/
--       ระบบพัสดุ/ผู้ดูแลระบบ) =====
-- เดิม "ระบบพัสดุ"(id 1) มีแค่ "หน้าแรกพัสดุ" เป็นลูก ส่วนคลังวัสดุ(10)/ครุภัณฑ์(20)/จัดซื้อจัดจ้าง(30)/
-- สัญญาและตรวจรับ(40)/เอกสารและรายงาน(50)/ตั้งค่าพัสดุ(60) เป็นกลุ่มบนสุดแยกกันเองทั้งหมด ทำให้ sidebar
-- มีหัวข้อระดับบนสุดเกะกะเจ็ดกลุ่ม — ย้ายทั้งหกกลุ่มให้เป็นลูกของ "ระบบพัสดุ"(id 1) แทน (renderNav()/
-- _renderNavNodes() รองรับกลุ่มซ้อนกลุ่มหลายชั้นอยู่แล้วตั้งแต่ A07 Task 2 ไม่ต้องแก้โค้ด แค่ข้อมูล)
-- คง 3 กลุ่มย่อย จัดซื้อจัดจ้าง/สัญญาและตรวจรับ/เอกสารและรายงาน แยกกันไว้ตามเดิม (ไม่ยุบรวมเป็นกลุ่มเดียว)
UPDATE `nav_items` SET `parent_id` = 1, `sort_order` = 20 WHERE `id` = 20 AND `parent_id` IS NULL; -- ครุภัณฑ์
UPDATE `nav_items` SET `parent_id` = 1, `sort_order` = 30 WHERE `id` = 10 AND `parent_id` IS NULL; -- คลังวัสดุ
UPDATE `nav_items` SET `parent_id` = 1, `sort_order` = 40 WHERE `id` = 30 AND `parent_id` IS NULL; -- จัดซื้อจัดจ้าง
UPDATE `nav_items` SET `parent_id` = 1, `sort_order` = 50 WHERE `id` = 40 AND `parent_id` IS NULL; -- สัญญาและตรวจรับ
UPDATE `nav_items` SET `parent_id` = 1, `sort_order` = 60 WHERE `id` = 50 AND `parent_id` IS NULL; -- เอกสารและรายงาน
UPDATE `nav_items` SET `parent_id` = 1, `sort_order` = 70 WHERE `id` = 60 AND `parent_id` IS NULL; -- ตั้งค่าพัสดุ

-- เพิ่มเมนู "ทะเบียนครุภัณฑ์" -> asset_list.php (หน้าเดิมของระบบแจ้งซ่อม) เป็นลูกแรกของกลุ่มครุภัณฑ์
-- (id 67 ถัดจาก MAX(id)=66 เดิม) permission_code ตรงกับ page_permissions ของ asset_list.php เอง
-- (asset.asset.view — ดู DB/seeds/pm_rbac.sql) sort_order=1 มาก่อน "รายละเอียดครุภัณฑ์"(sort=5, ปิดอยู่)
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(67, 20, 'asset', 'ทะเบียนครุภัณฑ์', 'fa-solid fa-boxes-stacked', 'asset_list.php', 'asset.asset.view', 1, 1);

-- ย้าย "แบบฟอร์ม"(id 51) จากใต้ "เอกสารและรายงาน"(50) ไปใต้ "ตั้งค่าพัสดุ"(60) แทน เปลี่ยนชื่อเป็น
-- "ออกแบบฟอร์ม" ให้เข้าธีมหมวดตั้งค่า (เนื้อหาไฟล์ pm/document/form.php เดิมไม่เปลี่ยน)
UPDATE `nav_items` SET `parent_id` = 60, `label_th` = 'ออกแบบฟอร์ม', `sort_order` = 50 WHERE `id` = 51 AND `url` = 'pm/document/form.php';

-- ปิดเมนูแยก "ปีงบประมาณ"(id 64) — ย้ายเข้าไปเป็นแท็บหนึ่งในหน้า "ข้อมูลหลัก" (pm/settings/master.php
-- ?set=fiscal_year) แล้ว ดูรายละเอียดการรวมหน้าใน public/pm/settings/master.php และ
-- public/pm/settings/fiscal_year.php (ไฟล์หลังยังคงมี POST handler เดิมอยู่ ไม่ได้ลบ แค่ไม่มีหน้า GET
-- ของตัวเองอีกต่อไป — redirect ไป master.php?set=fiscal_year แทน)
UPDATE `nav_items` SET `is_active` = 0 WHERE `id` = 64 AND `url` = 'pm/settings/fiscal_year.php';

-- ===== H01 Task 2: เปิดเมนู "รายงานรายเดือน" (แผนสุดท้ายของเฟส 5 ทั้งเฟส) =====
-- id 52 เป็นโครงที่ A07 Task 2 วางไว้ (is_active=0) ชี้ไปที่ pm/report/monthly.php
-- H01 Task 2 สร้างไฟล์จริงแล้ว จึงเปิดใช้งาน
UPDATE `nav_items` SET `is_active` = 1 WHERE `id` = 52 AND `url` = 'pm/report/monthly.php';

-- ขยายความกว้าง permission_code รองรับ OR permissions (คั่นด้วย "|")
ALTER TABLE `nav_items` MODIFY COLUMN `permission_code` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL;

-- เพิ่มเมนูอนุมัติใบเบิก และจ่ายของตามใบเบิก (ให้ approver/dept_head/store_officer เข้าถึงได้จาก sidebar)
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(18, 10, 'inventory', 'อนุมัติใบเบิก', 'fa-solid fa-stamp', 'pm/inventory/requisition_approve.php', 'inventory.requisition.approve', 32, 1),
(19, 10, 'inventory', 'จ่ายของตามใบเบิก', 'fa-solid fa-box-open', 'pm/inventory/requisition_issue.php', 'inventory.requisition.issue', 33, 1);

-- อัปเดต permission_code ของเมนูให้รองรับทั้งผู้ปฏิบัติและผู้อนุมัติ/ผู้ดู
UPDATE `nav_items` SET `permission_code` = 'asset.asset.view|asset.depreciation.run' WHERE `id` = 21 AND `url` = 'pm/asset/depreciation.php';
UPDATE `nav_items` SET `permission_code` = 'asset.asset.manage|asset.disposal.approve' WHERE `id` = 23 AND `url` = 'pm/asset/disposal.php';
UPDATE `nav_items` SET `permission_code` = 'procurement.plan.view|procurement.plan.approve' WHERE `id` = 31 AND `url` = 'pm/procurement/plan.php';
UPDATE `nav_items` SET `permission_code` = 'procurement.request.create|procurement.request.approve' WHERE `id` = 32 AND `url` = 'pm/procurement/request.php';
UPDATE `nav_items` SET `permission_code` = 'contract.contract.view|contract.contract.manage' WHERE `id` = 41 AND `url` = 'pm/contract/contract.php';
UPDATE `nav_items` SET `permission_code` = 'report.audit.view|report.audit.manage' WHERE `id` = 53 AND `url` = 'pm/report/audit.php';

-- ===== Multi-Warehouse Upgrade: โอนวัสดุระหว่างคลัง & ตั้งค่าคลังและสิทธิ์ประจำคลัง =====
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(68, 10, 'inventory', 'โอนวัสดุระหว่างคลัง', 'fa-solid fa-right-left', 'pm/inventory/transfer.php', 'inventory.requisition.issue|inventory.requisition.create', 22, 1),
(69, 10, 'inventory', 'ตั้งค่าคลังวัสดุ', 'fa-solid fa-warehouse', 'pm/inventory/warehouses.php', 'inventory.material.manage', 45, 1);

-- ===== Asset Lifecycle 2.0 & Inventory 2.0 Modules (Modules A, D, E, F) =====
INSERT IGNORE INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(70, 20, 'asset',     'โอนย้ายครุภัณฑ์',              'fa-solid fa-people-carry-box',    'pm/asset/transfer.php',         'asset.asset.view|asset.asset.manage',                       25, 1),
(71, 20, 'asset',     'ยืม-คืนครุภัณฑ์และ Home-Ward',  'fa-solid fa-hand-holding-medical','pm/asset/loan.php',             'asset.asset.view|asset.asset.manage',                       28, 1),
(72, 20, 'asset',     'ประกันและสัญญา MA',             'fa-solid fa-shield-halved',       'pm/asset/service_contract.php', 'asset.asset.view|asset.asset.manage',                       35, 1),
(73, 20, 'asset',     'รถพยาบาล EMS และเชื้อเพลิง',    'fa-solid fa-truck-medical',       'pm/asset/vehicle_ems.php',      'asset.asset.view|asset.asset.manage|repair.repair.create',  40, 1),
(74, 10, 'inventory', 'ตัดจำหน่ายวัสดุเสื่อมสภาพ',     'fa-solid fa-trash-can-arrow-up',  'pm/inventory/disposal.php',     'inventory.material.view|inventory.material.manage',         42, 1);
