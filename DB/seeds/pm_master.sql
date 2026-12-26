-- DB/seeds/pm_master.sql — ข้อมูลตั้งต้นของตารางข้อมูลหลัก (A06)
-- Run: mysql -u root knhre < DB/seeds/pm_master.sql
-- ทุกคำสั่งใช้ INSERT IGNORE — รันซ้ำได้ปลอดภัย ไม่ทับแถวที่แก้ไขผ่านหน้าจัดการแล้ว

-- ===== หมวดวัสดุ (material_categories) อิงตามที่หน่วยงานสาธารณสุขใช้จริง =====
INSERT IGNORE INTO `material_categories` (`code`, `name_th`, `sort_order`) VALUES
('office',    'วัสดุสำนักงาน',              10),
('medical',   'วัสดุการแพทย์',              20),
('pharma',    'วัสดุเวชภัณฑ์มิใช่ยา',        30),
('lab',       'วัสดุวิทยาศาสตร์และการแพทย์', 40),
('computer',  'วัสดุคอมพิวเตอร์',           50),
('electric',  'วัสดุไฟฟ้าและวิทยุ',          60),
('household', 'วัสดุงานบ้านงานครัว',        70),
('fuel',      'วัสดุเชื้อเพลิงและหล่อลื่น',   80),
('construct', 'วัสดุก่อสร้าง',              90),
('other',     'วัสดุอื่น ๆ',               100),
('drug',      'ยาแผนปัจจุบัน',              5),
('thai_herb', 'ยาสมุนไพรและแพทย์แผนไทย',     8),
('dental',    'วัสดุทันตกรรม',              25);

-- ===== หน่วยนับ (units) — หน่วยที่ใช้จริงในงานพัสดุโรงพยาบาล =====
INSERT IGNORE INTO `units` (`code`, `name_th`, `sort_order`) VALUES
('piece',   'ชิ้น',    10),
('item',    'อัน',    20),
('box',     'กล่อง',   30),
('bottle',  'ขวด',    40),
('pack',    'ห่อ',    50),
('set',     'ชุด',    60),
('sheet',   'แผง',    70),
('tube',    'หลอด',   80),
('roll',    'ม้วน',   90),
('ream',    'รีม',   100),
('gallon',  'แกลลอน', 110),
('bag',     'ถุง',   120),
('pair',    'คู่',   130),
('unit',    'เครื่อง', 140),
('can',     'กระป๋อง', 150),
('tablet',  'เม็ด',   160),
('capsule', 'แคปซูล',  170),
('vial',    'ไวอัล',   180),
('ampoule', 'แอมพูล',  190),
('test',    'เทสต์',   200);

-- ===== แหล่งเงิน (funding_sources) =====
INSERT IGNORE INTO `funding_sources` (`code`, `name_th`, `sort_order`) VALUES
('budget',   'เงินงบประมาณ',       10),
('revenue',  'เงินบำรุง',          20),
('donation', 'เงินบริจาค',         30),
('nhso',     'เงินกองทุน สปสช.',    40),
('central',  'งบกลาง',            50),
('other',    'แหล่งเงินอื่น',       60);

-- ===== หมวดครุภัณฑ์ (asset_categories) =====
-- รหัสต้องตรงกับค่า enum เดิมในคอลัมน์ assets.category เป๊ะ ๆ (อ่านค่าจริงด้วย
-- SHOW COLUMNS FROM assets LIKE 'category' ก่อนเขียนไฟล์นี้ — ห้ามเดาจากความจำ)
-- ค่าที่อ่านได้ 12 ค่า:
--   computer, office, vehicle, medical, durable, structure, construction,
--   agriculture, electrical_radio, kitchen, advertising, other
-- เฟส 2 จะแปลงคอลัมน์นี้เป็น FK มาที่ตารางนี้ รหัสไม่ตรงจะแปลงไม่ได้
INSERT IGNORE INTO `asset_categories` (`code`, `name_th`, `sort_order`, `default_life_years`, `default_salvage_rate`) VALUES
('computer',         'ครุภัณฑ์คอมพิวเตอร์',        10, 5,  0.00),
('office',           'ครุภัณฑ์สำนักงาน',           20, 8,  0.00),
('vehicle',          'ครุภัณฑ์ยานพาหนะและขนส่ง',    30, 10, 10.00),
('medical',          'ครุภัณฑ์การแพทย์',           40, 10, 0.00),
('durable',          'ครุภัณฑ์งานบ้านงานครัว',       50, 8,  0.00),
('structure',        'ครุภัณฑ์โรงงาน',             60, 15, 0.00),
('construction',     'ครุภัณฑ์ก่อสร้าง',            70, 15, 0.00),
('agriculture',      'ครุภัณฑ์การเกษตร',           80, 8,  0.00),
('electrical_radio', 'ครุภัณฑ์ไฟฟ้าและวิทยุ',       90, 8,  0.00),
('kitchen',          'ครุภัณฑ์งานบ้านงานครัว (ครัว)', 100, 8,  0.00),
('advertising',      'ครุภัณฑ์โฆษณาและเผยแพร่',      110, 8,  0.00),
('other',            'ครุภัณฑ์อื่น ๆ',              120, 5,  0.00);

-- ===== ผู้ลงนาม (org_signatories) =====
-- fullname และ position_title ส่วนใหญ่เว้นว่างให้ผู้ดูแลกรอกเองผ่านหน้าจัดการ
-- ยกเว้น position_title ที่ใส่ค่าเริ่มต้นตามตำแหน่งไว้ล่วงหน้า
INSERT IGNORE INTO `org_signatories` (`role_code`, `fullname`, `position_title`, `sort_order`) VALUES
('director',    '', 'ผู้อำนวยการโรงพยาบาล',       10),
('deputy',      '', 'รองผู้อำนวยการฝ่ายบริหาร',    20),
('head_supply', '', 'หัวหน้ากลุ่มงานพัสดุ',        30),
('officer',     '', 'เจ้าหน้าที่พัสดุ',            40);
