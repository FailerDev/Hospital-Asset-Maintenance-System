-- DB/seeds/pm_rbac.sql — ข้อมูลตั้งต้นของระบบสิทธิ์ (RBAC v2)
-- รันซ้ำได้ปลอดภัย: ใช้ INSERT IGNORE ทุกจุด
-- Run: "/c/Program Files/MariaDB 10.11/bin/mysql.exe" -u root knhre < DB/seeds/pm_rbac.sql

-- ---------- permissions ----------
INSERT IGNORE INTO `permissions` (`code`, `module`, `label_th`, `sort_order`) VALUES
-- แกนกลาง
('core.index.view',               'core',        'เข้าหน้าหลัก',                        10),
('core.profile.view',             'core',        'ดูและแก้ไขโปรไฟล์ตนเอง',              20),
('core.scan.use',                 'core',        'สแกน QR ครุภัณฑ์',                    30),
-- ครุภัณฑ์
('asset.asset.view',              'asset',       'ดูทะเบียนครุภัณฑ์',                   100),
('asset.asset.manage',            'asset',       'เพิ่ม แก้ไข ลบ ครุภัณฑ์',              110),
('asset.depreciation.run',        'asset',       'คำนวณค่าเสื่อมราคา',                  120),
('asset.count.manage',            'asset',       'ตรวจนับครุภัณฑ์ประจำปี',              130),
('asset.disposal.approve',        'asset',       'อนุมัติการจำหน่ายพัสดุ',              140),
-- งานซ่อม
('repair.repair.create',          'repair',      'แจ้งซ่อม',                            200),
('repair.repair.view_own',        'repair',      'ดูรายการแจ้งซ่อมของตนเอง',            210),
('repair.repair.manage',          'repair',      'รับงานและจัดการงานซ่อม',              220),
-- คลังวัสดุ
('inventory.material.view',       'inventory',   'ดูทะเบียนวัสดุและยอดคงเหลือ',         300),
('inventory.material.manage',     'inventory',   'เพิ่ม แก้ไข ลบ วัสดุ',                 310),
('inventory.receipt.create',      'inventory',   'รับวัสดุเข้าคลัง',                     320),
('inventory.requisition.create',  'inventory',   'สร้างใบเบิกวัสดุ',                     330),
('inventory.requisition.approve', 'inventory',   'อนุมัติใบเบิกวัสดุ',                   340),
('inventory.requisition.issue',   'inventory',   'จ่ายวัสดุตามใบเบิก',                   350),
('inventory.period.close',        'inventory',   'ปิดงวดบัญชีวัสดุ',                     360),
-- จัดซื้อจัดจ้าง
('procurement.plan.view',         'procurement', 'ดูแผนจัดซื้อจัดจ้าง',                 400),
('procurement.plan.approve',      'procurement', 'อนุมัติแผนจัดซื้อจัดจ้าง',            410),
('procurement.request.create',    'procurement', 'สร้างรายงานขอซื้อขอจ้าง',             420),
('procurement.request.approve',   'procurement', 'อนุมัติรายงานขอซื้อขอจ้าง',           430),
('procurement.vendor.manage',     'procurement', 'จัดการทะเบียนผู้ขาย',                 440),
('procurement.committee.manage',  'procurement', 'แต่งตั้งคณะกรรมการ',                  450),
-- สัญญาและตรวจรับ
('contract.contract.view',        'contract',    'ดูทะเบียนสัญญาและงวดงาน',             495),
('contract.contract.manage',      'contract',    'จัดการสัญญาและใบสั่งซื้อ',            500),
('contract.guarantee.manage',     'contract',    'จัดการหลักประกัน',                    510),
('contract.inspection.perform',   'contract',    'ตรวจรับพัสดุ',                        520),
('contract.disbursement.submit',  'contract',    'ตั้งเบิกค่าจ้างเหมา',                 530),
-- เอกสารและรายงาน
('document.template.manage',      'document',    'จัดการแบบฟอร์มเอกสาร',                600),
('document.generate',             'document',    'ออกเอกสารราชการ',                     610),
('report.dashboard.view',         'report',      'ดูแดชบอร์ดและรายงานสรุป',             700),
('report.cost.view',              'report',      'ดูรายงานค่าใช้จ่าย',                  710),
('report.audit.view',             'report',      'ดูชุดตรวจ สตง. และ ว.804',            720),
('report.audit.manage',           'report',      'บันทึกผลชุดตรวจ สตง. และ ว.804',      725),
-- ระบบ
('system.user.manage',            'system',      'จัดการผู้ใช้และสิทธิ์',                800),
('system.settings.manage',        'system',      'ตั้งค่าระบบ',                         810),
('system.audit.view',             'system',      'ดูบันทึกการใช้งาน',                   820);

-- ---------- roles ----------
INSERT IGNORE INTO `roles` (`code`, `name_th`, `description`, `is_system`, `sort_order`) VALUES
('admin',          'ผู้ดูแลระบบ',             'เข้าถึงได้ทุกส่วนของระบบ',                     1, 10),
('supply_head',    'หัวหน้าเจ้าหน้าที่พัสดุ',  'สร้าง จัดการ และอนุมัติงานพัสดุได้ทุกโมดูล (ครุภัณฑ์ คลังวัสดุ จัดซื้อจัดจ้าง สัญญา เอกสาร รายงาน) รวมถึงปิดงวดบัญชีวัสดุ', 1, 20),
('supply_officer', 'เจ้าหน้าที่พัสดุ',         'สร้างและแก้ไขงานพัสดุได้ แต่อนุมัติไม่ได้',     1, 30),
('store_officer',  'เจ้าหน้าที่คลัง',          'รับเข้าและจ่ายวัสดุ',                          1, 40),
('inspector',      'กรรมการตรวจรับ',           'ตรวจรับพัสดุตามที่ได้รับแต่งตั้ง',             1, 50),
('approver',       'ผู้อนุมัติ',               'อนุมัติและดูรายงาน แต่ไม่แก้ไขข้อมูล',         1, 60),
('dept_head',      'หัวหน้าหน่วยงาน',          'เบิกวัสดุและอนุมัติใบเบิกของหน่วยงานตนเอง',    1, 70),
('technician',     'ช่างซ่อม',                 'รับงานและจัดการงานซ่อม',                       1, 80),
('staff',          'ผู้ใช้ทั่วไป',             'แจ้งซ่อมและขอเบิกวัสดุ',                       1, 90);

