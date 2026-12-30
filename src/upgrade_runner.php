<?php
// src/upgrade_runner.php — Database upgrade / health check runner
// ตรวจสอบและติดตั้ง schema ที่ขาดหายไปโดยอัตโนมัติ (safe, idempotent)

/**
 * ตรวจสอบ database และคืน array ของปัญหาที่พบ (ไม่แก้ไขอะไร)
 */
function dbUpgradeCheck(PDO $pdo): array
{
    $issues = [];

    foreach (_upgradeExpectedTables() as $tableName => $def) {
        $tableExists = $pdo->query("SHOW TABLES LIKE '{$tableName}'")->fetchColumn();

        if (!$tableExists) {
            $issues[] = [
                'type'  => 'missing_table',
                'table' => $tableName,
                'label' => "ตาราง `{$tableName}` ขาดหายไป",
            ];
            continue;
        }

        foreach (array_keys($def['columns']) as $colName) {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
            );
            $stmt->execute([$tableName, $colName]);
            if (!$stmt->fetchColumn()) {
                $issues[] = [
                    'type'   => 'missing_column',
                    'table'  => $tableName,
                    'column' => $colName,
                    'label'  => "คอลัมน์ `{$tableName}.{$colName}` ขาดหายไป",
                ];
            }
        }
    }

    // ตรวจความกว้างคอลัมน์ permission_code (ต้อง >= 255 รองรับ OR permissions คั่นด้วย "|")
    foreach (['page_permissions', 'nav_items'] as $permTbl) {
        try {
            $stmt = $pdo->prepare(
                "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'permission_code'"
            );
            $stmt->execute([$permTbl]);
            $maxLen = $stmt->fetchColumn();
            if ($maxLen !== false && (int)$maxLen < 255) {
                $issues[] = [
                    'type'   => 'missing_column',
                    'table'  => $permTbl,
                    'column' => 'permission_code (varchar(255))',
                    'label'  => "คอลัมน์ `{$permTbl}.permission_code` กว้าง {$maxLen} (ต้องขยายเป็น varchar(255))",
                ];
            }
        } catch (PDOException $e) {
            // ข้ามถ้าตารางยังไม่มี
        }
    }

    // ตรวจดัชนี inspection_item_id บน assets (ต้องเป็น non-unique ix_asset_inspection_item และไม่มี uniq_asset_inspection_item เดิม)
    try {
        $hasOldUniq = (int)$pdo->query(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets' AND INDEX_NAME = 'uniq_asset_inspection_item'"
        )->fetchColumn();
        $hasNewIdx = (int)$pdo->query(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets' AND INDEX_NAME = 'ix_asset_inspection_item'"
        )->fetchColumn();
        if ($hasOldUniq > 0 || $hasNewIdx === 0) {
            $issues[] = [
                'type'   => 'missing_column',
                'table'  => 'assets',
                'column' => 'KEY ix_asset_inspection_item',
                'label'  => 'ดัชนี `assets.ix_asset_inspection_item` (non-unique รองรับแตกรายการครุภัณฑ์) ยังไม่ได้อัปเดต',
            ];
        }
    } catch (PDOException $e) {
        // ข้ามถ้าตารางยังไม่มี
    }

    // ตรวจ UNIQUE KEY uniq_users_hash_cid บน users
    try {
        $idxStmt = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'uniq_users_hash_cid'"
        );
        if ((int)$idxStmt->fetchColumn() === 0) {
            $issues[] = [
                'type'   => 'missing_column',
                'table'  => 'users',
                'column' => 'UNIQUE KEY uniq_users_hash_cid',
                'label'  => 'ดัชนี `users.uniq_users_hash_cid` ขาดหายไป',
            ];
        }
    } catch (PDOException $e) {
        // ข้ามถ้าตารางยังไม่มี
    }

    // ตรวจคอลัมน์ GENERATED STORED ที่ต้องแปลงเป็นคอลัมน์ปกติ (รองรับ MySQL 5.6.5-8.4 / MariaDB 10.0-11.x / Navicat)
    foreach ([
        ['materials', 'is_low_stock'],
        ['material_lots', 'is_available'],
        ['material_lots', 'expiry_sort'],
    ] as [$genTbl, $genCol]) {
        try {
            $stmt = $pdo->prepare(
                "SELECT EXTRA FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
            );
            $stmt->execute([$genTbl, $genCol]);
            $extra = $stmt->fetchColumn();
            if ($extra !== false && stripos((string)$extra, 'GENERATED') !== false) {
                $issues[] = [
                    'type'   => 'missing_column',
                    'table'  => $genTbl,
                    'column' => $genCol,
                    'label'  => "คอลัมน์ `{$genTbl}.{$genCol}` ยังเป็น GENERATED STORED (ต้องแปลงเป็นคอลัมน์ปกติ)",
                ];
            }
        } catch (PDOException $e) {
            // ข้ามถ้าตารางยังไม่มี
        }
    }

    // ตรวจ settings keys
    try {
        $existingKeys = $pdo->query("SELECT setting_key FROM settings")->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_keys(_upgradeRequiredSettings()) as $key) {
            if (!in_array($key, $existingKeys, true)) {
                $issues[] = [
                    'type'  => 'missing_setting',
                    'key'   => $key,
                    'label' => "Settings key `{$key}` ขาดหายไป",
                ];
            }
        }
    } catch (PDOException $e) {
        // settings table ไม่มี — ถูกจับที่ missing_table แล้ว
    }

    // ตรวจ departments seed data
    try {
        $deptCount = (int)$pdo->query("SELECT COUNT(*) FROM departments")->fetchColumn();
        if ($deptCount === 0) {
            $issues[] = [
                'type'  => 'missing_seed',
                'table' => 'departments',
                'label' => 'ตาราง departments ว่างเปล่า (ยังไม่มีข้อมูลแผนก)',
            ];
        }
    } catch (PDOException $e) {
        // ตารางไม่มี — จับได้จาก missing_table แล้ว
    }

    // ตรวจ permissions + role_permissions (เช่น report.audit.manage)
    try {
        foreach (_upgradeRequiredPermissions() as $perm) {
            $st = $pdo->prepare("SELECT id FROM permissions WHERE code = ?");
            $st->execute([$perm[0]]);
            $permId = $st->fetchColumn();
            if ($permId === false) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'permissions',
                    'label' => "สิทธิ์ `{$perm[0]}` ขาดหายไปจากตาราง permissions",
                ];
            } else {
                foreach (_upgradeRequiredRolePermissions() as [$roleCode, $permCode]) {
                    if ($permCode !== $perm[0]) continue;
                    $rp = $pdo->prepare(
                        "SELECT COUNT(*) FROM role_permissions rp
                         JOIN roles r ON r.id = rp.role_id
                         WHERE r.code = ? AND rp.permission_id = ?"
                    );
                    $rp->execute([$roleCode, (int)$permId]);
                    if ((int)$rp->fetchColumn() === 0) {
                        $issues[] = [
                            'type'  => 'missing_seed',
                            'table' => 'role_permissions',
                            'label' => "บทบาท `{$roleCode}` ยังไม่ได้รับสิทธิ์ `{$permCode}`",
                        ];
                    }
                }
                // ยืนยันว่า approver ไม่มี report.audit.manage
                if ($perm[0] === 'report.audit.manage') {
                    $rev = $pdo->prepare(
                        "SELECT COUNT(*) FROM role_permissions rp
                         JOIN roles r ON r.id = rp.role_id
                         WHERE r.code = 'approver' AND rp.permission_id = ?"
                    );
                    $rev->execute([(int)$permId]);
                    if ((int)$rev->fetchColumn() > 0) {
                        $issues[] = [
                            'type'  => 'missing_seed',
                            'table' => 'role_permissions',
                            'label' => 'บทบาท `approver` ไม่ควรถือสิทธิ์ `report.audit.manage` (ต้องเพิกถอน)',
                        ];
                    }
                }
                // ยืนยันว่า inspector ไม่มี contract.contract.manage (SoD: อ่านอย่างเดียวด้วย contract.contract.view)
                if ($perm[0] === 'contract.contract.view') {
                    $revInsp = $pdo->query(
                        "SELECT COUNT(*) FROM role_permissions rp
                         JOIN roles r ON r.id = rp.role_id
                         JOIN permissions p ON p.id = rp.permission_id
                         WHERE r.code = 'inspector' AND p.code = 'contract.contract.manage'"
                    );
                    if ((int)$revInsp->fetchColumn() > 0) {
                        $issues[] = [
                            'type'  => 'missing_seed',
                            'table' => 'role_permissions',
                            'label' => 'บทบาท `inspector` ไม่ควรถือสิทธิ์ `contract.contract.manage` (ต้องเพิกถอนเพื่อแยกหน้าที่ SoD)',
                        ];
                    }
                }
            }
        }
    } catch (PDOException $e) {
        // ตารางไม่มี — จับที่ missing_table แล้ว
    }

    // ตรวจ page_permissions (หน้าที่ขาดหรือสิทธิ์ไม่ตรง)
    try {
        $existingPP = $pdo->query("SELECT page, permission_code, is_public FROM page_permissions")
                          ->fetchAll(PDO::FETCH_ASSOC);
        $ppMap = [];
        foreach ($existingPP as $row) {
            $ppMap[$row['page']] = $row;
        }
        foreach (_upgradeRequiredPagePermissions() as $page => [$permCode, $isPublic, $note]) {
            if (!isset($ppMap[$page])) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'page_permissions',
                    'label' => "page_permissions ขาดหน้า `{$page}`",
                ];
            } elseif ($ppMap[$page]['permission_code'] !== $permCode || (int)$ppMap[$page]['is_public'] !== (int)$isPublic) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'page_permissions',
                    'label' => "page_permissions ของหน้า `{$page}` ต้องอัปเดตสิทธิ์ให้ตรงสเปก",
                ];
            }
        }
    } catch (PDOException $e) {
        // ข้ามถ้าตารางยังไม่มี
    }

    // ตรวจ nav_items (เมนูที่ขาดหรือสิทธิ์/สถานะไม่ตรง)
    try {
        $existingNav = $pdo->query("SELECT id, url, permission_code, is_active FROM nav_items")
                           ->fetchAll(PDO::FETCH_ASSOC);
        $navMap = [];
        foreach ($existingNav as $row) {
            $navMap[(int)$row['id']] = $row;
        }
        foreach (_upgradeRequiredNavItems() as $item) {
            $nid = (int)$item['id'];
            if (!isset($navMap[$nid])) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'nav_items',
                    'label' => "เมนู `{$item['label_th']}` ({$item['url']}) ขาดหายไปจาก nav_items",
                ];
            } elseif ($navMap[$nid]['permission_code'] !== $item['permission_code'] || (int)$navMap[$nid]['is_active'] !== (int)$item['is_active']) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'nav_items',
                    'label' => "เมนู `{$item['label_th']}` (id={$nid}) ต้องอัปเดตสิทธิ์/สถานะใน nav_items",
                ];
            }
        }
    } catch (PDOException $e) {
        // ข้ามถ้าตารางยังไม่มี
    }

    // ตรวจ doc_templates seed data
    try {
        if ((int)$pdo->query("SELECT COUNT(*) FROM doc_templates")->fetchColumn() === 0) {
            $issues[] = [
                'type'  => 'missing_seed',
                'table' => 'doc_templates',
                'label' => 'ตาราง doc_templates ว่างเปล่า (ยังไม่มีแม่แบบเอกสาร)',
            ];
        }
    } catch (PDOException $e) {
        // ข้ามถ้าตารางยังไม่มี
    }

    // ตรวจ audit_checklist seed data
    try {
        if ((int)$pdo->query("SELECT COUNT(*) FROM audit_checklist")->fetchColumn() === 0) {
            $issues[] = [
                'type'  => 'missing_seed',
                'table' => 'audit_checklist',
                'label' => 'ตาราง audit_checklist ว่างเปล่า (ยังไม่มีข้อตรวจ สตง./ว.804)',
            ];
        }
    } catch (PDOException $e) {
        // ข้ามถ้าตารางยังไม่มี
    }

    // ตรวจ Multi-Warehouse schema details (nullable doc_no, ENUM expansions, PK, seeds)
    try {
        $srNull = $pdo->query(
            "SELECT IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_receipts' AND COLUMN_NAME = 'doc_no'"
        )->fetchColumn();
        if ($srNull !== false && strtoupper((string)$srNull) === 'NO') {
            $issues[] = [
                'type'   => 'missing_column',
                'table'  => 'stock_receipts',
                'column' => 'doc_no (NULLABLE)',
                'label'  => 'คอลัมน์ `stock_receipts.doc_no` ต้องอนุญาตให้เป็น NULL สำหรับใบร่าง (draft)',
            ];
        }

        $slType = $pdo->query(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_ledger' AND COLUMN_NAME = 'txn_type'"
        )->fetchColumn();
        if ($slType !== false && strpos((string)$slType, 'transfer_in') === false) {
            $issues[] = [
                'type'   => 'missing_column',
                'table'  => 'stock_ledger',
                'column' => 'txn_type (transfer_out/transfer_in)',
                'label'  => 'คอลัมน์ `stock_ledger.txn_type` ต้องรองรับ transfer_out และ transfer_in',
            ];
        }

        $rqType = $pdo->query(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'requisitions' AND COLUMN_NAME = 'status'"
        )->fetchColumn();
        if ($rqType !== false && strpos((string)$rqType, 'partially_issued') === false) {
            $issues[] = [
                'type'   => 'missing_column',
                'table'  => 'requisitions',
                'column' => 'status (partially_issued)',
                'label'  => 'คอลัมน์ `requisitions.status` ต้องรองรับ partially_issued',
            ];
        }

        $smsPk = $pdo->query(
            "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION)
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_monthly_summary' AND CONSTRAINT_NAME = 'PRIMARY'"
        )->fetchColumn();
        if ($smsPk !== false && $smsPk !== null && (string)$smsPk !== 'warehouse_id,period_ym,material_id') {
            $issues[] = [
                'type'   => 'missing_column',
                'table'  => 'stock_monthly_summary',
                'column' => 'PRIMARY KEY (warehouse_id, period_ym, material_id)',
                'label'  => 'PRIMARY KEY ของ `stock_monthly_summary` ต้องแยกตามคลัง (warehouse_id, period_ym, material_id)',
            ];
        }

        $hasLotWhIdx = (int)$pdo->query(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'material_lots' AND INDEX_NAME = 'ix_lot_wh_fefo'"
        )->fetchColumn();
        if ($hasLotWhIdx === 0 && $pdo->query("SHOW TABLES LIKE 'material_lots'")->fetchColumn()) {
            $issues[] = [
                'type'   => 'missing_column',
                'table'  => 'material_lots',
                'column' => 'KEY ix_lot_wh_fefo',
                'label'  => 'ดัชนี `material_lots.ix_lot_wh_fefo` ขาดหายไป',
            ];
        }

        if ($pdo->query("SHOW TABLES LIKE 'warehouses'")->fetchColumn()) {
            if ((int)$pdo->query("SELECT COUNT(*) FROM warehouses")->fetchColumn() < 10) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'warehouses',
                    'label' => 'ข้อมูลตั้งต้นคลังวัสดุ (warehouses 10 คลัง) ยังไม่ครบ',
                ];
            }
        }

        if ($pdo->query("SHOW TABLES LIKE 'doc_types'")->fetchColumn()) {
            $trnDoc = (int)$pdo->query("SELECT COUNT(*) FROM doc_types WHERE code = 'trn'")->fetchColumn();
            if ($trnDoc === 0) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'doc_types',
                    'label' => 'ชนิดเอกสาร `trn` (ใบโอนวัสดุระหว่างคลัง) ขาดหายไป',
                ];
            }
        }

        if ($pdo->query("SHOW TABLES LIKE 'material_categories'")->fetchColumn()) {
            $newCats = (int)$pdo->query("SELECT COUNT(*) FROM material_categories WHERE code IN ('drug','thai_herb','dental')")->fetchColumn();
            if ($newCats < 3) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'material_categories',
                    'label' => 'หมวดวัสดุ `drug`, `thai_herb`, `dental` ยังไม่ครบ',
                ];
            }
        }

        if ($pdo->query("SHOW TABLES LIKE 'units'")->fetchColumn()) {
            $newUnits = (int)$pdo->query("SELECT COUNT(*) FROM units WHERE code IN ('tablet','capsule','vial','ampoule','test')")->fetchColumn();
            if ($newUnits < 5) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'units',
                    'label' => 'หน่วยนับทางยา/Lab (`tablet`, `capsule`, `vial`, `ampoule`, `test`) ยังไม่ครบ',
                ];
            }
        }

        // ตรวจ Asset 2.0, Repair 2.0 & Modules A–F schema details
        $auditEntType = $pdo->query(
            "SELECT DATA_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'entity_id'"
        )->fetchColumn();
        if ($auditEntType !== false && strtolower((string)$auditEntType) !== 'bigint') {
            $issues[] = [
                'type'   => 'missing_column',
                'table'  => 'audit_logs',
                'column' => 'entity_id (bigint)',
                'label'  => 'คอลัมน์ `audit_logs.entity_id` ต้องขยายเป็น bigint(20)',
            ];
        }

        $repStType = $pdo->query(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'repairs' AND COLUMN_NAME = 'status'"
        )->fetchColumn();
        if ($repStType !== false && strpos((string)$repStType, 'รอตรวจรับงาน') === false) {
            $issues[] = [
                'type'   => 'missing_column',
                'table'  => 'repairs',
                'column' => 'status (รอตรวจรับงาน/ซ่อมไม่ได้/ยกเลิก)',
                'label'  => 'คอลัมน์ `repairs.status` ต้องรองรับสถานะตรวจรับงานและซ่อมไม่ได้/ยกเลิก',
            ];
        }

        if ($pdo->query("SHOW TABLES LIKE 'doc_types'")->fetchColumn()) {
            $w1Docs = (int)$pdo->query("SELECT COUNT(*) FROM doc_types WHERE code IN ('rep','pwo','cal','atr','aln','mdsp','mln')")->fetchColumn();
            if ($w1Docs < 7) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'doc_types',
                    'label' => 'ชนิดเอกสารใหม่ (`rep`, `pwo`, `cal`, `atr`, `aln`, `mdsp`, `mln`) ยังไม่ครบ',
                ];
            }
        }

        if ($pdo->query("SHOW TABLES LIKE 'facility_locations'")->fetchColumn()) {
            if ((int)$pdo->query("SELECT COUNT(*) FROM facility_locations")->fetchColumn() === 0) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'facility_locations',
                    'label' => 'ข้อมูลจุดติดตั้งอาคารสถานที่เริ่มต้น (`facility_locations`) ยังว่างเปล่า',
                ];
            }
        }

        if ($pdo->query("SHOW TABLES LIKE 'assets'")->fetchColumn()) {
            $unmappedCats = (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL AND category_id IS NULL")->fetchColumn();
            if ($unmappedCats > 0) {
                $issues[] = [
                    'type'  => 'missing_seed',
                    'table' => 'assets',
                    'label' => "พบครุภัณฑ์ที่ยังไม่ได้ผูก `category_id` / อายุใช้งานมาตรฐาน {$unmappedCats} รายการ",
                ];
            }
        }
    } catch (PDOException $e) {
        // ข้ามถ้าตารางยังไม่มี
    }

    return $issues;
}

