-- DB/seeds/pm_fiscal_docs.sql — ปีงบประมาณและชนิดเอกสาร
-- รันซ้ำได้ปลอดภัย ใช้ INSERT IGNORE ทุกจุด

-- ---------- fiscal_years ----------
-- วันที่เก็บเป็น ค.ศ. ปีงบ 2569 = 1 ต.ค. 2025 ถึง 30 ก.ย. 2026
INSERT IGNORE INTO `fiscal_years` (`year_be`, `date_start`, `date_end`, `status`, `is_current`) VALUES
(2568, '2024-10-01', '2025-09-30', 'closed', 0),
(2569, '2025-10-01', '2026-09-30', 'open',   1),
(2570, '2026-10-01', '2027-09-30', 'open',   0);

-- ---------- doc_types ----------
-- คำนำหน้าอิงตามที่หน่วยงานสาธารณสุขใช้จริง แก้ได้ผ่านหน้าตั้งค่าภายหลัง
INSERT IGNORE INTO `doc_types` (`code`, `label_th`, `prefix`, `module`, `sort_order`) VALUES
('plan',   'แผนจัดซื้อจัดจ้างประจำปี',      'ผจ.', 'procurement', 10),
('proc',   'รายงานขอซื้อขอจ้าง',            'จจ.', 'procurement', 20),
('tor',    'ขอบเขตของงาน (TOR)',            'ทข.', 'procurement', 30),
('cmd',    'คำสั่งแต่งตั้งคณะกรรมการ',       'คส.', 'procurement', 40),
('cont',   'สัญญาและใบสั่งซื้อ',             'สญ.', 'contract',    50),
('bond',   'หลักประกัน',                    'ลป.', 'contract',    60),
('recv',   'ใบตรวจรับพัสดุ',                 'ตร.', 'contract',    70),
('bill',   'ใบตั้งเบิก',                     'บก.', 'contract',    80),
('req',    'ใบเบิกวัสดุ',                    'บว.', 'inventory',   90),
('rcv',    'ใบรับวัสดุเข้าคลัง',              'รว.', 'inventory',  100),
('ret',    'ใบคืนวัสดุ',                     'คว.', 'inventory',  110),
('annu',   'ใบตรวจนับพัสดุประจำปี',          'ตน.', 'asset',      120),
('disp',   'ใบจำหน่ายพัสดุ',                 'จน.', 'asset',      130);

-- ===== B04 Task 2: ตรวจนับสต็อกวัสดุคงคลัง =====
-- 'annu' ที่มีอยู่แล้วเป็นของการตรวจนับครุภัณฑ์ประจำปี (เฟส 2) คนละเรื่องกับตรวจนับวัสดุคงคลัง
-- จึงต้องมีรหัสของตัวเอง — ดู .superpowers/sdd/B04-task2-brief.md ขั้นที่ 1
INSERT IGNORE INTO `doc_types` (`code`, `label_th`, `prefix`, `module`, `sort_order`) VALUES
('mcnt', 'ใบตรวจนับวัสดุคงคลัง', 'ตว.', 'inventory', 95),
('trn',  'ใบโอนวัสดุระหว่างคลัง', 'อน.', 'inventory', 115);
