-- =============================================================================
-- KNHRE — Production install (schema + ข้อมูลจำเป็นทั้งหมด — ไฟล์เดียวจบ)
-- สร้างอัตโนมัติจาก schema จริง (migrations ทุกตัว apply แล้ว)
-- ข้อมูลที่ใส่: departments(24) + settings(ค่า default, secret ถูกล้าง) + admin 1 บัญชี
--   + ระบบสิทธิ์ RBAC ครบ (permissions/roles/role_permissions/page_permissions + admin
--     ได้บทบาท admin ทันที) + ข้อมูลหลัก (material_categories/units/funding_sources/
--     asset_categories/org_signatories) + เมนูฝั่งซ้าย (nav_items)
-- ครุภัณฑ์/งานซ่อม/audit = ว่าง (เริ่มกรอกจริงหลังขึ้นระบบ)
-- รัน: mysql -u <user> -p <database> < DB/install.sql   (ไฟล์เดียว ไม่ต้องรันไฟล์อื่นต่อ)
-- หลังติดตั้ง: เปลี่ยนรหัส admin, ตั้งค่า token แจ้งเตือนใน settings.php
--
-- หมายเหตุ: DB/seeds/pm_rbac.sql, pm_master.sql, pm_nav.sql ยังเก็บไว้แยกเพื่อใช้ "อัปเดต"
-- ข้อมูลชุดนี้บนฐานข้อมูลที่ติดตั้งไปแล้ว (เช่น หลัง merge ของแผนถัดไปที่เพิ่ม permission ใหม่)
-- แต่การ "ติดตั้งใหม่" ให้ใช้ไฟล์นี้ไฟล์เดียวเสมอ — ไม่ต้องรันไฟล์ seed ต่อท้ายอีกแล้ว
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `nav_items`;
DROP TABLE IF EXISTS `system_metrics`;
DROP TABLE IF EXISTS `page_permissions`;
DROP TABLE IF EXISTS `user_permissions`;
DROP TABLE IF EXISTS `user_roles`;
DROP TABLE IF EXISTS `role_permissions`;
DROP TABLE IF EXISTS `roles`;
DROP TABLE IF EXISTS `permissions`;
DROP TABLE IF EXISTS `doc_counters`;
DROP TABLE IF EXISTS `doc_types`;
DROP TABLE IF EXISTS `fiscal_years`;
DROP TABLE IF EXISTS `login_attempts`;
DROP TABLE IF EXISTS `audit_logs`;
DROP TABLE IF EXISTS `settings`;
DROP TABLE IF EXISTS `repairs`;
DROP TABLE IF EXISTS `vehicle_specs`;
DROP TABLE IF EXISTS `medical_specs`;
DROP TABLE IF EXISTS `computer_specs`;
DROP TABLE IF EXISTS `assets`;
DROP TABLE IF EXISTS `user_organizations`;
DROP TABLE IF EXISTS `user_identities`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `departments`;

-- ตารางด้านล่างนี้เพิ่มเข้ามาทีหลังชุดข้างบน (แผน A05 เป็นต้นไป) และไม่เคยมี DROP มาก่อน — ไม่มี
-- ปัญหากับการติดตั้งใหม่บนฐานข้อมูลเปล่า (ยังไม่มีตารางเหล่านี้อยู่แล้ว) แต่ทำให้การ "รันไฟล์นี้ซ้ำ"
-- หลังติดตั้งไม่สำเร็จบางส่วน (เช่น ผ่าน web installer ที่ public/setup.php) ไม่ปลอดภัย เพราะ
-- CREATE TABLE ที่ไม่มี DROP คู่กันจะพัง "Table already exists" ถ้าตารางถูกสร้างไปแล้วในความ
-- พยายามครั้งก่อน — เพิ่มให้ครบทุกตารางที่ไฟล์นี้สร้าง เพื่อให้รันซ้ำทั้งไฟล์ปลอดภัยเสมอไม่ว่า
-- จะรันสำเร็จ ล้มเหลว หรือล้มเหลวบางส่วนมาก่อนกี่ครั้งก็ตาม
DROP TABLE IF EXISTS `audit_checklist_results`;
DROP TABLE IF EXISTS `audit_checklist`;
DROP TABLE IF EXISTS `generated_document_bodies`;
DROP TABLE IF EXISTS `generated_documents`;
DROP TABLE IF EXISTS `doc_template_fields`;
DROP TABLE IF EXISTS `doc_templates`;
DROP TABLE IF EXISTS `disbursements`;
DROP TABLE IF EXISTS `inspection_committee_signoffs`;
DROP TABLE IF EXISTS `inspection_items`;
DROP TABLE IF EXISTS `inspections`;
DROP TABLE IF EXISTS `contract_guarantees`;
DROP TABLE IF EXISTS `contract_milestones`;
DROP TABLE IF EXISTS `contracts`;
DROP TABLE IF EXISTS `tor_specs`;
DROP TABLE IF EXISTS `tor_documents`;
DROP TABLE IF EXISTS `procurement_request_items`;
DROP TABLE IF EXISTS `procurement_requests`;
DROP TABLE IF EXISTS `procurement_plans`;
DROP TABLE IF EXISTS `committee_members`;
DROP TABLE IF EXISTS `committees`;
DROP TABLE IF EXISTS `vendor_evaluations`;
DROP TABLE IF EXISTS `vendors`;
DROP TABLE IF EXISTS `asset_disposal_items`;
DROP TABLE IF EXISTS `asset_disposals`;
DROP TABLE IF EXISTS `asset_count_items`;
DROP TABLE IF EXISTS `asset_counts`;
DROP TABLE IF EXISTS `asset_depreciation`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `notification_rules`;
DROP TABLE IF EXISTS `stock_transfer_lots`;
DROP TABLE IF EXISTS `stock_transfer_items`;
DROP TABLE IF EXISTS `stock_transfers`;
DROP TABLE IF EXISTS `material_lab_specs`;
DROP TABLE IF EXISTS `material_drug_specs`;
DROP TABLE IF EXISTS `material_units`;
DROP TABLE IF EXISTS `warehouse_materials`;
DROP TABLE IF EXISTS `user_warehouses`;
DROP TABLE IF EXISTS `warehouse_categories`;
DROP TABLE IF EXISTS `warehouses`;
DROP TABLE IF EXISTS `stock_monthly_summary`;
DROP TABLE IF EXISTS `stock_count_items`;
DROP TABLE IF EXISTS `stock_counts`;
DROP TABLE IF EXISTS `stock_return_items`;
DROP TABLE IF EXISTS `stock_returns`;
DROP TABLE IF EXISTS `requisition_issues`;
DROP TABLE IF EXISTS `requisition_items`;
DROP TABLE IF EXISTS `requisitions`;
DROP TABLE IF EXISTS `stock_receipt_items`;
DROP TABLE IF EXISTS `stock_receipts`;
DROP TABLE IF EXISTS `stock_ledger`;
DROP TABLE IF EXISTS `material_lots`;
DROP TABLE IF EXISTS `materials`;
DROP TABLE IF EXISTS `org_signatories`;
DROP TABLE IF EXISTS `asset_categories`;
DROP TABLE IF EXISTS `funding_sources`;
DROP TABLE IF EXISTS `units`;
DROP TABLE IF EXISTS `material_categories`;
DROP TABLE IF EXISTS `approvals`;
DROP TABLE IF EXISTS `attachment_blobs`;
DROP TABLE IF EXISTS `attachments`;
DROP TABLE IF EXISTS `vehicle_fuel_logs`;
DROP TABLE IF EXISTS `vehicle_trips`;
DROP TABLE IF EXISTS `vehicle_readiness_checks`;
DROP TABLE IF EXISTS `stock_loans`;
DROP TABLE IF EXISTS `stock_disposal_items`;
DROP TABLE IF EXISTS `stock_disposals`;
DROP TABLE IF EXISTS `asset_service_contract_items`;
DROP TABLE IF EXISTS `asset_service_contracts`;
DROP TABLE IF EXISTS `asset_loans`;
DROP TABLE IF EXISTS `asset_transfer_items`;
DROP TABLE IF EXISTS `asset_transfers`;
DROP TABLE IF EXISTS `asset_calibrations`;
DROP TABLE IF EXISTS `pm_logs`;
DROP TABLE IF EXISTS `pm_schedules`;
DROP TABLE IF EXISTS `facility_locations`;
DROP TABLE IF EXISTS `repair_status_logs`;
DROP TABLE IF EXISTS `user_2fa_recovery_codes`;

-- ---------- departments ----------
CREATE TABLE `departments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ชื่อแผนก (UNIQUE)',
  `code` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'รหัสย่อ (optional)',
  `sort_order` int(11) NOT NULL DEFAULT '0',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_dept_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- users ----------
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fullname` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `position` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `department` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `department_id` int(11) DEFAULT NULL,
  `phone` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `avatar_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` enum('active','pending','inactive') COLLATE utf8mb4_unicode_ci DEFAULT 'pending',
  `twofa_method` enum('none','totp','line') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none',
  `twofa_secret` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `twofa_line_cid` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `twofa_confirmed_at` datetime DEFAULT NULL,
  `twofa_force` enum('default','require','exempt') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'default',
  `hash_cid` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'SHA-256 hex of 13-digit Thai national ID',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`) USING BTREE,
  UNIQUE KEY `username` (`username`) USING BTREE,
  UNIQUE KEY `uniq_users_hash_cid` (`hash_cid`),
  KEY `idx_users_dept` (`department_id`),
  CONSTRAINT `fk_users_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE `user_identities` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `provider` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'provider_id | thaid',
  `provider_subject` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_id` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `raw_profile_json` longtext COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Sanitized metadata snapshot without raw pid/tokens',
  `last_synced_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_identity_provider_subject` (`provider`, `provider_subject`),
  UNIQUE KEY `uq_identity_user_provider` (`user_id`, `provider`),
  CONSTRAINT `fk_user_identities_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE `user_organizations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `hcode` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `hcode9` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `code9` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `hname_th` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `hname_eng` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `position` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `position_type` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `license_id` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `license_id_verify` tinyint(1) NOT NULL DEFAULT '0',
  `is_hr_admin` tinyint(1) NOT NULL DEFAULT '0',
  `is_director` tinyint(1) NOT NULL DEFAULT '0',
  `is_primary` tinyint(1) NOT NULL DEFAULT '0',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_org_user` (`user_id`),
  KEY `idx_user_org_hcode` (`hcode`),
  CONSTRAINT `fk_user_organizations_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_2fa_recovery_codes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `code_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`) USING BTREE,
  KEY `idx_2fa_recovery_user` (`user_id`),
  CONSTRAINT `fk_2fa_recovery_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

-- ---------- assets ----------
CREATE TABLE `assets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `asset_code` varchar(100) DEFAULT NULL COMMENT 'เลขครุภัณฑ์ (UNIQUE)',
  `name` varchar(255) NOT NULL COMMENT 'ชื่อ/รุ่นของครุภัณฑ์',
  `category` enum('computer','office','vehicle','medical','durable','structure','construction','agriculture','electrical_radio','kitchen','advertising','other') NOT NULL DEFAULT 'computer',
  `location` varchar(255) DEFAULT NULL,
  `responsible_person` varchar(255) NOT NULL DEFAULT '',
  `department_id` int(11) DEFAULT NULL,
  `status` enum('ใช้งานได้','ส่งซ่อม','ชำรุด','จำหน่าย') NOT NULL DEFAULT 'ใช้งานได้',
  `fiscal_year` int(11) DEFAULT NULL COMMENT 'ปีงบประมาณ พ.ศ.',
  `received_date` date DEFAULT NULL,
  `quantity` int(11) NOT NULL DEFAULT '1',
  `price` decimal(12,2) DEFAULT NULL,
  `notes` mediumtext,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `category_id` smallint(5) unsigned DEFAULT NULL COMMENT 'อ้างอิง asset_categories.id — เพิ่มคู่ขนานกับ category (enum เดิม) ไม่ลบ enum ทิ้งเพราะไฟล์เก่าหลายไฟล์ยังอ่านตรงอยู่ (asset_list.php, dashboard.php, export.php, print.php, master_data.php)',
  `life_years` smallint(5) unsigned NOT NULL DEFAULT 0 COMMENT 'อายุการใช้งาน (ปี) — 0 = ไม่คิดค่าเสื่อมราคา',
  `salvage_value` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'ราคาซาก — book value คิดค่าเสื่อมแล้วต้องไม่ต่ำกว่านี้',
  `depreciation_method` enum('straight_line') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'straight_line' COMMENT 'รองรับวิธีเดียวตามสเปกเฟสนี้ เผื่อขยายวิธีอื่นภายหลัง',
  `funding_source_id` smallint(5) unsigned DEFAULT NULL COMMENT 'อ้างอิง funding_sources.id (smallint ให้ตรงชนิดกับ funding_sources.id เพื่อให้สร้าง FK ได้ — tinyint ทำให้ errno 150)',
  `acquisition_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'วิธีได้มา เช่น จัดซื้อ/รับบริจาค/โอนย้าย',
  `brand` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `model` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `serial_number` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `warranty_expiry` date DEFAULT NULL,
  `fiscal_year_id` smallint(5) unsigned DEFAULT NULL COMMENT 'ปีงบที่รับเข้า',
  `contract_id` int(10) unsigned DEFAULT NULL COMMENT 'อ้างอิง contracts.id',
  `inspection_item_id` bigint(20) unsigned DEFAULT NULL COMMENT 'อ้างอิง inspection_items.id',
  `unit_price` decimal(12,2) DEFAULT NULL COMMENT 'ราคาทุนต่อหน่วยจริง',
  `asset_class` enum('capital','low_value','donated_non_dep') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'capital',
  `risk_level` enum('high','medium','low','non_medical') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'non_medical',
  `custodian_user_id` int(11) DEFAULT NULL,
  `vendor_id` int(10) unsigned DEFAULT NULL,
  `ma_contract_id` int(10) unsigned DEFAULT NULL,
  `loan_status` enum('none','loaned_ward','loaned_patient','backup_in_use') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none',
  `unit_seq` smallint(5) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`) USING BTREE,
  UNIQUE KEY `uniq_asset_code` (`asset_code`) USING BTREE,
  KEY `ix_asset_inspection_item` (`inspection_item_id`),
  KEY `idx_category` (`category`) USING BTREE,
  KEY `idx_status` (`status`) USING BTREE,
  KEY `idx_assets_dept` (`department_id`),
  KEY `ix_asset_live` (`deleted_at`,`category`,`name`),
  KEY `ix_asset_status` (`deleted_at`,`status`),
  KEY `ix_asset_dept` (`deleted_at`,`department_id`),
  KEY `ix_asset_category_id` (`category_id`),
  KEY `ix_asset_funding` (`funding_source_id`),
  KEY `ix_asset_fy` (`fiscal_year_id`),
  KEY `ix_asset_warranty` (`warranty_expiry`),
  KEY `ix_asset_risk` (`risk_level`),
  CONSTRAINT `fk_assets_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_asset_category_id` FOREIGN KEY (`category_id`) REFERENCES `asset_categories` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_asset_funding` FOREIGN KEY (`funding_source_id`) REFERENCES `funding_sources` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_asset_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

-- ---------- computer_specs ----------
CREATE TABLE `computer_specs` (
  `asset_id` int(11) NOT NULL,
  `computer_type` varchar(100) DEFAULT NULL COMMENT 'Desktop/Notebook/All-in-One/Printer/...',
  `cpu` varchar(255) DEFAULT NULL,
  `ram` varchar(100) DEFAULT NULL,
  `hdd` varchar(100) DEFAULT NULL,
  `os` varchar(100) DEFAULT NULL,
  `vga` varchar(100) DEFAULT NULL,
  `peripheral` varchar(255) DEFAULT NULL,
  `monitor` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`asset_id`) USING BTREE,
  CONSTRAINT `fk_computer_specs_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

-- ---------- medical_specs ----------
CREATE TABLE `medical_specs` (
  `asset_id` int(11) NOT NULL,
  `device_type` varchar(100) DEFAULT NULL COMMENT 'เตียงตรวจ/ECG/Infusion pump/X-ray ...',
  `brand` varchar(100) DEFAULT NULL,
  `model_number` varchar(100) DEFAULT NULL,
  `manufacturer` varchar(255) DEFAULT NULL,
  `calibration_date` date DEFAULT NULL,
  `next_calibration` date DEFAULT NULL,
  PRIMARY KEY (`asset_id`) USING BTREE,
  CONSTRAINT `fk_medical_specs_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