/**
 * Alias สำหรับสคริปต์ CLI/ทดสอบที่เรียก dbUpgradeRun($pdo)
 */
function dbUpgradeRun(PDO $pdo): array
{
    return dbUpgradeApply($pdo);
}

/**
 * ติดตั้งสิ่งที่ขาดหายไปทั้งหมด (idempotent — รันซ้ำกี่ครั้งก็ปลอดภัย)
 * คืน array ของ result แต่ละรายการ
 */
function dbUpgradeApply(PDO $pdo): array
{
    $applied = [];
    $errors  = [];

    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");

    try {
        // 1. สร้างตาราง + เพิ่มคอลัมน์ที่ขาด
        foreach (_upgradeExpectedTables() as $tableName => $def) {
            try {
                $pdo->exec($def['create_sql']);
            } catch (PDOException $e) {
                $errors[] = "สร้างตาราง `{$tableName}` ล้มเหลว: " . $e->getMessage();
                continue;
            }

            foreach ($def['columns'] as $colName => $alterSql) {
                try {
                    $stmt = $pdo->prepare(
                        "SELECT COUNT(*) FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
                    );
                    $stmt->execute([$tableName, $colName]);
                    if (!$stmt->fetchColumn()) {
                        $pdo->exec($alterSql);
                        $applied[] = ['icon' => 'columns', 'msg' => "เพิ่มคอลัมน์ `{$tableName}.{$colName}`"];
                    }
                } catch (PDOException $e) {
                    $errors[] = "เพิ่มคอลัมน์ `{$tableName}.{$colName}` ล้มเหลว: " . $e->getMessage();
                }
            }
        }

        // 1.5 ขยายความกว้าง permission_code เป็น varchar(255) (รองรับ OR permissions คั่นด้วย "|")
        foreach (['page_permissions', 'nav_items'] as $permTbl) {
            try {
                $stmt = $pdo->prepare(
                    "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'permission_code'"
                );
                $stmt->execute([$permTbl]);
                $maxLen = $stmt->fetchColumn();
                if ($maxLen !== false && (int)$maxLen < 255) {
                    $pdo->exec("ALTER TABLE `{$permTbl}` MODIFY COLUMN `permission_code` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL");
                    $applied[] = ['icon' => 'columns', 'msg' => "ขยาย `{$permTbl}.permission_code` เป็น varchar(255)"];
                }
            } catch (PDOException $e) {
                $errors[] = "ขยาย `{$permTbl}.permission_code` ล้มเหลว: " . $e->getMessage();
            }
        }

        // 1.6 แทนที่ UNIQUE KEY uniq_asset_inspection_item เดิมด้วย non-unique KEY ix_asset_inspection_item (รองรับแตกทะเบียนครุภัณฑ์ /001..N)
        try {
            $hasOldUniq = (int)$pdo->query(
                "SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets' AND INDEX_NAME = 'uniq_asset_inspection_item'"
            )->fetchColumn();
            if ($hasOldUniq > 0) {
                $pdo->exec("ALTER TABLE `assets` DROP INDEX `uniq_asset_inspection_item`");
                $applied[] = ['icon' => 'key', 'msg' => 'ปลด UNIQUE KEY `assets.uniq_asset_inspection_item` เพื่อรองรับแตกทะเบียนรายชิ้น'];
            }
            $hasNewIdx = (int)$pdo->query(
                "SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets' AND INDEX_NAME = 'ix_asset_inspection_item'"
            )->fetchColumn();
            if ($hasNewIdx === 0) {
                $pdo->exec("ALTER TABLE `assets` ADD KEY `ix_asset_inspection_item` (`inspection_item_id`)");
                $applied[] = ['icon' => 'key', 'msg' => 'เพิ่ม KEY `assets.ix_asset_inspection_item`'];
            }
        } catch (PDOException $e) {
            $errors[] = 'อัปเดตดัชนี `assets.ix_asset_inspection_item` ล้มเหลว: ' . $e->getMessage();
        }

        // 1.6.1 เพิ่ม UNIQUE KEY uniq_users_hash_cid บน users (เฉพาะเมื่อไม่มีข้อมูลซ้ำ)
        try {
            $hasHashIdx = (int)$pdo->query(
                "SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'uniq_users_hash_cid'"
            )->fetchColumn();
            if ($hasHashIdx === 0) {
                $dupHash = (int)$pdo->query(
                    "SELECT COUNT(*) FROM (
                        SELECT hash_cid FROM users
                        WHERE hash_cid IS NOT NULL
                        GROUP BY hash_cid HAVING COUNT(*) > 1
                     ) d"
                )->fetchColumn();
                if ($dupHash === 0) {
                    $pdo->exec("ALTER TABLE `users` ADD UNIQUE KEY `uniq_users_hash_cid` (`hash_cid`)");
                    $applied[] = ['icon' => 'key', 'msg' => 'เพิ่ม UNIQUE KEY `users.uniq_users_hash_cid`'];
                } else {
                    $errors[] = "ข้ามการสร้าง UNIQUE KEY `users.uniq_users_hash_cid` เนื่องจากพบ hash_cid ซ้ำ {$dupHash} รายการ";
                }
            }
        } catch (PDOException $e) {
            $errors[] = 'เพิ่ม UNIQUE KEY `users.uniq_users_hash_cid` ล้มเหลว: ' . $e->getMessage();
        }

        // 1.7 แปลงคอลัมน์ GENERATED STORED ทั้ง 3 ตัวเป็นคอลัมน์ปกติ + backfill ค่า (idempotent)
        $generatedMigrations = [
            [
                'table'    => 'materials',
                'column'   => 'is_low_stock',
                'alter'    => "ALTER TABLE `materials` MODIFY COLUMN `is_low_stock` tinyint(1) NOT NULL DEFAULT '0'",
                'backfill' => "UPDATE `materials` SET `is_low_stock` = IF(`min_qty` > 0 AND `qty_on_hand` <= `min_qty`, 1, 0)",
            ],
            [
                'table'    => 'material_lots',
                'column'   => 'is_available',
                'alter'    => "ALTER TABLE `material_lots` MODIFY COLUMN `is_available` tinyint(1) NOT NULL DEFAULT '0'",
                'backfill' => "UPDATE `material_lots` SET `is_available` = IF(`qty_remaining` > 0, 1, 0)",
            ],
            [
                'table'    => 'material_lots',
                'column'   => 'expiry_sort',
                'alter'    => "ALTER TABLE `material_lots` MODIFY COLUMN `expiry_sort` date NOT NULL DEFAULT '9999-12-31'",
                'backfill' => "UPDATE `material_lots` SET `expiry_sort` = COALESCE(`expiry_date`, '9999-12-31')",
            ],
        ];
        foreach ($generatedMigrations as $gm) {
            try {
                $stmt = $pdo->prepare(
                    "SELECT EXTRA FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
                );
                $stmt->execute([$gm['table'], $gm['column']]);
                $extra = $stmt->fetchColumn();
                if ($extra !== false && stripos((string)$extra, 'GENERATED') !== false) {
                    $pdo->exec($gm['alter']);
                    $pdo->exec($gm['backfill']);
                    $applied[] = [
                        'icon' => 'columns',
                        'msg'  => "แปลง `{$gm['table']}.{$gm['column']}` จาก GENERATED STORED เป็นคอลัมน์ปกติและ backfill ค่าแล้ว",
                    ];
                }
            } catch (PDOException $e) {
                $errors[] = "แปลงคอลัมน์ `{$gm['table']}.{$gm['column']}` ล้มเหลว: " . $e->getMessage();
            }
        }

        // 2. เพิ่ม settings keys ที่ขาด
        foreach (_upgradeRequiredSettings() as $key => [$value, $type, $desc, $category]) {
            try {
                $stmt = $pdo->prepare(
                    "INSERT IGNORE INTO settings (setting_key, setting_value, setting_type, description, category)
                     VALUES (?, ?, ?, ?, ?)"
                );
                $stmt->execute([$key, $value, $type, $desc, $category]);
                if ($stmt->rowCount() > 0) {
                    $applied[] = ['icon' => 'sliders', 'msg' => "เพิ่ม settings key `{$key}`"];
                }
            } catch (PDOException $e) {
                $errors[] = "เพิ่ม setting `{$key}` ล้มเหลว: " . $e->getMessage();
            }
        }

        // 3. Seed departments ถ้าว่างเปล่า
        try {
            $deptCount = (int)$pdo->query("SELECT COUNT(*) FROM departments")->fetchColumn();
            if ($deptCount === 0) {
                $stmt = $pdo->prepare(
                    "INSERT IGNORE INTO departments (id, name, code, sort_order, active) VALUES (?, ?, ?, ?, ?)"
                );
                foreach (_upgradeDepartmentsSeed() as $row) {
                    $stmt->execute($row);
                }
                $applied[] = ['icon' => 'building', 'msg' => 'เพิ่มข้อมูลแผนก 24 รายการ'];
            }
        } catch (PDOException $e) {
            $errors[] = "Seed departments ล้มเหลว: " . $e->getMessage();
        }

        // 4. Seed แม่แบบเอกสารจริง 4 แบบ (F03) ถ้ายังไม่มี — require ที่นี่ (ไม่ใช่หัวไฟล์) เพราะ
        // ต้องมี $pdo/session ที่ src/init.php เตรียมไว้แล้วก่อน (public/upgrade.php require init.php
        // มาก่อนเสมอ) ตัวฟังก์ชันเองก็ idempotent อยู่แล้ว (เช็ค templateGetByCode() ทีละแบบ)
        try {
            require_once __DIR__ . '/modules/documents/templates.php';
            $tplResult = seedDocumentTemplates();
            foreach ($tplResult['applied'] as $code) {
                $applied[] = ['icon' => 'file-lines', 'msg' => "เพิ่มแม่แบบเอกสาร `{$code}`"];
            }
        } catch (Throwable $e) {
            $errors[] = 'Seed แม่แบบเอกสารล้มเหลว: ' . $e->getMessage();
        }

        // 5. Seed ข้อตรวจ สตง./ว.804 จริง 22 ข้อ (G01) ถ้ายังไม่มี
        try {
            require_once __DIR__ . '/modules/reports/audit_checklist.php';
            $auditResult = seedAuditChecklistItems();
            if (!empty($auditResult['applied'])) {
                $applied[] = [
                    'icon' => 'clipboard-check',
                    'msg'  => 'เพิ่มข้อตรวจ สตง./ว.804 ' . count($auditResult['applied']) . ' ข้อ',
                ];
            }
        } catch (Throwable $e) {
            $errors[] = 'Seed ข้อตรวจ สตง./ว.804 ล้มเหลว: ' . $e->getMessage();
        }

        // 6. Sync permissions + role_permissions (เช่น report.audit.manage)
        try {
            $insPerm = $pdo->prepare(
                "INSERT IGNORE INTO permissions (code, module, label_th, sort_order) VALUES (?, ?, ?, ?)"
            );
            foreach (_upgradeRequiredPermissions() as $perm) {
                $insPerm->execute($perm);
                if ($insPerm->rowCount() > 0) {
                    $applied[] = ['icon' => 'shield-halved', 'msg' => "เพิ่มสิทธิ์ `{$perm[0]}`"];
                }
            }

            $insRp = $pdo->prepare(
                "INSERT IGNORE INTO role_permissions (role_id, permission_id, scope)
                 SELECT r.id, p.id, 'all' FROM roles r JOIN permissions p ON p.code = ? WHERE r.code = ?"
            );
            foreach (_upgradeRequiredRolePermissions() as [$roleCode, $permCode]) {
                $insRp->execute([$permCode, $roleCode]);
                if ($insRp->rowCount() > 0) {
                    $applied[] = ['icon' => 'user-shield', 'msg' => "ให้สิทธิ์ `{$permCode}` แก่บทบาท `{$roleCode}`"];
                }
            }

            $delApv = $pdo->exec(
                "DELETE rp FROM role_permissions rp
                 JOIN roles r ON r.id = rp.role_id
                 JOIN permissions p ON p.id = rp.permission_id
                 WHERE r.code = 'approver' AND p.code = 'report.audit.manage'"
            );
            if ($delApv > 0) {
                $applied[] = ['icon' => 'user-shield', 'msg' => 'เพิกถอนสิทธิ์ `report.audit.manage` จากบทบาท `approver`'];
            }

            $delInsp = $pdo->exec(
                "DELETE rp FROM role_permissions rp
                 JOIN roles r ON r.id = rp.role_id
                 JOIN permissions p ON p.id = rp.permission_id
                 WHERE r.code = 'inspector' AND p.code = 'contract.contract.manage'"
            );
            if ($delInsp > 0) {
                $applied[] = ['icon' => 'user-shield', 'msg' => 'เพิกถอนสิทธิ์ `contract.contract.manage` จากบทบาท `inspector` (แยกหน้าที่ SoD)'];
            }
        } catch (PDOException $e) {
            $errors[] = 'Sync permissions/role_permissions ล้มเหลว: ' . $e->getMessage();
        }

        // 7. Sync page_permissions (เพิ่มหน้าที่ขาด + อัปเดตสิทธิ์ให้รองรับ OR permissions)
        try {
            $insPp = $pdo->prepare(
                "INSERT INTO page_permissions (page, permission_code, is_public, note)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE permission_code = VALUES(permission_code), is_public = VALUES(is_public)"
            );
            $chkPp = $pdo->prepare("SELECT permission_code, is_public FROM page_permissions WHERE page = ?");
            foreach (_upgradeRequiredPagePermissions() as $page => [$permCode, $isPublic, $note]) {
                $chkPp->execute([$page]);
                $cur = $chkPp->fetch(PDO::FETCH_ASSOC);
                if ($cur === false || $cur['permission_code'] !== $permCode || (int)$cur['is_public'] !== (int)$isPublic) {
                    $insPp->execute([$page, $permCode, $isPublic, $note]);
                    $applied[] = ['icon' => 'lock-open', 'msg' => "อัปเดต page_permissions ของ `{$page}`"];
                }
            }
        } catch (PDOException $e) {
            $errors[] = 'Sync page_permissions ล้มเหลว: ' . $e->getMessage();
        }

        // 8. Sync nav_items (เพิ่มเมนูอนุมัติ/จ่ายของ + อัปเดต OR permissions + เปิดเมนูสัญญา)
        try {
            $chkNav = $pdo->prepare("SELECT permission_code, is_active FROM nav_items WHERE id = ?");
            $insNav = $pdo->prepare(
                "INSERT INTO nav_items (id, parent_id, module, label_th, icon, url, permission_code, sort_order, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE permission_code = VALUES(permission_code), is_active = VALUES(is_active)"
            );
            foreach (_upgradeRequiredNavItems() as $item) {
                $chkNav->execute([(int)$item['id']]);
                $cur = $chkNav->fetch(PDO::FETCH_ASSOC);
                if ($cur === false || $cur['permission_code'] !== $item['permission_code'] || (int)$cur['is_active'] !== (int)$item['is_active']) {
                    $insNav->execute([
                        (int)$item['id'], $item['parent_id'], $item['module'], $item['label_th'],
                        $item['icon'], $item['url'], $item['permission_code'], (int)$item['sort_order'], (int)$item['is_active'],
                    ]);
                    $applied[] = ['icon' => 'bars', 'msg' => "อัปเดตเมนู `{$item['label_th']}` ({$item['url']})"];
                }
            }
        } catch (PDOException $e) {
            $errors[] = 'Sync nav_items ล้มเหลว: ' . $e->getMessage();
        }

        // 9. Multi-Warehouse structural migrations (ENUMs, nullable doc_no, PKs, indexes, seeds & backfills)
        try {
            // 9.1 stock_receipts.doc_no -> DEFAULT NULL สำหรับใบร่าง
            $srNull = $pdo->query(
                "SELECT IS_NULLABLE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_receipts' AND COLUMN_NAME = 'doc_no'"
            )->fetchColumn();
            if ($srNull !== false && strtoupper((string)$srNull) === 'NO') {
                $pdo->exec("ALTER TABLE `stock_receipts` MODIFY COLUMN `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL");
                $applied[] = ['icon' => 'columns', 'msg' => 'ปรับ `stock_receipts.doc_no` ให้รองรับ NULL (draft)'];
            }

            // 9.2 stock_ledger.txn_type -> เพิ่ม transfer_out, transfer_in + ดัชนีรายคลัง
            $slType = $pdo->query(
                "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_ledger' AND COLUMN_NAME = 'txn_type'"
            )->fetchColumn();
            if ($slType !== false && strpos((string)$slType, 'transfer_in') === false) {
                $pdo->exec(
                    "ALTER TABLE `stock_ledger` MODIFY COLUMN `txn_type`
                     enum('receive','issue','return','adjust','dispose','count','transfer_out','transfer_in')
                     COLLATE utf8mb4_unicode_ci NOT NULL"
                );
                $applied[] = ['icon' => 'columns', 'msg' => 'ขยาย `stock_ledger.txn_type` รองรับ transfer_out/transfer_in'];
            }
            $hasLedWhIdx = (int)$pdo->query(
                "SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_ledger' AND INDEX_NAME = 'ix_led_wh_mat_date'"
            )->fetchColumn();
            if ($hasLedWhIdx === 0) {
                $pdo->exec(
                    "ALTER TABLE `stock_ledger`
                     ADD KEY `ix_led_wh_mat_date` (`warehouse_id`, `material_id`, `txn_date`, `id`),
                     ADD KEY `ix_led_wh_fy_date` (`warehouse_id`, `fiscal_year_id`, `txn_date`)"
                );
                $applied[] = ['icon' => 'key', 'msg' => 'เพิ่มดัชนีรายคลังบน `stock_ledger`'];
            }

            // 9.3 requisitions.status -> เพิ่ม partially_issued
            $rqType = $pdo->query(
                "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'requisitions' AND COLUMN_NAME = 'status'"
            )->fetchColumn();
            if ($rqType !== false && strpos((string)$rqType, 'partially_issued') === false) {
                $pdo->exec(
                    "ALTER TABLE `requisitions` MODIFY COLUMN `status`
                     enum('pending','approved','partially_issued','rejected','issued')
                     COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending'"
                );
                $applied[] = ['icon' => 'columns', 'msg' => 'ขยาย `requisitions.status` รองรับ partially_issued'];
            }

            // 9.4 material_lots -> ix_lot_wh_fefo & ix_lot_status
            $hasLotWhIdx = (int)$pdo->query(
                "SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'material_lots' AND INDEX_NAME = 'ix_lot_wh_fefo'"
            )->fetchColumn();
            if ($hasLotWhIdx === 0) {
                $pdo->exec(
                    "ALTER TABLE `material_lots`
                     ADD KEY `ix_lot_wh_fefo` (`warehouse_id`, `material_id`, `is_available`, `expiry_sort`, `received_date`, `id`),
                     ADD KEY `ix_lot_status` (`warehouse_id`, `lot_status`)"
                );
                $applied[] = ['icon' => 'key', 'msg' => 'เพิ่มดัชนี `material_lots.ix_lot_wh_fefo`'];
            }

            // 9.5 materials -> uniq_material_barcode
            $hasMatBcIdx = (int)$pdo->query(
                "SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'materials' AND INDEX_NAME = 'uniq_material_barcode'"
            )->fetchColumn();
            if ($hasMatBcIdx === 0) {
                $pdo->exec("ALTER TABLE `materials` ADD UNIQUE KEY `uniq_material_barcode` (`barcode`)");
                $applied[] = ['icon' => 'key', 'msg' => 'เพิ่ม UNIQUE KEY `materials.uniq_material_barcode`'];
            }

            // 9.6 stock_monthly_summary -> PK (warehouse_id, period_ym, material_id)
            $smsPk = $pdo->query(
                "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION)
                 FROM information_schema.KEY_COLUMN_USAGE
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_monthly_summary' AND CONSTRAINT_NAME = 'PRIMARY'"
            )->fetchColumn();
            if ($smsPk !== false && $smsPk !== null && (string)$smsPk !== 'warehouse_id,period_ym,material_id') {
                $pdo->exec("ALTER TABLE `stock_monthly_summary` DROP PRIMARY KEY, ADD PRIMARY KEY (`warehouse_id`, `period_ym`, `material_id`)");
                $applied[] = ['icon' => 'key', 'msg' => 'อัปเดต PRIMARY KEY ของ `stock_monthly_summary` เป็นรายคลัง'];
            }

            // 9.7 Seed หมวดวัสดุใหม่, หน่วยนับใหม่, ชนิดเอกสารโอนคลัง (trn), และคลังวัสดุ 10 คลัง
            $insCat = $pdo->prepare("INSERT IGNORE INTO `material_categories` (`code`, `name_th`, `sort_order`) VALUES (?, ?, ?)");
            foreach ([
                ['drug',      'ยาแผนปัจจุบัน',          5],
                ['thai_herb', 'ยาสมุนไพรและแพทย์แผนไทย', 8],
                ['dental',    'วัสดุทันตกรรม',          25],
            ] as $cRow) {
                $insCat->execute($cRow);
                if ($insCat->rowCount() > 0) {
                    $applied[] = ['icon' => 'tags', 'msg' => "เพิ่มหมวดวัสดุ `{$cRow[0]}` ({$cRow[1]})"];
                }
            }

            $insUnit = $pdo->prepare("INSERT IGNORE INTO `units` (`code`, `name_th`, `sort_order`) VALUES (?, ?, ?)");
            foreach ([
                ['tablet',  'เม็ด',   160],
                ['capsule', 'แคปซูล',  170],
                ['vial',    'ไวอัล',   180],
                ['ampoule', 'แอมพูล',  190],
                ['test',    'เทสต์',   200],
            ] as $uRow) {
                $insUnit->execute($uRow);
                if ($insUnit->rowCount() > 0) {
                    $applied[] = ['icon' => 'ruler', 'msg' => "เพิ่มหน่วยนับ `{$uRow[0]}` ({$uRow[1]})"];
                }
            }

            $insDoc = $pdo->prepare("INSERT IGNORE INTO `doc_types` (`code`, `label_th`, `prefix`, `module`, `sort_order`) VALUES (?, ?, ?, ?, ?)");
            $insDoc->execute(['trn', 'ใบโอนวัสดุระหว่างคลัง', 'อน.', 'inventory', 115]);
            if ($insDoc->rowCount() > 0) {
                $applied[] = ['icon' => 'file-shield', 'msg' => 'เพิ่มชนิดเอกสาร `trn` (อน.) ใบโอนวัสดุระหว่างคลัง'];
            }

            $insWh = $pdo->prepare(
                "INSERT IGNORE INTO `warehouses`
                    (`id`, `code`, `name_th`, `warehouse_kind`, `profile_type`, `parent_warehouse_id`, `department_id`,
                     `doc_prefix`, `require_lot_no`, `require_expiry_date`, `default_quarantine_on_receive`, `block_expired_issue`,
                     `expiry_warn_days_critical`, `expiry_warn_days_warn`, `expiry_warn_days_notice`, `icon`, `theme_tone`, `sort_order`, `is_active`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $whAdded = 0;
            foreach (_upgradeWarehousesSeed() as $wRow) {
                $insWh->execute($wRow);
                $whAdded += $insWh->rowCount();
            }
            if ($whAdded > 0) {
                $applied[] = ['icon' => 'warehouse', 'msg' => "เพิ่มคลังวัสดุมาตรฐาน {$whAdded} คลัง"];
            }

            $pdo->exec(
                "INSERT IGNORE INTO `warehouse_categories` (`warehouse_id`, `category_id`)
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
                    OR (w.code = 'SUB-PCU'      AND c.code IN ('drug','thai_herb','medical','pharma'))"
            );

            // 9.8 Backfill ข้อมูลเดิมเข้าคลังพัสดุกลาง (warehouse_id = 1) อย่างปลอดภัยและ idempotent
            $pdo->exec(
                "INSERT IGNORE INTO `warehouse_materials`
                    (`warehouse_id`, `material_id`, `qty_on_hand`, `min_qty`, `max_qty`, `bin_location`, `is_low_stock`, `is_active`)
                 SELECT 1, m.id, m.qty_on_hand, m.min_qty, m.max_qty, m.location,
                        IF(m.min_qty > 0 AND m.qty_on_hand <= m.min_qty, 1, 0), m.is_active
                 FROM `materials` m
                 WHERE m.deleted_at IS NULL
                   AND NOT EXISTS (SELECT 1 FROM `warehouse_materials` wm WHERE wm.material_id = m.id)"
            );
            $pdo->exec(
                "UPDATE `stock_ledger` SET `wh_balance_after` = `balance_after`
                 WHERE `warehouse_id` = 1 AND `wh_balance_after` = 0 AND `balance_after` <> 0"
            );
            $pdo->exec(
                "UPDATE `stock_receipt_items` SET `line_total` = ROUND(`qty` * `unit_cost`, 2)
                 WHERE `line_total` = 0 AND `qty` > 0 AND `unit_cost` > 0"
            );
            $pdo->exec(
                "UPDATE `stock_receipts` sr
                 SET sr.`total_amount` = COALESCE((SELECT SUM(sri.`line_total`) FROM `stock_receipt_items` sri WHERE sri.`receipt_id` = sr.`id`), 0)
                 WHERE sr.`total_amount` = 0"
            );
            $pdo->exec(
                "INSERT IGNORE INTO `user_warehouses`
                    (`user_id`, `warehouse_id`, `access_level`, `can_receive`, `can_issue`, `can_approve`, `can_count`, `can_close_period`, `is_default`)
                 SELECT u.id, w.id, 'manager', 1, 1, 1, 1, 1, IF(w.id = 1, 1, 0)
                 FROM `users` u
                 JOIN `user_roles` ur ON ur.user_id = u.id
                 JOIN `roles` r ON r.id = ur.role_id
                 CROSS JOIN `warehouses` w
                 WHERE r.code IN ('admin', 'supply_head')"
            );
            $pdo->exec(
                "INSERT IGNORE INTO `user_warehouses`
                    (`user_id`, `warehouse_id`, `access_level`, `can_receive`, `can_issue`, `can_approve`, `can_count`, `can_close_period`, `is_default`)
                 SELECT u.id, 1, 'operator', 1, 1, 0, 1, 0, 1
                 FROM `users` u
                 JOIN `user_roles` ur ON ur.user_id = u.id
                 JOIN `roles` r ON r.id = ur.role_id
                 WHERE r.code IN ('store_officer', 'supply_officer')
                   AND NOT EXISTS (SELECT 1 FROM `user_warehouses` uw WHERE uw.user_id = u.id)"
            );
        } catch (PDOException $e) {
            $errors[] = 'Multi-Warehouse migration ล้มเหลว: ' . $e->getMessage();
        }

        // 10. Asset 2.0, Smart Repair 2.0 & Modules A–F structural migrations + 501-asset accounting backfill
        try {
            // 10.1 Gate 4: audit_logs.entity_id -> bigint(20)
            $auditEntType = $pdo->query(
                "SELECT DATA_TYPE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'entity_id'"
            )->fetchColumn();
            if ($auditEntType !== false && strtolower((string)$auditEntType) !== 'bigint') {
                $pdo->exec("ALTER TABLE `audit_logs` MODIFY COLUMN `entity_id` bigint(20) DEFAULT NULL");
                $applied[] = ['icon' => 'columns', 'msg' => 'ขยาย `audit_logs.entity_id` เป็น bigint(20)'];
            }

            // 10.2 assets.contract_id -> int(10) unsigned + indexes
            $astContType = $pdo->query(
                "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets' AND COLUMN_NAME = 'contract_id'"
            )->fetchColumn();
            if ($astContType !== false && stripos((string)$astContType, 'unsigned') === false) {
                $pdo->exec("ALTER TABLE `assets` MODIFY COLUMN `contract_id` int(10) unsigned DEFAULT NULL");
                $applied[] = ['icon' => 'columns', 'msg' => 'ปรับชนิด `assets.contract_id` เป็น int(10) unsigned'];
            }
            if ((int)$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets' AND INDEX_NAME = 'ix_asset_warranty'")->fetchColumn() === 0) {
                $pdo->exec("ALTER TABLE `assets` ADD KEY `ix_asset_warranty` (`warranty_expiry`), ADD KEY `ix_asset_risk` (`risk_level`)");
                $applied[] = ['icon' => 'key', 'msg' => 'เพิ่มดัชนี `ix_asset_warranty` และ `ix_asset_risk` บน `assets`'];
            }

            // 10.3 repairs.status ENUM expansion + estimated_cost decimal(12,2) + indexes
            $repStType = $pdo->query(
                "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'repairs' AND COLUMN_NAME = 'status'"
            )->fetchColumn();
            if ($repStType !== false && strpos((string)$repStType, 'รอตรวจรับงาน') === false) {
                $pdo->exec(
                    "ALTER TABLE `repairs`
                     MODIFY COLUMN `status` enum('รอดำเนินการ','รับงานแล้ว','กำลังซ่อม','รออะไหล่','ส่งต่อภายนอก','รอตรวจรับงาน','ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'รอดำเนินการ',
                     MODIFY COLUMN `estimated_cost` decimal(12,2) DEFAULT NULL"
                );
                $applied[] = ['icon' => 'columns', 'msg' => 'ขยาย `repairs.status` และ `repairs.estimated_cost`'];
            }
            if ((int)$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'repairs' AND INDEX_NAME = 'uniq_repair_docno'")->fetchColumn() === 0) {
                $pdo->exec(
                    "ALTER TABLE `repairs`
                     ADD UNIQUE KEY `uniq_repair_docno` (`doc_no`),
                     ADD KEY `ix_repair_dept` (`department_id`, `status`),
                     ADD KEY `ix_repair_loc` (`facility_location_id`),
                     ADD KEY `ix_repair_assigned` (`assigned_user_id`, `status`)"
                );
                $applied[] = ['icon' => 'key', 'msg' => 'เพิ่มดัชนี `uniq_repair_docno`, `ix_repair_dept`, `ix_repair_loc`, `ix_repair_assigned` บน `repairs`'];
            }

            // 10.4 Seed 7 new doc_types (Gate 3)
            $insDocW1 = $pdo->prepare("INSERT IGNORE INTO `doc_types` (`code`, `label_th`, `prefix`, `module`, `sort_order`) VALUES (?, ?, ?, ?, ?)");
            foreach ([
                ['rep',  'ใบแจ้งซ่อมบำรุง',                    'ซบ.', 'repair',    140],
                ['pwo',  'ใบงานบำรุงรักษาเชิงป้องกัน (PM)',    'บร.', 'repair',    145],
                ['cal',  'ใบสอบเทียบเครื่องมือแพทย์',           'สท.', 'asset',     150],
                ['atr',  'ใบโอนย้ายครุภัณฑ์',                  'อค.', 'asset',     155],
                ['aln',  'ใบยืม-คืนครุภัณฑ์และอุปกรณ์การแพทย์', 'ยอ.', 'asset',     160],
                ['mdsp', 'ใบตัดจำหน่ายวัสดุเสื่อมสภาพ',        'จว.', 'inventory', 165],
                ['mln',  'ใบยืม-คืนเวชภัณฑ์ระหว่างหน่วยงาน',    'ยค.', 'inventory', 170],
            ] as $dtRow) {
                $insDocW1->execute($dtRow);
                if ($insDocW1->rowCount() > 0) {
                    $applied[] = ['icon' => 'file-shield', 'msg' => "เพิ่มชนิดเอกสาร `{$dtRow[0]}` ({$dtRow[2]}) {$dtRow[1]}"];
                }
            }

            // 10.5 Seed 6 facility_locations มาตรฐานของโรงพยาบาล
            if ((int)$pdo->query("SELECT COUNT(*) FROM `facility_locations`")->fetchColumn() === 0) {
                $insLoc = $pdo->prepare(
                    "INSERT IGNORE INTO `facility_locations`
                        (`id`, `code`, `building`, `floor`, `room_name`, `department_id`, `utility_zone`, `qr_token`, `is_active`)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)"
                );
                foreach ([
                    [1, 'LOC-OPD-01',  'อาคารผู้ป่วยนอก',        'ชั้น 1', 'โถงผู้ป่วยนอกและจุดคัดกรอง OPD',    4,  'ปรับอากาศ/ไฟฟ้า/ทั่วไป',          'KNH-LOC-OPD-01'],
                    [2, 'LOC-ER-01',   'อาคารอุบัติเหตุฉุกเฉิน',  'ชั้น 1', 'ห้องฉุกเฉินและอุบัติเหตุ ER',        6,  'ก๊าซทางการแพทย์/ไฟฟ้าสำรอง',       'KNH-LOC-ER-01'],
                    [3, 'LOC-IPD-01',  'อาคารผู้ป่วยใน',          'ชั้น 2', 'หอผู้ป่วยในรวม IPD',               5,  'ประปา/ปรับอากาศ/ห้องน้ำ',          'KNH-LOC-IPD-01'],
                    [4, 'LOC-LR-01',   'อาคารผู้ป่วยใน',          'ชั้น 1', 'ห้องคลอด LR',                      8,  'ก๊าซทางการแพทย์/ปรับอากาศ',        'KNH-LOC-LR-01'],
                    [5, 'LOC-LAB-01',  'อาคารชันสูตรและรังสี',     'ชั้น 1', 'ห้องปฏิบัติการเทคนิคการแพทย์ LAB',    9,  'ระบบน้ำ RO/ไฟฟ้าควบคุมอุณหภูมิ',    'KNH-LOC-LAB-01'],
                    [6, 'LOC-CSSD-01', 'อาคารสนับสนุนบริการ',     'ชั้น 1', 'อาคารซักฟอกและงานจ่ายกลาง',         23, 'ไอน้ำ/ประปา/ไฟฟ้ากำลัง',            'KNH-LOC-CSSD-01'],
                ] as $locRow) {
                    $insLoc->execute($locRow);
                }
                $applied[] = ['icon' => 'location-dot', 'msg' => 'เพิ่มข้อมูลจุดติดตั้งอาคารสถานที่เริ่มต้น 6 จุด (Location QR)'];
            }

            // 10.6 Live 501-Asset Accounting Backfill (category_id, unit_price, fiscal_year_id, asset_class, life_years, salvage_value=1.00, brand/model, risk_level)
            $bfCat = $pdo->exec(
                "UPDATE `assets` a
                 JOIN `asset_categories` ac ON ac.code = a.category
                 SET a.category_id = ac.id
                 WHERE a.category_id IS NULL"
            );
            if ($bfCat > 0) {
                $applied[] = ['icon' => 'database', 'msg' => "ผูก `assets.category_id` ตามหมวดมาตรฐาน {$bfCat} รายการ"];
            }

            $pdo->exec(
                "UPDATE `assets`
                 SET `unit_price` = ROUND(`price` / GREATEST(`quantity`, 1), 2)
                 WHERE `unit_price` IS NULL AND `price` IS NOT NULL"
            );

            $pdo->exec(
                "UPDATE `assets` a
                 JOIN `fiscal_years` fy ON fy.year_be = COALESCE(
                     NULLIF(a.fiscal_year, 0),
                     IF(a.received_date IS NOT NULL, YEAR(a.received_date) + 543 + IF(MONTH(a.received_date) >= 10, 1, 0), NULL)
                 )
                 SET a.fiscal_year_id = fy.id
                 WHERE a.fiscal_year_id IS NULL"
            );

            // ครุภัณฑ์ต่ำกว่าเกณฑ์ (< 10,000 บาทต่อหน่วย) -> asset_class = 'low_value', life_years = 0, salvage_value = 0.00
            $bfLow = $pdo->exec(
                "UPDATE `assets`
                 SET `asset_class` = 'low_value', `life_years` = 0, `salvage_value` = 0.00
                 WHERE `deleted_at` IS NULL
                   AND COALESCE(`unit_price`, `price`, 0) > 0
                   AND COALESCE(`unit_price`, `price`, 0) < 10000
                   AND `life_years` = 0
                   AND `asset_class` = 'capital'"
            );
            if ($bfLow > 0) {
                $applied[] = ['icon' => 'tags', 'msg' => "จำแนกครุภัณฑ์ต่ำกว่าเกณฑ์ (< 10,000 บาท) จำนวน {$bfLow} รายการ"];
            }

            // ครุภัณฑ์ตามเกณฑ์ (>= 10,000 บาท หรือครุภัณฑ์หลักที่ยังไม่ตั้งอายุใช้งาน) -> เติม life_years มาตรฐาน + มูลค่าซากขั้นต่ำ 1.00 บาท
            $bfCap = $pdo->exec(
                "UPDATE `assets` a
                 JOIN `asset_categories` ac ON ac.id = a.category_id
                 SET a.life_years = ac.default_life_years,
                     a.salvage_value = CASE
                         WHEN ac.default_salvage_rate > 0 AND COALESCE(a.price, 0) > 0
                             THEN ROUND(a.price * ac.default_salvage_rate / 100, 2)
                         WHEN a.salvage_value = 0
                             THEN 1.00
                         ELSE a.salvage_value
                     END
                 WHERE a.deleted_at IS NULL
                   AND a.asset_class = 'capital'
                   AND a.life_years = 0
                   AND (COALESCE(a.unit_price, a.price, 0) >= 10000 OR a.price IS NULL OR a.price = 0)"
            );
            if ($bfCap > 0) {
                $applied[] = ['icon' => 'calculator', 'msg' => "เติมอายุใช้งานมาตรฐานและราคาซาก 1 บาท ให้ครุภัณฑ์ {$bfCap} รายการ"];
            }

            // Sync brand/model จากตาราง spec เดิมเข้า assets และจำแนกความเสี่ยงเครื่องมือแพทย์เริ่มต้น
            $pdo->exec(
                "UPDATE `assets` a
                 JOIN `medical_specs` ms ON ms.asset_id = a.id
                 SET a.brand = COALESCE(NULLIF(a.brand, ''), NULLIF(ms.brand, '')),
                     a.model = COALESCE(NULLIF(a.model, ''), NULLIF(ms.model_number, ''))
                 WHERE (a.brand IS NULL OR a.brand = '' OR a.model IS NULL OR a.model = '')"
            );
            $pdo->exec(
                "UPDATE `assets` a
                 JOIN `vehicle_specs` vs ON vs.asset_id = a.id
                 SET a.brand = COALESCE(NULLIF(a.brand, ''), NULLIF(vs.brand, '')),
                     a.model = COALESCE(NULLIF(a.model, ''), NULLIF(vs.model, ''))
                 WHERE (a.brand IS NULL OR a.brand = '' OR a.model IS NULL OR a.model = '')"
            );
            $pdo->exec(
                "UPDATE `assets`
                 SET `risk_level` = CASE
                     WHEN `name` REGEXP 'Defib|Ventilator|Infusion|Syringe|Anesthesia|Incubator|กระตุกหัวใจ|ช่วยหายใจ|ดมยา|ตู้อบ|ฟอกไต' THEN 'high'
                     ELSE 'medium'
                 END
                 WHERE `category` = 'medical' AND `risk_level` = 'non_medical'"
            );

            // 10.7 Backfill repairs.department_id, fiscal_year_id และ repair_status_logs ตั้งต้น
            $pdo->exec(
                "UPDATE `repairs` r
                 LEFT JOIN `assets` a ON a.id = r.asset_id
                 LEFT JOIN `departments` d ON d.name = TRIM(r.department)
                 LEFT JOIN `users` u ON u.id = r.user_id
                 SET r.department_id = COALESCE(a.department_id, d.id, u.department_id)
                 WHERE r.department_id IS NULL"
            );
            $pdo->exec(
                "UPDATE `repairs` r
                 JOIN `fiscal_years` fy ON DATE(r.created_at) BETWEEN fy.date_start AND fy.date_end
                 SET r.fiscal_year_id = fy.id
                 WHERE r.fiscal_year_id IS NULL"
            );
            $insInitLog = $pdo->exec(
                "INSERT INTO `repair_status_logs` (`repair_id`, `from_status`, `to_status`, `actor_user_id`, `note`, `created_at`)
                 SELECT r.id, NULL, 'รอดำเนินการ', r.user_id, 'บันทึกแจ้งซ่อมเข้าระบบ', r.created_at
                 FROM `repairs` r
                 WHERE NOT EXISTS (SELECT 1 FROM `repair_status_logs` l WHERE l.repair_id = r.id)"
            );
            if ($insInitLog > 0) {
                $pdo->exec(
                    "INSERT INTO `repair_status_logs` (`repair_id`, `from_status`, `to_status`, `actor_user_id`, `note`, `created_at`)
                     SELECT r.id, 'รอดำเนินการ', r.status, NULL, r.repair_notes, COALESCE(r.completed_at, r.updated_at, r.created_at)
                     FROM `repairs` r
                     WHERE r.status <> 'รอดำเนินการ'
                       AND (SELECT COUNT(*) FROM `repair_status_logs` l WHERE l.repair_id = r.id) = 1"
                );
                $applied[] = ['icon' => 'clock-rotate-left', 'msg' => "สร้างไทม์ไลน์ประวัติงานซ่อมย้อนหลัง {$insInitLog} รายการ"];
            }
        } catch (PDOException $e) {
            $errors[] = 'Asset/Repair 2.0 migration ล้มเหลว: ' . $e->getMessage();
        }

    } finally {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
    }

    return ['applied' => $applied, 'errors' => $errors];
}

// =============================================================================
// Schema definition — ตาราง, คอลัมน์, settings ที่ระบบต้องการ
// =============================================================================

function _upgradeExpectedTables(): array
{
    return [

        'departments' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `departments` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
              `code` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `sort_order` int(11) NOT NULL DEFAULT '0',
              `active` tinyint(1) NOT NULL DEFAULT '1',
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_dept_name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'code'       => "ALTER TABLE `departments` ADD COLUMN `code` varchar(30) DEFAULT NULL",
                'sort_order' => "ALTER TABLE `departments` ADD COLUMN `sort_order` int(11) NOT NULL DEFAULT 0",
                'active'     => "ALTER TABLE `departments` ADD COLUMN `active` tinyint(1) NOT NULL DEFAULT 1",
            ],
        ],

        'users' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `users` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `username` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
              `password` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
              `fullname` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
              `position` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
              `department` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
              `department_id` int(11) DEFAULT NULL,
              `phone` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `status` enum('active','pending','inactive') COLLATE utf8mb4_unicode_ci DEFAULT 'pending',
              `twofa_method` enum('none','totp','line') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none',
              `twofa_secret` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `twofa_line_cid` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `twofa_confirmed_at` datetime DEFAULT NULL,
              `twofa_force` enum('default','require','exempt') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'default',
              `hash_cid` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'SHA-256 hex of 13-digit Thai national ID',
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `username` (`username`),
              UNIQUE KEY `uniq_users_hash_cid` (`hash_cid`),
              KEY `idx_users_dept` (`department_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'department_id'      => "ALTER TABLE `users` ADD COLUMN `department_id` int(11) DEFAULT NULL",
                'phone'              => "ALTER TABLE `users` ADD COLUMN `phone` varchar(20) DEFAULT NULL",
                'twofa_method'       => "ALTER TABLE `users` ADD COLUMN `twofa_method` enum('none','totp','line') NOT NULL DEFAULT 'none'",
                'twofa_secret'       => "ALTER TABLE `users` ADD COLUMN `twofa_secret` varchar(64) DEFAULT NULL",
                'twofa_line_cid'     => "ALTER TABLE `users` ADD COLUMN `twofa_line_cid` varchar(20) DEFAULT NULL",
                'twofa_confirmed_at' => "ALTER TABLE `users` ADD COLUMN `twofa_confirmed_at` datetime DEFAULT NULL",
                'twofa_force'        => "ALTER TABLE `users` ADD COLUMN `twofa_force` enum('default','require','exempt') NOT NULL DEFAULT 'default'",
                'hash_cid'           => "ALTER TABLE `users` ADD COLUMN `hash_cid` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'SHA-256 hex of 13-digit Thai national ID'",
            ],
        ],

        'user_identities' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `user_identities` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
            'columns' => [],
        ],

        'user_organizations' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `user_organizations` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'user_2fa_recovery_codes' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `user_2fa_recovery_codes` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `user_id` int(11) NOT NULL,
              `code_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
              `used_at` datetime DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_2fa_recovery_user` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'assets' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `assets` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `asset_code` varchar(100) DEFAULT NULL,
              `name` varchar(255) NOT NULL,
              `category` enum('computer','office','vehicle','medical','durable','structure','construction','agriculture','electrical_radio','kitchen','advertising','other') NOT NULL DEFAULT 'computer',
              `location` varchar(255) DEFAULT NULL,
              `responsible_person` varchar(255) NOT NULL DEFAULT '',
              `department_id` int(11) DEFAULT NULL,
              `status` enum('ใช้งานได้','ส่งซ่อม','ชำรุด','จำหน่าย') NOT NULL DEFAULT 'ใช้งานได้',
              `fiscal_year` int(11) DEFAULT NULL,
              `received_date` date DEFAULT NULL,
              `quantity` int(11) NOT NULL DEFAULT '1',
              `price` decimal(12,2) DEFAULT NULL,
              `notes` text,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              `deleted_at` timestamp NULL DEFAULT NULL,
              `category_id` smallint(5) unsigned DEFAULT NULL,
              `life_years` smallint(5) unsigned NOT NULL DEFAULT 0,
              `salvage_value` decimal(12,2) NOT NULL DEFAULT 0.00,
              `depreciation_method` enum('straight_line') NOT NULL DEFAULT 'straight_line',
              `funding_source_id` smallint(5) unsigned DEFAULT NULL,
              `acquisition_type` varchar(30) DEFAULT NULL,
              `brand` varchar(100) DEFAULT NULL,
              `model` varchar(100) DEFAULT NULL,
              `serial_number` varchar(100) DEFAULT NULL,
              `warranty_expiry` date DEFAULT NULL,
              `fiscal_year_id` smallint(5) unsigned DEFAULT NULL,
              `contract_id` int(10) unsigned DEFAULT NULL,
              `inspection_item_id` bigint(20) unsigned DEFAULT NULL,
              `unit_price` decimal(12,2) DEFAULT NULL,
              `asset_class` enum('capital','low_value','donated_non_dep') NOT NULL DEFAULT 'capital',
              `risk_level` enum('high','medium','low','non_medical') NOT NULL DEFAULT 'non_medical',
              `custodian_user_id` int(11) DEFAULT NULL,
              `vendor_id` int(10) unsigned DEFAULT NULL,
              `ma_contract_id` int(10) unsigned DEFAULT NULL,
              `loan_status` enum('none','loaned_ward','loaned_patient','backup_in_use') NOT NULL DEFAULT 'none',
              `unit_seq` smallint(5) unsigned DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_asset_code` (`asset_code`),
              KEY `ix_asset_inspection_item` (`inspection_item_id`),
              KEY `idx_category` (`category`),
              KEY `idx_status` (`status`),
              KEY `idx_assets_dept` (`department_id`),
              KEY `ix_asset_warranty` (`warranty_expiry`),
              KEY `ix_asset_risk` (`risk_level`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'columns' => [
                'asset_code'          => "ALTER TABLE `assets` ADD COLUMN `asset_code` varchar(100) DEFAULT NULL",
                'responsible_person'  => "ALTER TABLE `assets` ADD COLUMN `responsible_person` varchar(255) NOT NULL DEFAULT ''",
                'department_id'       => "ALTER TABLE `assets` ADD COLUMN `department_id` int(11) DEFAULT NULL",
                'fiscal_year'         => "ALTER TABLE `assets` ADD COLUMN `fiscal_year` int(11) DEFAULT NULL",
                'received_date'       => "ALTER TABLE `assets` ADD COLUMN `received_date` date DEFAULT NULL",
                'notes'               => "ALTER TABLE `assets` ADD COLUMN `notes` text",
                'deleted_at'          => "ALTER TABLE `assets` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL",
                'category_id'         => "ALTER TABLE `assets` ADD COLUMN `category_id` smallint(5) unsigned DEFAULT NULL",
                'life_years'          => "ALTER TABLE `assets` ADD COLUMN `life_years` smallint(5) unsigned NOT NULL DEFAULT 0",
                'salvage_value'       => "ALTER TABLE `assets` ADD COLUMN `salvage_value` decimal(12,2) NOT NULL DEFAULT 0.00",
                'depreciation_method' => "ALTER TABLE `assets` ADD COLUMN `depreciation_method` enum('straight_line') NOT NULL DEFAULT 'straight_line'",
                'funding_source_id'   => "ALTER TABLE `assets` ADD COLUMN `funding_source_id` smallint(5) unsigned DEFAULT NULL",
                'acquisition_type'    => "ALTER TABLE `assets` ADD COLUMN `acquisition_type` varchar(30) DEFAULT NULL",
                'brand'               => "ALTER TABLE `assets` ADD COLUMN `brand` varchar(100) DEFAULT NULL",
                'model'               => "ALTER TABLE `assets` ADD COLUMN `model` varchar(100) DEFAULT NULL",
                'serial_number'       => "ALTER TABLE `assets` ADD COLUMN `serial_number` varchar(100) DEFAULT NULL",
                'warranty_expiry'     => "ALTER TABLE `assets` ADD COLUMN `warranty_expiry` date DEFAULT NULL",
                'fiscal_year_id'      => "ALTER TABLE `assets` ADD COLUMN `fiscal_year_id` smallint(5) unsigned DEFAULT NULL",
                'contract_id'         => "ALTER TABLE `assets` ADD COLUMN `contract_id` int(10) unsigned DEFAULT NULL",
                'inspection_item_id'  => "ALTER TABLE `assets` ADD COLUMN `inspection_item_id` bigint(20) unsigned DEFAULT NULL",
                'unit_price'          => "ALTER TABLE `assets` ADD COLUMN `unit_price` decimal(12,2) DEFAULT NULL",
                'asset_class'         => "ALTER TABLE `assets` ADD COLUMN `asset_class` enum('capital','low_value','donated_non_dep') NOT NULL DEFAULT 'capital'",
                'risk_level'          => "ALTER TABLE `assets` ADD COLUMN `risk_level` enum('high','medium','low','non_medical') NOT NULL DEFAULT 'non_medical'",
                'custodian_user_id'   => "ALTER TABLE `assets` ADD COLUMN `custodian_user_id` int(11) DEFAULT NULL",
                'vendor_id'           => "ALTER TABLE `assets` ADD COLUMN `vendor_id` int(10) unsigned DEFAULT NULL",
                'ma_contract_id'      => "ALTER TABLE `assets` ADD COLUMN `ma_contract_id` int(10) unsigned DEFAULT NULL",
                'loan_status'         => "ALTER TABLE `assets` ADD COLUMN `loan_status` enum('none','loaned_ward','loaned_patient','backup_in_use') NOT NULL DEFAULT 'none'",
                'unit_seq'            => "ALTER TABLE `assets` ADD COLUMN `unit_seq` smallint(5) unsigned DEFAULT NULL",
            ],
        ],

        'computer_specs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `computer_specs` (
              `asset_id` int(11) NOT NULL,
              `computer_type` varchar(100) DEFAULT NULL,
              `cpu` varchar(255) DEFAULT NULL,
              `ram` varchar(100) DEFAULT NULL,
              `hdd` varchar(100) DEFAULT NULL,
              `os` varchar(100) DEFAULT NULL,
              `vga` varchar(100) DEFAULT NULL,
              `peripheral` varchar(255) DEFAULT NULL,
              `monitor` varchar(100) DEFAULT NULL,
              PRIMARY KEY (`asset_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'columns' => [
                'computer_type' => "ALTER TABLE `computer_specs` ADD COLUMN `computer_type` varchar(100) DEFAULT NULL",
                'vga'           => "ALTER TABLE `computer_specs` ADD COLUMN `vga` varchar(100) DEFAULT NULL",
                'peripheral'    => "ALTER TABLE `computer_specs` ADD COLUMN `peripheral` varchar(255) DEFAULT NULL",
                'monitor'       => "ALTER TABLE `computer_specs` ADD COLUMN `monitor` varchar(100) DEFAULT NULL",
            ],
        ],

        'medical_specs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `medical_specs` (
              `asset_id` int(11) NOT NULL,
              `device_type` varchar(100) DEFAULT NULL,
              `brand` varchar(100) DEFAULT NULL,
              `model_number` varchar(100) DEFAULT NULL,
              `manufacturer` varchar(255) DEFAULT NULL,
              `calibration_date` date DEFAULT NULL,
              `next_calibration` date DEFAULT NULL,
              PRIMARY KEY (`asset_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'columns' => [
                'device_type'      => "ALTER TABLE `medical_specs` ADD COLUMN `device_type` varchar(100) DEFAULT NULL",
                'manufacturer'     => "ALTER TABLE `medical_specs` ADD COLUMN `manufacturer` varchar(255) DEFAULT NULL",
                'next_calibration' => "ALTER TABLE `medical_specs` ADD COLUMN `next_calibration` date DEFAULT NULL",
            ],
        ],

        'vehicle_specs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `vehicle_specs` (
              `asset_id` int(11) NOT NULL,
              `vehicle_type` varchar(100) DEFAULT NULL,
              `license_plate` varchar(20) DEFAULT NULL,
              `brand` varchar(100) DEFAULT NULL,
              `model` varchar(100) DEFAULT NULL,
              `year` int(11) DEFAULT NULL,
              `fuel_type` varchar(50) DEFAULT NULL,
              `mileage` int(11) DEFAULT NULL,
              `last_service_date` date DEFAULT NULL,
              PRIMARY KEY (`asset_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'columns' => [
                'vehicle_type'      => "ALTER TABLE `vehicle_specs` ADD COLUMN `vehicle_type` varchar(100) DEFAULT NULL",
                'fuel_type'         => "ALTER TABLE `vehicle_specs` ADD COLUMN `fuel_type` varchar(50) DEFAULT NULL",
                'last_service_date' => "ALTER TABLE `vehicle_specs` ADD COLUMN `last_service_date` date DEFAULT NULL",
            ],
        ],

        'repairs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `repairs` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `doc_no` varchar(40) DEFAULT NULL,
              `fiscal_year_id` smallint(5) unsigned DEFAULT NULL,
              `repair_type` enum('asset','facility','it_service','pm_followup') NOT NULL DEFAULT 'asset',
              `asset_id` int(11) DEFAULT NULL,
              `facility_location_id` int(10) unsigned DEFAULT NULL,
              `department_id` int(11) DEFAULT NULL,
              `staff_name` varchar(255) NOT NULL DEFAULT '',
              `contact_phone` varchar(20) DEFAULT NULL,
              `department` varchar(255) DEFAULT NULL,
              `repair_location` varchar(255) NOT NULL DEFAULT '',
              `model` varchar(255) NOT NULL DEFAULT '',
              `asset_category_label` varchar(100) NOT NULL DEFAULT '',
              `serial_number` varchar(100) NOT NULL DEFAULT '',
              `urgency` enum('ปกติ','ด่วน','ด่วนมาก') NOT NULL DEFAULT 'ปกติ',
              `clinical_impact` enum('none','degraded','patient_critical') NOT NULL DEFAULT 'none',
              `problem_description` mediumtext,
              `status` enum('รอดำเนินการ','รับงานแล้ว','กำลังซ่อม','รออะไหล่','ส่งต่อภายนอก','รอตรวจรับงาน','ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก') NOT NULL DEFAULT 'รอดำเนินการ',
              `assigned_to` varchar(255) DEFAULT NULL,
              `assigned_user_id` int(11) DEFAULT NULL,
              `repair_notes` mediumtext,
              `root_cause` varchar(255) DEFAULT NULL,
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
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_repair_docno` (`doc_no`),
              KEY `idx_asset_id` (`asset_id`),
              KEY `idx_user_id` (`user_id`),
              KEY `idx_status` (`status`),
              KEY `ix_repair_dept` (`department_id`,`status`),
              KEY `ix_repair_loc` (`facility_location_id`),
              KEY `ix_repair_assigned` (`assigned_user_id`,`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'columns' => [
                'doc_no'               => "ALTER TABLE `repairs` ADD COLUMN `doc_no` varchar(40) DEFAULT NULL",
                'fiscal_year_id'       => "ALTER TABLE `repairs` ADD COLUMN `fiscal_year_id` smallint(5) unsigned DEFAULT NULL",
                'repair_type'          => "ALTER TABLE `repairs` ADD COLUMN `repair_type` enum('asset','facility','it_service','pm_followup') NOT NULL DEFAULT 'asset'",
                'facility_location_id' => "ALTER TABLE `repairs` ADD COLUMN `facility_location_id` int(10) unsigned DEFAULT NULL",
                'department_id'        => "ALTER TABLE `repairs` ADD COLUMN `department_id` int(11) DEFAULT NULL",
                'staff_name'           => "ALTER TABLE `repairs` ADD COLUMN `staff_name` varchar(255) NOT NULL DEFAULT ''",
                'contact_phone'        => "ALTER TABLE `repairs` ADD COLUMN `contact_phone` varchar(20) DEFAULT NULL",
                'department'           => "ALTER TABLE `repairs` ADD COLUMN `department` varchar(255) DEFAULT NULL",
                'repair_location'      => "ALTER TABLE `repairs` ADD COLUMN `repair_location` varchar(255) NOT NULL DEFAULT ''",
                'model'                => "ALTER TABLE `repairs` ADD COLUMN `model` varchar(255) NOT NULL DEFAULT ''",
                'asset_category_label' => "ALTER TABLE `repairs` ADD COLUMN `asset_category_label` varchar(100) NOT NULL DEFAULT ''",
                'serial_number'        => "ALTER TABLE `repairs` ADD COLUMN `serial_number` varchar(100) NOT NULL DEFAULT ''",
                'clinical_impact'      => "ALTER TABLE `repairs` ADD COLUMN `clinical_impact` enum('none','degraded','patient_critical') NOT NULL DEFAULT 'none'",
                'assigned_user_id'     => "ALTER TABLE `repairs` ADD COLUMN `assigned_user_id` int(11) DEFAULT NULL",
                'root_cause'           => "ALTER TABLE `repairs` ADD COLUMN `root_cause` varchar(255) DEFAULT NULL",
                'estimated_cost'       => "ALTER TABLE `repairs` ADD COLUMN `estimated_cost` decimal(12,2) DEFAULT NULL",
                'external_labor_cost'  => "ALTER TABLE `repairs` ADD COLUMN `external_labor_cost` decimal(12,2) NOT NULL DEFAULT '0.00'",
                'external_parts_cost'  => "ALTER TABLE `repairs` ADD COLUMN `external_parts_cost` decimal(12,2) NOT NULL DEFAULT '0.00'",
                'external_vendor'      => "ALTER TABLE `repairs` ADD COLUMN `external_vendor` varchar(255) DEFAULT NULL",
                'vendor_id'            => "ALTER TABLE `repairs` ADD COLUMN `vendor_id` int(10) unsigned DEFAULT NULL",
                'is_warranty_claim'    => "ALTER TABLE `repairs` ADD COLUMN `is_warranty_claim` tinyint(1) NOT NULL DEFAULT '0'",
                'service_contract_id'  => "ALTER TABLE `repairs` ADD COLUMN `service_contract_id` int(10) unsigned DEFAULT NULL",
                'downtime_start'       => "ALTER TABLE `repairs` ADD COLUMN `downtime_start` datetime DEFAULT NULL",
                'downtime_end'         => "ALTER TABLE `repairs` ADD COLUMN `downtime_end` datetime DEFAULT NULL",
                'replacement_loan_id'  => "ALTER TABLE `repairs` ADD COLUMN `replacement_loan_id` bigint(20) unsigned DEFAULT NULL",
                'acknowledged_at'      => "ALTER TABLE `repairs` ADD COLUMN `acknowledged_at` datetime DEFAULT NULL",
                'started_at'           => "ALTER TABLE `repairs` ADD COLUMN `started_at` datetime DEFAULT NULL",
                'completed_at'         => "ALTER TABLE `repairs` ADD COLUMN `completed_at` timestamp NULL DEFAULT NULL",
                'verified_by'          => "ALTER TABLE `repairs` ADD COLUMN `verified_by` int(11) DEFAULT NULL",
                'verified_at'          => "ALTER TABLE `repairs` ADD COLUMN `verified_at` datetime DEFAULT NULL",
                'satisfaction_score'   => "ALTER TABLE `repairs` ADD COLUMN `satisfaction_score` tinyint(3) unsigned DEFAULT NULL",
                'user_id'              => "ALTER TABLE `repairs` ADD COLUMN `user_id` int(11) DEFAULT NULL",
            ],
        ],

        'settings' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `settings` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `setting_key` varchar(255) NOT NULL,
              `setting_value` text,
              `setting_type` enum('text','number','boolean','json') DEFAULT 'text',
              `description` text,
              `category` varchar(100) DEFAULT 'general',
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `setting_key` (`setting_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'columns' => [
                'description' => "ALTER TABLE `settings` ADD COLUMN `description` text",
                'category'    => "ALTER TABLE `settings` ADD COLUMN `category` varchar(100) DEFAULT 'general'",
            ],
        ],

        'audit_logs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `audit_logs` (
              `id` bigint(20) NOT NULL AUTO_INCREMENT,
              `user_id` int(11) DEFAULT NULL,
              `username` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `action` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
              `entity_type` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `entity_id` bigint(20) DEFAULT NULL,
              `description` text COLLATE utf8mb4_unicode_ci,
              `ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_user_id` (`user_id`),
              KEY `idx_action` (`action`),
              KEY `idx_entity` (`entity_type`,`entity_id`),
              KEY `idx_created_at` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'username'    => "ALTER TABLE `audit_logs` ADD COLUMN `username` varchar(50) DEFAULT NULL",
                'entity_type' => "ALTER TABLE `audit_logs` ADD COLUMN `entity_type` varchar(40) DEFAULT NULL",
                'entity_id'   => "ALTER TABLE `audit_logs` ADD COLUMN `entity_id` bigint(20) DEFAULT NULL",
                'ip'          => "ALTER TABLE `audit_logs` ADD COLUMN `ip` varchar(45) DEFAULT NULL",
                'user_agent'  => "ALTER TABLE `audit_logs` ADD COLUMN `user_agent` varchar(255) DEFAULT NULL",
            ],
        ],

        'login_attempts' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `login_attempts` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `ip` varchar(45) NOT NULL,
              `username` varchar(255) DEFAULT NULL,
              `success` tinyint(1) NOT NULL DEFAULT '0',
              `stage` enum('password','twofa') NOT NULL DEFAULT 'password',
              `attempted_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_ip_time` (`ip`,`attempted_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'columns' => [
                'username' => "ALTER TABLE `login_attempts` ADD COLUMN `username` varchar(255) DEFAULT NULL",
                'success'  => "ALTER TABLE `login_attempts` ADD COLUMN `success` tinyint(1) NOT NULL DEFAULT 0",
                'stage'    => "ALTER TABLE `login_attempts` ADD COLUMN `stage` enum('password','twofa') NOT NULL DEFAULT 'password'",
            ],
        ],

        'permissions' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `permissions` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `code` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
              `module` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
              `label_th` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
              `sort_order` int(11) NOT NULL DEFAULT '0',
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_perm_code` (`code`),
              KEY `ix_perm_module` (`module`, `sort_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'roles' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `roles` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `code` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
              `name_th` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
              `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `is_system` tinyint(1) NOT NULL DEFAULT '0',
              `sort_order` int(11) NOT NULL DEFAULT '0',
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_role_code` (`code`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'role_permissions' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `role_permissions` (
              `role_id` int(11) NOT NULL,
              `permission_id` int(11) NOT NULL,
              `scope` enum('all','department','own') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'all',
              PRIMARY KEY (`role_id`, `permission_id`),
              KEY `ix_rp_perm` (`permission_id`),
              CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_rp_perm` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'user_roles' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `user_roles` (
              `user_id` int(11) NOT NULL,
              `role_id` int(11) NOT NULL,
              `assigned_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`user_id`, `role_id`),
              KEY `ix_ur_role` (`role_id`),
              CONSTRAINT `fk_ur_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_ur_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'user_permissions' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `user_permissions` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'nav_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `nav_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'page_permissions' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `page_permissions` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `page` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
              `permission_code` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `is_public` tinyint(1) NOT NULL DEFAULT '0',
              `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_pp_page` (`page`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'fiscal_years' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `fiscal_years` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'doc_types' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `doc_types` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'doc_counters' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `doc_counters` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `fiscal_year_id` smallint(5) unsigned NOT NULL,
              `doc_type_code` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
              `current_no` int(10) unsigned NOT NULL DEFAULT '0',
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_counter` (`fiscal_year_id`, `doc_type_code`),
              CONSTRAINT `fk_counter_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'attachments' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `attachments` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'attachment_blobs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `attachment_blobs` (
              `attachment_id` bigint(20) unsigned NOT NULL,
              `content` longblob NOT NULL,
              PRIMARY KEY (`attachment_id`),
              CONSTRAINT `fk_att_blob_att` FOREIGN KEY (`attachment_id`) REFERENCES `attachments` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'approvals' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `approvals` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        // ===== A06: ตารางข้อมูลหลัก (master data) ใช้ร่วมกันทุกโมดูล =====
        // อ่านผ่าน src/modules/shared/master_data.php เท่านั้น ห้ามเขียน SQL ตรงจากโมดูลอื่น
        'material_categories' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `material_categories` (
              `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
              `code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
              `name_th` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
              `sort_order` int(11) NOT NULL DEFAULT '0',
              `is_active` tinyint(1) NOT NULL DEFAULT '1',
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_matcat_code` (`code`),
              KEY `ix_matcat_active` (`is_active`, `sort_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'units' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `units` (
              `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
              `code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
              `name_th` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
              `sort_order` int(11) NOT NULL DEFAULT '0',
              `is_active` tinyint(1) NOT NULL DEFAULT '1',
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_unit_code` (`code`),
              KEY `ix_unit_active` (`is_active`, `sort_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'funding_sources' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `funding_sources` (
              `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
              `code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
              `name_th` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
              `sort_order` int(11) NOT NULL DEFAULT '0',
              `is_active` tinyint(1) NOT NULL DEFAULT '1',
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_fund_code` (`code`),
              KEY `ix_fund_active` (`is_active`, `sort_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'asset_categories' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_categories` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        // ===== A08: ตัววัดการเติบโตของระบบ (สเปกหัวข้อ 5.7) =====
        'system_metrics' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `system_metrics` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `captured_on` date NOT NULL,
              `metric_key` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
              `metric_value` bigint(20) NOT NULL,
              `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_metric_day` (`captured_on`, `metric_key`),
              KEY `ix_metric_key_date` (`metric_key`, `captured_on`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'org_signatories' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `org_signatories` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        // ===== Multi-Warehouse Master & RBAC =====
        'warehouses' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `warehouses` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'warehouse_categories' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `warehouse_categories` (
              `warehouse_id` smallint(5) unsigned NOT NULL,
              `category_id` smallint(5) unsigned NOT NULL,
              PRIMARY KEY (`warehouse_id`, `category_id`),
              KEY `ix_whcat_cat` (`category_id`),
              CONSTRAINT `fk_whcat_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_whcat_cat` FOREIGN KEY (`category_id`) REFERENCES `material_categories` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'user_warehouses' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `user_warehouses` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        // ===== B01 Task 1: ทะเบียนวัสดุ (materials) และล็อตวัสดุ (material_lots) =====
        'materials' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `materials` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'barcode'              => "ALTER TABLE `materials` ADD COLUMN `barcode` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `code`",
                'primary_warehouse_id' => "ALTER TABLE `materials` ADD COLUMN `primary_warehouse_id` smallint(5) unsigned DEFAULT NULL AFTER `category_id`",
                'storage_temp'         => "ALTER TABLE `materials` ADD COLUMN `storage_temp` enum('RT','2_8C','MINUS_20C','MINUS_80C','CONTROLLED') COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `location`",
                'ven_class'            => "ALTER TABLE `materials` ADD COLUMN `ven_class` enum('V','E','N') COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `storage_temp`",
            ],
        ],

        'warehouse_materials' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `warehouse_materials` (
              `warehouse_id` smallint(5) unsigned NOT NULL,
              `material_id` int(10) unsigned NOT NULL,
              `qty_on_hand` decimal(12,3) NOT NULL DEFAULT '0.000',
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'material_units' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `material_units` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'material_drug_specs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `material_drug_specs` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'material_lab_specs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `material_lab_specs` (
              `material_id` int(10) unsigned NOT NULL,
              `analyzer_model` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `tests_per_unit` int(10) unsigned DEFAULT NULL,
              `open_vial_stability_days` smallint(5) unsigned DEFAULT NULL,
              `require_lot_qc` tinyint(1) NOT NULL DEFAULT '1',
              `storage_note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`material_id`),
              CONSTRAINT `fk_mlab_mat` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'material_lots' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `material_lots` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'warehouse_id'       => "ALTER TABLE `material_lots` ADD COLUMN `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1' AFTER `id`",
                'lot_status'         => "ALTER TABLE `material_lots` ADD COLUMN `lot_status` enum('available','quarantine','hold','recalled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'available' AFTER `ref_id`",
                'parent_lot_id'      => "ALTER TABLE `material_lots` ADD COLUMN `parent_lot_id` bigint(20) unsigned DEFAULT NULL AFTER `lot_status`",
                'qc_passed_at'       => "ALTER TABLE `material_lots` ADD COLUMN `qc_passed_at` datetime DEFAULT NULL AFTER `parent_lot_id`",
                'qc_passed_by'       => "ALTER TABLE `material_lots` ADD COLUMN `qc_passed_by` int(11) DEFAULT NULL AFTER `qc_passed_at`",
                'qc_note'            => "ALTER TABLE `material_lots` ADD COLUMN `qc_note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `qc_passed_by`",
                'opened_at'          => "ALTER TABLE `material_lots` ADD COLUMN `opened_at` datetime DEFAULT NULL AFTER `qc_note`",
                'in_use_expiry_date' => "ALTER TABLE `material_lots` ADD COLUMN `in_use_expiry_date` date DEFAULT NULL AFTER `opened_at`",
                'expiry_sort'        => "ALTER TABLE `material_lots`
                    ADD COLUMN `expiry_sort` date NOT NULL DEFAULT '9999-12-31',
                    DROP INDEX `ix_lot_fefo`,
                    ADD KEY `ix_lot_fefo` (`material_id`, `is_available`, `expiry_sort`, `received_date`, `id`)",
            ],
        ],

        'stock_ledger' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_ledger` (
              `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `fiscal_year_id` smallint(5) unsigned NOT NULL,
              `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
              `material_id` int(10) unsigned NOT NULL,
              `lot_id` bigint(20) unsigned DEFAULT NULL,
              `txn_type` enum('receive','issue','return','adjust','dispose','count','transfer_out','transfer_in') COLLATE utf8mb4_unicode_ci NOT NULL,
              `txn_date` date NOT NULL,
              `qty_change` decimal(12,3) NOT NULL COMMENT 'บวกคือรับเข้า ลบคือจ่ายออก',
              `balance_after` decimal(12,3) NOT NULL COMMENT 'ยอดคงเหลือของวัสดุนี้หลังรายการนี้',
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'warehouse_id'     => "ALTER TABLE `stock_ledger` ADD COLUMN `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1' AFTER `fiscal_year_id`",
                'wh_balance_after' => "ALTER TABLE `stock_ledger` ADD COLUMN `wh_balance_after` decimal(12,3) NOT NULL DEFAULT '0.000' AFTER `balance_after`",
            ],
        ],

        'stock_receipts' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_receipts` (
              `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
              `doc_no` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `status` enum('draft','posted','cancelled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'posted',
              `fiscal_year_id` smallint(5) unsigned NOT NULL,
              `receipt_date` date NOT NULL,
              `source` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'warehouse_id'     => "ALTER TABLE `stock_receipts` ADD COLUMN `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1' AFTER `id`",
                'status'           => "ALTER TABLE `stock_receipts` ADD COLUMN `status` enum('draft','posted','cancelled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'posted' AFTER `doc_no`",
                'vendor_id'        => "ALTER TABLE `stock_receipts` ADD COLUMN `vendor_id` int(10) unsigned DEFAULT NULL AFTER `source`",
                'contract_id'      => "ALTER TABLE `stock_receipts` ADD COLUMN `contract_id` int(10) unsigned DEFAULT NULL AFTER `vendor_id`",
                'inspection_id'    => "ALTER TABLE `stock_receipts` ADD COLUMN `inspection_id` int(10) unsigned DEFAULT NULL AFTER `contract_id`",
                'invoice_no'       => "ALTER TABLE `stock_receipts` ADD COLUMN `invoice_no` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `inspection_id`",
                'delivery_note_no' => "ALTER TABLE `stock_receipts` ADD COLUMN `delivery_note_no` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `invoice_no`",
                'vat_mode'         => "ALTER TABLE `stock_receipts` ADD COLUMN `vat_mode` enum('none','included','excluded') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none' AFTER `funding_source_id`",
                'discount_amount'  => "ALTER TABLE `stock_receipts` ADD COLUMN `discount_amount` decimal(14,2) NOT NULL DEFAULT '0.00' AFTER `vat_mode`",
                'total_amount'     => "ALTER TABLE `stock_receipts` ADD COLUMN `total_amount` decimal(14,2) NOT NULL DEFAULT '0.00' AFTER `discount_amount`",
                'posted_by'        => "ALTER TABLE `stock_receipts` ADD COLUMN `posted_by` int(11) DEFAULT NULL AFTER `created_by`",
                'posted_at'        => "ALTER TABLE `stock_receipts` ADD COLUMN `posted_at` datetime DEFAULT NULL AFTER `posted_by`",
            ],
        ],

        'stock_receipt_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_receipt_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'inspection_item_id' => "ALTER TABLE `stock_receipt_items` ADD COLUMN `inspection_item_id` bigint(20) unsigned DEFAULT NULL AFTER `receipt_id`",
                'input_unit_id'      => "ALTER TABLE `stock_receipt_items` ADD COLUMN `input_unit_id` smallint(5) unsigned DEFAULT NULL AFTER `lot_id`",
                'input_qty'          => "ALTER TABLE `stock_receipt_items` ADD COLUMN `input_qty` decimal(12,3) DEFAULT NULL AFTER `input_unit_id`",
                'conversion_factor'  => "ALTER TABLE `stock_receipt_items` ADD COLUMN `conversion_factor` decimal(12,4) NOT NULL DEFAULT '1.0000' AFTER `input_qty`",
                'pack_unit_cost'     => "ALTER TABLE `stock_receipt_items` ADD COLUMN `pack_unit_cost` decimal(12,4) DEFAULT NULL AFTER `conversion_factor`",
                'line_total'         => "ALTER TABLE `stock_receipt_items` ADD COLUMN `line_total` decimal(14,2) NOT NULL DEFAULT '0.00' AFTER `unit_cost`",
                'is_quarantined'     => "ALTER TABLE `stock_receipt_items` ADD COLUMN `is_quarantined` tinyint(1) NOT NULL DEFAULT '0' AFTER `expiry_date`",
            ],
        ],

        'requisitions' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `requisitions` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'warehouse_id' => "ALTER TABLE `requisitions` ADD COLUMN `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1' AFTER `id`",
                'repair_id'    => "ALTER TABLE `requisitions` ADD COLUMN `repair_id` int(11) DEFAULT NULL AFTER `department_id`",
            ],
        ],

        'requisition_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `requisition_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'requisition_issues' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `requisition_issues` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'fefo_override_reason' => "ALTER TABLE `requisition_issues` ADD COLUMN `fefo_override_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `unit_cost`",
            ],
        ],

        'stock_returns' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_returns` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'warehouse_id' => "ALTER TABLE `stock_returns` ADD COLUMN `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1' AFTER `id`",
            ],
        ],

        'stock_return_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_return_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'return_condition' => "ALTER TABLE `stock_return_items` ADD COLUMN `return_condition` enum('good','quarantine','damaged') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'good' AFTER `qty`",
                'return_lot_id'    => "ALTER TABLE `stock_return_items` ADD COLUMN `return_lot_id` bigint(20) unsigned DEFAULT NULL AFTER `return_condition`",
            ],
        ],

        'stock_counts' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_counts` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'warehouse_id'    => "ALTER TABLE `stock_counts` ADD COLUMN `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1' AFTER `id`",
                'location_filter' => "ALTER TABLE `stock_counts` ADD COLUMN `location_filter` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `status`",
                'is_blind_count'  => "ALTER TABLE `stock_counts` ADD COLUMN `is_blind_count` tinyint(1) NOT NULL DEFAULT '0' AFTER `location_filter`",
                'committee_id'    => "ALTER TABLE `stock_counts` ADD COLUMN `committee_id` int(10) unsigned DEFAULT NULL AFTER `is_blind_count`",
            ],
        ],

        'stock_count_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_count_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'variance_reason' => "ALTER TABLE `stock_count_items` ADD COLUMN `variance_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `qty_actual`",
            ],
        ],

        'stock_monthly_summary' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_monthly_summary` (
              `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1',
              `period_ym` char(7) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'รูปแบบ YYYY-MM เช่น 2026-09 (ปี ค.ศ. ตรงกับ txn_date)',
              `material_id` int(10) unsigned NOT NULL,
              `fiscal_year_id` smallint(5) unsigned NOT NULL,
              `opening_qty` decimal(12,3) NOT NULL DEFAULT 0.000,
              `received_qty` decimal(12,3) NOT NULL DEFAULT 0.000,
              `issued_qty` decimal(12,3) NOT NULL DEFAULT 0.000,
              `adjusted_qty` decimal(12,3) NOT NULL DEFAULT 0.000,
              `closing_qty` decimal(12,3) NOT NULL DEFAULT 0.000,
              `opening_value` decimal(14,2) NOT NULL DEFAULT '0.00',
              `received_value` decimal(14,2) NOT NULL DEFAULT '0.00',
              `issued_value` decimal(14,2) NOT NULL DEFAULT '0.00',
              `adjusted_value` decimal(14,2) NOT NULL DEFAULT '0.00',
              `closing_value` decimal(14,2) NOT NULL DEFAULT '0.00',
              `closed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `closed_by` int(11) DEFAULT NULL,
              PRIMARY KEY (`warehouse_id`,`period_ym`,`material_id`),
              KEY `ix_sms_material` (`material_id`,`period_ym`),
              KEY `ix_sms_fy` (`fiscal_year_id`,`period_ym`),
              KEY `fk_sms_user` (`closed_by`),
              CONSTRAINT `fk_sms_wh` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_sms_material` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_sms_fy` FOREIGN KEY (`fiscal_year_id`) REFERENCES `fiscal_years` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_sms_user` FOREIGN KEY (`closed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [
                'warehouse_id'   => "ALTER TABLE `stock_monthly_summary` ADD COLUMN `warehouse_id` smallint(5) unsigned NOT NULL DEFAULT '1' FIRST",
                'opening_value'  => "ALTER TABLE `stock_monthly_summary` ADD COLUMN `opening_value` decimal(14,2) NOT NULL DEFAULT '0.00' AFTER `closing_qty`",
                'received_value' => "ALTER TABLE `stock_monthly_summary` ADD COLUMN `received_value` decimal(14,2) NOT NULL DEFAULT '0.00' AFTER `opening_value`",
                'issued_value'   => "ALTER TABLE `stock_monthly_summary` ADD COLUMN `issued_value` decimal(14,2) NOT NULL DEFAULT '0.00' AFTER `received_value`",
                'adjusted_value' => "ALTER TABLE `stock_monthly_summary` ADD COLUMN `adjusted_value` decimal(14,2) NOT NULL DEFAULT '0.00' AFTER `issued_value`",
                'closing_value'  => "ALTER TABLE `stock_monthly_summary` ADD COLUMN `closing_value` decimal(14,2) NOT NULL DEFAULT '0.00' AFTER `adjusted_value`",
            ],
        ],

        'stock_transfers' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_transfers` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'stock_transfer_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_transfer_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'stock_transfer_lots' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_transfer_lots` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        // ===== B06 Task 1: ชั้นแจ้งเตือน (notification_rules, notifications) =====
        // อ่าน/เขียนผ่าน src/modules/shared/notifications.php เท่านั้น
        'notification_rules' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `notification_rules` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],
        'notifications' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `notifications` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        // ===== C01 Task 1: ค่าเสื่อมราคาครุภัณฑ์ (เฟส 2) =====
        'asset_depreciation' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_depreciation` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        // ===== C02 Task 1: ตรวจนับครุภัณฑ์ประจำปี (เฟส 2) =====
        'asset_counts' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_counts` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'asset_count_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_count_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        // ===== C03 Task 1: จำหน่ายพัสดุ (เฟส 2) =====
        'asset_disposals' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_disposals` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'asset_disposal_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_disposal_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'vendors' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `vendors` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
            'columns' => [],
        ],

        'vendor_evaluations' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `vendor_evaluations` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'committees' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `committees` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'committee_members' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `committee_members` (
              `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `committee_id` int(10) unsigned NOT NULL,
              `user_id` int(11) NOT NULL,
              `role_in_committee` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ข้อความอิสระ เช่น ประธานกรรมการ/กรรมการ/กรรมการและเลขานุการ',
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_committee_member` (`committee_id`, `user_id`),
              KEY `ix_committeemember_user` (`user_id`),
              CONSTRAINT `fk_committeemember_committee` FOREIGN KEY (`committee_id`) REFERENCES `committees` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_committeemember_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'procurement_plans' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `procurement_plans` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'procurement_requests' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `procurement_requests` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'procurement_request_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `procurement_request_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'tor_documents' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `tor_documents` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'tor_specs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `tor_specs` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'contracts' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `contracts` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'contract_milestones' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `contract_milestones` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'contract_guarantees' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `contract_guarantees` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'inspections' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `inspections` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'inspection_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `inspection_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'inspection_committee_signoffs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `inspection_committee_signoffs` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'disbursements' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `disbursements` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'doc_templates' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `doc_templates` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'doc_template_fields' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `doc_template_fields` (
              `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `template_id` int(10) unsigned NOT NULL,
              `field_key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
              `label_th` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
              `is_loop` tinyint(1) NOT NULL DEFAULT 0,
              `sort_order` int(11) NOT NULL DEFAULT 0,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_template_field_key` (`template_id`, `field_key`),
              CONSTRAINT `fk_template_field_template` FOREIGN KEY (`template_id`) REFERENCES `doc_templates` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'generated_documents' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `generated_documents` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'generated_document_bodies' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `generated_document_bodies` (
              `id` bigint(20) unsigned NOT NULL,
              `body_html` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
              PRIMARY KEY (`id`),
              CONSTRAINT `fk_generated_doc_body` FOREIGN KEY (`id`) REFERENCES `generated_documents` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        // ---------- ชุดตรวจ สตง./ว.804 (G01 — เฟส 5 ส่วนที่สอง) ----------
        'audit_checklist' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `audit_checklist` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'audit_checklist_results' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `audit_checklist_results` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        // ---------- Smart Repair 2.0, HA Calibration/PM, Asset Transfers/Loans, Service Contracts, Stock Disposal & Vehicle EMS ----------
        'repair_status_logs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `repair_status_logs` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'facility_locations' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `facility_locations` (
              `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `code` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
              `building` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
              `floor` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `room_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
              `department_id` int(11) DEFAULT NULL,
              `utility_zone` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `qr_token` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              `is_active` tinyint(1) NOT NULL DEFAULT '1',
              `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_facloc_code` (`code`),
              UNIQUE KEY `uniq_facloc_token` (`qr_token`),
              KEY `ix_facloc_dept` (`department_id`, `is_active`),
              CONSTRAINT `fk_facloc_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'pm_schedules' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `pm_schedules` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'pm_logs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `pm_logs` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'asset_calibrations' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_calibrations` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'asset_transfers' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_transfers` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'asset_transfer_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_transfer_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'asset_loans' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_loans` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'asset_service_contracts' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_service_contracts` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'asset_service_contract_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `asset_service_contract_items` (
              `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `service_contract_id` int(10) unsigned NOT NULL,
              `asset_id` int(11) NOT NULL,
              `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uniq_asci_pair` (`service_contract_id`, `asset_id`),
              KEY `ix_asci_asset` (`asset_id`),
              CONSTRAINT `fk_asci_sc` FOREIGN KEY (`service_contract_id`) REFERENCES `asset_service_contracts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_asci_asset` FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'stock_disposals' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_disposals` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'stock_disposal_items' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_disposal_items` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'stock_loans' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `stock_loans` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'vehicle_readiness_checks' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `vehicle_readiness_checks` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'vehicle_trips' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `vehicle_trips` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

        'vehicle_fuel_logs' => [
            'create_sql' => "CREATE TABLE IF NOT EXISTS `vehicle_fuel_logs` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'columns' => [],
        ],

    ];
}