-- INSERT IGNORE ด้านบนจะไม่ทับแถว supply_head ที่เคยถูกสร้างไว้แล้วจากการรัน seed ชุดก่อนหน้า
-- (ซึ่งตอนนั้น description ยังเป็นข้อความเดิมที่ไม่ตรงกับสิทธิ์จริง) จึงต้อง UPDATE เฉพาะคอลัมน์
-- description ตรงนี้ให้เป็นปัจจุบันเสมอ ไม่ว่าฐานข้อมูลจะเพิ่งสร้างใหม่หรือเคยรัน seed มาก่อน
-- คำสั่งนี้ไม่เพิ่มแถวและไม่กระทบสิทธิ์ใด ๆ (ดูเหตุผลของสิทธิ์ที่ role_permissions ของ supply_head)
UPDATE `roles` SET `description` = 'สร้าง จัดการ และอนุมัติงานพัสดุได้ทุกโมดูล (ครุภัณฑ์ คลังวัสดุ จัดซื้อจัดจ้าง สัญญา เอกสาร รายงาน) รวมถึงปิดงวดบัญชีวัสดุ'
WHERE `code` = 'supply_head';

-- ---------- role_permissions ----------
-- admin ได้ทุก permission ด้วย scope กว้างสุด
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r CROSS JOIN `permissions` p WHERE r.code = 'admin';

-- ทุกบทบาทได้สิทธิ์พื้นฐาน
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE p.code IN ('core.index.view','core.profile.view','core.scan.use');

-- staff: แจ้งซ่อมและเบิกวัสดุ เห็นเฉพาะของตนเอง
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'own' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'staff'
  AND p.code IN ('repair.repair.create','repair.repair.view_own','inventory.requisition.create');

-- technician: งานซ่อมเต็มรูปแบบ บวกครุภัณฑ์และแดชบอร์ด (แทน editor เดิม)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'technician'
  AND p.code IN ('repair.repair.create','repair.repair.view_own','repair.repair.manage',
                 'asset.asset.view','asset.asset.manage',
                 'report.dashboard.view','report.cost.view');

-- dept_head: ของตนเองสำหรับการขอ และของหน่วยงานสำหรับการอนุมัติ
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'own' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'dept_head'
  AND p.code IN ('repair.repair.create','repair.repair.view_own','inventory.requisition.create');
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'department' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'dept_head'
  AND p.code IN ('inventory.requisition.approve','inventory.material.view');

-- store_officer: คลังวัสดุ
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'store_officer'
  AND p.code IN ('inventory.material.view','inventory.material.manage',
                 'inventory.receipt.create','inventory.requisition.issue');

-- supply_officer: สร้างและแก้ไขได้ทุกโมดูลพัสดุ แต่ไม่มีสิทธิ์อนุมัติ
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'supply_officer'
  AND p.code IN ('asset.asset.view','asset.asset.manage','asset.count.manage',
                 'inventory.material.view','inventory.material.manage','inventory.receipt.create',
                 'procurement.plan.view','procurement.request.create','procurement.vendor.manage',
                 'procurement.committee.manage',
                 'contract.contract.manage','contract.guarantee.manage','contract.disbursement.submit',
                 'document.generate','report.dashboard.view','report.cost.view','report.audit.manage');

-- supply_head: ทุกอย่างในโมดูลพัสดุ รวมสิทธิ์อนุมัติและปิดงวด
--
-- หมายเหตุ (2026-09-11): การให้สิทธิ์แบบกว้างด้วย p.module IN (...) ด้านล่างนี้เป็นความตั้งใจ
-- และผ่านการอนุมัติจากเจ้าของผลิตภัณฑ์ (product owner) แล้วว่าถูกต้อง — หัวหน้าเจ้าหน้าที่พัสดุ
-- ตัวจริงต้องสร้างเอกสารได้ด้วย ไม่ใช่แค่อนุมัติ จึงตั้งใจให้ทั้ง .create และ .approve ของงาน
-- เดียวกันอยู่ในบทบาทเดียวกัน (เช่น inventory.requisition.create คู่กับ .approve,
-- procurement.request.create คู่กับ .approve) การควบคุมแยกหน้าที่ (separation of duties) ของ
-- บทบาทนี้ — ห้ามผู้ใช้อนุมัติเอกสารที่ตนเองเป็นผู้สร้าง — จะถูกบังคับใช้ที่ชั้นแอปพลิเคชัน
-- (application layer) ไม่ใช่ในข้อมูลชุดนี้ บทบาท dept_head ก็อาศัยกลไกควบคุมชั้นแอปพลิเคชัน
-- เดียวกันนี้เช่นกัน
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'supply_head'
  AND p.module IN ('asset','inventory','procurement','contract','document','report');

-- inspector: ตรวจรับ พร้อมสิทธิ์ดูข้อมูลที่จำเป็นต่อการตรวจ (อ่านอย่างเดียวสำหรับสัญญา เพื่อแยกหน้าที่ SoD)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'inspector'
  AND p.code IN ('contract.inspection.perform','contract.contract.view',
                 'asset.asset.view','inventory.material.view');

-- approver: ทุกสิทธิ์ที่ลงท้ายด้วย .approve บวกรายงานแบบดูเท่านั้น (ไม่รวม report.audit.manage)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'approver'
  AND (p.code LIKE '%.approve' OR (p.module = 'report' AND p.code <> 'report.audit.manage'));

DELETE rp FROM `role_permissions` rp
JOIN `roles` r ON r.id = rp.role_id
JOIN `permissions` p ON p.id = rp.permission_id
WHERE r.code = 'approver' AND p.code = 'report.audit.manage';