-- ---------- vehicle_specs ----------
CREATE TABLE `vehicle_specs` (
  `asset_id` int(11) NOT NULL,
  `vehicle_type` varchar(100) DEFAULT NULL COMMENT 'รถพยาบาล/จักรยานยนต์/เตียงเข็น ...',
  `license_plate` varchar(20) DEFAULT NULL,
  `brand` varchar(100) DEFAULT NULL,
  `model` varchar(100) DEFAULT NULL,
  `year` int(11) DEFAULT NULL,
  `fuel_type` varchar(50) DEFAULT NULL,
  `mileage` int(11) DEFAULT NULL,
  `last_service_date` date DEFAULT NULL,
  PRIMARY KEY (`asset_id`) USING BTREE,
  CONSTRAINT `fk_vehicle_specs_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

-- ---------- repairs ----------
CREATE TABLE `repairs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fiscal_year_id` smallint(5) unsigned DEFAULT NULL,
  `repair_type` enum('asset','facility','it_service','pm_followup') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'asset',
  `asset_id` int(11) DEFAULT NULL,
  `facility_location_id` int(10) unsigned DEFAULT NULL,
  `department_id` int(11) DEFAULT NULL,
  `staff_name` varchar(255) NOT NULL DEFAULT '',
  `contact_phone` varchar(20) DEFAULT NULL,
  `department` varchar(255) DEFAULT NULL,
  `repair_location` varchar(255) NOT NULL DEFAULT '',
  `model` varchar(255) NOT NULL DEFAULT '' COMMENT 'snapshot ชื่อ/รุ่นครุภัณฑ์หรือจุดแจ้งซ่อม',
  `asset_category_label` varchar(100) NOT NULL DEFAULT '' COMMENT 'snapshot ประเภทย่อย (Notebook, เตียงตรวจ, อาคารสถานที่ ฯลฯ)',
  `serial_number` varchar(100) NOT NULL DEFAULT '' COMMENT 'snapshot เลขครุภัณฑ์หรือรหัสจุดติดตั้ง',
  `urgency` enum('ปกติ','ด่วน','ด่วนมาก') NOT NULL DEFAULT 'ปกติ',
  `clinical_impact` enum('none','degraded','patient_critical') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none',
  `problem_description` mediumtext,
  `status` enum('รอดำเนินการ','รับงานแล้ว','กำลังซ่อม','รออะไหล่','ส่งต่อภายนอก','รอตรวจรับงาน','ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก') NOT NULL DEFAULT 'รอดำเนินการ',
  `assigned_to` varchar(255) DEFAULT NULL,
  `assigned_user_id` int(11) DEFAULT NULL,
  `repair_notes` mediumtext,
  `root_cause` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estimated_cost` decimal(12,2) DEFAULT NULL,
  `external_labor_cost` decimal(12,2) NOT NULL DEFAULT '0.00',
  `external_parts_cost` decimal(12,2) NOT NULL DEFAULT '0.00',
  `external_vendor` varchar(255) DEFAULT NULL,
  `vendor_id` int(10) unsigned DEFAULT NULL,
  `is_warranty_claim` tinyint(1) NOT NULL DEFAULT '0',
  `service_contract_id` int(10) unsigned DEFAULT NULL,
  `downtime_start` datetime DEFAULT NULL,
  `downtime_end` datetime DEFAULT NULL,
  `replacement_loan_id` bigint(20) unsigned DEFAULT NULL,
  `acknowledged_at` datetime DEFAULT NULL,
  `started_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `completed_at` timestamp NULL DEFAULT NULL,
  `verified_by` int(11) DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `satisfaction_score` tinyint(3) unsigned DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`) USING BTREE,
  UNIQUE KEY `uniq_repair_docno` (`doc_no`),
  KEY `idx_asset_id` (`asset_id`) USING BTREE,
  KEY `idx_user_id` (`user_id`) USING BTREE,
  KEY `idx_status` (`status`) USING BTREE,
  KEY `ix_repair_status_date` (`status`,`created_at`),
  KEY `ix_repair_created` (`created_at`),
  KEY `ix_repair_dept` (`department_id`,`status`),
  KEY `ix_repair_loc` (`facility_location_id`),
  KEY `ix_repair_assigned` (`assigned_user_id`,`status`),
  CONSTRAINT `fk_repairs_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_repairs_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_repairs_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

-- ---------- settings ----------
CREATE TABLE `settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(255) NOT NULL,
  `setting_value` mediumtext,
  `setting_type` enum('text','number','boolean','json') DEFAULT 'text',
  `description` mediumtext,
  `category` varchar(100) DEFAULT 'general',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`) USING BTREE,
  UNIQUE KEY `setting_key` (`setting_key`) USING BTREE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

-- ---------- audit_logs ----------
CREATE TABLE `audit_logs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `username` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'snapshot ของ username ตอน log',
  `action` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `entity_type` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `entity_id` bigint(20) DEFAULT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_action` (`action`),
  KEY `idx_entity` (`entity_type`,`entity_id`),
  KEY `idx_created_at` (`created_at`),
  KEY `ix_audit_user_date` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- permissions ----------
CREATE TABLE `permissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `module` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `label_th` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_perm_code` (`code`),
  KEY `ix_perm_module` (`module`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- roles ----------
CREATE TABLE `roles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name_th` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_system` tinyint(1) NOT NULL DEFAULT '0',
  `sort_order` int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_role_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- role_permissions ----------