function _upgradeRequiredSettings(): array
{
    // [default_value, type, description, category]
    return [
        'hospital_name'              => [function_exists('defaultHospitalName') ? defaultHospitalName() : 'โรงพยาบาลแก่งสนามนาง', 'text',    'ชื่อโรงพยาบาล',                   'general'],
        'department_name'            => ['กลุ่มงานสุขภาพดิจิทัล',  'text',    'ชื่อกลุ่มงาน',                    'general'],
        'admin_email'                => ['admin@hospital.com',       'text',    'อีเมล admin',                     'general'],
        'color_primary'              => ['#0f172a',                  'text',    'สีหลัก',                          'appearance'],
        'color_accent'               => ['#6366f1',                  'text',    'สีเน้น',                          'appearance'],
        'theme'                      => ['light',                    'text',    'ธีมการแสดงผล',                    'appearance'],
        'language'                   => ['th',                       'text',    'ภาษา',                            'appearance'],
        'date_format'                => ['d/m/Y',                    'text',    'รูปแบบวันที่',                    'appearance'],
        'time_format'                => ['H:i',                      'text',    'รูปแบบเวลา',                      'appearance'],
        'items_per_page'             => ['100',                      'number',  'จำนวนรายการต่อหน้า',              'system'],
        'system_url'                 => ['',                         'text',    'URL ระบบ',                        'system'],
        'maintenance_mode'           => ['0',                        'boolean', 'โหมดบำรุงรักษา',                  'system'],
        'maintenance_message'        => ['ระบบกำลังปิดปรับปรุง กรุณากลับมาใหม่ภายหลัง', 'text', 'ข้อความ maintenance mode', 'system'],
        'telegram_bot_token'         => ['',                         'text',    'Telegram Bot Token',              'notification'],
        'telegram_chat_id'           => ['',                         'text',    'Telegram Chat ID',                'notification'],
        'enable_telegram'            => ['0',                        'boolean', 'เปิดใช้งานการแจ้งเตือน Telegram', 'notification'],
        'moph_client_id'             => ['',                         'text',    'MOPH Client ID',                  'notification'],
        'moph_secret'                => ['',                         'text',    'MOPH Secret',                     'notification'],
        'moph_notify_token'          => ['',                         'text',    'MOPH Notify Token',               'notification'],
        'enable_line_notifications'  => ['0',                        'boolean', 'เปิดใช้งานการแจ้งเตือน LINE',    'notification'],
        'enable_email_notifications' => ['0',                        'boolean', 'เปิดใช้งานการแจ้งเตือนอีเมล',   'notification'],
        'director_name'              => ['',                         'text',    'ชื่อ ผอ. โรงพยาบาล',             'document'],
        'director_title'             => ['',                         'text',    'ตำแหน่ง ผอ.',                    'document'],
        'admin_chief_name'           => ['',                         'text',    'ชื่อหัวหน้ากลุ่มงานบริหาร',      'document'],
        'admin_chief_title'          => ['',                         'text',    'ตำแหน่งหัวหน้ากลุ่มงานบริหาร',  'document'],
        'document_form_prefix'       => ['นม. 0033',                 'text',    'คำนำหน้าเลขที่ใบงาน',            'document'],
        'twofa_enabled'              => ['0',                        'boolean', 'เปิดใช้งาน 2FA ทั้งระบบ',          'security'],
        'twofa_required_roles'       => ['',                         'text',    'รหัสบทบาทที่บังคับ 2FA (csv, รหัสจากตาราง roles)', 'security'],
        'twofa_totp_issuer'          => ['',                         'text',    'ชื่อ Issuer สำหรับแอป Authenticator', 'security'],
        'twofa_line_setup_message'   => ['กรอกหมายเลข CID ที่ลงทะเบียนกับแอปหมอพร้อม เพื่อรับรหัสยืนยันผ่าน LINE', 'text', 'ข้อความอธิบายหน้ากรอก CID', 'security'],
        'moph_alert_api_url'         => ['',                         'text',    'MOPH Alert API URL',               'security'],
        'moph_alert_client_key'      => ['',                         'text',    'MOPH Alert API Client Key',        'security'],
        'moph_alert_secret_key'      => ['',                         'text',    'MOPH Alert API Secret Key',        'security'],
    ];
}