-- ---------- page_permissions ----------
-- ค่าเริ่มต้นคือปฏิเสธ: หน้าที่ไม่มีแถวในตารางนี้จะเข้าไม่ได้
-- ชุดนี้ถอดมาจาก whitelist เดิมใน src/init.php เพื่อให้พฤติกรรมของหน้าเก่าเหมือนเดิมทุกประการ
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('logout.php',                  NULL,                     1, 'ต้องออกจากระบบได้เสมอ'),
('twofa_setup.php',             NULL,                     1, 'ก่อนเข้าสู่ระบบสมบูรณ์'),
('twofa_verify.php',            NULL,                     1, 'ก่อนเข้าสู่ระบบสมบูรณ์'),
('index.php',                   'core.index.view',        0, NULL),
('profile.php',                 'core.profile.view',      0, NULL),
('scan.php',                    'core.scan.use',          0, NULL),
('scan_qr.php',                 'core.scan.use',          0, NULL),
('my_repairs.php',              'repair.repair.view_own', 0, NULL),
('repair.php',                  'repair.repair.create',   0, NULL),
('repair_print.php',            'repair.repair.view_own', 0, NULL),
('repair_print_external.php',   'repair.repair.view_own', 0, NULL),
('repair_list.php',             'repair.repair.manage',   0, NULL),
('repair_export.php',           'repair.repair.manage',   0, NULL),
('pm_schedule.php',             'repair.repair.manage',   0, NULL),
('repair_cost_report.php',      'report.cost.view',       0, NULL),
('dashboard.php',               'report.dashboard.view',  0, NULL),
('print.php',                   'report.dashboard.view',  0, NULL),
('export.php',                  'report.dashboard.view',  0, NULL),
('asset_list.php',              'asset.asset.view',       0, NULL),
('asset_qr.php',                'asset.asset.view',       0, NULL),
('asset_form.php',              'asset.asset.manage',     0, NULL),
('download_template.php',       'asset.asset.manage',     0, NULL),
('users.php',                   'system.user.manage',     0, NULL),
('user_action.php',             'system.user.manage',     0, NULL),
('departments.php',             'system.settings.manage', 0, NULL),
('settings.php',                'system.settings.manage', 0, NULL),
('security.php',                'system.settings.manage', 0, NULL),
('upgrade.php',                 'system.settings.manage', 0, NULL),
('setup.php',                   'system.settings.manage', 0, NULL),
('audit_log.php',               'system.audit.view',      0, NULL);

-- ---------- A05: หน้าดาวน์โหลดไฟล์แนบ ----------
-- A07: page ใช้ path เทียบกับ public/ (ไม่ใช่ basename ล้วน ๆ) เพราะหน้านี้อยู่ใต้ public/pm/
-- เพื่อไม่ให้ชนกับไฟล์ชื่อเดียวกันในโฟลเดอร์อื่นในอนาคต — ดู currentPageKey() ใน permission.php
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/attachment.php', 'core.index.view', 0, 'ดาวน์โหลดไฟล์แนบ สิทธิ์ต่อไฟล์ตรวจในหน้าเอง');

-- ---------- A06 Task 3: หน้าจัดการข้อมูลหลักของระบบพัสดุ ----------
-- A07: page ใช้ path เทียบกับ public/ ด้วยเหตุผลเดียวกับข้างบน (อยู่ใต้ public/pm/settings/)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/settings/master.php', 'system.settings.manage', 0, 'จัดการข้อมูลหลักของระบบพัสดุ');

-- ---------- A07 Task 4: หน้าแรกของระบบพัสดุ ----------
-- ต้องลงทะเบียนเป็น "pm/index.php" (path เทียบกับ public/) ไม่ใช่ basename "index.php" เฉย ๆ
-- มิเช่นนั้นจะชนกับหน้าแรกเดิมของระบบแจ้งซ่อม (public/index.php) ที่ลงทะเบียนไว้แล้วด้านบน
-- — นี่คือเหตุผลที่ A07 Task 1 (currentPageKey() คำนวณ path เต็ม) ต้องทำเสร็จก่อนหน้านี้
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/index.php', 'core.index.view', 0, 'หน้าแรกระบบพัสดุ');

-- ---------- A08 Task 2: หน้าสุขภาพระบบและการเติบโตของข้อมูล ----------
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/settings/health.php', 'system.settings.manage', 0, 'สุขภาพระบบและการเติบโตของข้อมูล');

-- ---------- A08 Task 3: หน้าจัดการปีงบประมาณ ----------
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/settings/fiscal_year.php', 'system.settings.manage', 0, 'จัดการปีงบประมาณ');

-- ---------- B02 Task 2: หน้าทะเบียนวัสดุ ----------
-- A07: page ใช้ path เทียบกับ public/ ด้วยเหตุผลเดียวกับข้างบน (อยู่ใต้ public/pm/inventory/)
-- ระวังอย่าสับสนกับ nav_items.url เดิม ('pm/inventory/material.php' เอกพจน์ ยังปิดใช้งานอยู่
-- ในตาราง nav_items) — หน้าเว็บจริงของ B02 คือ "materials.php" (พหูพจน์) ตามที่ระบุใน brief
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/inventory/materials.php', 'inventory.material.view', 0, 'ทะเบียนวัสดุ');

-- ---------- B02 Task 3: ฟอร์มบันทึกใบรับเข้า และหน้าแสดงใบรับเข้า ----------
-- A07: page ใช้ path เทียบกับ public/ ด้วยเหตุผลเดียวกับข้างบน (อยู่ใต้ public/pm/inventory/)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/inventory/receive.php', 'inventory.receipt.create', 0, 'บันทึกใบรับวัสดุเข้าคลัง'),
('pm/inventory/receive_view.php', 'inventory.material.view', 0, 'ดูใบรับวัสดุที่บันทึกแล้ว');

-- ---------- B02 Task 4: หน้าแรกคลังวัสดุ ----------
-- A07: page ใช้ path เทียบกับ public/ ด้วยเหตุผลเดียวกับข้างบน (อยู่ใต้ public/pm/inventory/)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/inventory/index.php', 'inventory.material.view', 0, 'หน้าแรกคลังวัสดุ');

