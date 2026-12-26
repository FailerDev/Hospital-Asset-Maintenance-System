-- DB/seeds/pm_notification_rules.sql — กฎแจ้งเตือน 5 ข้อของเฟส 1 (B06)
-- ตามสเปกหัวข้อ 11.3 — 3 เหตุการณ์ที่เหลือ (สัญญา/ตรวจรับ) รอโมดูลที่ยังไม่มีในเฟสถัดไป
-- Run: "/c/Program Files/MariaDB 10.11/bin/mysql.exe" -u root -p knhre < DB/seeds/pm_notification_rules.sql

INSERT IGNORE INTO `notification_rules`
    (`event_code`, `channel`, `recipient_type`, `recipient_ref`, `template`, `mode`, `throttle_minutes`, `is_active`)
VALUES
('requisition.pending_approval', 'moph', 'role', 'supply_head',
 'มีใบเบิกวัสดุรออนุมัติ\nเลขที่: {doc_no}\nหน่วยงาน: {department_name}\nผู้ขอ: {creator_name}\nจำนวนรายการ: {item_count}\nกรุณาตรวจสอบและอนุมัติที่ระบบ',
 'instant', 0, 1),

('requisition.decided', 'moph', 'actor', NULL,
 'ใบเบิกวัสดุเลขที่ {doc_no} ได้รับการ{decision_label}แล้ว\nหมายเหตุ: {comment}',
 'instant', 0, 1),

('inventory.low_stock', 'moph', 'role', 'store_officer',
 'สรุปวัสดุต่ำกว่าจุดสั่งซื้อประจำวันที่ {report_date}\nจำนวน {count} รายการ:\n{list}',
 'digest', 0, 1),

('inventory.lot_expiring', 'moph', 'role', 'store_officer',
 'สรุปล็อตวัสดุใกล้หมดอายุประจำวันที่ {report_date}\n\nหมดอายุใน 7 วัน ({count7} รายการ):\n{list7}\n\nหมดอายุใน 30 วัน ({count30} รายการ):\n{list30}\n\nหมดอายุใน 90 วัน ({count90} รายการ):\n{list90}',
 'digest', 0, 1),

('inventory.period_not_closed', 'moph', 'role', 'supply_head',
 'ยังไม่ได้ปิดงวดบัญชีวัสดุของเดือน {period_ym}\nกรุณาปิดงวดที่เมนู "บัญชีวัสดุ"',
 'instant', 1440, 1);