function _upgradeDepartmentsSeed(): array
{
    return [
        [1,  'IT',              null, 10,  1],
        [2,  'งานประกัน',       null, 20,  1],
        [3,  'กลุ่มการพยาบาล', null, 30,  1],
        [4,  'OPD',             null, 40,  1],
        [5,  'IPD',             null, 50,  1],
        [6,  'ER',              null, 60,  1],
        [7,  'NCD',             null, 70,  1],
        [8,  'LR',              null, 80,  1],
        [9,  'LAB',             null, 90,  1],
        [10, 'X-Ray',           null, 100, 1],
        [11, 'รังสี',           null, 105, 1],
        [12, 'ห้องยา',          null, 110, 1],
        [13, 'ห้องบัตร',        null, 120, 1],
        [14, 'ทันตกรรม',        null, 130, 1],
        [15, 'บริหาร',          null, 140, 1],
        [16, 'PCU',             null, 150, 1],
        [17, 'สุขาภิบาล',       null, 160, 1],
        [18, 'ส่งเสริม',        null, 170, 1],
        [19, 'แพทย์แผนไทย',    null, 180, 1],
        [20, 'กายภาพ',          null, 190, 1],
        [21, 'โรงช่าง/พัสดุ',  null, 200, 1],
        [22, 'โภชนาการ',        null, 210, 1],
        [23, 'ซักฟอก/ซัพพลาย', null, 220, 1],
        [24, 'จุดบริการอื่นๆ',  null, 999, 1],
    ];
}