-- ---------- B03 Task 3: หน้าจอขอเบิกและดูใบเบิก ----------
-- A07: page ใช้ path เทียบกับ public/ ด้วยเหตุผลเดียวกับข้างบน (อยู่ใต้ public/pm/inventory/)
-- ทั้งสองหน้าใช้สิทธิ์เดียวกัน (inventory.requisition.create) เป็นยามระดับหน้า — การตรวจว่า
-- "ดูใบเบิกฉบับนี้ได้ไหม" (ต่อเอกสาร) เป็นคนละชั้น ตรวจแยกด้วย canViewRequisition() ในหน้าเว็บเอง
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/inventory/requisition.php', 'inventory.requisition.create', 0, 'ขอเบิกวัสดุ + รายการของฉัน'),
('pm/inventory/requisition_view.php', 'inventory.requisition.create', 0, 'ดูรายละเอียดใบเบิก');

-- ---------- B03 Task 4: หน้าจออนุมัติใบเบิกวัสดุ ----------
-- A07: page ใช้ path เทียบกับ public/ ด้วยเหตุผลเดียวกับข้างบน (อยู่ใต้ public/pm/inventory/)
-- สิทธิ์ inventory.requisition.approve เป็นทั้งยามระดับหน้าและสิทธิ์ที่ scopeFilter() ใช้กรอง
-- รายการรออนุมัติในหน้านั้นเอง (ดูคอมเมนต์หัวไฟล์ requisition_approve.php)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/inventory/requisition_approve.php', 'inventory.requisition.approve', 0, 'อนุมัติใบเบิกวัสดุ');

-- ---------- B03 Task 5: หน้าจอจ่ายของตามใบเบิกที่อนุมัติแล้ว ----------
-- A07: page ใช้ path เทียบกับ public/ ด้วยเหตุผลเดียวกับข้างบน (อยู่ใต้ public/pm/inventory/)
-- สิทธิ์ inventory.requisition.issue เป็นทั้งยามระดับหน้าและสิทธิ์ที่ requisitionList()/issueRequisition()
-- ตรวจอีกชั้นภายในโมดูลเอง (ดูคอมเมนต์หัวไฟล์ requisition_issue.php)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/inventory/requisition_issue.php', 'inventory.requisition.issue', 0, 'จ่ายวัสดุตามใบเบิกที่อนุมัติแล้ว');

-- ---------- B04 Task 3: หน้าจอคืนวัสดุ ----------
-- A07: page ใช้ path เทียบกับ public/ ด้วยเหตุผลเดียวกับข้างบน (อยู่ใต้ public/pm/inventory/)
-- return.php ใช้สิทธิ์เดียวกับ receive.php (inventory.receipt.create) เพราะทั้งคู่คือ "แก้ไขยอด
-- คงคลังทางเข้า" ในมุมมองสิทธิ์ (รับเข้า/คืนเข้า) — return_view.php ใช้ inventory.material.view
-- เหมือน receive_view.php/requisition_view.php ทุกประการ (ดูรายละเอียดในโมดูล)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/inventory/return.php', 'inventory.receipt.create', 0, 'คืนวัสดุกลับเข้าคลัง'),
('pm/inventory/return_view.php', 'inventory.material.view', 0, 'ดูใบคืนวัสดุ');

-- ---------- B04 Task 4: หน้าจอตรวจนับสต็อก ----------
-- A07: page ใช้ path เทียบกับ public/ ด้วยเหตุผลเดียวกับข้างบน (อยู่ใต้ public/pm/inventory/)
-- count.php ใช้ inventory.material.manage (ไม่ใช่ .view) เพราะหน้านี้ "แก้ไข" ยอดคงคลังจริง
-- (เริ่มรอบ/กรอกผลนับ/ปิดรอบซึ่งปรับยอดผ่าน postLedger()) — count_view.php ใช้ .view เหมือน
-- return_view.php/requisition_view.php ทุกประการ เพราะเป็นแค่การดูผลรอบที่ปิดแล้ว
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/inventory/count.php', 'inventory.material.manage', 0, 'เริ่มและกรอกผลตรวจนับสต็อก'),
('pm/inventory/count_view.php', 'inventory.material.view', 0, 'ดูผลตรวจนับสต็อก'),
-- ---------- B05 Task 4: หน้าจอบัญชีวัสดุรายเดือน + ปิดงวด ----------
-- ledger.php ใช้ inventory.material.view (ไม่ใช่ .manage) เพราะหน้านี้เป็นหน้า "ดู" รายงานเป็นหลัก
-- ต่อให้ไม่มีสิทธิ์ inventory.period.close ก็ยังเข้ามาดูตัวเลขรายเดือนได้ — ปุ่มปิดงวด/เปิดงวดคืน
-- ถูกซ่อน/ป้องกันแยกด้วย can()/requirePermission('inventory.period.close') ในตัวไฟล์เองอีกชั้น
-- (permission นี้ถูกสร้างไว้แล้วตั้งแต่ A02 พร้อมมอบให้บทบาท admin/supply_head แล้ว ไม่ต้องเพิ่มที่นี่)
('pm/inventory/ledger.php', 'inventory.material.view', 0, 'ดูบัญชีเดินสะพัดวัสดุรายเดือน + ปิดงวด');

-- ---------- C01 Task 3: หน้าจอค่าเสื่อมราคาครุภัณฑ์ ----------
-- depreciation.php ใช้ asset.asset.view (ไม่ใช่ .run) เพราะหน้านี้เป็นหน้า "ดู" ประวัติค่าเสื่อม/
-- book value เป็นหลัก ต่อให้ไม่มีสิทธิ์ asset.depreciation.run ก็ยังเข้ามาดูตัวเลขได้ — ปุ่ม
-- "คำนวณค่าเสื่อมปีงบนี้" ถูกซ่อน/ป้องกันแยกด้วย can()/requirePermission('asset.depreciation.run')
-- ในตัวไฟล์เองอีกชั้น (permission นี้ถูกสร้างไว้แล้วตั้งแต่ A02 พร้อมมอบให้บทบาท admin/supply_head แล้ว)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/asset/depreciation.php', 'asset.asset.view', 0, 'ดูค่าเสื่อมราคาครุภัณฑ์ + คำนวณค่าเสื่อม (ปุ่มคำนวณป้องกันด้วย asset.depreciation.run แยกอีกชั้น)');