CREATE TABLE `role_permissions` (
  `role_id` int(11) NOT NULL,
  `permission_id` int(11) NOT NULL,
  `scope` enum('all','department','own') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'all',
  PRIMARY KEY (`role_id`, `permission_id`),
  KEY `ix_rp_perm` (`permission_id`),
  CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_rp_perm` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- user_roles ----------
CREATE TABLE `user_roles` (
  `user_id` int(11) NOT NULL,
  `role_id` int(11) NOT NULL,
  `assigned_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `role_id`),
  KEY `ix_ur_role` (`role_id`),
  CONSTRAINT `fk_ur_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_ur_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- user_permissions ----------
CREATE TABLE `user_permissions` (
  `user_id` int(11) NOT NULL,
  `permission_id` int(11) NOT NULL,
  `effect` enum('allow','deny') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'allow',
  `scope` enum('own','department','all') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'all',
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `granted_by` int(11) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `permission_id`),
  KEY `ix_up_perm` (`permission_id`),
  KEY `ix_up_granted_by` (`granted_by`),
  CONSTRAINT `fk_up_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_up_perm` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_up_granted_by` FOREIGN KEY (`granted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- page_permissions ----------
CREATE TABLE `page_permissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `page` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `permission_code` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_public` tinyint(1) NOT NULL DEFAULT '0',
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pp_page` (`page`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- login_attempts ----------
CREATE TABLE `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ip` varchar(45) NOT NULL,
  `username` varchar(255) DEFAULT NULL,
  `success` tinyint(1) NOT NULL DEFAULT '0',
  `stage` enum('password','twofa') NOT NULL DEFAULT 'password',
  `attempted_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`) USING BTREE,
  KEY `idx_ip_time` (`ip`,`attempted_at`) USING BTREE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- fiscal_years ----------
CREATE TABLE `fiscal_years` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `year_be` smallint(5) unsigned NOT NULL COMMENT 'ปีงบประมาณ พ.ศ. เช่น 2569',
  `date_start` date NOT NULL COMMENT '1 ต.ค. ปีก่อนหน้า (ค.ศ.)',
  `date_end` date NOT NULL COMMENT '30 ก.ย. ปีนั้น (ค.ศ.)',
  `status` enum('open','closed','archived') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `is_current` tinyint(1) NOT NULL DEFAULT '0',
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_fy_year` (`year_be`),
  KEY `ix_fy_current` (`is_current`),
  KEY `ix_fy_range` (`date_start`, `date_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- doc_types ----------
CREATE TABLE `doc_types` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `label_th` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prefix` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'คำนำหน้าเลขที่ เช่น จจ.',
  `format_pattern` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '{prefix}{no}/{year}',
  `number_padding` tinyint(3) unsigned NOT NULL DEFAULT '3',
  `module` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_doctype_code` (`code`),
  KEY `ix_doctype_module` (`module`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- doc_counters ----------
CREATE TABLE `doc_counters` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `doc_type_code` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `current_no` int(10) unsigned NOT NULL DEFAULT '0',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_counter` (`fiscal_year_id`, `doc_type_code`),
  CONSTRAINT `fk_counter_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- attachments ----------
CREATE TABLE `attachments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `entity_type` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `entity_id` bigint(20) unsigned NOT NULL,
  `original_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stored_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mime_type` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `size_bytes` int(10) unsigned NOT NULL,
  `sha256` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `uploaded_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_stored_name` (`stored_name`),
  KEY `ix_att_entity` (`entity_type`, `entity_id`, `deleted_at`),
  KEY `ix_att_sha` (`sha256`),
  CONSTRAINT `fk_att_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- attachment_blobs ----------
CREATE TABLE `attachment_blobs` (
  `attachment_id` bigint(20) unsigned NOT NULL,
  `content` longblob NOT NULL,
  PRIMARY KEY (`attachment_id`),
  CONSTRAINT `fk_att_blob_att` FOREIGN KEY (`attachment_id`) REFERENCES `attachments` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- approvals ----------
CREATE TABLE `approvals` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `entity_type` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `entity_id` bigint(20) unsigned NOT NULL,
  `step_no` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `approver_id` int(11) DEFAULT NULL,
  `decision` enum('approve','reject') COLLATE utf8mb4_unicode_ci NOT NULL,
  `decided_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `comment` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `content_hash` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_apv_entity` (`entity_type`, `entity_id`, `step_no`),
  KEY `ix_apv_approver` (`approver_id`, `decided_at`),
  CONSTRAINT `fk_apv_user` FOREIGN KEY (`approver_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== A06: ตารางข้อมูลหลัก (master data) ใช้ร่วมกันทุกโมดูล =====
-- อ่านผ่าน src/modules/shared/master_data.php เท่านั้น ห้ามเขียน SQL ตรงจากโมดูลอื่น
CREATE TABLE `material_categories` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name_th` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_matcat_code` (`code`),
  KEY `ix_matcat_active` (`is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `units` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name_th` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_unit_code` (`code`),
  KEY `ix_unit_active` (`is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `funding_sources` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name_th` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_fund_code` (`code`),
  KEY `ix_fund_active` (`is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `asset_categories` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name_th` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `default_life_years` smallint(5) unsigned NOT NULL DEFAULT '5' COMMENT 'อายุใช้งานมาตรฐาน ปี',
  `default_salvage_rate` decimal(5,2) NOT NULL DEFAULT '0.00' COMMENT 'ร้อยละของราคาทุนที่เหลือเป็นมูลค่าซาก',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_astcat_code` (`code`),
  KEY `ix_astcat_active` (`is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `org_signatories` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `role_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'director, deputy, head_supply, officer',
  `fullname` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `position_title` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `signature_attachment_id` bigint(20) unsigned DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_signatory_role` (`role_code`),
  CONSTRAINT `fk_signatory_att` FOREIGN KEY (`signature_attachment_id`) REFERENCES `attachments` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Multi-Warehouse Master & RBAC (warehouses / warehouse_categories / user_warehouses) =====
CREATE TABLE `warehouses` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name_th` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `warehouse_kind` enum('main','sub','pcu') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'main',
  `profile_type` enum('general','pharmacy','lab','medical_supply','dental','maintenance','computer') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'general',
  `parent_warehouse_id` smallint(5) unsigned DEFAULT NULL,
  `department_id` int(11) DEFAULT NULL,
  `doc_prefix` varchar(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `require_lot_no` tinyint(1) NOT NULL DEFAULT '0',
  `require_expiry_date` tinyint(1) NOT NULL DEFAULT '0',
  `default_quarantine_on_receive` tinyint(1) NOT NULL DEFAULT '0',
  `block_expired_issue` tinyint(1) NOT NULL DEFAULT '0',
  `expiry_warn_days_critical` smallint(5) unsigned NOT NULL DEFAULT '30',
  `expiry_warn_days_warn` smallint(5) unsigned NOT NULL DEFAULT '90',
  `expiry_warn_days_notice` smallint(5) unsigned NOT NULL DEFAULT '180',
  `icon` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'fa-solid fa-warehouse',
  `theme_tone` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'brand',
  `sort_order` int(11) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_warehouse_code` (`code`),
  KEY `ix_wh_active` (`is_active`, `warehouse_kind`, `sort_order`),
  CONSTRAINT `fk_wh_parent` FOREIGN KEY (`parent_warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_wh_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `warehouse_categories` (
  `warehouse_id` smallint(5) unsigned NOT NULL,
  `category_id` smallint(5) unsigned NOT NULL,
  PRIMARY KEY (`warehouse_id`, `category_id`),
  KEY `ix_whcat_cat` (`category_id`),
  CONSTRAINT `fk_whcat_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_whcat_cat` FOREIGN KEY (`category_id`) REFERENCES `material_categories` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_warehouses` (
  `user_id` int(11) NOT NULL,
  `warehouse_id` smallint(5) unsigned NOT NULL,
  `access_level` enum('viewer','operator','approver','manager') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'operator',
  `can_receive` tinyint(1) NOT NULL DEFAULT '1',
  `can_issue` tinyint(1) NOT NULL DEFAULT '1',
  `can_approve` tinyint(1) NOT NULL DEFAULT '0',
  `can_count` tinyint(1) NOT NULL DEFAULT '1',
  `can_close_period` tinyint(1) NOT NULL DEFAULT '0',
  `is_default` tinyint(1) NOT NULL DEFAULT '0',
  `assigned_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `warehouse_id`),
  KEY `ix_uw_wh` (`warehouse_id`),
  CONSTRAINT `fk_uw_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_uw_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== B01 Task 1: ทะเบียนวัสดุ (materials) และล็อตวัสดุ (material_lots) =====
-- อ่าน/เขียนผ่าน src/modules/inventory/materials.php และ lots.php เท่านั้น
-- qty_on_hand / qty_remaining เป็น cache — ความจริงอยู่ที่ stock_ledger (แผนถัดไป)
CREATE TABLE `materials` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `barcode` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `category_id` smallint(5) unsigned DEFAULT NULL,
  `primary_warehouse_id` smallint(5) unsigned DEFAULT NULL,
  `unit_id` smallint(5) unsigned DEFAULT NULL,
  `min_qty` decimal(12,3) NOT NULL DEFAULT '0.000' COMMENT 'จุดสั่งซื้อ',
  `max_qty` decimal(12,3) NOT NULL DEFAULT '0.000',
  `qty_on_hand` decimal(12,3) NOT NULL DEFAULT '0.000' COMMENT 'cache — ความจริงอยู่ที่ stock_ledger',
  `default_price` decimal(12,4) NOT NULL DEFAULT '0.0000',
  `location` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `storage_temp` enum('RT','2_8C','MINUS_20C','MINUS_80C','CONTROLLED') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ven_class` enum('V','E','N') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_low_stock` tinyint(1) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_material_code` (`code`),
  UNIQUE KEY `uniq_material_barcode` (`barcode`),
  KEY `ix_mat_active` (`is_active`, `category_id`, `code`),
  KEY `ix_mat_low` (`is_low_stock`, `category_id`, `code`),
  KEY `ix_mat_live` (`deleted_at`, `is_active`),
  KEY `ix_mat_primary_wh` (`primary_warehouse_id`),
  CONSTRAINT `fk_mat_cat` FOREIGN KEY (`category_id`) REFERENCES `material_categories` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_mat_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_mat_pwh` FOREIGN KEY (`primary_warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `warehouse_materials` (
  `warehouse_id` smallint(5) unsigned NOT NULL,
  `material_id` int(10) unsigned NOT NULL,
  `qty_on_hand` decimal(12,3) NOT NULL DEFAULT '0.000' COMMENT 'cache ต่อคลัง — เขียนผ่าน postLedger() เท่านั้น',
  `min_qty` decimal(12,3) NOT NULL DEFAULT '0.000',
  `max_qty` decimal(12,3) NOT NULL DEFAULT '0.000',
  `bin_location` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_low_stock` tinyint(1) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`warehouse_id`, `material_id`),
  KEY `ix_wm_low` (`warehouse_id`, `is_low_stock`, `is_active`),
  KEY `ix_wm_mat` (`material_id`),
  CONSTRAINT `fk_wm_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_wm_mat` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `material_units` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `material_id` int(10) unsigned NOT NULL,
  `unit_id` smallint(5) unsigned NOT NULL,
  `conversion_factor` decimal(12,4) NOT NULL DEFAULT '1.0000',
  `barcode` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `last_pack_cost` decimal(12,4) DEFAULT NULL,
  `is_default_receive` tinyint(1) NOT NULL DEFAULT '0',
  `is_default_issue` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_mat_unit` (`material_id`, `unit_id`),
  UNIQUE KEY `uniq_mat_unit_barcode` (`barcode`),
  CONSTRAINT `fk_mu_mat` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_mu_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `material_drug_specs` (
  `material_id` int(10) unsigned NOT NULL,
  `generic_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `trade_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `strength` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dosage_form` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ed_type` enum('ED','NED') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `drug_account` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_high_alert` tinyint(1) NOT NULL DEFAULT '0',
  `is_narcotic` tinyint(1) NOT NULL DEFAULT '0',
  `tmt_code` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `hosxp_icode` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`material_id`),
  KEY `ix_mdrug_hosxp` (`hosxp_icode`),
  CONSTRAINT `fk_mdrug_mat` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `material_lab_specs` (
  `material_id` int(10) unsigned NOT NULL,
  `analyzer_model` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tests_per_unit` int(10) unsigned DEFAULT NULL,
  `open_vial_stability_days` smallint(5) unsigned DEFAULT NULL,
  `require_lot_qc` tinyint(1) NOT NULL DEFAULT '1',
  `storage_note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`material_id`),
  CONSTRAINT `fk_mlab_mat` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ix_lot_fefo คือ index ที่ทำให้การเลือกล็อตแบบ FEFO ไม่ต้อง sort กลางอากาศ
-- expiry_sort คือ generated column ที่แปลง NULL ของ expiry_date เป็น 9999-12-31 (COALESCE)
-- เพื่อให้เรียงด้วยคอลัมน์ DATE ธรรมดาตัวเดียวได้ตรง ๆ แทนนิพจน์ "expiry_date IS NULL" ซึ่ง
-- index เดินต่อให้ไม่ได้ (ดูรายละเอียดที่ lotsForMaterial() ใน src/modules/inventory/lots.php)
-- FK เป็น ON DELETE RESTRICT โดยตั้งใจ — วัสดุ/ปีงบที่มีล็อตอ้างถึงต้องลบไม่ได้
CREATE TABLE `material_lots` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
  `material_id` int(10) unsigned NOT NULL,
  `lot_no` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `qty_received` decimal(12,3) NOT NULL DEFAULT '0.000',
  `qty_remaining` decimal(12,3) NOT NULL DEFAULT '0.000' COMMENT 'cache — ความจริงอยู่ที่ stock_ledger',
  `unit_cost` decimal(12,4) NOT NULL DEFAULT '0.0000',
  `expiry_date` date DEFAULT NULL,
  `received_date` date NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `ref_type` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ref_id` bigint(20) unsigned DEFAULT NULL,
  `lot_status` enum('available','quarantine','hold','recalled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'available',
  `parent_lot_id` bigint(20) unsigned DEFAULT NULL,
  `qc_passed_at` datetime DEFAULT NULL,
  `qc_passed_by` int(11) DEFAULT NULL,
  `qc_note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `opened_at` datetime DEFAULT NULL,
  `in_use_expiry_date` date DEFAULT NULL,
  `is_available` tinyint(1) NOT NULL DEFAULT '0',
  `expiry_sort` date NOT NULL DEFAULT '9999-12-31',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_lot_fefo` (`material_id`, `is_available`, `expiry_sort`, `received_date`, `id`),
  KEY `ix_lot_wh_fefo` (`warehouse_id`, `material_id`, `is_available`, `expiry_sort`, `received_date`, `id`),
  KEY `ix_lot_expiry` (`is_available`, `expiry_date`),
  KEY `ix_lot_fy` (`fiscal_year_id`),
  KEY `ix_lot_status` (`warehouse_id`, `lot_status`),
  CONSTRAINT `fk_lot_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_lot_material` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_lot_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== B01 Task 2: บัญชีเดินสะพัดวัสดุ (stock_ledger) =====
-- อ่าน/เขียนผ่าน src/modules/inventory/ledger.php เท่านั้น — postLedger() คือทางเดียวที่เขียนแถวได้
--
-- PK เป็น (id, fiscal_year_id) โดยตั้งใจ: MySQL บังคับว่าคอลัมน์ partition key ต้องอยู่ใน
-- PK/UNIQUE ทุกตัว และเพิ่มทีหลังไม่ได้โดยไม่สร้างตารางใหม่ทั้งใบ — ราคาที่จ่ายคือ secondary
-- index กว้างขึ้น 2 ไบต์ต่อแถว ดูเกณฑ์ว่าเมื่อไรควร partition จริงในสเปกหัวข้อ 5.7
--
-- ไม่มี FOREIGN KEY ไปยัง materials/material_lots เพราะตารางที่ partition แล้วรองรับ FK ไม่ได้
-- ความถูกต้องบังคับที่ postLedger() ซึ่งตรวจว่าวัสดุและล็อตมีอยู่จริงก่อนเขียนเสมอ ไม่ใช่ลืมใส่
--
-- ไม่มีฟังก์ชันแก้ไข/ลบแถวในตารางนี้โดยตั้งใจ — การกลับรายการทำด้วยการลงรายการตรงข้ามเสมอ
CREATE TABLE `stock_ledger` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
  `material_id` int(10) unsigned NOT NULL,
  `lot_id` bigint(20) unsigned DEFAULT NULL,
  `txn_type` enum('receive','issue','return','adjust','dispose','count','transfer_out','transfer_in') COLLATE utf8mb4_unicode_ci NOT NULL,
  `txn_date` date NOT NULL,
  `qty_change` decimal(12,3) NOT NULL COMMENT 'บวกคือรับเข้า ลบคือจ่ายออก',
  `balance_after` decimal(12,3) NOT NULL COMMENT 'ยอดคงเหลือรวมทั้งโรงพยาบาลของวัสดุนี้หลังรายการนี้',
  `wh_balance_after` decimal(12,3) NOT NULL DEFAULT '0.000' COMMENT 'ยอดคงเหลือในคลังนี้หลังรายการนี้',
  `unit_cost` decimal(12,4) NOT NULL DEFAULT '0.0000',
  `ref_type` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ref_id` bigint(20) unsigned NOT NULL,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `department_id` int(11) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`, `fiscal_year_id`),
  KEY `ix_led_mat_date` (`material_id`, `txn_date`, `id`),
  KEY `ix_led_wh_mat_date` (`warehouse_id`, `material_id`, `txn_date`, `id`),
  KEY `ix_led_wh_fy_date` (`warehouse_id`, `fiscal_year_id`, `txn_date`),
  KEY `ix_led_lot` (`lot_id`, `id`),
  KEY `ix_led_ref` (`ref_type`, `ref_id`),
  KEY `ix_led_fy_date` (`fiscal_year_id`, `txn_date`, `material_id`),
  KEY `ix_led_dept_date` (`department_id`, `txn_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== B02 Task 1: รับเข้าคลัง (stock_receipts / stock_receipt_items) =====
-- อ่าน/เขียนผ่าน src/modules/inventory/receiving.php เท่านั้น — receiveStock() ประกอบ
-- nextDocNo() กับ postLedger() เข้าด้วยกันในธุรกรรมเดียว
CREATE TABLE `stock_receipts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` enum('draft','posted','cancelled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'posted',
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `receipt_date` date NOT NULL,
  `source` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'ผู้ขาย/แหล่งที่มา',
  `vendor_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `inspection_id` int(10) unsigned DEFAULT NULL,
  `invoice_no` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_note_no` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `funding_source_id` smallint(5) unsigned DEFAULT NULL,
  `vat_mode` enum('none','included','excluded') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none',
  `discount_amount` decimal(14,2) NOT NULL DEFAULT '0.00',
  `total_amount` decimal(14,2) NOT NULL DEFAULT '0.00',
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `posted_by` int(11) DEFAULT NULL,
  `posted_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_receipt_docno` (`doc_no`),
  KEY `ix_receipt_fy_date` (`fiscal_year_id`, `receipt_date`),
  KEY `ix_receipt_wh_status` (`warehouse_id`, `status`, `receipt_date`),
  CONSTRAINT `fk_receipt_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_receipt_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_receipt_fund` FOREIGN KEY (`funding_source_id`) REFERENCES `funding_sources` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_receipt_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- lot_id ไม่มี FK ไปยัง material_lots แม้จะมีคอลัมน์อยู่ เพราะแถวนี้ถูกสร้างก่อนล็อตจะมีอยู่จริง
-- แล้วเติม lot_id เข้าไปหลังสร้างล็อตสำเร็จในธุรกรรมเดียวกัน (ดู receiveStock() ใน receiving.php)
CREATE TABLE `stock_receipt_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `receipt_id` bigint(20) unsigned NOT NULL,
  `inspection_item_id` bigint(20) unsigned DEFAULT NULL,
  `material_id` int(10) unsigned NOT NULL,
  `lot_id` bigint(20) unsigned DEFAULT NULL COMMENT 'เติมหลังสร้างล็อตสำเร็จ',
  `input_unit_id` smallint(5) unsigned DEFAULT NULL,
  `input_qty` decimal(12,3) DEFAULT NULL,
  `conversion_factor` decimal(12,4) NOT NULL DEFAULT '1.0000',
  `pack_unit_cost` decimal(12,4) DEFAULT NULL,
  `qty` decimal(12,3) NOT NULL,
  `unit_cost` decimal(12,4) NOT NULL DEFAULT '0.0000',
  `line_total` decimal(14,2) NOT NULL DEFAULT '0.00',
  `lot_no` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `is_quarantined` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `ix_ritem_receipt` (`receipt_id`),
  KEY `ix_ritem_material` (`material_id`),
  CONSTRAINT `fk_ritem_receipt` FOREIGN KEY (`receipt_id`) REFERENCES `stock_receipts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_ritem_material` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== B03 Task 1: ส่วนสร้างใบเบิก (requisitions / requisition_items / requisition_issues) =====
-- อ่าน/เขียนผ่าน src/modules/inventory/requisitions.php เท่านั้น — createRequisition() ตรวจ
-- input ทั้งหมดก่อนแตะฐานข้อมูล (ไม่เช็คว่ามีของพอ เพราะใบเบิกคือคำขอ ไม่ใช่การจอง) แล้วจ่าย
-- เลขที่เอกสาร 'req' หลังผ่านการตรวจสอบทั้งหมด เหมือน receiveStock() ใน B02 การอนุมัติ
-- (approvals) และการจ่ายจริง (requisition_issues, issueFefo) เป็นงานของ Task 2
CREATE TABLE `requisitions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `department_id` int(11) DEFAULT NULL,
  `repair_id` int(11) DEFAULT NULL,
  `requested_date` date NOT NULL,
  `purpose` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` enum('pending','approved','partially_issued','rejected','issued') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_req_docno` (`doc_no`),
  KEY `ix_req_status` (`status`, `requested_date`),
  KEY `ix_req_wh_status` (`warehouse_id`, `status`, `requested_date`),
  KEY `ix_req_dept` (`department_id`, `status`),
  KEY `ix_req_creator` (`created_by`, `status`),
  KEY `ix_req_repair` (`repair_id`),
  CONSTRAINT `fk_req_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_req_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_req_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_req_repair` FOREIGN KEY (`repair_id`) REFERENCES `repairs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_req_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `requisition_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `requisition_id` bigint(20) unsigned NOT NULL,
  `material_id` int(10) unsigned NOT NULL,
  `qty_requested` decimal(12,3) NOT NULL,
  `qty_approved` decimal(12,3) DEFAULT NULL,
  `qty_issued` decimal(12,3) NOT NULL DEFAULT '0.000',
  PRIMARY KEY (`id`),
  KEY `ix_ritem_req` (`requisition_id`),
  KEY `ix_ritem_material` (`material_id`),
  CONSTRAINT `fk_reqitem_req` FOREIGN KEY (`requisition_id`) REFERENCES `requisitions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_reqitem_material` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- requisition_issues.lot_id ไม่มี FK ไปยัง material_lots โดยตั้งใจ ด้วยเหตุผลเดียวกับ stock_ledger
-- — ล็อตที่จ่ายไปแล้วต้องอ้างอิงได้ตลอดไปแม้จะยุ่งเกี่ยวกับการล้าง/archive ตารางล็อตในอนาคต
-- ความถูกต้องบังคับที่ชั้นโมดูลตอนเขียนแถว ไม่ใช่ที่ระดับฐานข้อมูล
CREATE TABLE `requisition_issues` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `requisition_item_id` bigint(20) unsigned NOT NULL,
  `lot_id` bigint(20) unsigned NOT NULL,
  `qty` decimal(12,3) NOT NULL,
  `unit_cost` decimal(12,4) NOT NULL DEFAULT '0.0000',
  `fefo_override_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_issue_item` (`requisition_item_id`),
  KEY `ix_issue_lot` (`lot_id`),
  CONSTRAINT `fk_issue_item` FOREIGN KEY (`requisition_item_id`) REFERENCES `requisition_items` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== B04 Task 1: คืนวัสดุ (stock_returns / stock_return_items) =====
-- อ่าน/เขียนผ่าน src/modules/inventory/returns.php เท่านั้น — returnStock() อ้างอิงใบเบิกเดิม
-- (requisition_issues) เสมอ ไม่ใช่คืนอิสระ ยอดกลับเข้าล็อตเดิมที่จ่ายไป (ไม่ใช่ล็อตใหม่) เพราะ
-- ล็อตเดิมมีวันหมดอายุอยู่แล้ว การสร้างล็อตใหม่จะทำให้ FEFO ครั้งถัดไปได้ข้อมูลวันหมดอายุที่ผิดไป
CREATE TABLE `stock_returns` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `return_date` date NOT NULL,
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_return_docno` (`doc_no`),
  KEY `ix_return_fy_date` (`fiscal_year_id`, `return_date`),
  KEY `ix_return_wh_date` (`warehouse_id`, `return_date`),
  CONSTRAINT `fk_return_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_return_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_return_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stock_return_items มี FK ไปยัง requisition_issues ตรง ๆ (ต่างจาก stock_ledger/requisition_issues
-- เองที่ไม่มี FK ไปยัง material_lots) เพราะ requisition_issues เป็นตารางที่ไม่มีการลบแถวเลยในระบบ
-- ทั้งหมด (append-only เหมือน ledger) การอ้างอิงตรงจึงปลอดภัย
CREATE TABLE `stock_return_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `return_id` bigint(20) unsigned NOT NULL,
  `requisition_issue_id` bigint(20) unsigned NOT NULL,
  `qty` decimal(12,3) NOT NULL,
  `return_condition` enum('good','quarantine','damaged') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'good',
  `return_lot_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_returnitem_return` (`return_id`),
  KEY `ix_returnitem_issue` (`requisition_issue_id`),
  CONSTRAINT `fk_returnitem_return` FOREIGN KEY (`return_id`) REFERENCES `stock_returns` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_returnitem_issue` FOREIGN KEY (`requisition_issue_id`) REFERENCES `requisition_issues` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== B04 Task 2: ตรวจนับสต็อกวัสดุคงคลัง (stock_counts / stock_count_items) =====
-- อ่าน/เขียนผ่าน src/modules/inventory/stock_counts.php เท่านั้น — ปรับยอดระดับล็อต ไม่ใช่ระดับ
-- วัสดุ (การตัดสินใจด้านสถาปัตยกรรมที่ล็อกไว้แล้ว) doc_no เป็น NULL จนกว่า finalizeStockCount()
-- จะสำเร็จ — รอบที่ยังเป็น draft ยังไม่ใช่เอกสารทางการ ยังแก้ไขได้อิสระ เลขที่เอกสารจ่ายให้ตอนปิด
-- รอบเท่านั้น เพื่อไม่ให้รอบที่เริ่มแล้วแต่ไม่เคยปิดกินเลขทิ้งไปเปล่า ๆ
CREATE TABLE `stock_counts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'เติมตอนปิดรอบ ไม่ใช่ตอนเริ่ม',
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `count_date` date NOT NULL,
  `status` enum('draft','finalized') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
  `location_filter` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_blind_count` tinyint(1) NOT NULL DEFAULT '0',
  `committee_id` int(10) unsigned DEFAULT NULL,
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `finalized_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_count_status` (`status`, `count_date`),
  KEY `ix_count_wh_status` (`warehouse_id`, `status`, `count_date`),
  KEY `ix_count_fy` (`fiscal_year_id`),
  CONSTRAINT `fk_count_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_count_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_count_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_count_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `count_id` bigint(20) unsigned NOT NULL,
  `lot_id` bigint(20) unsigned NOT NULL,
  `material_id` int(10) unsigned NOT NULL COMMENT 'denormalized จาก lot_id ตอนสแนปช็อต เผื่อ query รายงานไม่ต้อง join',
  `qty_system` decimal(12,3) NOT NULL COMMENT 'สแนปช็อต qty_remaining ตอนเริ่มรอบ',
  `qty_actual` decimal(12,3) DEFAULT NULL COMMENT 'null จนกว่าจะกรอกผลนับ',
  `variance_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_count_lot` (`count_id`, `lot_id`),
  KEY `ix_countitem_material` (`material_id`),
  CONSTRAINT `fk_countitem_count` FOREIGN KEY (`count_id`) REFERENCES `stock_counts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_countitem_lot` FOREIGN KEY (`lot_id`) REFERENCES `material_lots` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- สรุปยอดวัสดุรายเดือนและการปิดงวดบัญชี (B05) ----------
-- แถวในตารางนี้เขียนได้ทางเดียวคือผ่าน closeMonthlyPeriod()/reopenMonthlyPeriod() ใน
-- src/modules/inventory/monthly_summary.php เท่านั้น "แถวมีอยู่ = งวดนั้นปิดแล้ว" เสมอ ไม่มี
-- สถานะ draft เก็บในตารางนี้ — postLedger() เช็คตารางนี้ก่อนยอมให้ลงรายการทุกครั้ง (ดูคอมเมนต์
-- ในไฟล์ ledger.php หัวข้อ "1.5")
CREATE TABLE `stock_monthly_summary` (
  `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
  `period_ym` char(7) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'รูปแบบ YYYY-MM เช่น 2026-09 (ปี ค.ศ. ตรงกับ txn_date)',
  `material_id` int(10) unsigned NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `opening_qty` decimal(12,3) NOT NULL DEFAULT 0.000 COMMENT 'ยอดยกมาต้นเดือน = closing_qty ของเดือนก่อนหน้า หรือ 0 ถ้าเป็นงวดแรกของวัสดุนี้',
  `received_qty` decimal(12,3) NOT NULL DEFAULT 0.000 COMMENT 'ผลรวม qty_change ของ txn_type=receive ในเดือนนี้ (ค่าบวกเสมอ)',
  `issued_qty` decimal(12,3) NOT NULL DEFAULT 0.000 COMMENT 'ค่าสัมบูรณ์ของผลรวม qty_change ของ txn_type=issue ในเดือนนี้ (แสดงเป็นบวก แม้ ledger เก็บติดลบ)',
  `adjusted_qty` decimal(12,3) NOT NULL DEFAULT 0.000 COMMENT 'ผลรวมมีเครื่องหมายของ txn_type IN (return,adjust,dispose,count,transfer_in,transfer_out) รวมกัน',
  `closing_qty` decimal(12,3) NOT NULL DEFAULT 0.000 COMMENT 'ยอดคงเหลือปลายเดือน = opening_qty + received_qty - issued_qty + adjusted_qty',
  `opening_value` decimal(14,2) NOT NULL DEFAULT '0.00',
  `received_value` decimal(14,2) NOT NULL DEFAULT '0.00',
  `issued_value` decimal(14,2) NOT NULL DEFAULT '0.00',
  `adjusted_value` decimal(14,2) NOT NULL DEFAULT '0.00',
  `closing_value` decimal(14,2) NOT NULL DEFAULT '0.00',
  `closed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'เวลาที่ปิดงวด — แถวนี้เขียนครั้งเดียวตอนปิดงวดเท่านั้น',
  `closed_by` int(11) DEFAULT NULL,
  PRIMARY KEY (`warehouse_id`,`period_ym`,`material_id`),
  KEY `ix_sms_material` (`material_id`,`period_ym`),
  KEY `ix_sms_fy` (`fiscal_year_id`,`period_ym`),
  KEY `fk_sms_user` (`closed_by`),
  CONSTRAINT `fk_sms_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_sms_material` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_sms_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_sms_user` FOREIGN KEY (`closed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- โอนวัสดุระหว่างคลัง (stock_transfers / stock_transfer_items / stock_transfer_lots) ----------
CREATE TABLE `stock_transfers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `from_warehouse_id` smallint(5) unsigned NOT NULL,
  `to_warehouse_id` smallint(5) unsigned NOT NULL,
  `transfer_date` date NOT NULL,
  `status` enum('draft','pending','completed','cancelled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `completed_by` int(11) DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_transfer_docno` (`doc_no`),
  KEY `ix_trn_from` (`from_warehouse_id`, `status`, `transfer_date`),
  KEY `ix_trn_to` (`to_warehouse_id`, `status`, `transfer_date`),
  KEY `ix_trn_fy` (`fiscal_year_id`),
  CONSTRAINT `fk_trn_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_trn_from_wh` FOREIGN KEY (`from_warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_trn_to_wh` FOREIGN KEY (`to_warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_trn_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_trn_completer` FOREIGN KEY (`completed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_transfer_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `transfer_id` bigint(20) unsigned NOT NULL,
  `material_id` int(10) unsigned NOT NULL,
  `input_unit_id` smallint(5) unsigned DEFAULT NULL,
  `input_qty` decimal(12,3) DEFAULT NULL,
  `conversion_factor` decimal(12,4) NOT NULL DEFAULT '1.0000',
  `qty` decimal(12,3) NOT NULL,
  `qty_transferred` decimal(12,3) NOT NULL DEFAULT '0.000',
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_trni_transfer` (`transfer_id`),
  KEY `ix_trni_material` (`material_id`),
  CONSTRAINT `fk_trni_transfer` FOREIGN KEY (`transfer_id`) REFERENCES `stock_transfers` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_trni_material` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_transfer_lots` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `transfer_item_id` bigint(20) unsigned NOT NULL,
  `source_lot_id` bigint(20) unsigned NOT NULL,
  `dest_lot_id` bigint(20) unsigned NOT NULL,
  `qty` decimal(12,3) NOT NULL,
  `unit_cost` decimal(12,4) NOT NULL DEFAULT '0.0000',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_trnl_item` (`transfer_item_id`),
  KEY `ix_trnl_src` (`source_lot_id`),
  KEY `ix_trnl_dst` (`dest_lot_id`),
  CONSTRAINT `fk_trnl_item` FOREIGN KEY (`transfer_item_id`) REFERENCES `stock_transfer_items` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- ชั้นแจ้งเตือน (B06) ----------
-- ใช้ Telegram/MOPH Notify ที่มีอยู่แล้วใน src/functions.php เท่านั้น — ไม่มี integration ใหม่
-- recipient_type/recipient_ref เป็นข้อมูลอธิบายผู้รับในเนื้อความเท่านั้น ไม่ใช่ปลายทางการส่งจริง
-- เพราะช่องทางที่มีอยู่ส่งแบบ broadcast ทั้งระบบ ไม่มีกลไกส่งถึงผู้ใช้รายคน (ดูคอมเมนต์หัวแผน B06)
CREATE TABLE `notification_rules` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `event_code` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'เช่น requisition.pending_approval',
  `channel` enum('telegram','moph','both') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'moph',
  `recipient_type` enum('role','department_role','actor') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'role=ทุกคนที่ถือบทบาทนี้ · department_role=ตีความในเนื้อความเท่านั้น (broadcast จริงส่งเหมือนกันหมด) · actor=ผู้ก่อเหตุการณ์นี้เอง (เช่น ผู้สร้างใบเบิก) — ใช้แค่ระบุใน payload/เอกสารประกอบ',
  `recipient_ref` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'รหัสบทบาทเมื่อ recipient_type IN (role, department_role) เช่น supply_head — NULL เมื่อ actor',
  `template` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ข้อความ Thai template ใช้ {placeholder} แทนค่าตัวแปร',
  `mode` enum('instant','digest') COLLATE utf8mb4_unicode_ci NOT NULL,
  `throttle_minutes` int(11) NOT NULL DEFAULT 0 COMMENT '0 = ไม่ throttle · จำกัดไม่ให้ event_code เดียวกันเข้าคิวถี่กว่านี้',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_notif_rule_event` (`event_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `notifications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_code` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `channel` enum('telegram','moph') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ช่องทางเดียวต่อแถว — กฎที่ channel=both ขยายเป็น 2 แถวตอนเข้าคิว',
  `ref_type` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'เช่น requisition — ไม่มี FK โดยเจตนา (ref_type เปลี่ยนความหมายตาม event_code เหมือน stock_ledger)',
  `ref_id` bigint(20) unsigned DEFAULT NULL,
  `payload` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ข้อความที่ render แทนค่าตัวแปรเสร็จแล้ว พร้อมส่งตรง ๆ ไม่ต้อง render ซ้ำตอนส่ง',
  `status` enum('queued','sent','failed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'queued',
  `attempts` int(11) NOT NULL DEFAULT 0,
  `sent_at` datetime DEFAULT NULL,
  `error` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_notif_event_created` (`event_code`,`created_at`),
  KEY `ix_notif_status_channel` (`status`,`channel`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- ค่าเสื่อมราคาครุภัณฑ์ (C01 — เฟส 2) ----------
-- หนึ่งแถวต่อ (asset_id, fiscal_year_id) เขียนครั้งเดียวไม่แก้ย้อนหลัง (เหมือน stock_monthly_summary
-- ของ B05) แต่ไม่บังคับลำดับปีงบข้ามครุภัณฑ์คนละชิ้น — บังคับลำดับเฉพาะภายในชิ้นเดียวกันเท่านั้น
-- (ดูเหตุผลในคอมเมนต์หัวแผน C01)
CREATE TABLE `asset_depreciation` (
  `asset_id` int(11) NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `opening_book_value` decimal(12,2) NOT NULL COMMENT 'book value ต้นปีงบ = closing ของปีงบก่อนหน้า หรือ price ถ้าเป็นปีแรก',
  `depreciation_amount` decimal(12,2) NOT NULL COMMENT 'ค่าเสื่อมของปีงบนี้ (ปีแรกคิดตามสัดส่วนเดือน ปีสุดท้ายปรับให้ไม่ต่ำกว่า salvage_value)',
  `closing_book_value` decimal(12,2) NOT NULL COMMENT 'opening_book_value - depreciation_amount ต้องไม่ต่ำกว่า salvage_value ณ ขณะคำนวณเสมอ',
  `calculated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `calculated_by` int(11) DEFAULT NULL,
  PRIMARY KEY (`asset_id`,`fiscal_year_id`),
  KEY `ix_assetdep_fy` (`fiscal_year_id`),
  KEY `fk_assetdep_user` (`calculated_by`),
  CONSTRAINT `fk_assetdep_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_assetdep_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_assetdep_user` FOREIGN KEY (`calculated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- ตรวจนับครุภัณฑ์ประจำปี (C02 — เฟส 2) ----------
-- ไม่มีการปรับยอดหรือ postLedger() ใด ๆ ในตารางนี้ — เป็นรายงานสถานภาพ (audit finding) เท่านั้น
-- expected_* เป็นสแนปช็อตค่าจริงของ assets ณ ตอนเริ่มรอบ (เหมือน qty_system ของ stock_count_items
-- ใน B04) ไม่ใช่ค่าที่ระบบไปแก้ assets จริง
CREATE TABLE `asset_counts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'เติมตอนปิดรอบ ไม่ใช่ตอนเริ่ม เหมือน stock_counts ของ B04',
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `count_date` date NOT NULL,
  `status` enum('draft','finalized') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `finalized_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_assetcount_status` (`status`, `count_date`),
  KEY `ix_assetcount_fy` (`fiscal_year_id`),
  CONSTRAINT `fk_assetcount_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_assetcount_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `asset_count_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `count_id` bigint(20) unsigned NOT NULL,
  `asset_id` int(11) NOT NULL,
  `expected_location` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'สแนปช็อต assets.location ตอนเริ่มรอบ',
  `expected_department_id` int(11) DEFAULT NULL COMMENT 'สแนปช็อต assets.department_id ตอนเริ่มรอบ',
  `expected_responsible_person` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'สแนปช็อต assets.responsible_person ตอนเริ่มรอบ',
  `found_status` enum('pending','found','not_found','moved','damaged') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `actual_location` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'กรอกโดยผู้ตรวจนับเมื่อ found_status = moved',
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_assetcount_asset` (`count_id`, `asset_id`),
  KEY `ix_assetcountitem_asset` (`asset_id`),
  CONSTRAINT `fk_assetcountitem_count` FOREIGN KEY (`count_id`) REFERENCES `asset_counts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_assetcountitem_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- จำหน่ายพัสดุ (C03 — เฟส 2) ----------
-- จ่ายเลขที่เอกสารตอนสร้างคำขอทันที (ไม่ใช่ตอนอนุมัติ) เพราะเป็นเอกสารทางการตั้งแต่ยื่นขอ
-- เหมือน requisitions ของ B03 ทุกประการ ใช้ตาราง approvals กลางร่วมกับทุกโมดูลในระบบ
CREATE TABLE `asset_disposals` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `disposal_date` date NOT NULL,
  `disposal_type` enum('sale','donation','exchange','destroy','transfer') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ขายทอดตลาด/บริจาค/แลกเปลี่ยน/ทำลาย/โอน ตามสเปกหัวข้อ 4.3',
  `reason` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` enum('pending','approved','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_assetdisp_docno` (`doc_no`),
  KEY `ix_assetdisp_status` (`status`, `disposal_date`),
  KEY `ix_assetdisp_fy` (`fiscal_year_id`),
  CONSTRAINT `fk_assetdisp_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_assetdisp_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `asset_disposal_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `disposal_id` bigint(20) unsigned NOT NULL,
  `asset_id` int(11) NOT NULL,
  `book_value_at_disposal` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT 'สแนปช็อต assetBookValue() ตอนยื่นขอ — ไม่เปลี่ยนตามหลัง แม้ค่าเสื่อมจะคำนวณเพิ่มทีหลัง (แต่ครุภัณฑ์ที่จำหน่ายแล้วคิดค่าเสื่อมต่อไม่ได้อยู่แล้วตาม C01)',
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_assetdisp_asset` (`disposal_id`, `asset_id`),
  KEY `ix_assetdispitem_asset` (`asset_id`),
  CONSTRAINT `fk_assetdispitem_disposal` FOREIGN KEY (`disposal_id`) REFERENCES `asset_disposals` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_assetdispitem_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- ทะเบียนผู้ขาย + ประเมินผู้ขาย (D01 — เฟส 3) ----------
-- soft delete ตามรูปแบบ materials ของ B01 (deleted_at) — อ่านย้อนหลังได้เสมอเพราะเอกสารเก่า
-- (procurement_requests ของแผนถัดไป) อาจอ้างอิงผู้ขายที่ถูกปิดใช้งานไปแล้ว
CREATE TABLE `vendors` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `vendor_code` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tax_id` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'เลขประจำตัวผู้เสียภาษี',
  `vendor_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'เช่น บุคคลธรรมดา/นิติบุคคล — ข้อความอิสระ ไม่ผูก enum ตายตัว',
  `address` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `phone` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contact_person` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `note` text COLLATE utf8mb4_unicode_ci,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_vendor_code` (`vendor_code`),
  KEY `ix_vendor_active` (`deleted_at`, `is_active`, `name`),
  CONSTRAINT `fk_vendor_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE `vendor_evaluations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `vendor_id` int(10) unsigned NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `ref_type` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'อ้างอิงงาน/สัญญาที่ประเมิน — ไม่มี FK โดยเจตนา (เฟส 4 ยังไม่มีตาราง contracts) เหมือน stock_ledger.ref_type',
  `ref_id` bigint(20) unsigned DEFAULT NULL,
  `score` decimal(5,2) NOT NULL COMMENT 'คะแนน 0-100',
  `criteria_note` text COLLATE utf8mb4_unicode_ci COMMENT 'เกณฑ์/เหตุผลประกอบคะแนน เก็บเป็นข้อความอิสระ',
  `evaluated_date` date NOT NULL,
  `evaluated_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_vendoreval_vendor` (`vendor_id`, `evaluated_date`),
  KEY `ix_vendoreval_fy` (`fiscal_year_id`),
  CONSTRAINT `fk_vendoreval_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_vendoreval_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_vendoreval_user` FOREIGN KEY (`evaluated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- คณะกรรมการจัดซื้อจัดจ้าง (D02 — เฟส 3) ----------
-- จ่ายเลขที่เอกสารตอนสร้างคำสั่งทันที (ไม่มีขั้นตอนอนุมัติแยก — ผู้ออกคำสั่งคือผู้มีอำนาจแต่งตั้งเอง)
-- สมาชิกกำหนดตอนสร้างเท่านั้น เปลี่ยนองค์ประกอบภายหลังต้องยุบแล้วออกคำสั่งใหม่ (ดูคอมเมนต์หัวแผน D02)
CREATE TABLE `committees` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `committee_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ข้อความอิสระ เช่น คณะกรรมการซื้อหรือจ้างโดยวิธีเฉพาะเจาะจง',
  `purpose` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'วัตถุประสงค์/งานที่แต่งตั้งเพื่อ',
  `appointed_date` date NOT NULL,
  `status` enum('active','dissolved') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_committee_docno` (`doc_no`),
  KEY `ix_committee_status` (`status`, `appointed_date`),
  KEY `ix_committee_fy` (`fiscal_year_id`),
  CONSTRAINT `fk_committee_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_committee_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `committee_members` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `committee_id` int(10) unsigned NOT NULL,
  `user_id` int(11) NOT NULL,
  `role_in_committee` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ข้อความอิสระ เช่น ประธานกรรมการ/กรรมการ/กรรมการและเลขานุการ',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_committee_member` (`committee_id`, `user_id`),
  KEY `ix_committeemember_user` (`user_id`),
  CONSTRAINT `fk_committeemember_committee` FOREIGN KEY (`committee_id`) REFERENCES `committees` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_committeemember_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- แผนจัดซื้อจัดจ้างประจำปี (D03 — เฟส 3) ----------
-- แต่ละแถวคือรายการที่วางแผนจะจัดซื้อ/จ้างหนึ่งรายการ (ไม่มีตาราง _items แยกตามสเปก)
-- จ่ายเลขที่เอกสารตอนสร้างทันที ใช้ approvals ตารางกลางเหมือนใบเบิกวัสดุของ B03
CREATE TABLE `procurement_plans` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `item_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ชื่อรายการที่วางแผนจะจัดซื้อ/จ้าง',
  `budget_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `funding_source_id` smallint(5) unsigned DEFAULT NULL,
  `procurement_method` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'ข้อความอิสระ เช่น วิธีเฉพาะเจาะจง/e-bidding',
  `planned_month` tinyint(3) unsigned DEFAULT NULL COMMENT 'เดือนที่คาดว่าจะดำเนินการ 1-12',
  `responsible_department_id` int(11) DEFAULT NULL,
  `status` enum('pending','approved','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_procplan_docno` (`doc_no`),
  KEY `ix_procplan_status` (`status`, `fiscal_year_id`),
  KEY `ix_procplan_fy` (`fiscal_year_id`),
  KEY `ix_procplan_funding` (`funding_source_id`),
  KEY `ix_procplan_dept` (`responsible_department_id`),
  CONSTRAINT `fk_procplan_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_procplan_funding` FOREIGN KEY (`funding_source_id`) REFERENCES `funding_sources` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_procplan_dept` FOREIGN KEY (`responsible_department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_procplan_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- รายงานขอซื้อขอจ้าง (D04 — เฟส 3) ----------
-- จ่ายเลขที่เอกสารตอนสร้างทันที ใช้ approvals ตารางกลาง — เหมือน procurement_plans ของ D03
-- และ createRequisition() ของ B03 ทุกประการ total_amount คำนวณจากผลรวมรายการย่อยเสมอ
CREATE TABLE `procurement_requests` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `procurement_plan_id` int(10) unsigned DEFAULT NULL COMMENT 'อ้างอิงรายการในแผนจัดซื้อประจำปี ถ้ามี — ไม่บังคับ',
  `vendor_id` int(10) unsigned DEFAULT NULL COMMENT 'ผู้ขายที่คาดว่าจะติดต่อ ถ้าทราบแล้ว — ไม่บังคับ',
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `procurement_method` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'ข้อความอิสระ เช่น วิธีเฉพาะเจาะจง/e-bidding',
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'คำนวณจากผลรวม procurement_request_items เสมอ ไม่รับค่าจากผู้ใช้ตรง ๆ',
  `reason` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` enum('pending','approved','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_procreq_docno` (`doc_no`),
  KEY `ix_procreq_status` (`status`, `fiscal_year_id`),
  KEY `ix_procreq_fy` (`fiscal_year_id`),
  KEY `ix_procreq_plan` (`procurement_plan_id`),
  KEY `ix_procreq_vendor` (`vendor_id`),
  CONSTRAINT `fk_procreq_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_procreq_plan` FOREIGN KEY (`procurement_plan_id`) REFERENCES `procurement_plans` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_procreq_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_procreq_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `procurement_request_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `request_id` int(10) unsigned NOT NULL,
  `item_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `quantity` decimal(12,3) NOT NULL,
  `unit` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estimated_unit_price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `estimated_total` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'quantity * estimated_unit_price คำนวณตอนบันทึก',
  PRIMARY KEY (`id`),
  KEY `ix_procreqitem_request` (`request_id`),
  CONSTRAINT `fk_procreqitem_request` FOREIGN KEY (`request_id`) REFERENCES `procurement_requests` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- ขอบเขตของงาน TOR (D05 — เฟส 3, ปิดเฟส 3) ----------
-- draft -> เพิ่ม/แก้สเปกได้เรื่อย ๆ -> ปิดร่าง (finalize) เหมือน stock_counts ของ B04 เป๊ะ
-- จ่ายเลขที่เอกสารตอนปิดร่างเท่านั้น (doc_no เป็น NULL จนกว่าจะ finalize)
CREATE TABLE `tor_documents` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'เติมตอนปิดร่าง ไม่ใช่ตอนสร้าง',
  `procurement_request_id` int(10) unsigned NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `committee_id` int(10) unsigned DEFAULT NULL COMMENT 'คณะกรรมการผู้จัดทำ ถ้ามี — ไม่บังคับ',
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prepared_date` date NOT NULL,
  `status` enum('draft','finalized') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finalized_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_tor_docno` (`doc_no`),
  KEY `ix_tor_status` (`status`, `prepared_date`),
  KEY `ix_tor_request` (`procurement_request_id`),
  KEY `ix_tor_committee` (`committee_id`),
  KEY `ix_tor_fy` (`fiscal_year_id`),
  CONSTRAINT `fk_tor_request` FOREIGN KEY (`procurement_request_id`) REFERENCES `procurement_requests` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_tor_committee` FOREIGN KEY (`committee_id`) REFERENCES `committees` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_tor_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_tor_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tor_specs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tor_document_id` int(10) unsigned NOT NULL,
  `spec_no` int(11) NOT NULL COMMENT 'ลำดับข้อสเปก กำหนดอัตโนมัติเรียงจาก 1',
  `description` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `quantity` decimal(12,3) DEFAULT NULL,
  `unit` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_torspec_no` (`tor_document_id`, `spec_no`),
  CONSTRAINT `fk_torspec_document` FOREIGN KEY (`tor_document_id`) REFERENCES `tor_documents` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- สัญญาและงวดงาน (E01 — เฟส 4) ----------
-- จ่ายเลขที่เอกสารตอนสร้างทันที ไม่มีขั้นตอนอนุมัติแยก (สัญญาบันทึกข้อตกลงที่อนุมัติแล้วจากเฟส 3)
-- percent ของทุกงวดงานรวมกันต้องเป็น 100.00 พอดี ตรวจตอนสร้าง — ดูคอมเมนต์หัวแผน E01
CREATE TABLE `contracts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `vendor_id` int(10) unsigned NOT NULL,
  `procurement_request_id` int(10) unsigned DEFAULT NULL,
  `contract_type` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ข้อความอิสระ เช่น จ้างเหมาบริการ/ซื้อขาย/จ้างก่อสร้าง',
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `wht_rate` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'อัตราภาษีหัก ณ ที่จ่าย (%) เช่น 3.00',
  `wht_amount` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'amount × wht_rate / 100 คำนวณตอนสร้าง',
  `fine_rate` decimal(6,4) NOT NULL DEFAULT 0.0000 COMMENT 'อัตราค่าปรับต่อวัน เป็นเศษส่วนของ amount เช่น 0.0001 = 0.01%/วัน',
  `deadline_date` date NOT NULL,
  `warranty_months` int(11) NOT NULL DEFAULT 0,
  `status` enum('active','completed','terminated') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_contract_docno` (`doc_no`),
  KEY `ix_contract_status` (`status`, `deadline_date`),
  KEY `ix_contract_fy` (`fiscal_year_id`),
  KEY `ix_contract_vendor` (`vendor_id`),
  KEY `ix_contract_request` (`procurement_request_id`),
  CONSTRAINT `fk_contract_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_contract_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_contract_request` FOREIGN KEY (`procurement_request_id`) REFERENCES `procurement_requests` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_contract_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `contract_milestones` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `contract_id` int(10) unsigned NOT NULL,
  `milestone_no` int(11) NOT NULL COMMENT 'ลำดับงวดงาน เริ่มจาก 1',
  `percent` decimal(5,2) NOT NULL COMMENT 'สัดส่วนของมูลค่าสัญญา — รวมทุกงวดของสัญญาเดียวกันต้องเท่ากับ 100.00',
  `amount` decimal(14,2) NOT NULL COMMENT 'contracts.amount × percent / 100 คำนวณตอนสร้าง',
  `due_date` date NOT NULL,
  `delivered_date` date DEFAULT NULL,
  `fine_days` int(11) DEFAULT NULL COMMENT 'จำนวนวันที่ส่งช้า คำนวณตอนบันทึก delivered_date',
  `fine_amount` decimal(14,2) DEFAULT NULL COMMENT 'contracts.amount × contracts.fine_rate × fine_days',
  `status` enum('pending','delivered') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_milestone_no` (`contract_id`, `milestone_no`),
  CONSTRAINT `fk_milestone_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- หลักประกันสัญญา (E02 — เฟส 4) ----------
-- จ่ายเลขที่เอกสารตอนสร้างทันที ไม่มีขั้นตอนอนุมัติแยก — สถานะเปลี่ยนแบบ state transition ธรรมดา
-- (held -> returned หรือ held -> forfeited) ไม่ใช่ workflow อนุมัติ
CREATE TABLE `contract_guarantees` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contract_id` int(10) unsigned NOT NULL,
  `guarantee_kind` enum('ซอง','สัญญา','ผลงาน') COLLATE utf8mb4_unicode_ci NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `issuer` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'ผู้ออกหลักประกัน เช่น ชื่อธนาคาร — ไม่บังคับ',
  `reference_no` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'เลขที่หนังสือค้ำประกัน/เช็ค — ไม่บังคับ',
  `received_date` date NOT NULL,
  `expiry_date` date NOT NULL,
  `return_date` date DEFAULT NULL,
  `forfeit_reason` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` enum('held','returned','forfeited') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'held',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_guarantee_docno` (`doc_no`),
  KEY `ix_guarantee_status` (`status`, `expiry_date`),
  KEY `ix_guarantee_contract` (`contract_id`),
  CONSTRAINT `fk_guarantee_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_guarantee_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- ตรวจรับพัสดุ (E03 — เฟส 4) ----------
-- รูปแบบ draft -> เพิ่มรายการ + กรรมการลงนามทีละคน -> ปิดการตรวจรับ (finalize)
-- เหมือน tor_documents (D05) ไม่ใช่ตารางกลาง approvals — ดูเหตุผลในหัวแผน E03
CREATE TABLE `inspections` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `committee_id` int(10) unsigned NOT NULL,
  `delivery_note_no` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `invoice_no` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `inspection_date` date NOT NULL,
  `result` enum('pending','ผ่าน','ไม่ผ่าน') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `status` enum('draft','finalized') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finalized_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_inspection_docno` (`doc_no`),
  KEY `ix_inspection_status` (`status`),
  KEY `ix_inspection_contract` (`contract_id`),
  KEY `ix_inspection_committee` (`committee_id`),
  KEY `ix_inspection_fy` (`fiscal_year_id`),
  CONSTRAINT `fk_inspection_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_inspection_committee` FOREIGN KEY (`committee_id`) REFERENCES `committees` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_inspection_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_inspection_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- id เป็น bigint unsigned ให้ตรงกับ assets.inspection_item_id ที่ C01 เตรียมไว้ล่วงหน้าแล้ว
CREATE TABLE `inspection_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `inspection_id` int(10) unsigned NOT NULL,
  `item_no` int(11) NOT NULL,
  `target_type` enum('asset','material') COLLATE utf8mb4_unicode_ci NOT NULL,
  `material_id` int(10) unsigned DEFAULT NULL COMMENT 'ใช้เมื่อ target_type=material',
  `asset_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'ใช้เมื่อ target_type=asset',
  `asset_category_id` smallint(5) unsigned DEFAULT NULL COMMENT 'ใช้เมื่อ target_type=asset',
  `qty` decimal(12,3) NOT NULL,
  `unit_cost` decimal(12,4) NOT NULL,
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `target_id` bigint(20) unsigned DEFAULT NULL COMMENT 'assets.id หรือ stock_receipts.id ที่สร้างตอน finalize — NULL จนกว่าจะลงทะเบียน',
  `registered_at` datetime DEFAULT NULL COMMENT 'กันการลงทะเบียนซ้ำ (idempotency guard)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_inspection_item_no` (`inspection_id`, `item_no`),
  KEY `ix_inspection_item_material` (`material_id`),
  KEY `ix_inspection_item_category` (`asset_category_id`),
  CONSTRAINT `fk_inspection_item_inspection` FOREIGN KEY (`inspection_id`) REFERENCES `inspections` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_inspection_item_material` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_inspection_item_category` FOREIGN KEY (`asset_category_id`) REFERENCES `asset_categories` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `inspection_committee_signoffs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `inspection_id` int(10) unsigned NOT NULL,
  `committee_member_id` int(10) unsigned NOT NULL,
  `decision` enum('accept','reject') COLLATE utf8mb4_unicode_ci NOT NULL,
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `signed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_inspection_signoff_member` (`inspection_id`, `committee_member_id`),
  CONSTRAINT `fk_signoff_inspection` FOREIGN KEY (`inspection_id`) REFERENCES `inspections` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_signoff_committee_member` FOREIGN KEY (`committee_member_id`) REFERENCES `committee_members` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- nav_items ----------
CREATE TABLE `nav_items` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` smallint(5) unsigned DEFAULT NULL,
  `module` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `label_th` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `icon` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `url` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `permission_code` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  KEY `ix_nav_parent` (`parent_id`, `sort_order`),
  KEY `ix_nav_active` (`is_active`, `sort_order`),
  CONSTRAINT `fk_nav_parent` FOREIGN KEY (`parent_id`) REFERENCES `nav_items` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- system_metrics (A08 — ตัววัดการเติบโตของระบบ, สเปกหัวข้อ 5.7) ----------
CREATE TABLE `system_metrics` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `captured_on` date NOT NULL,
  `metric_key` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `metric_value` bigint(20) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_metric_day` (`captured_on`, `metric_key`),
  KEY `ix_metric_key_date` (`metric_key`, `captured_on`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- ตั้งเบิก (E04 — เฟส 4, แผนสุดท้ายของเฟส) ----------
-- ตั้งเบิกหนึ่งใบต่อหนึ่งงวดงานที่ส่งมอบแล้วเท่านั้น (contract_milestones.status='delivered')
-- single-action ไม่มีขั้นตอนอนุมัติในระบบนี้ — ดูเหตุผลในหัวแผน E04
CREATE TABLE `disbursements` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contract_id` int(10) unsigned NOT NULL,
  `contract_milestone_id` int(10) unsigned NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `wht_amount` decimal(14,2) NOT NULL,
  `fine_amount` decimal(14,2) NOT NULL,
  `net_amount` decimal(14,2) NOT NULL,
  `disbursement_date` date NOT NULL,
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_disbursement_docno` (`doc_no`),
  UNIQUE KEY `uniq_disbursement_milestone` (`contract_milestone_id`),
  KEY `ix_disbursement_contract` (`contract_id`),
  CONSTRAINT `fk_disbursement_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_disbursement_milestone` FOREIGN KEY (`contract_milestone_id`) REFERENCES `contract_milestones` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_disbursement_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- แม่แบบเอกสาร (F01 — เฟส 5 ส่วนที่ 1) ----------
CREATE TABLE `doc_templates` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name_th` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `body_html` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `paper_size` enum('A4','A4-landscape') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'A4',
  `version` int(10) unsigned NOT NULL DEFAULT 1,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_doc_template_code` (`code`),
  KEY `ix_doc_template_active` (`is_active`),
  CONSTRAINT `fk_doc_template_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ลบ fields ตามไปด้วยเมื่อลบแม่แบบ (CASCADE) — เหมือน contract_milestones/inspection_items
CREATE TABLE `doc_template_fields` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `template_id` int(10) unsigned NOT NULL,
  `field_key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `label_th` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_loop` tinyint(1) NOT NULL DEFAULT 0,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_template_field_key` (`template_id`, `field_key`),
  CONSTRAINT `fk_template_field_template` FOREIGN KEY (`template_id`) REFERENCES `doc_templates` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- ออกเอกสาร (F02 — เฟส 5 ส่วนที่ 1) ----------
-- id เป็น bigint unsigned เพราะเป็นตารางที่จะเติบโตเรื่อย ๆ ทุกครั้งที่มีการพิมพ์ (เหมือน stock_ledger)
CREATE TABLE `generated_documents` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `template_id` int(10) unsigned NOT NULL,
  `template_version` int(10) unsigned NOT NULL,
  `source_type` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_id` int(10) unsigned NOT NULL,
  `content_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `generated_by` int(11) DEFAULT NULL,
  `generated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_generated_doc_template` (`template_id`),
  KEY `ix_generated_doc_source` (`source_type`, `source_id`),
  CONSTRAINT `fk_generated_doc_template` FOREIGN KEY (`template_id`) REFERENCES `doc_templates` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_generated_doc_user` FOREIGN KEY (`generated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ตาราง 1:1 แยกเนื้อหา HTML ยาว ๆ ออกจาก metadata (ตามสเปก) — id ไม่ auto_increment เอง
-- เขียนค่า id ให้ตรงกับ generated_documents.id ที่เพิ่งสร้างเสมอ (ดู renderer.php Task 2)
CREATE TABLE `generated_document_bodies` (
  `id` bigint(20) unsigned NOT NULL,
  `body_html` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_generated_doc_body` FOREIGN KEY (`id`) REFERENCES `generated_documents` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- ชุดตรวจ สตง./ว.804 (G01 — เฟส 5 ส่วนที่สอง) ----------
CREATE TABLE `audit_checklist` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `category` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `code` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `question_th` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_audit_checklist_code` (`code`),
  KEY `ix_audit_checklist_category` (`category`),
  KEY `ix_audit_checklist_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- id เป็น bigint unsigned ให้ตรงชนิดกับ attachments.entity_id (polymorphic ไม่มี FK จริง
-- แต่ค่าต้องอยู่ในช่วงที่ attachments.entity_id รับได้)
CREATE TABLE `audit_checklist_results` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `checklist_id` smallint(5) unsigned NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `result` enum('ผ่าน','ไม่ผ่าน','ไม่เกี่ยวข้อง') COLLATE utf8mb4_unicode_ci NOT NULL,
  `note` varchar(1000) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `checked_by` int(11) DEFAULT NULL,
  `checked_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_audit_result_year` (`checklist_id`, `fiscal_year_id`),
  KEY `ix_audit_result_fy` (`fiscal_year_id`),
  CONSTRAINT `fk_audit_result_checklist` FOREIGN KEY (`checklist_id`) REFERENCES `audit_checklist` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_audit_result_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_audit_result_user` FOREIGN KEY (`checked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Smart Repair 2.0, HA Calibration/PM, Asset Transfers/Loans, Service Contracts, Stock Disposal & Vehicle EMS =====
CREATE TABLE `repair_status_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `repair_id` int(11) NOT NULL,
  `from_status` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `to_status` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `actor_user_id` int(11) DEFAULT NULL,
  `assigned_user_id` int(11) DEFAULT NULL,
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_rslog_repair` (`repair_id`, `created_at`),
  CONSTRAINT `fk_rslog_repair` FOREIGN KEY (`repair_id`) REFERENCES `repairs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_rslog_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `facility_locations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `building` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `floor` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `room_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `department_id` int(11) DEFAULT NULL,
  `utility_zone` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'ไฟฟ้า/ประปา/ปรับอากาศ/ก๊าซทางการแพทย์/อาคารทั่วไป',
  `qr_token` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_facloc_code` (`code`),
  UNIQUE KEY `uniq_facloc_token` (`qr_token`),
  KEY `ix_facloc_dept` (`department_id`, `is_active`),
  CONSTRAINT `fk_facloc_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pm_schedules` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `target_type` enum('asset','facility') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'asset',
  `asset_id` int(11) DEFAULT NULL,
  `facility_location_id` int(10) unsigned DEFAULT NULL,
  `title` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `interval_months` smallint(5) unsigned NOT NULL DEFAULT '6',
  `responsible_team` enum('biomed','it','facility','vehicle') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'biomed',
  `assigned_user_id` int(11) DEFAULT NULL,
  `checklist_text` text COLLATE utf8mb4_unicode_ci,
  `last_done_date` date DEFAULT NULL,
  `next_due_date` date NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_pmsched_due` (`is_active`, `next_due_date`),
  KEY `ix_pmsched_asset` (`asset_id`),
  KEY `ix_pmsched_loc` (`facility_location_id`),
  CONSTRAINT `fk_pmsched_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pmsched_loc` FOREIGN KEY (`facility_location_id`) REFERENCES `facility_locations` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pmsched_user` FOREIGN KEY (`assigned_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pm_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `schedule_id` int(10) unsigned DEFAULT NULL,
  `asset_id` int(11) DEFAULT NULL,
  `facility_location_id` int(10) unsigned DEFAULT NULL,
  `performed_date` date NOT NULL,
  `performed_by` int(11) DEFAULT NULL,
  `performer_name` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `vendor_id` int(10) unsigned DEFAULT NULL,
  `checklist_result_text` text COLLATE utf8mb4_unicode_ci,
  `result` enum('pass','conditional','fail_needs_repair') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pass',
  `followup_repair_id` int(11) DEFAULT NULL,
  `cost` decimal(12,2) NOT NULL DEFAULT '0.00',
  `next_due_date` date DEFAULT NULL,
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pmlog_docno` (`doc_no`),
  KEY `ix_pmlog_asset` (`asset_id`, `performed_date`),
  KEY `ix_pmlog_sched` (`schedule_id`),
  CONSTRAINT `fk_pmlog_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_pmlog_sched` FOREIGN KEY (`schedule_id`) REFERENCES `pm_schedules` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_pmlog_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pmlog_loc` FOREIGN KEY (`facility_location_id`) REFERENCES `facility_locations` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `asset_calibrations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `asset_id` int(11) NOT NULL,
  `calibration_date` date NOT NULL,
  `next_calibration_date` date NOT NULL,
  `performed_by_type` enum('moph_me','external_agency','in_house') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'moph_me',
  `vendor_id` int(10) unsigned DEFAULT NULL,
  `agency_name` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `certificate_no` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sticker_code` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tolerance_summary` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `electrical_safety_pass` tinyint(1) NOT NULL DEFAULT '1',
  `result` enum('pass','adjusted_pass','fail_out_of_service') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pass',
  `followup_repair_id` int(11) DEFAULT NULL,
  `cost` decimal(12,2) NOT NULL DEFAULT '0.00',
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `recorded_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_assetcal_docno` (`doc_no`),
  KEY `ix_assetcal_asset` (`asset_id`, `calibration_date`),
  KEY `ix_assetcal_next` (`next_calibration_date`),
  CONSTRAINT `fk_assetcal_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_assetcal_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_assetcal_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_assetcal_user` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `asset_transfers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `transfer_date` date NOT NULL,
  `from_department_id` int(11) DEFAULT NULL,
  `to_department_id` int(11) NOT NULL,
  `to_location` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `to_custodian_user_id` int(11) DEFAULT NULL,
  `to_responsible_person` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `source_count_id` bigint(20) unsigned DEFAULT NULL,
  `reason` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` enum('pending','approved','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `created_by` int(11) DEFAULT NULL,
  `decided_by` int(11) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_assettrn_docno` (`doc_no`),
  KEY `ix_assettrn_status` (`status`, `transfer_date`),
  KEY `ix_assettrn_to_dept` (`to_department_id`),
  CONSTRAINT `fk_assettrn_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_assettrn_from_dept` FOREIGN KEY (`from_department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_assettrn_to_dept` FOREIGN KEY (`to_department_id`) REFERENCES `departments` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_assettrn_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `asset_transfer_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `transfer_id` bigint(20) unsigned NOT NULL,
  `asset_id` int(11) NOT NULL,
  `from_department_id` int(11) DEFAULT NULL,
  `from_location` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `from_responsible_person` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_assettrni_pair` (`transfer_id`, `asset_id`),
  KEY `ix_assettrni_asset` (`asset_id`),
  CONSTRAINT `fk_assettrni_transfer` FOREIGN KEY (`transfer_id`) REFERENCES `asset_transfers` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_assettrni_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `asset_loans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `loan_kind` enum('inter_ward','repair_backup','patient_homeward') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'inter_ward',
  `asset_id` int(11) NOT NULL,
  `from_department_id` int(11) DEFAULT NULL,
  `borrower_department_id` int(11) DEFAULT NULL,
  `borrower_user_id` int(11) DEFAULT NULL,
  `borrower_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `borrower_phone` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `patient_hn` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `patient_cid_hash` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `caregiver_address` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `linked_repair_id` int(11) DEFAULT NULL,
  `loan_date` datetime NOT NULL,
  `due_date` date NOT NULL,
  `returned_at` datetime DEFAULT NULL,
  `returned_to_user_id` int(11) DEFAULT NULL,
  `out_condition` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `return_condition` enum('good','needs_cleaning','damaged') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` enum('active','returned','cancelled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_assetloan_docno` (`doc_no`),
  KEY `ix_assetloan_asset` (`asset_id`, `status`),
  KEY `ix_assetloan_due` (`status`, `due_date`),
  CONSTRAINT `fk_assetloan_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_assetloan_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_assetloan_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `asset_service_contracts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `contract_code` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `coverage_type` enum('warranty','full_ma','preventive_only','labor_only') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'full_ma',
  `contract_id` int(10) unsigned DEFAULT NULL,
  `vendor_id` int(10) unsigned DEFAULT NULL,
  `vendor_name` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `vendor_phone` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `contract_amount` decimal(14,2) NOT NULL DEFAULT '0.00',
  `pm_visits_per_year` tinyint(3) unsigned NOT NULL DEFAULT '2',
  `response_sla_hours` smallint(5) unsigned NOT NULL DEFAULT '24',
  `status` enum('active','expired','cancelled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_asc_code` (`contract_code`),
  KEY `ix_asc_dates` (`status`, `end_date`),
  CONSTRAINT `fk_asc_contract` FOREIGN KEY (`contract_id`) REFERENCES `contracts` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_asc_vendor` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `asset_service_contract_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `service_contract_id` int(10) unsigned NOT NULL,
  `asset_id` int(11) NOT NULL,
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_asci_pair` (`service_contract_id`, `asset_id`),
  KEY `ix_asci_asset` (`asset_id`),
  CONSTRAINT `fk_asci_sc` FOREIGN KEY (`service_contract_id`) REFERENCES `asset_service_contracts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_asci_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_disposals` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `disposal_date` date NOT NULL,
  `disposal_reason` enum('expired','damaged','recalled','obsolete','qc_failed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'expired',
  `committee_id` int(10) unsigned DEFAULT NULL,
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` enum('pending','approved','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `total_value` decimal(14,2) NOT NULL DEFAULT '0.00',
  `created_by` int(11) DEFAULT NULL,
  `approved_by` int(11) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_stkdisp_docno` (`doc_no`),
  KEY `ix_stkdisp_wh_status` (`warehouse_id`, `status`, `disposal_date`),
  CONSTRAINT `fk_stkdisp_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_stkdisp_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_stkdisp_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_disposal_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `disposal_id` bigint(20) unsigned NOT NULL,
  `material_id` int(10) unsigned NOT NULL,
  `lot_id` bigint(20) unsigned NOT NULL,
  `qty` decimal(12,3) NOT NULL,
  `unit_cost` decimal(12,4) NOT NULL DEFAULT '0.0000',
  `line_value` decimal(14,2) NOT NULL DEFAULT '0.00',
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_stkdispi_disp` (`disposal_id`),
  KEY `ix_stkdispi_lot` (`lot_id`),
  CONSTRAINT `fk_stkdispi_disp` FOREIGN KEY (`disposal_id`) REFERENCES `stock_disposals` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_stkdispi_mat` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_loans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fiscal_year_id` smallint(5) unsigned NOT NULL,
  `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
  `direction` enum('lend_out','borrow_in') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'lend_out',
  `partner_hospital` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `material_id` int(10) unsigned NOT NULL,
  `source_lot_id` bigint(20) unsigned DEFAULT NULL,
  `return_lot_id` bigint(20) unsigned DEFAULT NULL,
  `qty` decimal(12,3) NOT NULL,
  `qty_settled` decimal(12,3) NOT NULL DEFAULT '0.000',
  `unit_cost` decimal(12,4) NOT NULL DEFAULT '0.0000',
  `loan_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `settled_date` date DEFAULT NULL,
  `status` enum('open','settled','cancelled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_stkloan_docno` (`doc_no`),
  KEY `ix_stkloan_wh_status` (`warehouse_id`, `status`),
  CONSTRAINT `fk_stkloan_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_stkloan_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_stkloan_mat` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `vehicle_readiness_checks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `asset_id` int(11) NOT NULL,
  `check_date` date NOT NULL,
  `shift_name` enum('เช้า','บ่าย','ดึก') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'เช้า',
  `mileage` int(11) DEFAULT NULL,
  `fuel_level` enum('full','three_quarters','half','quarter','low') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'full',
  `oxygen_psi` int(11) DEFAULT NULL,
  `defib_ok` tinyint(1) NOT NULL DEFAULT '1',
  `suction_ok` tinyint(1) NOT NULL DEFAULT '1',
  `siren_light_ok` tinyint(1) NOT NULL DEFAULT '1',
  `tire_brake_ok` tinyint(1) NOT NULL DEFAULT '1',
  `overall_ready` tinyint(1) NOT NULL DEFAULT '1',
  `followup_repair_id` int(11) DEFAULT NULL,
  `note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `checked_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_vrc_asset_date` (`asset_id`, `check_date`),
  CONSTRAINT `fk_vrc_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_vrc_user` FOREIGN KEY (`checked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `vehicle_trips` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `asset_id` int(11) NOT NULL,
  `trip_type` enum('ems_refer','official','community','supply') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ems_refer',
  `destination` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `purpose` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `driver_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `depart_at` datetime NOT NULL,
  `return_at` datetime DEFAULT NULL,
  `odometer_start` int(11) NOT NULL,
  `odometer_end` int(11) DEFAULT NULL,
  `distance_km` int(11) DEFAULT NULL,
  `status` enum('in_transit','completed','cancelled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in_transit',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_vtrip_asset` (`asset_id`, `depart_at`),
  CONSTRAINT `fk_vtrip_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_vtrip_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `vehicle_fuel_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `asset_id` int(11) NOT NULL,
  `fill_date` date NOT NULL,
  `odometer` int(11) NOT NULL,
  `liters` decimal(10,3) NOT NULL,
  `price_per_liter` decimal(10,3) NOT NULL DEFAULT '0.000',
  `total_cost` decimal(12,2) NOT NULL,
  `km_per_liter` decimal(8,2) DEFAULT NULL,
  `station_or_receipt` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `recorded_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_vfuel_asset` (`asset_id`, `fill_date`),
  CONSTRAINT `fk_vfuel_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_vfuel_user` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== ข้อมูล: แผนก (dictionary) =====
INSERT INTO `departments` (`id`,`name`,`code`,`sort_order`,`active`) VALUES
(1,'IT',NULL,10,1),
(2,'งานประกัน',NULL,20,1),
(3,'กลุ่มการพยาบาล',NULL,30,1),
(4,'OPD',NULL,40,1),
(5,'IPD',NULL,50,1),
(6,'ER',NULL,60,1),
(7,'NCD',NULL,70,1),
(8,'LR',NULL,80,1),
(9,'LAB',NULL,90,1),
(10,'X-Ray',NULL,100,1),
(11,'รังสี',NULL,105,1),
(12,'ห้องยา',NULL,110,1),
(13,'ห้องบัตร',NULL,120,1),
(14,'ทันตกรรม',NULL,130,1),
(15,'บริหาร',NULL,140,1),
(16,'PCU',NULL,150,1),
(17,'สุขาภิบาล',NULL,160,1),
(18,'ส่งเสริม',NULL,170,1),
(19,'แพทย์แผนไทย',NULL,180,1),
(20,'กายภาพ',NULL,190,1),
(21,'โรงช่าง/พัสดุ',NULL,200,1),
(22,'โภชนาการ',NULL,210,1),
(23,'ซักฟอก/ซัพพลาย',NULL,220,1),
(24,'จุดบริการอื่นๆ',NULL,999,1);

-- ===== ข้อมูล: ผู้ดูแลระบบ (เปลี่ยนรหัสผ่านทันทีหลังติดตั้ง) =====
INSERT INTO `users` (`id`,`username`,`password`,`fullname`,`position`,`department`,`department_id`,`phone`,`status`) VALUES
(1,'admin','$2y$10$dmE6emtEtYjODhZAiyHvKuh14SGLEQKqP5dH7fhHMZzA.kNZdJkt2','ผู้ดูแลระบบ','System Administrator','IT',1,'000-0000000','active');

SET FOREIGN_KEY_CHECKS = 1;

-- หมายเหตุ: INSERT INTO `settings` ย้ายไปไว้ท้ายสุดของไฟล์นี้โดยตั้งใจ (ดูคอมเมนต์ตรงนั้น) — เดิม
-- เคยอยู่ตรงนี้ แต่ทำให้ installerNeedsSchema() (src/installer.php) เข้าใจผิดว่าติดตั้งเสร็จแล้ว
-- ทั้งที่ RBAC/ข้อมูลหลัก/เมนู/กฎแจ้งเตือนด้านล่างยังไม่ได้รันเลยถ้ามีคำสั่งใดล้มเหลวก่อนถึงตรงนั้น

-- =============================================================================
-- ข้อมูล: ปีงบประมาณและชนิดเอกสาร — เดิมอยู่ใน DB/seeds/pm_fiscal_docs.sql
-- จำเป็นต่อการทำงานพื้นฐาน: ต้องมีปีงบที่ is_current=1 เสมอ มิฉะนั้นการสร้างเอกสาร
-- (ใบเบิก/ใบรับ/สัญญา ฯลฯ) ในทุกโมดูลจะไม่มีปีงบให้ผูกและใช้งานไม่ได้ตั้งแต่ต้น
-- =============================================================================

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
('disp',   'ใบจำหน่ายพัสดุ',                 'จน.', 'asset',      130),
('mcnt',   'ใบตรวจนับวัสดุคงคลัง',              'ตว.', 'inventory',   95),
('trn',    'ใบโอนวัสดุระหว่างคลัง',             'อน.', 'inventory',  115),
('rep',    'ใบแจ้งซ่อมบำรุง',                   'ซบ.', 'repair',     140),
('pwo',    'ใบงานบำรุงรักษาเชิงป้องกัน (PM)',   'บร.', 'repair',     145),
('cal',    'ใบสอบเทียบเครื่องมือแพทย์',          'สท.', 'asset',      150),
('atr',    'ใบโอนย้ายครุภัณฑ์',                 'อค.', 'asset',      155),
('aln',    'ใบยืม-คืนครุภัณฑ์และอุปกรณ์การแพทย์','ยอ.', 'asset',      160),
('mdsp',   'ใบตัดจำหน่ายวัสดุเสื่อมสภาพ',       'จว.', 'inventory',  165),
('mln',    'ใบยืม-คืนเวชภัณฑ์ระหว่างหน่วยงาน',   'ยค.', 'inventory',  170);

-- ===== จุดติดตั้งและอาคารสถานที่มาตรฐานสำหรับแจ้งซ่อม Location QR =====
INSERT IGNORE INTO `facility_locations` (`id`, `code`, `building`, `floor`, `room_name`, `department_id`, `utility_zone`, `qr_token`, `is_active`) VALUES
(1, 'LOC-OPD-01',  'อาคารผู้ป่วยนอก',        'ชั้น 1', 'โถงผู้ป่วยนอกและจุดคัดกรอง OPD', 4,  'ปรับอากาศ/ไฟฟ้า/ทั่วไป', 'KNH-LOC-OPD-01',  1),
(2, 'LOC-ER-01',   'อาคารอุบัติเหตุฉุกเฉิน',  'ชั้น 1', 'ห้องฉุกเฉินและอุบัติเหตุ ER',     6,  'ก๊าซทางการแพทย์/ไฟฟ้าสำรอง', 'KNH-LOC-ER-01', 1),
(3, 'LOC-IPD-01',  'อาคารผู้ป่วยใน',          'ชั้น 2', 'หอผู้ป่วยในรวม IPD',            5,  'ประปา/ปรับอากาศ/ห้องน้ำ', 'KNH-LOC-IPD-01', 1),
(4, 'LOC-LR-01',   'อาคารผู้ป่วยใน',          'ชั้น 1', 'ห้องคลอด LR',                   8,  'ก๊าซทางการแพทย์/ปรับอากาศ', 'KNH-LOC-LR-01', 1),
(5, 'LOC-LAB-01',  'อาคารชันสูตรและรังสี',     'ชั้น 1', 'ห้องปฏิบัติการเทคนิคการแพทย์ LAB', 9,  'ระบบน้ำ RO/ไฟฟ้าควบคุมอุณหภูมิ', 'KNH-LOC-LAB-01', 1),
(6, 'LOC-CSSD-01', 'อาคารสนับสนุนบริการ',     'ชั้น 1', 'อาคารซักฟอกและงานจ่ายกลาง',      23, 'ไอน้ำ/ประปา/ไฟฟ้ากำลัง', 'KNH-LOC-CSSD-01', 1);

-- =============================================================================
-- ข้อมูล: ตารางข้อมูลหลัก (A06) — เดิมอยู่ใน DB/seeds/pm_master.sql
-- =============================================================================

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

-- ===== คลังวัสดุ (warehouses: 7 คลังใหญ่ + 3 คลังย่อย/รพ.สต.) =====
INSERT IGNORE INTO `warehouses`
    (`id`, `code`, `name_th`, `warehouse_kind`, `profile_type`, `parent_warehouse_id`, `department_id`,
     `doc_prefix`, `require_lot_no`, `require_expiry_date`, `default_quarantine_on_receive`, `block_expired_issue`,
     `expiry_warn_days_critical`, `expiry_warn_days_warn`, `expiry_warn_days_notice`, `icon`, `theme_tone`, `sort_order`, `is_active`)
VALUES
(1,  'WH-GEN',       'คลังพัสดุกลาง',                     'main', 'general',        NULL, 21, 'พก',  0, 0, 0, 0, 30,  90,  180, 'fa-solid fa-boxes-stacked',               'brand', 10,  1),
(2,  'WH-DRUG',      'คลังยาเวชภัณฑ์',                    'main', 'pharmacy',       NULL, 12, 'ยา',  1, 1, 0, 1, 90,  180, 365, 'fa-solid fa-pills',                       'ok',    20,  1),
(3,  'WH-LAB',       'คลัง Lab และวิทยาศาสตร์การแพทย์',    'main', 'lab',            NULL, 9,  'LAB', 1, 1, 1, 1, 30,  90,  180, 'fa-solid fa-flask-vial',                  'info',  30,  1),
(4,  'WH-MED',       'คลังเวชภัณฑ์มิใช่ยาและจ่ายกลาง',     'main', 'medical_supply', NULL, 23, 'วพ',  0, 1, 0, 1, 30,  90,  180, 'fa-solid fa-kit-medical',                 'ok',    40,  1),
(5,  'WH-DENT',      'คลังทันตกรรม',                      'main', 'dental',         NULL, 14, 'ทต',  0, 1, 0, 1, 30,  90,  180, 'fa-solid fa-tooth',                       'info',  50,  1),
(6,  'WH-IT',        'คลังคอมพิวเตอร์',                    'main', 'computer',       NULL, 1,  'IT',  0, 0, 0, 0, 30,  90,  180, 'fa-solid fa-computer',                    'brand', 60,  1),
(7,  'WH-MAINT',     'คลังช่างและซ่อมบำรุง',               'main', 'maintenance',    NULL, 21, 'ชบ',  0, 0, 0, 0, 30,  90,  180, 'fa-solid fa-screwdriver-wrench',          'warn',  70,  1),
(8,  'SUB-OPD-DRUG', 'คลังย่อยห้องจ่ายยา OPD/ER',          'sub',  'pharmacy',       2,    12, 'OPD', 1, 1, 0, 1, 30,  90,  180, 'fa-solid fa-prescription-bottle-medical', 'ok',    110, 1),
(9,  'SUB-IPD',      'คลังย่อยหอผู้ป่วยใน',                 'sub',  'medical_supply', 4,    5,  'IPD', 0, 1, 0, 1, 30,  90,  180, 'fa-solid fa-bed-pulse',                   'info',  120, 1),
(10, 'SUB-PCU',      'คลังย่อย รพ.สต. เครือข่าย CUP',       'pcu',  'pharmacy',       2,    16, 'PCU', 1, 1, 0, 1, 60,  120, 180, 'fa-solid fa-house-medical',               'ok',    130, 1);

INSERT IGNORE INTO `warehouse_categories` (`warehouse_id`, `category_id`)
SELECT w.id, c.id FROM `warehouses` w JOIN `material_categories` c
WHERE (w.code = 'WH-GEN'       AND c.code IN ('office','household','other'))
   OR (w.code = 'WH-DRUG'      AND c.code IN ('drug','thai_herb'))
   OR (w.code = 'WH-LAB'       AND c.code IN ('lab'))
   OR (w.code = 'WH-MED'       AND c.code IN ('medical','pharma'))
   OR (w.code = 'WH-DENT'      AND c.code IN ('dental','medical'))
   OR (w.code = 'WH-IT'        AND c.code IN ('computer'))
   OR (w.code = 'WH-MAINT'     AND c.code IN ('electric','fuel','construct','other'))
   OR (w.code = 'SUB-OPD-DRUG' AND c.code IN ('drug','thai_herb','pharma'))
   OR (w.code = 'SUB-IPD'      AND c.code IN ('medical','pharma','drug'))
   OR (w.code = 'SUB-PCU'      AND c.code IN ('drug','thai_herb','medical','pharma'));

INSERT IGNORE INTO `user_warehouses` (`user_id`, `warehouse_id`, `access_level`, `can_receive`, `can_issue`, `can_approve`, `can_count`, `can_close_period`, `is_default`)
SELECT 1, w.id, 'manager', 1, 1, 1, 1, 1, IF(w.id = 1, 1, 0) FROM `warehouses` w;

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

-- ===== หมวดครุภัณฑ์ (asset_categories) — รหัสต้องตรงกับค่า enum assets.category เป๊ะ ๆ =====
INSERT IGNORE INTO `asset_categories` (`code`, `name_th`, `sort_order`, `default_life_years`, `default_salvage_rate`) VALUES
('computer',         'ครุภัณฑ์คอมพิวเตอร์',        10, 5,  0.00),
('office',           'ครุภัณฑ์สำนักงาน',           20, 8,  0.00),
('vehicle',          'ครุภัณฑ์ยานพาหนะและขนส่ง',    30, 10, 10.00),
('medical',          'ครุภัณฑ์การแพทย์',           40, 10, 0.00),
('durable',          'ครุภัณฑ์งานบ้านทั่วไป',       50, 8,  0.00),
('structure',        'ครุภัณฑ์โรงงาน',             60, 15, 0.00),
('construction',     'ครุภัณฑ์ก่อสร้าง',            70, 15, 0.00),
('agriculture',      'ครุภัณฑ์การเกษตร',           80, 8,  0.00),
('electrical_radio', 'ครุภัณฑ์ไฟฟ้าและวิทยุ',       90, 8,  0.00),
('kitchen',          'ครุภัณฑ์เครื่องครัว',          100, 8,  0.00),
('advertising',      'ครุภัณฑ์โฆษณาและเผยแพร่',      110, 8,  0.00),
('other',            'ครุภัณฑ์อื่น ๆ',              120, 5,  0.00);

-- ===== ผู้ลงนาม (org_signatories) — fullname/position_title ส่วนใหญ่เว้นว่างให้กรอกเองภายหลัง =====
INSERT IGNORE INTO `org_signatories` (`role_code`, `fullname`, `position_title`, `sort_order`) VALUES
('director',    '', 'ผู้อำนวยการโรงพยาบาล',       10),
('deputy',      '', 'รองผู้อำนวยการฝ่ายบริหาร',    20),
('head_supply', '', 'หัวหน้ากลุ่มงานพัสดุ',        30),
('officer',     '', 'เจ้าหน้าที่พัสดุ',            40);

-- =============================================================================
-- ข้อมูล: ระบบสิทธิ์ RBAC v2 (A02/A08) — เดิมอยู่ใน DB/seeds/pm_rbac.sql
-- page_permissions เป็นแบบ default-deny: หน้าที่ไม่มีแถวในตารางนี้จะเข้าไม่ได้เลย
-- =============================================================================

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

-- technician: งานซ่อมเต็มรูปแบบ บวกครุภัณฑ์ แดชบอร์ด และการเบิกอะไหล่คลังซ่อมบำรุง
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'technician'
  AND p.code IN ('repair.repair.create','repair.repair.view_own','repair.repair.manage',
                 'asset.asset.view','asset.asset.manage',
                 'inventory.material.view','inventory.requisition.create',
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

-- supply_head: ทุกอย่างในโมดูลพัสดุ รวมสิทธิ์อนุมัติและปิดงวด (ตั้งใจให้ .create คู่กับ .approve
-- อยู่ในบทบาทเดียวกัน — separation of duties บังคับใช้ที่ชั้นแอปพลิเคชัน ไม่ใช่ข้อมูลชุดนี้)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'supply_head'
  AND p.module IN ('asset','inventory','procurement','contract','document','report');

-- inspector: ตรวจรับ พร้อมสิทธิ์ดูข้อมูลที่จำเป็นต่อการตรวจ
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'inspector'
  AND p.code IN ('contract.inspection.perform','contract.contract.manage',
                 'asset.asset.view','inventory.material.view');

-- approver: ทุกสิทธิ์ที่ลงท้ายด้วย .approve บวกรายงานแบบดูเท่านั้น (ไม่รวม report.audit.manage)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `scope`)
SELECT r.id, p.id, 'all' FROM `roles` r JOIN `permissions` p
WHERE r.code = 'approver'
  AND (p.code LIKE '%.approve' OR (p.module = 'report' AND p.code <> 'report.audit.manage'));

-- ---------- page_permissions ----------
-- ค่าเริ่มต้นคือปฏิเสธ: หน้าที่ไม่มีแถวในตารางนี้จะเข้าไม่ได้
INSERT IGNORE INTO `page_permissions` (`page`, `permission_code`, `is_public`, `note`) VALUES
('logout.php',                  NULL,                     1, 'ต้องออกจากระบบได้เสมอ'),
('twofa_setup.php',             NULL,                     1, 'ก่อนเข้าสู่ระบบสมบูรณ์'),
('twofa_verify.php',            NULL,                     1, 'ก่อนเข้าสู่ระบบสมบูรณ์'),
('auth_provider.php',           NULL,                     1, 'เข้าสู่ระบบด้วย Provider ID (ก่อนล็อกอิน)'),
('auth_provider_callback.php',  NULL,                     1, 'Callback สำหรับ Provider ID OAuth'),
('auth_thaid.php',              NULL,                     1, 'เข้าสู่ระบบด้วย ThaiD (ก่อนล็อกอิน)'),
('auth_thaid_callback.php',     NULL,                     1, 'Callback สำหรับ ThaiD OAuth'),
('index.php',                   'core.index.view',        0, NULL),
('profile.php',                 'core.profile.view',      0, NULL),
('scan.php',                    'core.scan.use',          0, NULL),
('scan_qr.php',                 'core.scan.use',          0, NULL),
('my_repairs.php',              'repair.repair.view_own', 0, NULL),
('repair.php',                  'repair.repair.create',   0, NULL),
('repair_print.php',            'repair.repair.view_own', 0, NULL),
('repair_print_external.php',   'repair.repair.view_own', 0, NULL),
('repair_list.php',             'repair.repair.manage',   0, NULL),
('repair_settings.php',         'repair.repair.manage',   0, 'ตั้งค่าเอกสารราชการของระบบแจ้งซ่อม'),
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
('api/test_telegram.php',       'system.settings.manage', 0, 'ทดสอบส่งข้อความแจ้งเตือน Telegram (เรียกจากหน้า settings ด้วย AJAX)'),
('api/test_moph_notify.php',    'system.settings.manage', 0, 'ทดสอบการเชื่อมต่อ MOPH Notify (เรียกจากหน้า settings ด้วย AJAX)'),
('security.php',                'system.settings.manage', 0, NULL),
('upgrade.php',                 'system.settings.manage', 0, NULL),
('setup.php',                   'system.settings.manage', 0, NULL),
('audit_log.php',               'system.audit.view',      0, NULL),
('pm/attachment.php',           'core.index.view',        0, 'ดาวน์โหลดไฟล์แนบ สิทธิ์ต่อไฟล์ตรวจในหน้าเอง'),
('pm/settings/master.php',      'system.settings.manage', 0, 'จัดการข้อมูลหลักของระบบพัสดุ'),
('pm/index.php',                'core.index.view',        0, 'หน้าแรกระบบพัสดุ'),
('pm/settings/health.php',      'system.settings.manage', 0, 'สุขภาพระบบและการเติบโตของข้อมูล'),
('pm/settings/fiscal_year.php', 'system.settings.manage', 0, 'จัดการปีงบประมาณ'),
('pm/inventory/materials.php',  'inventory.material.view', 0, 'ทะเบียนวัสดุ'),
('pm/inventory/receive.php',    'inventory.receipt.create', 0, 'บันทึกใบรับวัสดุเข้าคลัง'),
('pm/inventory/receive_view.php', 'inventory.material.view', 0, 'ดูใบรับวัสดุที่บันทึกแล้ว'),
('pm/inventory/index.php',      'inventory.material.view', 0, 'หน้าแรกคลังวัสดุ'),
('pm/inventory/requisition.php', 'inventory.requisition.create', 0, 'ขอเบิกวัสดุ + รายการของฉัน'),
('pm/inventory/requisition_view.php', 'inventory.requisition.create|inventory.requisition.approve|inventory.requisition.issue|inventory.receipt.create|inventory.material.view', 0, 'ดูรายละเอียดใบเบิก'),
('pm/inventory/requisition_approve.php', 'inventory.requisition.approve', 0, 'อนุมัติใบเบิกวัสดุ'),
('pm/inventory/requisition_issue.php', 'inventory.requisition.issue', 0, 'จ่ายวัสดุตามใบเบิกที่อนุมัติแล้ว'),
('pm/inventory/return.php',     'inventory.receipt.create', 0, 'คืนวัสดุกลับเข้าคลัง'),
('pm/inventory/return_view.php', 'inventory.material.view', 0, 'ดูใบคืนวัสดุ'),
('pm/inventory/count.php',      'inventory.material.manage', 0, 'เริ่มและกรอกผลตรวจนับสต็อก'),
('pm/inventory/count_view.php', 'inventory.material.view', 0, 'ดูผลตรวจนับสต็อก'),
('pm/inventory/ledger.php',     'inventory.material.view', 0, 'ดูบัญชีเดินสะพัดวัสดุรายเดือน + ปิดงวด'),
('pm/inventory/warehouses.php', 'inventory.material.manage', 0, 'ตั้งค่าคลังและสิทธิ์ประจำคลัง'),
('pm/inventory/transfer.php',   'inventory.requisition.issue|inventory.requisition.create', 0, 'โอนวัสดุระหว่างคลัง'),
('pm/asset/depreciation.php',   'asset.asset.view', 0, 'ดูค่าเสื่อมราคาครุภัณฑ์ + คำนวณค่าเสื่อม (ปุ่มคำนวณป้องกันด้วย asset.depreciation.run แยกอีกชั้น)'),
('pm/asset/count.php',          'asset.count.manage', 0, 'เริ่มและกรอกผลตรวจนับครุภัณฑ์ประจำปี'),
('pm/asset/count_view.php',     'asset.asset.view', 0, 'ดูผลตรวจนับครุภัณฑ์ที่ปิดรอบแล้ว'),
('pm/asset/disposal.php',       'asset.asset.manage|asset.disposal.approve|asset.asset.view', 0, 'ยื่นขอจำหน่ายพัสดุ + ดู/อนุมัติคำขอ (ปุ่มอนุมัติป้องกันด้วย asset.disposal.approve แยกอีกชั้น)'),
('pm/procurement/vendor.php',   'procurement.vendor.manage', 0, 'ทะเบียนผู้ขาย'),
('pm/procurement/vendor_view.php', 'procurement.vendor.manage', 0, 'ดูรายละเอียดผู้ขาย + ประวัติการประเมิน + บันทึกผลประเมินใหม่'),
('pm/procurement/committee.php', 'procurement.committee.manage', 0, 'คำสั่งแต่งตั้งคณะกรรมการจัดซื้อจัดจ้าง'),
('pm/procurement/plan.php',     'procurement.plan.view|procurement.plan.approve', 0, 'แผนจัดซื้อจัดจ้างประจำปี (สร้าง+ดู; อนุมัติป้องกันด้วย procurement.plan.approve แยกอีกชั้น)'),
('pm/procurement/request.php',  'procurement.request.create|procurement.request.approve|procurement.plan.view', 0, 'รายงานขอซื้อขอจ้าง (สร้าง+ดู; อนุมัติป้องกันด้วย procurement.request.approve แยกอีกชั้น)'),
('pm/procurement/tor.php',      'document.generate', 0, 'จัดทำเอกสารขอบเขตของงาน (TOR)'),
('pm/asset/detail.php',         'asset.asset.view', 0, 'ดูรายละเอียดครุภัณฑ์ + แก้ไขข้อมูลค่าเสื่อม/แหล่งเงิน + ต้นทุนซ่อมสะสม (แก้ไขจริงป้องกันด้วย asset.asset.manage แยกอีกชั้น)'),
('pm/contract/contract.php',    'contract.contract.manage', 0, 'สัญญาและงวดงาน'),
('pm/contract/guarantee.php',   'contract.guarantee.manage', 0, 'หลักประกันสัญญา'),
('pm/contract/inspection.php',  'core.index.view', 0, 'ตรวจรับพัสดุ (เปิดให้กรรมการที่ถูกแต่งตั้งลงนามได้ — หน้าตรวจสิทธิ์ contract.inspection.perform/ความเป็นกรรมการเอง)'),
('pm/contract/disbursement.php', 'contract.disbursement.submit', 0, 'ตั้งเบิกจ่ายเงิน'),
('pm/document/form.php',        'document.template.manage', 0, 'จัดการแม่แบบเอกสาร'),
('pm/document/generate.php',    'document.generate', 0, 'ออกเอกสารจากแม่แบบ (ปลายทางจากปุ่มพิมพ์ ไม่มีเมนู)'),
('pm/document/print.php',       'document.generate', 0, 'แสดงผล/พิมพ์เอกสารที่ออกแล้ว (ปลายทางจากปุ่มพิมพ์ ไม่มีเมนู)'),
('pm/document/verify.php',      NULL, 1, 'ตรวจสอบเอกสารด้วย QR — ปลายทางจากกระดาษที่พิมพ์แล้ว ล็อกอินอย่างเดียวพอ ไม่ต้องมีสิทธิ์เฉพาะ'),
('pm/report/audit.php',         'report.audit.view|report.audit.manage', 0, 'ชุดตรวจ สตง./ว.804'),
('pm/report/monthly.php',       'report.cost.view', 0, 'รายงานรายเดือน'),
('repair_locations.php',        'repair.repair.manage', 0, 'จุดติดตั้งและอาคารสถานที่ QR'),
('pm/asset/transfer.php',       'asset.asset.view|asset.asset.manage', 0, 'โอนย้ายครุภัณฑ์ข้ามหน่วยงาน'),
('pm/asset/loan.php',           'asset.asset.view|asset.asset.manage', 0, 'ยืม-คืนครุภัณฑ์และอุปกรณ์ Home-Ward'),
('pm/asset/service_contract.php', 'asset.asset.view|asset.asset.manage', 0, 'คุมประกันครุภัณฑ์และสัญญา MA'),
('pm/asset/vehicle_ems.php',    'asset.asset.view|asset.asset.manage|repair.repair.create', 0, 'รถพยาบาลฉุกเฉิน EMS และสมุดคุมเชื้อเพลิง'),
('pm/inventory/disposal.php',   'inventory.material.view|inventory.material.manage', 0, 'ตัดจำหน่ายวัสดุเสื่อมสภาพและยืม-คืนเวชภัณฑ์');

-- ---------- user_roles: บัญชี admin ที่ install.sql สร้างไว้ต้องได้บทบาท admin ทันที ----------
-- ถ้าไม่มีคำสั่งนี้ บัญชี admin ที่เพิ่งติดตั้งใหม่จะไม่มีแถวใน user_roles เลย แล้วจะไปโดน
-- fallback ถัดไปจับให้เป็น 'staff' แทน — เข้าเว็บได้แต่ทำอะไรไม่ได้เลยเพราะ page_permissions
-- เป็น default-deny (ดูหมายเหตุด้านบน)
INSERT IGNORE INTO `user_roles` (`user_id`, `role_id`)
SELECT u.id, r.id FROM `users` u JOIN `roles` r ON r.code = 'admin'
WHERE u.username = 'admin';

-- กันผู้ใช้ตกหล่น (fallback บทบาทสิทธิ์น้อยสุด สำหรับผู้ใช้ที่ไม่มีแถวใน user_roles เลย)
INSERT IGNORE INTO `user_roles` (`user_id`, `role_id`)
SELECT u.id, r.id FROM `users` u JOIN `roles` r ON r.code = 'staff'
WHERE NOT EXISTS (SELECT 1 FROM `user_roles` ur WHERE ur.user_id = u.id);

-- =============================================================================
-- ข้อมูล: เมนูฝั่งซ้าย (A07) — เดิมอยู่ใน DB/seeds/pm_nav.sql
-- =============================================================================
-- แถวเรียงลำดับให้ parent มาก่อน child เสมอ (nav_items.parent_id อ้างตัวเอง — fk_nav_parent —
-- ต่างจาก DB/seeds/pm_nav.sql ต้นฉบับที่ INSERT กลุ่มแบบ parent_id=NULL ก่อนแล้วค่อย UPDATE ย้าย
-- เข้ากลุ่มทีหลัง ที่นี่รวมเป็นค่าสุดท้ายในคำสั่งเดียว จึงต้องเรียงตามลำดับชั้นแทน)
INSERT INTO `nav_items` (`id`, `parent_id`, `module`, `label_th`, `icon`, `url`, `permission_code`, `sort_order`, `is_active`) VALUES
(1,  NULL, 'core',        'ระบบพัสดุ',         'fa-solid fa-boxes-packing',    NULL,                            NULL,                          10, 1),
(2,  1,    'core',        'หน้าแรกพัสดุ',       'fa-solid fa-house',            'pm/index.php',                  'core.index.view',              10, 1),
(10, 1,    'inventory',   'คลังวัสดุ',         'fa-solid fa-boxes-stacked',    NULL,                            NULL,                          30, 1),
(20, 1,    'asset',       'ครุภัณฑ์',           'fa-solid fa-desktop',          NULL,                            NULL,                          20, 1),
(30, 1,    'procurement', 'จัดซื้อจัดจ้าง',      'fa-solid fa-cart-shopping',    NULL,                            NULL,                          40, 1),
(40, 1,    'contract',    'สัญญาและตรวจรับ',     'fa-solid fa-file-signature',   NULL,                            NULL,                          50, 1),
(50, 1,    'document',    'เอกสารและรายงาน',    'fa-solid fa-file-lines',       NULL,                            NULL,                          60, 1),
(60, 1,    'system',      'ตั้งค่าพัสดุ',        'fa-solid fa-sliders',          NULL,                            NULL,                          70, 1),
(11, 10,   'inventory',   'ทะเบียนวัสดุ',       'fa-solid fa-clipboard-list',   'pm/inventory/materials.php',    'inventory.material.view',      10, 1),
(12, 10,   'inventory',   'รับเข้าคลัง',        'fa-solid fa-truck-ramp-box',   'pm/inventory/receive.php',      'inventory.receipt.create',     20, 1),
(13, 10,   'inventory',   'ใบเบิก',            'fa-solid fa-file-export',      'pm/inventory/requisition.php',  'inventory.requisition.create', 30, 1),
(14, 10,   'inventory',   'บัญชีวัสดุ',         'fa-solid fa-book',             'pm/inventory/ledger.php',       'inventory.material.view',      40, 1),
(15, 10,   'inventory',   'หน้าแรกคลังวัสดุ',   'fa-solid fa-boxes-stacked',    'pm/inventory/index.php',        'inventory.material.view',      5,  1),
(16, 10,   'inventory',   'คืนวัสดุ',          'fa-solid fa-rotate-left',      'pm/inventory/return.php',       'inventory.receipt.create',     25, 1),
(17, 10,   'inventory',   'ตรวจนับสต็อก',       'fa-solid fa-clipboard-check',  'pm/inventory/count.php',        'inventory.material.manage',    35, 1),
(18, 10,   'inventory',   'อนุมัติใบเบิก',      'fa-solid fa-stamp',            'pm/inventory/requisition_approve.php', 'inventory.requisition.approve', 32, 1),
(19, 10,   'inventory',   'จ่ายของตามใบเบิก',   'fa-solid fa-box-open',         'pm/inventory/requisition_issue.php',   'inventory.requisition.issue',   33, 1),
(68, 10,   'inventory',   'โอนวัสดุระหว่างคลัง', 'fa-solid fa-right-left',       'pm/inventory/transfer.php',            'inventory.requisition.issue|inventory.requisition.create', 22, 1),
(69, 10,   'inventory',   'ตั้งค่าคลังวัสดุ',    'fa-solid fa-warehouse',        'pm/inventory/warehouses.php',          'inventory.material.manage',     45, 1),
(74, 10,   'inventory',   'ตัดจำหน่ายวัสดุเสื่อมสภาพ', 'fa-solid fa-trash-can-arrow-up', 'pm/inventory/disposal.php',   'inventory.material.view|inventory.material.manage', 42, 1),
(21, 20,   'asset',       'ค่าเสื่อมราคา',      'fa-solid fa-chart-line',       'pm/asset/depreciation.php',     'asset.asset.view|asset.depreciation.run', 10, 1),
(22, 20,   'asset',       'ตรวจนับประจำปี',      'fa-solid fa-clipboard-check',  'pm/asset/count.php',            'asset.count.manage',           20, 1),
(23, 20,   'asset',       'จำหน่ายพัสดุ',       'fa-solid fa-box-archive',      'pm/asset/disposal.php',         'asset.asset.manage|asset.disposal.approve', 30, 1),
(70, 20,   'asset',       'โอนย้ายครุภัณฑ์',     'fa-solid fa-people-carry-box', 'pm/asset/transfer.php',         'asset.asset.view|asset.asset.manage', 25, 1),
(71, 20,   'asset',       'ยืม-คืนครุภัณฑ์และ Home-Ward', 'fa-solid fa-hand-holding-medical', 'pm/asset/loan.php', 'asset.asset.view|asset.asset.manage', 28, 1),
(72, 20,   'asset',       'ประกันและสัญญา MA',   'fa-solid fa-shield-halved',    'pm/asset/service_contract.php', 'asset.asset.view|asset.asset.manage', 35, 1),
(73, 20,   'asset',       'รถพยาบาล EMS และเชื้อเพลิง', 'fa-solid fa-truck-medical', 'pm/asset/vehicle_ems.php', 'asset.asset.view|asset.asset.manage|repair.repair.create', 40, 1),
(66, 20,   'asset',       'รายละเอียดครุภัณฑ์',  'fa-solid fa-circle-info',      'pm/asset/detail.php',           'asset.asset.view',             5,  0),
(67, 20,   'asset',       'ทะเบียนครุภัณฑ์',     'fa-solid fa-boxes-stacked',    'asset_list.php',                'asset.asset.view',             1,  1),
(31, 30,   'procurement', 'แผนจัดซื้อ',         'fa-solid fa-list-check',       'pm/procurement/plan.php',       'procurement.plan.view|procurement.plan.approve', 10, 1),
(32, 30,   'procurement', 'ขอซื้อขอจ้าง',       'fa-solid fa-file-circle-plus', 'pm/procurement/request.php',    'procurement.request.create|procurement.request.approve', 20, 1),
(33, 30,   'document',    'TOR',               'fa-solid fa-file-contract',    'pm/procurement/tor.php',        'document.generate',            30, 1),
(34, 30,   'procurement', 'ผู้ขาย',            'fa-solid fa-truck-field',      'pm/procurement/vendor.php',     'procurement.vendor.manage',    40, 1),
(35, 30,   'procurement', 'คณะกรรมการ',        'fa-solid fa-users',            'pm/procurement/committee.php',  'procurement.committee.manage', 50, 1),
(41, 40,   'contract',    'สัญญา',             'fa-solid fa-file-signature',   'pm/contract/contract.php',      'contract.contract.manage',     10, 1),
(42, 40,   'contract',    'หลักประกัน',         'fa-solid fa-shield-halved',    'pm/contract/guarantee.php',     'contract.guarantee.manage',    20, 1),
(43, 40,   'contract',    'ตรวจรับ',           'fa-solid fa-square-check',     'pm/contract/inspection.php',    'contract.inspection.perform',  30, 1),
(44, 40,   'contract',    'ตั้งเบิก',           'fa-solid fa-money-check-dollar', 'pm/contract/disbursement.php', 'contract.disbursement.submit', 40, 1),
(52, 50,   'report',      'รายงานรายเดือน',     'fa-solid fa-chart-column',     'pm/report/monthly.php',         'report.cost.view',             20, 1),
(53, 50,   'report',      'ชุดตรวจ สตง.',       'fa-solid fa-magnifying-glass-chart', 'pm/report/audit.php',     'report.audit.view|report.audit.manage', 30, 1),
(51, 60,   'document',    'ออกแบบฟอร์ม',        'fa-solid fa-file-lines',       'pm/document/form.php',          'document.template.manage',     50, 1),
(61, 60,   'system',      'ข้อมูลหลัก',         'fa-solid fa-database',         'pm/settings/master.php',        'system.settings.manage',       10, 1),
(62, 60,   'system',      'ชนิดเอกสาร',         'fa-solid fa-file-shield',      'pm/settings/doctype.php',       'system.settings.manage',       20, 0),
(63, 60,   'system',      'ผู้ลงนาม',           'fa-solid fa-signature',        'pm/settings/signatory.php',     'system.settings.manage',       30, 0),
(64, 60,   'system',      'ปีงบประมาณ',         'fa-solid fa-calendar-days',    'pm/settings/fiscal_year.php',   'system.settings.manage',       40, 0),
(65, 60,   'system',      'สุขภาพระบบ',         'fa-solid fa-heart-pulse',      'pm/settings/health.php',        'system.settings.manage',       15, 1);
-- หมายเหตุ: ค่า parent_id/sort_order/is_active ด้านบนคือผลลัพธ์สุดท้ายหลังผ่าน UPDATE สะสม
-- หลายรอบใน DB/seeds/pm_nav.sql ตลอดประวัติการพัฒนา (ดูไฟล์นั้นถ้าต้องการรายละเอียดที่มาแต่ละจุด)
-- id=62/63/64 เป็นโครงเมนูของหน้าที่ยังไม่ถูกสร้างจริง (ชนิดเอกสาร/ผู้ลงนาม/หน้าปีงบฯ แยก — ย้าย
-- เป็นแท็บใน master.php แล้ว) จึงตั้ง is_active=0 ไว้ตามเดิม ไม่ใช่ข้อผิดพลาด

-- =============================================================================
-- ข้อมูล: กฎแจ้งเตือน 5 ข้อของเฟส 1 (B06) — เดิมอยู่ใน DB/seeds/pm_notification_rules.sql
-- ตามสเปกหัวข้อ 11.3 — 3 เหตุการณ์ที่เหลือ (สัญญา/ตรวจรับ) รอโมดูลที่ยังไม่มีในเฟสถัดไป
-- ไม่ส่งจริงจนกว่าจะตั้งค่า token ใน settings.php (telegram_bot_token/moph_notify_token)
-- =============================================================================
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

-- =============================================================================
-- ข้อมูล: การตั้งค่าระบบ (secret/token ถูกล้าง ตั้งค่าจริงใน settings.php)
-- ตั้งใจวางไว้เป็นคำสั่งสุดท้ายของทั้งไฟล์ — installerNeedsSchema() (src/installer.php) ใช้
-- COUNT(*) ของตาราง settings เป็นสัญญาณว่า "ติดตั้งครบทั้งไฟล์แล้วจริงหรือยัง" ถ้าคำสั่งนี้อยู่
-- ก่อนคำสั่งอื่นที่ยังไม่ได้รัน (เช่น RBAC/เมนู/กฎแจ้งเตือนด้านบน) การติดตั้งที่ล้มเหลวกลางคันจะถูก
-- อ่านผิดว่า "เสร็จแล้ว" ทั้งที่ยังไม่ครบ — ต้องอยู่ท้ายสุดเสมอไม่ว่าจะเพิ่มข้อมูลส่วนไหนในอนาคต
-- =============================================================================
INSERT INTO `settings` (`setting_key`,`setting_value`,`setting_type`,`description`,`category`) VALUES
('hospital_name','โรงพยาบาลแก่งสนามนาง','text','ชื่อโรงพยาบาล','general'),
('department_name','กลุ่มงานสุขภาพดิจิทัล','text','ชื่อกลุ่มงาน','general'),
('telegram_bot_token','','text','Telegram Bot Token','notification'),
('telegram_chat_id','','text','Telegram Chat ID','notification'),
('system_url','','text','URL ระบบ','system'),
('items_per_page','100','number','จำนวนรายการต่อหน้า','system'),
('enable_telegram','0','boolean','เปิดใช้งานการแจ้งเตือน Telegram','notification'),
('maintenance_mode','0','boolean','โหมดบำรุงรักษา','system'),
('maintenance_message','ระบบกำลังปิดปรับปรุง กรุณากลับมาใหม่ภายหลัง','text','ข้อความ maintenance mode','system'),
('enable_email_notifications','0','boolean','เปิดใช้งานการแจ้งเตือนอีเมล','notification'),
('theme','light','text','ธีมการแสดงผล','appearance'),
('language','th','text','ภาษา','appearance'),
('date_format','d/m/Y','text','รูปแบบวันที่','appearance'),
('time_format','H:i','text','รูปแบบเวลา','appearance'),
('admin_email','admin@hospital.com','text',NULL,'general'),
('moph_client_id','','text',NULL,'general'),
('moph_secret','','text',NULL,'general'),
('moph_notify_token','','text',NULL,'general'),
('enable_line_notifications','1','text',NULL,'general'),
('color_primary','#0f172a','text',NULL,'general'),
('color_accent','#6366f1','text',NULL,'general'),
('director_name','','text','ชื่อ ผอ. โรงพยาบาล','document'),
('director_title','','text','ตำแหน่ง ผอ.','document'),
('admin_chief_name','','text','ชื่อหัวหน้ากลุ่มงานบริหาร','document'),
('admin_chief_title','','text','ตำแหน่งหัวหน้ากลุ่มงานบริหาร','document'),
('document_form_prefix','นม. 0033','text','คำนำหน้าเลขที่ใบงาน','document'),
('twofa_enabled','0','boolean','เปิดใช้งาน 2FA ทั้งระบบ','security'),
('twofa_required_roles','','text','รหัสบทบาทที่บังคับ 2FA (csv, รหัสจากตาราง roles เช่น admin)','security'),
('twofa_totp_issuer','','text','ชื่อ Issuer สำหรับแอป Authenticator (ว่าง = ใช้ชื่อโรงพยาบาล)','security'),
('twofa_line_setup_message','กรอกหมายเลข CID ที่ลงทะเบียนกับแอปหมอพร้อม เพื่อรับรหัสยืนยันผ่าน LINE','text','ข้อความอธิบายหน้ากรอก CID (LINE OTP)','security'),
('moph_alert_api_url','','text','MOPH Alert API URL (สำหรับส่ง OTP รายบุคคล)','security'),
('moph_alert_client_key','','text','MOPH Alert API Client Key','security'),
('moph_alert_secret_key','','text','MOPH Alert API Secret Key','security');