function _upgradeWarehousesSeed(): array
{
    return [
        [1,  'WH-GEN',       'คลังพัสดุกลาง',                     'main', 'general',        null, 21, 'พก',  0, 0, 0, 0, 30,  90,  180, 'fa-solid fa-boxes-stacked',               'brand', 10,  1],
        [2,  'WH-DRUG',      'คลังยาเวชภัณฑ์',                    'main', 'pharmacy',       null, 12, 'ยา',  1, 1, 0, 1, 90,  180, 365, 'fa-solid fa-pills',                       'ok',    20,  1],
        [3,  'WH-LAB',       'คลัง Lab และวิทยาศาสตร์การแพทย์',    'main', 'lab',            null, 9,  'LAB', 1, 1, 1, 1, 30,  90,  180, 'fa-solid fa-flask-vial',                  'info',  30,  1],
        [4,  'WH-MED',       'คลังเวชภัณฑ์มิใช่ยาและจ่ายกลาง',     'main', 'medical_supply', null, 23, 'วพ',  0, 1, 0, 1, 30,  90,  180, 'fa-solid fa-kit-medical',                 'ok',    40,  1],
        [5,  'WH-DENT',      'คลังทันตกรรม',                      'main', 'dental',         null, 14, 'ทต',  0, 1, 0, 1, 30,  90,  180, 'fa-solid fa-tooth',                       'info',  50,  1],
        [6,  'WH-IT',        'คลังคอมพิวเตอร์',                    'main', 'computer',       null, 1,  'IT',  0, 0, 0, 0, 30,  90,  180, 'fa-solid fa-computer',                    'brand', 60,  1],
        [7,  'WH-MAINT',     'คลังช่างและซ่อมบำรุง',               'main', 'maintenance',    null, 21, 'ชบ',  0, 0, 0, 0, 30,  90,  180, 'fa-solid fa-screwdriver-wrench',          'warn',  70,  1],
        [8,  'SUB-OPD-DRUG', 'คลังย่อยห้องจ่ายยา OPD/ER',          'sub',  'pharmacy',       2,    12, 'OPD', 1, 1, 0, 1, 30,  90,  180, 'fa-solid fa-prescription-bottle-medical', 'ok',    110, 1],
        [9,  'SUB-IPD',      'คลังย่อยหอผู้ป่วยใน',                 'sub',  'medical_supply', 4,    5,  'IPD', 0, 1, 0, 1, 30,  90,  180, 'fa-solid fa-bed-pulse',                   'info',  120, 1],
        [10, 'SUB-PCU',      'คลังย่อย รพ.สต. เครือข่าย CUP',       'pcu',  'pharmacy',       2,    16, 'PCU', 1, 1, 0, 1, 60,  120, 180, 'fa-solid fa-house-medical',               'ok',    130, 1],
    ];
}