-- ---------- C02 Task 3: หน้าจอตรวจนับครุภัณฑ์ประจำปี ----------
-- count.php ใช้ asset.count.manage (ไม่ใช่ .view) เพราะหน้านี้ "แก้ไข" ผลตรวจนับจริง (เริ่มรอบ/
-- กรอกผลนับ/ปิดรอบ) — count_view.php ใช้ asset.asset.view เหมือน depreciation.php/materials.php
-- ทุกประการ เพราะเป็นแค่การดูผลรอบที่ปิดแล้ว (ไม่มีการปรับยอด/แก้ทะเบียนครุภัณฑ์จริงในทั้งสองหน้า)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/asset/count.php', 'asset.count.manage', 0, 'เริ่มและกรอกผลตรวจนับครุภัณฑ์ประจำปี'),
('pm/asset/count_view.php', 'asset.asset.view', 0, 'ดูผลตรวจนับครุภัณฑ์ที่ปิดรอบแล้ว');

-- ---------- C03 Task 3: หน้าจอจำหน่ายพัสดุ (ยื่นขอ + ดู/อนุมัติ) ----------
-- ใช้ asset.asset.manage (กว้างกว่า asset.disposal.approve) เพราะหน้านี้เป็นสองโหมดในไฟล์เดียว
-- ตามรูปแบบ count.php ของ C02: โหมดยื่นขอต้องเปิดให้ผู้ถือ asset.asset.manage เข้าได้ (ไม่มีสิทธิ์
-- asset.disposal.create แยกต่างหาก — ดูบริบท C03 ว่าทำไมใช้สิทธิ์นี้ซ้ำแทนการเพิ่มสิทธิ์ใหม่)
-- ปุ่มอนุมัติ/ไม่อนุมัติจริงป้องกันด้วย requirePermission('asset.disposal.approve') แยกอีกชั้น
-- ในตัวไฟล์เอง (เหมือน count.php ป้องกันปุ่มปิดรอบด้วย requirePermission('asset.count.manage') ซ้ำ)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/asset/disposal.php', 'asset.asset.manage', 0, 'ยื่นขอจำหน่ายพัสดุ + ดู/อนุมัติคำขอ (ปุ่มอนุมัติป้องกันด้วย asset.disposal.approve แยกอีกชั้น)');

-- ---------- D01 Task 3: หน้าจอทะเบียนผู้ขาย + รายละเอียดผู้ขาย/ประวัติการประเมิน ----------
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/procurement/vendor.php', 'procurement.vendor.manage', 0, 'ทะเบียนผู้ขาย'),
('pm/procurement/vendor_view.php', 'procurement.vendor.manage', 0, 'ดูรายละเอียดผู้ขาย + ประวัติการประเมิน + บันทึกผลประเมินใหม่');

-- ---------- D02 Task 3: หน้าจอคำสั่งแต่งตั้งคณะกรรมการจัดซื้อจัดจ้าง ----------
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/procurement/committee.php', 'procurement.committee.manage', 0, 'คำสั่งแต่งตั้งคณะกรรมการจัดซื้อจัดจ้าง');

-- ---------- D03 Task 3: หน้าจอแผนจัดซื้อจัดจ้างประจำปี ----------
-- procurement.plan.view ทำหน้าที่ทั้งสร้าง+ดู (ดูบริบทแผน D03 ว่าทำไมใช้สิทธิ์นี้ซ้ำแทนการเพิ่ม
-- สิทธิ์ procurement.plan.create ใหม่) — ปุ่มอนุมัติ/ไม่อนุมัติจริงป้องกันด้วย
-- requirePermission('procurement.plan.approve') แยกอีกชั้นในตัวไฟล์เอง
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/procurement/plan.php', 'procurement.plan.view', 0, 'แผนจัดซื้อจัดจ้างประจำปี (สร้าง+ดู; อนุมัติป้องกันด้วย procurement.plan.approve แยกอีกชั้น)');

-- ---------- D04 Task 3: หน้าจอรายงานขอซื้อขอจ้าง ----------
-- procurement.request.create ทำหน้าที่ทั้งสร้าง+ดู (สิทธิ์นี้มีอยู่แล้วตรงตัวตั้งแต่ A02 ไม่ต้อง
-- ยืมสิทธิ์ .view เหมือน D03) — ปุ่มอนุมัติ/ไม่อนุมัติจริงป้องกันด้วย
-- requirePermission('procurement.request.approve') แยกอีกชั้นในตัวไฟล์เอง
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/procurement/request.php', 'procurement.request.create', 0, 'รายงานขอซื้อขอจ้าง (สร้าง+ดู; อนุมัติป้องกันด้วย procurement.request.approve แยกอีกชั้น)');

-- ---------- D05 Task 3: หน้าจอขอบเขตของงาน TOR ----------
-- ใช้ document.generate (ไม่ใช่สิทธิ์ตระกูล procurement.*) ตามที่ A07 วางเมนูนี้ไว้ตั้งใจ — ดูคอมเมนต์
-- หัวแผน D05 ว่าทำไม: เผื่อไว้สำหรับ "งานจัดทำเอกสารราชการ" ที่เฟส 5 จะขยายต่อด้วย template engine
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/procurement/tor.php', 'document.generate', 0, 'จัดทำเอกสารขอบเขตของงาน (TOR)');

-- ---------- C04 Task 2: หน้าจอรายละเอียดครุภัณฑ์ (แก้ไขข้อมูลค่าเสื่อม/แหล่งเงิน + ต้นทุนซ่อมสะสม) ----------
-- detail.php ใช้ asset.asset.view (ไม่ใช่ .manage) เพราะหน้านี้เป็นหน้า "ดู" รายละเอียดครุภัณฑ์เป็นหลัก
-- (ข้อมูลพื้นฐาน + book value + ประวัติค่าเสื่อม + สรุปต้นทุนซ่อมสะสม) ต่อให้ไม่มีสิทธิ์
-- asset.asset.manage ก็ยังเข้ามาดูได้ — ฟอร์มแก้ไขข้อมูลเพิ่มเติมถูกซ่อน/ป้องกันแยกด้วย
-- can()/requirePermission('asset.asset.manage') ในตัวไฟล์เองอีกชั้น (เหมือนรูปแบบของ
-- depreciation.php/count.php/disposal.php ทุกประการ)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/asset/detail.php', 'asset.asset.view', 0, 'ดูรายละเอียดครุภัณฑ์ + แก้ไขข้อมูลค่าเสื่อม/แหล่งเงิน + ต้นทุนซ่อมสะสม (แก้ไขจริงป้องกันด้วย asset.asset.manage แยกอีกชั้น)');

-- ---------- E01 Task 3: หน้าจอสัญญาและงวดงาน ----------
-- contract.contract.manage เป็นสิทธิ์เดียวทั้งสร้าง+จัดการ ไม่มีขั้นตอนอนุมัติแยก (สัญญาเป็นการ
-- บันทึกข้อตกลงที่รายงานขอซื้อขอจ้างอนุมัติไปแล้ว ไม่ใช่เอกสารที่ต้องอนุมัติซ้ำอีกชั้น)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/contract/contract.php', 'contract.contract.manage', 0, 'สัญญาและงวดงาน');

-- ---------- E02 Task 3: หน้าจอหลักประกันสัญญา ----------
-- contract.guarantee.manage เป็นสิทธิ์เดียวทั้งสร้าง+คืน+ริบ ไม่มีขั้นตอนอนุมัติแยก (state
-- transition ธรรมดา held -> returned/forfeited เหมือน committee.php ของ D02)
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/contract/guarantee.php', 'contract.guarantee.manage', 0, 'หลักประกันสัญญา');

-- ---------- E03 Task 4: หน้าจอตรวจรับพัสดุ ----------
-- contract.inspection.perform เป็นสิทธิ์เดียวครอบทุกการกระทำ (สร้าง/เพิ่มรายการ/ลงนามกรรมการ/
-- ปิดการตรวจรับ) เหมือน contract.contract.manage ของ E01 และ contract.guarantee.manage ของ E02
-- — permission code นี้ seed ไว้แล้วตั้งแต่ A02 (ดูบรรทัด 39 ของไฟล์นี้) ที่นี่เพิ่มแค่แถว
-- page_permissions ที่ผูกกับไฟล์หน้าจอจริงที่ Task 4 สร้างขึ้น
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/contract/inspection.php', 'contract.inspection.perform', 0, 'ตรวจรับพัสดุ');

-- ---------- E04 Task 3: หน้าจอตั้งเบิกจ่ายเงิน ----------
-- contract.disbursement.submit เป็นสิทธิ์เดียวทั้งสร้างและดู single-action ไม่มีขั้นตอนอนุมัติ
-- ในระบบนี้ (การอนุมัติเบิกจ่ายจริงเกิดในระบบการเงิน/GFMIS นอกขอบเขตโครงการ) — permission code
-- นี้ seed ไว้แล้วตั้งแต่ A02 ที่นี่เพิ่มแค่แถว page_permissions ที่ผูกกับไฟล์หน้าจอจริงที่
-- Task 3 สร้างขึ้น — แผนสุดท้ายของเฟส 4
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/contract/disbursement.php', 'contract.disbursement.submit', 0, 'ตั้งเบิกจ่ายเงิน');

-- ---------- F01 Task 4: หน้าจอจัดการแม่แบบเอกสาร ----------
-- document.template.manage เป็นสิทธิ์เดียวครอบทุกการกระทำ (สร้างแม่แบบ/แก้เนื้อหา WYSIWYG/
-- จัดการ placeholder fields/เปิดปิดใช้งาน) — permission code นี้ seed ไว้แล้วตั้งแต่ A02
-- (ถือโดย admin/supply_head เท่านั้น) ที่นี่เพิ่มแค่แถว page_permissions ที่ผูกกับไฟล์หน้าจอจริง
-- ที่ Task 4 สร้างขึ้น — แผนสุดท้ายของ F01
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/document/form.php', 'document.template.manage', 0, 'จัดการแม่แบบเอกสาร');

-- ---------- F02 Task 3: หน้าออกเอกสาร + แสดงผลพิมพ์ (ไม่มีเมนูชี้มา ไม่ต้องแตะ nav_items) ----------
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/document/generate.php', 'document.generate', 0, 'ออกเอกสารจากแม่แบบ (ปลายทางจากปุ่มพิมพ์ ไม่มีเมนู)'),
('pm/document/print.php', 'document.generate', 0, 'แสดงผล/พิมพ์เอกสารที่ออกแล้ว (ปลายทางจากปุ่มพิมพ์ ไม่มีเมนู)');

-- ---------- F03 Task 2: หน้าตรวจสอบเอกสารด้วย QR (ไม่มีเมนูชี้มา ล็อกอินอย่างเดียวพอ) ----------
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/document/verify.php', NULL, 1, 'ตรวจสอบเอกสารด้วย QR — ปลายทางจากกระดาษที่พิมพ์แล้ว ล็อกอินอย่างเดียวพอ ไม่ต้องมีสิทธิ์เฉพาะ');

-- ---------- G02 Task 1: หน้าจอชุดตรวจ สตง./ว.804 (แผนสุดท้ายของระบบชุดตรวจ สตง./ว.804 — G01-G02) ----------
-- permission_code นี้ (report.audit.view) seed ไว้แล้วตั้งแต่ A02 — ที่นี่เพิ่มแค่แถว
-- page_permissions ที่ผูกกับไฟล์หน้าจอจริงที่ G02 Task 1 สร้างขึ้น
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/report/audit.php', 'report.audit.view', 0, 'ชุดตรวจ สตง./ว.804');