function _upgradeRequiredPermissions(): array
{
    return [
        ['report.audit.manage',          'report',    'บันทึกผลชุดตรวจ สตง. และ ว.804',  725],
        ['inventory.material.view',      'inventory', 'ดูทะเบียนวัสดุและยอดคงเหลือ',     300],
        ['inventory.requisition.create', 'inventory', 'สร้างใบเบิกวัสดุ',                330],
        ['contract.contract.view',       'contract',  'ดูทะเบียนสัญญาและงวดงาน',         495],
    ];
}

function _upgradeRequiredRolePermissions(): array
{
    return [
        ['admin',          'report.audit.manage'],
        ['supply_head',    'report.audit.manage'],
        ['supply_officer', 'report.audit.manage'],
        ['technician',     'inventory.material.view'],
        ['technician',     'inventory.requisition.create'],
        ['admin',          'contract.contract.view'],
        ['supply_head',    'contract.contract.view'],
        ['supply_officer', 'contract.contract.view'],
        ['inspector',      'contract.contract.view'],
        ['approver',       'contract.contract.view'],
    ];
}

function _upgradeRequiredPagePermissions(): array
{
    return [
        'auth_provider.php'                    => [null, 1, 'เข้าสู่ระบบด้วย Provider ID (ก่อนล็อกอิน)'],
        'auth_provider_callback.php'           => [null, 1, 'Callback สำหรับ Provider ID OAuth'],
        'auth_thaid.php'                       => [null, 1, 'เข้าสู่ระบบด้วย ThaiD (ก่อนล็อกอิน)'],
        'auth_thaid_callback.php'              => [null, 1, 'Callback สำหรับ ThaiD OAuth'],
        'roles.php'                            => ['system.user.manage', 0, 'จัดการบทบาทและสิทธิ์ (RBAC Matrix)'],
        'repair_settings.php'                  => ['repair.repair.manage', 0, 'ตั้งค่าเอกสารราชการของระบบแจ้งซ่อม'],
        'repair_locations.php'                 => ['repair.repair.manage', 0, 'จุดติดตั้งและอาคารสถานที่ QR'],
        'api/test_telegram.php'                => ['system.settings.manage', 0, 'ทดสอบส่งข้อความแจ้งเตือน Telegram'],
        'api/test_moph_notify.php'             => ['system.settings.manage', 0, 'ทดสอบการเชื่อมต่อ MOPH Notify'],
        'pm/inventory/requisition_view.php'    => ['inventory.requisition.create|inventory.requisition.approve|inventory.requisition.issue|inventory.receipt.create|inventory.material.view', 0, 'ดูรายละเอียดใบเบิก'],
        'pm/inventory/warehouses.php'          => ['inventory.material.manage', 0, 'ตั้งค่าคลังและสิทธิ์ประจำคลัง'],
        'pm/inventory/warehouse.php'           => ['inventory.material.view', 0, 'พื้นที่ทำงานคลังวัสดุรายคลัง'],
        'pm/inventory/transfer.php'            => ['inventory.requisition.issue|inventory.requisition.create', 0, 'โอนวัสดุระหว่างคลัง'],
        'pm/inventory/disposal.php'            => ['inventory.material.view|inventory.material.manage', 0, 'ตัดจำหน่ายวัสดุเสื่อมสภาพและยืม-คืนเวชภัณฑ์'],
        'pm/asset/depreciation.php'            => ['asset.asset.view|asset.depreciation.run', 0, 'ดูค่าเสื่อมราคาครุภัณฑ์ + คำนวณค่าเสื่อม'],
        'pm/asset/disposal.php'                => ['asset.asset.manage|asset.disposal.approve', 0, 'ยื่นขอจำหน่ายพัสดุ + ดู/อนุมัติคำขอ'],
        'pm/asset/transfer.php'                => ['asset.asset.view|asset.asset.manage', 0, 'โอนย้ายครุภัณฑ์ข้ามหน่วยงาน'],
        'pm/asset/loan.php'                    => ['asset.asset.view|asset.asset.manage', 0, 'ยืม-คืนครุภัณฑ์และอุปกรณ์ Home-Ward'],
        'pm/asset/service_contract.php'        => ['asset.asset.view|asset.asset.manage', 0, 'คุมประกันครุภัณฑ์และสัญญา MA'],
        'pm/asset/vehicle_ems.php'             => ['asset.asset.view|asset.asset.manage|repair.repair.create', 0, 'รถพยาบาลฉุกเฉิน EMS และสมุดคุมเชื้อเพลิง'],
        'pm/procurement/plan.php'              => ['procurement.plan.view|procurement.plan.approve', 0, 'แผนจัดซื้อจัดจ้างประจำปี'],
        'pm/procurement/request.php'           => ['procurement.request.create|procurement.request.approve', 0, 'รายงานขอซื้อขอจ้าง'],
        'pm/contract/contract.php'             => ['contract.contract.view|contract.contract.manage', 0, 'สัญญาและงวดงาน'],
        'pm/contract/inspection.php'           => ['core.index.view', 0, 'ตรวจรับพัสดุ (เปิดให้กรรมการที่แต่งตั้งลงนามได้)'],
        'pm/report/audit.php'                  => ['report.audit.view|report.audit.manage', 0, 'ชุดตรวจ สตง./ว.804'],
    ];
}