-- ---------- H01 Task 2: หน้าจอรายงานรายเดือน (แผนสุดท้ายของเฟส 5 ทั้งเฟส) ----------
-- permission_code นี้ (report.cost.view) seed ไว้แล้วตั้งแต่ A02 — ที่นี่เพิ่มแค่แถว
-- page_permissions ที่ผูกกับไฟล์หน้าจอจริงที่ H01 Task 2 สร้างขึ้น
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/report/monthly.php', 'report.cost.view', 0, 'รายงานรายเดือน');

-- ---------- ย้ายผู้ใช้เดิมเข้าสู่บทบาทใหม่ (ประวัติ) ----------
-- การย้ายชุดนี้ทำงานเสร็จไปแล้วระหว่างแผน A03 ตอนที่ตาราง users ยังมีคอลัมน์ role อยู่
-- แผน A03 ได้ลบคอลัมน์ users.role ทิ้งไปหลังย้ายเสร็จ (user_roles เป็นแหล่งสิทธิ์เดียวแล้ว)
-- จึงไม่มี u.role ให้ query สี่คำสั่งเดิมได้อีกต่อไป เก็บไว้เป็นบันทึกการแมปเพื่อประวัติ:
--   users.role = 'admin'  → roles.code = 'admin'
--   users.role = 'editor' → roles.code = 'technician' และ 'supply_officer' (สองบทบาท)
--   users.role = 'user'   → roles.code = 'staff'
-- ผู้ใช้ใหม่นับจากนี้รับบทบาทผ่าน assignRoleByCode() ในโค้ด PHP โดยตรง ไม่ผ่าน seed นี้อีก

-- ---------- A08 Task 5: บัญชีตั้งต้นของการติดตั้งใหม่ต้องได้บทบาท admin ----------
-- DB/install.sql สร้างบัญชี username='admin' (id=1) ไว้เสมอในการติดตั้งใหม่ทุกครั้ง แต่ตั้งแต่
-- แผน A03 ลบคอลัมน์ users.role ออกไป user_roles จึงเป็นแหล่งสิทธิ์เดียว และสี่คำสั่ง "ย้ายผู้ใช้
-- เดิม" ด้านบนก็ทำงานไปแล้วครั้งเดียวตอน migrate ฐานเดิม (query กับ u.role ที่ไม่มีอยู่แล้วไม่ได้
-- อีกต่อไป) ถ้าไม่มีคำสั่งนี้ บัญชี admin ที่เพิ่งติดตั้งใหม่จะไม่มีแถวใน user_roules เลย แล้วจะไป
-- โดนคำสั่ง fallback ถัดไปด้านล่างจับให้เป็น 'staff' แทน — บทบาทที่ให้สิทธิ์น้อยที่สุด เปิดหน้า
-- ตั้งค่า/จัดการผู้ใช้ไม่ได้ และไม่มีทางแก้ไขสิทธิ์ตัวเองผ่านหน้าเว็บได้เลย ทำให้การติดตั้งใหม่
-- ใช้งานไม่ได้ตั้งแต่ต้น จึงต้องให้บทบาท admin แก่บัญชีนี้ไว้ก่อนที่ fallback จะรัน
-- ใช้ username='admin' แทน id=1 เพราะ username คืออัตลักษณ์ของบัญชีนี้ ส่วน id เป็นรายละเอียด
-- การ implement ที่ install.sql ในอนาคตอาจเปลี่ยนได้
INSERT IGNORE INTO `user_roles` (`user_id`, `role_id`)
SELECT u.id, r.id FROM `users` u JOIN `roles` r ON r.code = 'admin'
WHERE u.username = 'admin';

-- กันผู้ใช้ตกหล่น: users.role เป็น ENUM แต่ไม่มี NOT NULL จึงอาจเป็น NULL หรือค่าอื่นที่ไม่ตรงกับ
-- 'admin'/'editor'/'user' ทั้งสี่คำสั่งด้านบน ถ้าไม่ครอบไว้ ผู้ใช้กลุ่มนี้จะไม่มีแถวใน
-- user_roles เลย และแผน A03 ที่ให้ user_roles เป็นแหล่งสิทธิ์เดียวจะทำให้ผู้ใช้เหล่านี้เข้าใช้
-- งานหน้าไหนไม่ได้เลยแบบไม่มีข้อผิดพลาดให้เห็น จึงให้บทบาท staff ซึ่งเป็นบทบาทที่ให้สิทธิ์น้อย
-- ที่สุดเป็นค่าเริ่มต้นสำรอง (fallback) แทนการเดาบทบาทที่สูงกว่าให้กับค่าที่ไม่รู้จัก
INSERT IGNORE INTO `user_roles` (`user_id`, `role_id`)
SELECT u.id, r.id FROM `users` u JOIN `roles` r ON r.code = 'staff'
WHERE NOT EXISTS (SELECT 1 FROM `user_roles` ur WHERE ur.user_id = u.id);

-- ===== แก้บั๊กเดิม (ตั้งแต่ A07): เปลี่ยนชื่อไฟล์ pm.php -> pm_schedule.php =====
-- '/pm' ชนกับโฟลเดอร์ public/pm/ (ระบบพัสดุ) — .htaccess ตัด .php ออกจาก URL เสมอ ทำให้ Apache
-- DirectorySlash เจอว่า /pm ตรงกับโฟลเดอร์จริง แล้ว redirect ไป pm/index.php แทน ไม่มีทางเข้าถึง
-- pm.php ได้เลยทาง HTTP ตั้งแต่ A07 เพิ่มโฟลเดอร์ public/pm/ เข้ามา — INSERT IGNORE ด้านบนแก้ค่า
-- เริ่มต้นของการติดตั้งใหม่ไว้แล้ว แต่ฐานข้อมูลที่เคยรัน seed ชุดนี้มาก่อนยังมีแถวเดิม page='pm.php'
-- ค้างอยู่ ต้อง UPDATE แยกต่างหากเหมือนรูปแบบเดียวกับที่ DB/seeds/pm_nav.sql ใช้
UPDATE `page_permissions` SET `page` = 'pm_schedule.php' WHERE `page` = 'pm.php';

-- ---------- แยกหน้าตั้งค่าเอกสารราชการของระบบแจ้งซ่อมออกจากหน้าตั้งค่าระบบรวม ----------
-- เดิม "ตั้งค่าเอกสารราชการ" (document_form_prefix/director_name/...) อยู่ใน settings.php
-- ซึ่งต้องมีสิทธิ์ admin เต็ม (system.settings.manage) แม้ค่านี้ใช้แค่พิมพ์ใบงานขอซ่อม
-- ย้ายมาเป็นหน้าแยก repair_settings.php ใช้สิทธิ์ repair.repair.manage เหมือนหน้าอื่นในกลุ่ม
-- ระบบแจ้งซ่อม (repair_list.php ฯลฯ) เพื่อให้ผู้จัดการงานซ่อมที่ไม่ใช่ admin ตั้งค่าเองได้
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('repair_settings.php', 'repair.repair.manage', 0, 'ตั้งค่าเอกสารราชการของระบบแจ้งซ่อม (แยกจาก settings.php)'),
('api/test_telegram.php', 'system.settings.manage', 0, 'ทดสอบส่งข้อความแจ้งเตือน Telegram (เรียกจากหน้า settings ด้วย AJAX)'),
('api/test_moph_notify.php', 'system.settings.manage', 0, 'ทดสอบการเชื่อมต่อ MOPH Notify (เรียกจากหน้า settings ด้วย AJAX)');

-- ขยายความกว้าง permission_code รองรับ OR permissions (คั่นด้วย "|")
ALTER TABLE `page_permissions` MODIFY COLUMN `permission_code` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL;

-- ปลดล็อก RBAC deadlocks สำหรับบทบาทผู้อนุมัติ/คลัง/กรรมการตรวจรับ
UPDATE `page_permissions` SET `permission_code` = 'inventory.requisition.create|inventory.requisition.approve|inventory.requisition.issue|inventory.receipt.create|inventory.material.view' WHERE `page` = 'pm/inventory/requisition_view.php';
UPDATE `page_permissions` SET `permission_code` = 'asset.asset.manage|asset.disposal.approve|asset.asset.view' WHERE `page` = 'pm/asset/disposal.php';
UPDATE `page_permissions` SET `permission_code` = 'procurement.plan.view|procurement.plan.approve' WHERE `page` = 'pm/procurement/plan.php';
UPDATE `page_permissions` SET `permission_code` = 'procurement.request.create|procurement.request.approve|procurement.plan.view' WHERE `page` = 'pm/procurement/request.php';
UPDATE `page_permissions` SET `permission_code` = 'core.index.view' WHERE `page` = 'pm/contract/inspection.php';
UPDATE `page_permissions` SET `permission_code` = 'report.audit.view|report.audit.manage' WHERE `page` = 'pm/report/audit.php';

-- ===== Multi-Warehouse Upgrade: สิทธิ์ช่างเบิกอะไหล่ซ่อม + หน้าจัดการคลังและโอนระหว่างคลัง =====
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'technician'
  AND p.code IN ('inventory.material.view', 'inventory.requisition.create');

INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('pm/inventory/warehouses.php', 'inventory.material.manage', 0, 'ตั้งค่าคลังและสิทธิ์ประจำคลัง'),
('pm/inventory/warehouse.php',  'inventory.material.view',   0, 'พื้นที่ทำงานคลังวัสดุรายคลัง'),
('pm/inventory/transfer.php',   'inventory.requisition.issue|inventory.requisition.create', 0, 'โอนวัสดุระหว่างคลัง');

-- ===== Asset Lifecycle 2.0, Smart Repair 2.0 & Modules A–F Page Permissions =====
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('repair_locations.php',            'repair.repair.manage',                                      0, 'จุดติดตั้งและอาคารสถานที่ QR'),
('pm/asset/transfer.php',           'asset.asset.view|asset.asset.manage',                       0, 'โอนย้ายครุภัณฑ์ข้ามหน่วยงาน'),
('pm/asset/loan.php',               'asset.asset.view|asset.asset.manage',                       0, 'ยืม-คืนครุภัณฑ์และอุปกรณ์ Home-Ward'),
('pm/asset/service_contract.php',   'asset.asset.view|asset.asset.manage',                       0, 'คุมประกันครุภัณฑ์และสัญญา MA'),
('pm/asset/vehicle_ems.php',        'asset.asset.view|asset.asset.manage|repair.repair.create',  0, 'รถพยาบาลฉุกเฉิน EMS และสมุดคุมเชื้อเพลิง'),
('pm/inventory/disposal.php',       'inventory.material.view|inventory.material.manage',         0, 'ตัดจำหน่ายวัสดุเสื่อมสภาพและยืม-คืนเวชภัณฑ์');

-- ===== RBAC Hardening: contract.contract.view (แยกสิทธิ์ดูสัญญาสำหรับ inspector/approver) + จัดแนว page_permissions กับ nav_items =====
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code IN ('admin', 'supply_head', 'supply_officer', 'inspector', 'approver')
  AND p.code = 'contract.contract.view';

DELETE rp FROM `role_permissions` rp
JOIN `roles` r ON r.id = rp.role_id
JOIN `permissions` p ON p.id = rp.permission_id
WHERE r.code = 'inspector' AND p.code = 'contract.contract.manage';

UPDATE `page_permissions` SET `permission_code` = 'contract.contract.view|contract.contract.manage' WHERE `page` = 'pm/contract/contract.php';
UPDATE `page_permissions` SET `permission_code` = 'asset.asset.view|asset.depreciation.run' WHERE `page` = 'pm/asset/depreciation.php';
UPDATE `page_permissions` SET `permission_code` = 'asset.asset.manage|asset.disposal.approve' WHERE `page` = 'pm/asset/disposal.php';
UPDATE `page_permissions` SET `permission_code` = 'procurement.request.create|procurement.request.approve' WHERE `page` = 'pm/procurement/request.php';

-- ===== 3-Tier Enterprise Modular RBAC: หน้าจัดการบทบาทและสิทธิ์ =====
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('roles.php', 'system.user.manage', 0, 'จัดการบทบาทและสิทธิ์ (RBAC Matrix)');