function _upgradeRequiredNavItems(): array
{
    return [
        ['id' => 18, 'parent_id' => 10, 'module' => 'inventory',   'label_th' => 'อนุมัติใบเบิก',      'icon' => 'fa-solid fa-stamp',          'url' => 'pm/inventory/requisition_approve.php', 'permission_code' => 'inventory.requisition.approve', 'sort_order' => 32, 'is_active' => 1],
        ['id' => 19, 'parent_id' => 10, 'module' => 'inventory',   'label_th' => 'จ่ายของตามใบเบิก',   'icon' => 'fa-solid fa-box-open',       'url' => 'pm/inventory/requisition_issue.php',   'permission_code' => 'inventory.requisition.issue',   'sort_order' => 33, 'is_active' => 1],
        ['id' => 68, 'parent_id' => 10, 'module' => 'inventory',   'label_th' => 'โอนวัสดุระหว่างคลัง', 'icon' => 'fa-solid fa-right-left',     'url' => 'pm/inventory/transfer.php',            'permission_code' => 'inventory.requisition.issue|inventory.requisition.create', 'sort_order' => 22, 'is_active' => 1],
        ['id' => 69, 'parent_id' => 10, 'module' => 'inventory',   'label_th' => 'ตั้งค่าคลังวัสดุ',    'icon' => 'fa-solid fa-warehouse',      'url' => 'pm/inventory/warehouses.php',          'permission_code' => 'inventory.material.manage',     'sort_order' => 45, 'is_active' => 1],
        ['id' => 74, 'parent_id' => 10, 'module' => 'inventory',   'label_th' => 'ตัดจำหน่ายวัสดุเสื่อมสภาพ', 'icon' => 'fa-solid fa-trash-can-arrow-up', 'url' => 'pm/inventory/disposal.php', 'permission_code' => 'inventory.material.view|inventory.material.manage', 'sort_order' => 42, 'is_active' => 1],
        ['id' => 21, 'parent_id' => 20, 'module' => 'asset',       'label_th' => 'ค่าเสื่อมราคา',      'icon' => 'fa-solid fa-chart-line',     'url' => 'pm/asset/depreciation.php',            'permission_code' => 'asset.asset.view|asset.depreciation.run', 'sort_order' => 10, 'is_active' => 1],
        ['id' => 23, 'parent_id' => 20, 'module' => 'asset',       'label_th' => 'จำหน่ายพัสดุ',      'icon' => 'fa-solid fa-box-archive',    'url' => 'pm/asset/disposal.php',                'permission_code' => 'asset.asset.manage|asset.disposal.approve', 'sort_order' => 30, 'is_active' => 1],
        ['id' => 70, 'parent_id' => 20, 'module' => 'asset',       'label_th' => 'โอนย้ายครุภัณฑ์',     'icon' => 'fa-solid fa-people-carry-box', 'url' => 'pm/asset/transfer.php',              'permission_code' => 'asset.asset.view|asset.asset.manage', 'sort_order' => 25, 'is_active' => 1],
        ['id' => 71, 'parent_id' => 20, 'module' => 'asset',       'label_th' => 'ยืม-คืนครุภัณฑ์และ Home-Ward', 'icon' => 'fa-solid fa-hand-holding-medical', 'url' => 'pm/asset/loan.php',   'permission_code' => 'asset.asset.view|asset.asset.manage', 'sort_order' => 28, 'is_active' => 1],
        ['id' => 72, 'parent_id' => 20, 'module' => 'asset',       'label_th' => 'ประกันและสัญญา MA',   'icon' => 'fa-solid fa-shield-halved',  'url' => 'pm/asset/service_contract.php',        'permission_code' => 'asset.asset.view|asset.asset.manage', 'sort_order' => 35, 'is_active' => 1],
        ['id' => 73, 'parent_id' => 20, 'module' => 'asset',       'label_th' => 'รถพยาบาล EMS และเชื้อเพลิง', 'icon' => 'fa-solid fa-truck-medical', 'url' => 'pm/asset/vehicle_ems.php',    'permission_code' => 'asset.asset.view|asset.asset.manage|repair.repair.create', 'sort_order' => 40, 'is_active' => 1],
        ['id' => 31, 'parent_id' => 30, 'module' => 'procurement', 'label_th' => 'แผนจัดซื้อ',        'icon' => 'fa-solid fa-list-check',     'url' => 'pm/procurement/plan.php',              'permission_code' => 'procurement.plan.view|procurement.plan.approve', 'sort_order' => 10, 'is_active' => 1],
        ['id' => 32, 'parent_id' => 30, 'module' => 'procurement', 'label_th' => 'ขอซื้อขอจ้าง',      'icon' => 'fa-solid fa-file-circle-plus','url' => 'pm/procurement/request.php',          'permission_code' => 'procurement.request.create|procurement.request.approve', 'sort_order' => 20, 'is_active' => 1],
        ['id' => 41, 'parent_id' => 40, 'module' => 'contract',    'label_th' => 'สัญญา',            'icon' => 'fa-solid fa-file-signature', 'url' => 'pm/contract/contract.php',             'permission_code' => 'contract.contract.view|contract.contract.manage', 'sort_order' => 10, 'is_active' => 1],
        ['id' => 42, 'parent_id' => 40, 'module' => 'contract',    'label_th' => 'หลักประกัน',        'icon' => 'fa-solid fa-shield-halved',  'url' => 'pm/contract/guarantee.php',            'permission_code' => 'contract.guarantee.manage',    'sort_order' => 20, 'is_active' => 1],
        ['id' => 43, 'parent_id' => 40, 'module' => 'contract',    'label_th' => 'ตรวจรับ',          'icon' => 'fa-solid fa-square-check',   'url' => 'pm/contract/inspection.php',           'permission_code' => 'contract.inspection.perform',  'sort_order' => 30, 'is_active' => 1],
        ['id' => 44, 'parent_id' => 40, 'module' => 'contract',    'label_th' => 'ตั้งเบิก',          'icon' => 'fa-solid fa-money-check-dollar', 'url' => 'pm/contract/disbursement.php',   'permission_code' => 'contract.disbursement.submit', 'sort_order' => 40, 'is_active' => 1],
        ['id' => 53, 'parent_id' => 50, 'module' => 'report',      'label_th' => 'ชุดตรวจ สตง.',      'icon' => 'fa-solid fa-magnifying-glass-chart', 'url' => 'pm/report/audit.php',        'permission_code' => 'report.audit.view|report.audit.manage', 'sort_order' => 30, 'is_active' => 1],
    ];
}
