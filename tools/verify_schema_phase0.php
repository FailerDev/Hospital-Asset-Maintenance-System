<?php
// tools/verify_schema_phase0.php — ตรวจว่า schema ของเฟส 0 ครบถ้วน
// แผน A02 จะเพิ่มส่วนตรวจตาราง RBAC ลงไฟล์นี้
// Run: /c/xampp/php/php.exe tools/verify_schema_phase0.php
require_once __DIR__ . '/../src/db_config.php';

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) exit(1);
}

function indexExists(PDO $pdo, string $table, string $index): bool {
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?"
    );
    $stmt->execute([$table, $index]);
    return (int)$stmt->fetchColumn() > 0;
}

function indexColumns(PDO $pdo, string $table, string $index): string {
    $stmt = $pdo->prepare(
        "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?"
    );
    $stmt->execute([$table, $index]);
    return (string)($stmt->fetchColumn() ?: '');
}

function tableExists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
    );
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

// ---------- charset ----------
$wrongCharset = (int)$pdo->query(
    "SELECT COUNT(*) FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
       AND TABLE_COLLATION <> 'utf8mb4_unicode_ci'"
)->fetchColumn();
check('ทุกตารางเป็น utf8mb4_unicode_ci', $wrongCharset === 0);

// ---------- index ----------
foreach ([
    ['assets',     'ix_asset_live',         'deleted_at,category,name'],
    ['assets',     'ix_asset_status',       'deleted_at,status'],
    ['assets',     'ix_asset_dept',         'deleted_at,department_id'],
    ['repairs',    'ix_repair_status_date', 'status,created_at'],
    ['repairs',    'ix_repair_created',     'created_at'],
    ['audit_logs', 'ix_audit_user_date',    'user_id,created_at'],
] as [$t, $i, $expected]) {
    $actual = indexColumns($pdo, $t, $i);
    check(
        "index {$t}.{$i} มีคอลัมน์ตรงตามที่กำหนด (คาดหวัง: {$expected}, จริง: {$actual})",
        $actual === $expected
    );
}

check('index audit_logs.idx_user_id ถูกลบแล้ว', !indexExists($pdo, 'audit_logs', 'idx_user_id'));

// ---------- ตาราง RBAC ----------
foreach (['permissions', 'roles', 'role_permissions', 'user_roles', 'page_permissions'] as $t) {
    check("ตาราง {$t} มีอยู่", tableExists($pdo, $t));
}

$permCount = (int)$pdo->query("SELECT COUNT(*) FROM permissions")->fetchColumn();
check('permissions มีข้อมูลครบ 37 รายการ', $permCount === 37);

$roleCount = (int)$pdo->query("SELECT COUNT(*) FROM roles")->fetchColumn();
check('roles มีข้อมูลครบ 9 บทบาท', $roleCount === 9);

$adminPerms = (int)$pdo->query(
    "SELECT COUNT(*) FROM role_permissions rp
     JOIN roles r ON r.id = rp.role_id WHERE r.code = 'admin'"
)->fetchColumn();
check('ผู้ดูแลระบบได้ทุก permission', $adminPerms === $permCount);

$officerApprove = (int)$pdo->query(
    "SELECT COUNT(*) FROM role_permissions rp
     JOIN roles r       ON r.id = rp.role_id
     JOIN permissions p ON p.id = rp.permission_id
     WHERE r.code = 'supply_officer' AND p.code LIKE '%.approve'"
)->fetchColumn();
check('เจ้าหน้าที่พัสดุไม่มีสิทธิ์อนุมัติใด ๆ', $officerApprove === 0);

$orphanUsers = (int)$pdo->query(
    "SELECT COUNT(*) FROM users u
     LEFT JOIN user_roles ur ON ur.user_id = u.id
     WHERE ur.user_id IS NULL"
)->fetchColumn();
check('ผู้ใช้ทุกคนมีบทบาทอย่างน้อยหนึ่ง', $orphanUsers === 0);

$validPermCodes = array_flip($pdo->query("SELECT code FROM permissions")->fetchAll(PDO::FETCH_COLUMN));
$badPagePerm = 0;
foreach ($pdo->query("SELECT page, permission_code FROM page_permissions WHERE is_public = 0")->fetchAll(PDO::FETCH_ASSOC) as $ppRow) {
    $rawCode = trim((string)($ppRow['permission_code'] ?? ''));
    if ($rawCode === '') {
        $badPagePerm++;
        continue;
    }
    foreach (explode('|', $rawCode) as $part) {
        $part = trim($part);
        if ($part === '' || !isset($validPermCodes[$part])) {
            $badPagePerm++;
            break;
        }
    }
}
check('ทุกหน้าที่ไม่สาธารณะชี้ไปยัง permission ที่มีอยู่จริง', $badPagePerm === 0);

// ---------- ตารางปีงบประมาณและเลขที่เอกสาร ----------
foreach (['fiscal_years', 'doc_types', 'doc_counters'] as $t) {
    check("ตาราง {$t} มีอยู่", tableExists($pdo, $t));
}

$fyCount = (int)$pdo->query("SELECT COUNT(*) FROM fiscal_years")->fetchColumn();
check('fiscal_years มีข้อมูลอย่างน้อย 3 ปี', $fyCount >= 3);

$currentCount = (int)$pdo->query("SELECT COUNT(*) FROM fiscal_years WHERE is_current = 1")->fetchColumn();
check('มีปีงบที่เป็นปีปัจจุบันเพียงปีเดียว', $currentCount === 1);

$badRange = (int)$pdo->query(
    "SELECT COUNT(*) FROM fiscal_years
     WHERE date_start <> CONCAT(year_be - 544, '-10-01')
        OR date_end   <> CONCAT(year_be - 543, '-09-30')"
)->fetchColumn();
check('ช่วงวันของทุกปีงบตรงกับสูตร 1 ต.ค. ถึง 30 ก.ย.', $badRange === 0);

$corePhase0DocCodes = [
    'plan', 'proc', 'tor', 'cmd', 'cont', 'bond', 'recv', 'bill',
    'req', 'rcv', 'ret', 'annu', 'disp', 'mcnt',
];
$existingDocCodes = $pdo->query("SELECT code FROM doc_types")->fetchAll(PDO::FETCH_COLUMN);
$missingCoreDocCodes = array_diff($corePhase0DocCodes, $existingDocCodes);
$docTypeCount = count($existingDocCodes);
check(
    'doc_types มีชนิดเอกสารแกนหลักครบทั้ง 14 ชนิด และจำนวนรวมอย่างน้อย 14 ชนิด (ปัจจุบัน ' . $docTypeCount . ' ชนิด)',
    count($missingCoreDocCodes) === 0 && $docTypeCount >= 14
);

$noPrefix = (int)$pdo->query("SELECT COUNT(*) FROM doc_types WHERE prefix = '' OR format_pattern = ''")->fetchColumn();
check('ทุกชนิดเอกสารมีคำนำหน้าและรูปแบบเลข', $noPrefix === 0);

$orphanCounter = (int)$pdo->query(
    "SELECT COUNT(*) FROM doc_counters dc
     WHERE NOT EXISTS (SELECT 1 FROM doc_types dt WHERE dt.code = dc.doc_type_code)"
)->fetchColumn();
check('ทุกตัวนับชี้ไปยังชนิดเอกสารที่มีอยู่จริง', $orphanCounter === 0);

// ---------- ตารางไฟล์แนบและการอนุมัติ ----------
foreach (['attachments', 'approvals'] as $t) {
    check("ตาราง {$t} มีอยู่", tableExists($pdo, $t));
}

check('attachments มี index สำหรับค้นตาม entity',
    indexColumns($pdo, 'attachments', 'ix_att_entity') === 'entity_type,entity_id,deleted_at');
check('attachments บังคับให้ stored_name ไม่ซ้ำ',
    indexColumns($pdo, 'attachments', 'uniq_stored_name') === 'stored_name');
check('approvals มี index สำหรับค้นร่องรอยตาม entity',
    indexColumns($pdo, 'approvals', 'ix_apv_entity') === 'entity_type,entity_id,step_no');

$orphanFile = (int)$pdo->query(
    "SELECT COUNT(*) FROM attachments WHERE stored_name = '' OR sha256 = ''"
)->fetchColumn();
check('ทุกไฟล์แนบมีชื่อไฟล์ที่เก็บจริงและ hash', $orphanFile === 0);

$badDecision = (int)$pdo->query(
    "SELECT COUNT(*) FROM approvals WHERE step_no < 1"
)->fetchColumn();
check('ทุกการอนุมัติมีลำดับขั้นตั้งแต่ 1 ขึ้นไป', $badDecision === 0);

// ---------- ตารางข้อมูลหลัก (A06) ----------
foreach (['material_categories', 'units', 'funding_sources', 'asset_categories', 'org_signatories'] as $t) {
    check("ตาราง {$t} มีอยู่", tableExists($pdo, $t));
}

foreach ([
    'material_categories' => 10,
    'units'               => 15,
    'funding_sources'     => 6,
] as $t => $min) {
    $n = (int)$pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    check("{$t} มีข้อมูลอย่างน้อย {$min} รายการ", $n >= $min);
}

$assetCatCount = (int)$pdo->query("SELECT COUNT(*) FROM asset_categories")->fetchColumn();
check('asset_categories มีครบ 12 หมวดตาม enum เดิม', $assetCatCount === 12);

$signatoryCount = (int)$pdo->query("SELECT COUNT(*) FROM org_signatories")->fetchColumn();
check('org_signatories มีครบ 4 ตำแหน่ง', $signatoryCount === 4);

$badLife = (int)$pdo->query(
    "SELECT COUNT(*) FROM asset_categories WHERE default_life_years > 100 OR default_salvage_rate > 100"
)->fetchColumn();
check('อายุใช้งานและมูลค่าซากอยู่ในช่วงที่สมเหตุสมผล', $badLife === 0);

// ---------- รหัสหมวดครุภัณฑ์ต้องตรงกับ enum เดิมของ assets.category ทุกค่า ----------
// นี่คือข้อที่จะทำให้เฟส 2 แปลง enum เป็น FK ได้หรือไม่ได้
$enumRow = $pdo->query("SHOW COLUMNS FROM assets LIKE 'category'")->fetch(PDO::FETCH_ASSOC);
preg_match_all("/'([^']+)'/", $enumRow['Type'], $m);
$enumValues = $m[1];
$catCodes = $pdo->query("SELECT code FROM asset_categories")->fetchAll(PDO::FETCH_COLUMN);
sort($enumValues);
sort($catCodes);
check('รหัสใน asset_categories ตรงกับค่า enum ของ assets.category ทุกค่า', $enumValues === $catCodes);

// ---------- ตารางเมนู (A07) ----------
check('ตาราง nav_items มีอยู่', tableExists($pdo, 'nav_items'));

$navCount = (int)$pdo->query("SELECT COUNT(*) FROM nav_items")->fetchColumn();
check('nav_items มีข้อมูลเมนู', $navCount > 0);

$badPerm = 0;
foreach ($pdo->query("SELECT id, permission_code FROM nav_items WHERE permission_code IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $niRow) {
    $rawCode = trim((string)$niRow['permission_code']);
    if ($rawCode === '') {
        $badPerm++;
        continue;
    }
    foreach (explode('|', $rawCode) as $part) {
        $part = trim($part);
        if ($part === '' || !isset($validPermCodes[$part])) {
            $badPerm++;
            break;
        }
    }
}
check('ทุกรายการเมนูชี้ไปยังสิทธิ์ที่มีอยู่จริง', $badPerm === 0);

$orphanNav = (int)$pdo->query(
    "SELECT COUNT(*) FROM nav_items ni
     WHERE ni.parent_id IS NOT NULL
       AND NOT EXISTS (SELECT 1 FROM nav_items p WHERE p.id = ni.parent_id)"
)->fetchColumn();
check('ไม่มีรายการเมนูที่ชี้ไปยังกลุ่มที่ไม่มีอยู่', $orphanNav === 0);

$badPagePath = (int)$pdo->query(
    "SELECT COUNT(*) FROM page_permissions WHERE `page` LIKE '/%' OR `page` LIKE '%..%'"
)->fetchColumn();
check('ค่า page ทุกแถวเป็น path สัมพัทธ์ที่ปลอดภัย', $badPagePath === 0);

// ---------- ตารางตัววัดการเติบโตของระบบ (A08) ----------
check('ตาราง system_metrics มีอยู่', tableExists($pdo, 'system_metrics'));
check('system_metrics บังคับหนึ่งค่าต่อหนึ่งวันต่อหนึ่งตัววัด',
    indexColumns($pdo, 'system_metrics', 'uniq_metric_day') === 'captured_on,metric_key');

// ---------- ตารางคลังวัสดุ (B01) ----------
foreach (['materials', 'material_lots', 'stock_ledger'] as $t) {
    check("ตาราง {$t} มีอยู่", tableExists($pdo, $t));
}

// ix_lot_fefo เดินผ่าน expiry_sort (generated column ที่ COALESCE expiry_date เป็น
// 9999-12-31) ไม่ใช่ expiry_date ตรง ๆ — เปลี่ยนไปตอนแก้ปัญหา filesort ของ FEFO
// (ดูคอมเมนต์เหนือ CREATE TABLE material_lots ใน DB/install.sql)
check('material_lots มี index สำหรับ FEFO ที่เรียงถูกลำดับ',
    indexColumns($pdo, 'material_lots', 'ix_lot_fefo') === 'material_id,is_available,expiry_sort,received_date,id');
check('stock_ledger มี index สำหรับบัญชีวัสดุรายตัว',
    indexColumns($pdo, 'stock_ledger', 'ix_led_mat_date') === 'material_id,txn_date,id');
check('stock_ledger มี PK ที่เผื่อการ partition ตามปีงบ',
    indexColumns($pdo, 'stock_ledger', 'PRIMARY') === 'id,fiscal_year_id');

$zeroChange = (int)$pdo->query("SELECT COUNT(*) FROM stock_ledger WHERE qty_change = 0")->fetchColumn();
check('ไม่มีรายการในบัญชีที่ไม่เปลี่ยนแปลงยอด', $zeroChange === 0);

$noRef = (int)$pdo->query("SELECT COUNT(*) FROM stock_ledger WHERE ref_type = '' OR ref_id = 0")->fetchColumn();
check('ทุกรายการในบัญชีอ้างถึงเอกสารต้นทางได้', $noRef === 0);

// ---------- ตารางรับเข้าคลัง ----------
foreach (['stock_receipts', 'stock_receipt_items'] as $t) {
    check("ตาราง {$t} มีอยู่", tableExists($pdo, $t));
}

$orphanLot = (int)$pdo->query(
    "SELECT COUNT(*) FROM stock_receipt_items ri
     WHERE ri.lot_id IS NOT NULL
       AND NOT EXISTS (SELECT 1 FROM material_lots ml WHERE ml.id = ri.lot_id)"
)->fetchColumn();
check('ทุกรายการรับเข้าที่มี lot_id ชี้ไปยังล็อตที่มีอยู่จริง', $orphanLot === 0);

$noDocNo = (int)$pdo->query("SELECT COUNT(*) FROM stock_receipts WHERE doc_no = ''")->fetchColumn();
check('ทุกใบรับเข้ามีเลขที่เอกสาร', $noDocNo === 0);

$ledgerWithoutReceipt = (int)$pdo->query(
    "SELECT COUNT(*) FROM stock_ledger sl
     WHERE sl.ref_type = 'stock_receipt'
       AND NOT EXISTS (SELECT 1 FROM stock_receipts sr WHERE sr.id = sl.ref_id)"
)->fetchColumn();
check('ทุกรายการ ledger ที่อ้างใบรับเข้า ชี้ไปยังใบที่มีอยู่จริง', $ledgerWithoutReceipt === 0);

// ---------- ตารางใบเบิกวัสดุ ----------
foreach (['requisitions', 'requisition_items', 'requisition_issues'] as $t) {
    check("ตาราง {$t} มีอยู่", tableExists($pdo, $t));
}

$badStatus = (int)$pdo->query(
    "SELECT COUNT(*) FROM requisitions WHERE status = 'issued'
       AND id NOT IN (SELECT DISTINCT requisition_id FROM requisition_items ri
                       JOIN requisition_issues rqi ON rqi.requisition_item_id = ri.id)"
)->fetchColumn();
check('ใบเบิกที่สถานะ issued ต้องมีรายการจ่ายจริงอย่างน้อยหนึ่งแถว', $badStatus === 0);

$overIssued = (int)$pdo->query(
    "SELECT COUNT(*) FROM requisition_items WHERE qty_issued > qty_approved AND qty_approved IS NOT NULL"
)->fetchColumn();
check('ไม่มีรายการที่จ่ายเกินจำนวนที่อนุมัติ', $overIssued === 0);

$noDocNo = (int)$pdo->query("SELECT COUNT(*) FROM requisitions WHERE doc_no = ''")->fetchColumn();
check('ทุกใบเบิกมีเลขที่เอกสาร', $noDocNo === 0);

// ---------- ตารางคืนวัสดุและตรวจนับ ----------
foreach (['stock_returns', 'stock_return_items', 'stock_counts', 'stock_count_items'] as $t) {
    check("ตาราง {$t} มีอยู่", tableExists($pdo, $t));
}

$overReturned = (int)$pdo->query(
    "SELECT COUNT(*) FROM (
       SELECT sri.requisition_issue_id, SUM(sri.qty) AS returned, ri.qty AS issued
       FROM stock_return_items sri
       JOIN requisition_issues ri ON ri.id = sri.requisition_issue_id
       GROUP BY sri.requisition_issue_id, ri.qty
       HAVING returned > issued
     ) x"
)->fetchColumn();
check('ไม่มีรายการคืนวัสดุที่คืนเกินกว่าที่เบิกไปจริง', $overReturned === 0);

$finalizedWithoutDocNo = (int)$pdo->query(
    "SELECT COUNT(*) FROM stock_counts WHERE status = 'finalized' AND (doc_no IS NULL OR doc_no = '')"
)->fetchColumn();
check('รอบตรวจนับที่ปิดแล้วต้องมีเลขที่เอกสาร', $finalizedWithoutDocNo === 0);

$incompleteFinalized = (int)$pdo->query(
    "SELECT COUNT(*) FROM stock_counts sc
     WHERE sc.status = 'finalized'
       AND EXISTS (SELECT 1 FROM stock_count_items sci WHERE sci.count_id = sc.id AND sci.qty_actual IS NULL)"
)->fetchColumn();
check('ไม่มีรอบตรวจนับที่ปิดแล้วแต่ยังมีล็อตที่ไม่มีผลนับ', $incompleteFinalized === 0);

// ---------- ตารางสรุปยอดวัสดุรายเดือน (B05) ----------
$col = $pdo->query("SHOW COLUMNS FROM stock_monthly_summary")->fetchAll(PDO::FETCH_COLUMN);
check('stock_monthly_summary: มีคอลัมน์ครบ', count(array_diff(
    ['period_ym','material_id','fiscal_year_id','opening_qty','received_qty',
     'issued_qty','adjusted_qty','closing_qty','closed_at','closed_by'],
    $col
)) === 0);

$pk = $pdo->query(
    "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_monthly_summary' AND CONSTRAINT_NAME = 'PRIMARY'
     ORDER BY ORDINAL_POSITION"
)->fetchAll(PDO::FETCH_COLUMN);
check('stock_monthly_summary: PK คือ (warehouse_id, period_ym, material_id)', $pk === ['warehouse_id', 'period_ym', 'material_id']);

$fk = $pdo->query(
    "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_monthly_summary' AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
)->fetchAll(PDO::FETCH_COLUMN);
check('stock_monthly_summary: มี FK ไปยัง materials, fiscal_years, users ครบ',
    count(array_diff(['fk_sms_material', 'fk_sms_fy', 'fk_sms_user'], $fk)) === 0);

$engine = $pdo->query(
    "SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_monthly_summary'"
)->fetch(PDO::FETCH_ASSOC);
check('stock_monthly_summary: InnoDB + utf8mb4_unicode_ci', $engine['ENGINE'] === 'InnoDB' && $engine['TABLE_COLLATION'] === 'utf8mb4_unicode_ci');

// ---------- ชั้นแจ้งเตือน (B06) ----------
$col = $pdo->query("SHOW COLUMNS FROM notification_rules")->fetchAll(PDO::FETCH_COLUMN);
check('notification_rules: มีคอลัมน์ครบ', count(array_diff(
    ['id','event_code','channel','recipient_type','recipient_ref','template','mode','throttle_minutes','is_active','created_at'],
    $col
)) === 0);

$col2 = $pdo->query("SHOW COLUMNS FROM notifications")->fetchAll(PDO::FETCH_COLUMN);
check('notifications: มีคอลัมน์ครบ', count(array_diff(
    ['id','event_code','channel','ref_type','ref_id','payload','status','attempts','sent_at','error','created_at'],
    $col2
)) === 0);

$dupEvent = (int)$pdo->query(
    "SELECT COUNT(*) FROM (SELECT event_code FROM notification_rules GROUP BY event_code HAVING COUNT(*) > 1) t"
)->fetchColumn();
check('notification_rules: ไม่มี event_code ซ้ำกัน', $dupEvent === 0);

$activeCount = (int)$pdo->query("SELECT COUNT(*) FROM notification_rules WHERE is_active = 1")->fetchColumn();
check('notification_rules: มีกฎที่ active อย่างน้อย 5 ข้อ (seed เฟส 1)', $activeCount >= 5);

$engine = $pdo->query(
    "SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('notification_rules','notifications')"
)->fetchAll(PDO::FETCH_ASSOC);
$engineOk = true;
foreach ($engine as $row) {
    if ($row['ENGINE'] !== 'InnoDB' || $row['TABLE_COLLATION'] !== 'utf8mb4_unicode_ci') {
        $engineOk = false;
    }
}
check('notification_rules/notifications: InnoDB + utf8mb4_unicode_ci ทั้งคู่', $engineOk && count($engine) === 2);

// ---------- ขยายตาราง assets + ค่าเสื่อมราคา (C01 — เฟส 2) ----------
$col = $pdo->query("SHOW COLUMNS FROM assets")->fetchAll(PDO::FETCH_COLUMN);
check('assets: มีคอลัมน์ใหม่ของ C01 ครบ (ไม่ลบคอลัมน์เดิม)', count(array_diff(
    ['category', 'category_id', 'life_years', 'salvage_value', 'depreciation_method',
     'funding_source_id', 'acquisition_type', 'brand', 'model', 'serial_number',
     'warranty_expiry', 'fiscal_year_id', 'contract_id', 'inspection_item_id'],
    $col
)) === 0);

$nullCategoryId = (int)$pdo->query(
    "SELECT COUNT(*) FROM assets WHERE category_id IS NULL"
)->fetchColumn();
check('assets: ไม่มีแถวใดที่ category_id เป็น NULL (mapping code กับ category ครบ 1:1)', $nullCategoryId === 0);

$col2 = $pdo->query("SHOW COLUMNS FROM asset_depreciation")->fetchAll(PDO::FETCH_COLUMN);
check('asset_depreciation: มีคอลัมน์ครบ', count(array_diff(
    ['asset_id','fiscal_year_id','opening_book_value','depreciation_amount',
     'closing_book_value','calculated_at','calculated_by'],
    $col2
)) === 0);

$pk = $pdo->query(
    "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asset_depreciation' AND CONSTRAINT_NAME = 'PRIMARY'
     ORDER BY ORDINAL_POSITION"
)->fetchAll(PDO::FETCH_COLUMN);
check('asset_depreciation: PK คือ (asset_id, fiscal_year_id)', $pk === ['asset_id', 'fiscal_year_id']);

// ---------- ตรวจนับครุภัณฑ์ประจำปี (C02 — เฟส 2) ----------
$col = $pdo->query("SHOW COLUMNS FROM asset_counts")->fetchAll(PDO::FETCH_COLUMN);
check('asset_counts: มีคอลัมน์ครบ', count(array_diff(
    ['id','doc_no','fiscal_year_id','count_date','status','note','created_by','finalized_at','created_at'],
    $col
)) === 0);

$col2 = $pdo->query("SHOW COLUMNS FROM asset_count_items")->fetchAll(PDO::FETCH_COLUMN);
check('asset_count_items: มีคอลัมน์ครบ', count(array_diff(
    ['id','count_id','asset_id','expected_location','expected_department_id',
     'expected_responsible_person','found_status','actual_location','note'],
    $col2
)) === 0);

$dup = (int)$pdo->query(
    "SELECT COUNT(*) FROM (SELECT count_id, asset_id FROM asset_count_items GROUP BY count_id, asset_id HAVING COUNT(*) > 1) t"
)->fetchColumn();
check('asset_count_items: ไม่มีครุภัณฑ์ซ้ำกันในรอบเดียวกัน', $dup === 0);

$finalizedNoDocNo = (int)$pdo->query(
    "SELECT COUNT(*) FROM asset_counts WHERE status = 'finalized' AND (doc_no IS NULL OR doc_no = '')"
)->fetchColumn();
check('asset_counts: ทุกรอบที่ finalized ต้องมีเลขที่เอกสารแล้ว', $finalizedNoDocNo === 0);

$finalizedPending = (int)$pdo->query(
    "SELECT COUNT(*) FROM asset_count_items aci
     JOIN asset_counts ac ON ac.id = aci.count_id
     WHERE ac.status = 'finalized' AND aci.found_status = 'pending'"
)->fetchColumn();
check('asset_counts: ไม่มีรอบที่ปิดแล้วแต่ยังมีครุภัณฑ์ที่ found_status = pending', $finalizedPending === 0);

// ---------- จำหน่ายพัสดุ (C03 — เฟส 2) ----------
$col = $pdo->query("SHOW COLUMNS FROM asset_disposals")->fetchAll(PDO::FETCH_COLUMN);
check('asset_disposals: มีคอลัมน์ครบ', count(array_diff(
    ['id','doc_no','fiscal_year_id','disposal_date','disposal_type','reason','status','created_by','created_at'],
    $col
)) === 0);

$col2 = $pdo->query("SHOW COLUMNS FROM asset_disposal_items")->fetchAll(PDO::FETCH_COLUMN);
check('asset_disposal_items: มีคอลัมน์ครบ', count(array_diff(
    ['id','disposal_id','asset_id','book_value_at_disposal','note'],
    $col2
)) === 0);

$approvedNotDisposed = (int)$pdo->query(
    "SELECT COUNT(*) FROM asset_disposal_items adi
     JOIN asset_disposals ad ON ad.id = adi.disposal_id
     JOIN assets a ON a.id = adi.asset_id
     WHERE ad.status = 'approved' AND a.status != 'จำหน่าย'"
)->fetchColumn();
check('asset_disposals: ทุกครุภัณฑ์ในคำขอที่อนุมัติแล้วต้องมี assets.status = จำหน่าย', $approvedNotDisposed === 0);

$dupPending = (int)$pdo->query(
    "SELECT COUNT(*) FROM (
        SELECT adi.asset_id FROM asset_disposal_items adi
        JOIN asset_disposals ad ON ad.id = adi.disposal_id
        WHERE ad.status = 'pending'
        GROUP BY adi.asset_id HAVING COUNT(*) > 1
    ) t"
)->fetchColumn();
check('asset_disposals: ไม่มีครุภัณฑ์ชิ้นใดมีคำขอจำหน่ายที่ pending ซ้อนกันมากกว่า 1 คำขอ', $dupPending === 0);

// ---------- ทะเบียนผู้ขาย + ประเมินผู้ขาย (D01 — เฟส 3) ----------
$col = $pdo->query("SHOW COLUMNS FROM vendors")->fetchAll(PDO::FETCH_COLUMN);
check('vendors: มีคอลัมน์ครบ', count(array_diff(
    ['id','vendor_code','name','tax_id','vendor_type','address','phone','email',
     'contact_person','is_active','note','created_by','created_at','updated_at','deleted_at'],
    $col
)) === 0);

$col2 = $pdo->query("SHOW COLUMNS FROM vendor_evaluations")->fetchAll(PDO::FETCH_COLUMN);
check('vendor_evaluations: มีคอลัมน์ครบ', count(array_diff(
    ['id','vendor_id','fiscal_year_id','ref_type','ref_id','score','criteria_note',
     'evaluated_date','evaluated_by','created_at'],
    $col2
)) === 0);

$scoreOutOfRange = (int)$pdo->query(
    "SELECT COUNT(*) FROM vendor_evaluations WHERE score < 0 OR score > 100"
)->fetchColumn();
check('vendor_evaluations: คะแนนทุกแถวอยู่ในช่วง 0-100', $scoreOutOfRange === 0);

// ---------- คณะกรรมการจัดซื้อจัดจ้าง (D02 — เฟส 3) ----------
$col = $pdo->query("SHOW COLUMNS FROM committees")->fetchAll(PDO::FETCH_COLUMN);
check('committees: มีคอลัมน์ครบ', count(array_diff(
    ['id','doc_no','fiscal_year_id','committee_type','purpose','appointed_date','status','created_by','created_at'],
    $col
)) === 0);

$col2 = $pdo->query("SHOW COLUMNS FROM committee_members")->fetchAll(PDO::FETCH_COLUMN);
check('committee_members: มีคอลัมน์ครบ', count(array_diff(
    ['id','committee_id','user_id','role_in_committee'],
    $col2
)) === 0);

$noMembers = (int)$pdo->query(
    "SELECT COUNT(*) FROM committees c
     WHERE NOT EXISTS (SELECT 1 FROM committee_members cm WHERE cm.committee_id = c.id)"
)->fetchColumn();
check('committees: ทุกคณะกรรมการต้องมีสมาชิกอย่างน้อย 1 คน', $noMembers === 0);

// ---------- แผนจัดซื้อจัดจ้างประจำปี (D03 — เฟส 3) ----------
$col = $pdo->query("SHOW COLUMNS FROM procurement_plans")->fetchAll(PDO::FETCH_COLUMN);
check('procurement_plans: มีคอลัมน์ครบ', count(array_diff(
    ['id','doc_no','fiscal_year_id','item_name','budget_amount','funding_source_id',
     'procurement_method','planned_month','responsible_department_id','status','created_by','created_at'],
    $col
)) === 0);

$badMonth = (int)$pdo->query(
    "SELECT COUNT(*) FROM procurement_plans WHERE planned_month IS NOT NULL AND (planned_month < 1 OR planned_month > 12)"
)->fetchColumn();
check('procurement_plans: planned_month อยู่ในช่วง 1-12 เสมอ (หรือ NULL)', $badMonth === 0);

// ---------- รายงานขอซื้อขอจ้าง (D04 — เฟส 3) ----------
$col = $pdo->query("SHOW COLUMNS FROM procurement_requests")->fetchAll(PDO::FETCH_COLUMN);
check('procurement_requests: มีคอลัมน์ครบ', count(array_diff(
    ['id','doc_no','fiscal_year_id','procurement_plan_id','vendor_id','title',
     'procurement_method','total_amount','reason','status','created_by','created_at'],
    $col
)) === 0);

$col2 = $pdo->query("SHOW COLUMNS FROM procurement_request_items")->fetchAll(PDO::FETCH_COLUMN);
check('procurement_request_items: มีคอลัมน์ครบ', count(array_diff(
    ['id','request_id','item_name','quantity','unit','estimated_unit_price','estimated_total'],
    $col2
)) === 0);

$totalMismatch = (int)$pdo->query(
    "SELECT COUNT(*) FROM procurement_requests pr
     WHERE pr.total_amount != COALESCE(
        (SELECT SUM(estimated_total) FROM procurement_request_items pri WHERE pri.request_id = pr.id), 0
     )"
)->fetchColumn();
check('procurement_requests: total_amount ตรงกับผลรวมรายการย่อยเสมอ', $totalMismatch === 0);

// ---------- ขอบเขตของงาน TOR (D05 — เฟส 3, ปิดเฟส 3) ----------
$col = $pdo->query("SHOW COLUMNS FROM tor_documents")->fetchAll(PDO::FETCH_COLUMN);
check('tor_documents: มีคอลัมน์ครบ', count(array_diff(
    ['id','doc_no','procurement_request_id','fiscal_year_id','committee_id','title',
     'prepared_date','status','created_by','created_at','finalized_at'],
    $col
)) === 0);

$col2 = $pdo->query("SHOW COLUMNS FROM tor_specs")->fetchAll(PDO::FETCH_COLUMN);
check('tor_specs: มีคอลัมน์ครบ', count(array_diff(
    ['id','tor_document_id','spec_no','description','quantity','unit','note'],
    $col2
)) === 0);

$finalizedNoDocNo = (int)$pdo->query(
    "SELECT COUNT(*) FROM tor_documents WHERE status = 'finalized' AND (doc_no IS NULL OR doc_no = '')"
)->fetchColumn();
check('tor_documents: ทุกฉบับที่ finalized ต้องมีเลขที่เอกสารแล้ว', $finalizedNoDocNo === 0);

$finalizedNoSpec = (int)$pdo->query(
    "SELECT COUNT(*) FROM tor_documents td
     WHERE td.status = 'finalized'
       AND NOT EXISTS (SELECT 1 FROM tor_specs ts WHERE ts.tor_document_id = td.id)"
)->fetchColumn();
check('tor_documents: ไม่มีฉบับที่ finalized แล้วแต่ไม่มีสเปกสักข้อ', $finalizedNoSpec === 0);

// ---------- สัญญาและงวดงาน (E01 — เฟส 4) ----------
$col = $pdo->query("SHOW COLUMNS FROM contracts")->fetchAll(PDO::FETCH_COLUMN);
check('contracts: มีคอลัมน์ครบ', count(array_diff(
    ['id','doc_no','fiscal_year_id','vendor_id','procurement_request_id','contract_type',
     'title','amount','wht_rate','wht_amount','fine_rate','deadline_date','warranty_months',
     'status','created_by','created_at'],
    $col
)) === 0);

$col2 = $pdo->query("SHOW COLUMNS FROM contract_milestones")->fetchAll(PDO::FETCH_COLUMN);
check('contract_milestones: มีคอลัมน์ครบ', count(array_diff(
    ['id','contract_id','milestone_no','percent','amount','due_date','delivered_date',
     'fine_days','fine_amount','status'],
    $col2
)) === 0);

$percentMismatch = (int)$pdo->query(
    "SELECT COUNT(*) FROM (
        SELECT contract_id, SUM(percent) AS total_pct FROM contract_milestones GROUP BY contract_id
        HAVING ABS(total_pct - 100.00) > 0.01
    ) t"
)->fetchColumn();
check('contract_milestones: percent ของทุกสัญญารวมกันเป็น 100.00 เสมอ', $percentMismatch === 0);

// ---------- หลักประกันสัญญา (E02 — เฟส 4) ----------
$col = $pdo->query("SHOW COLUMNS FROM contract_guarantees")->fetchAll(PDO::FETCH_COLUMN);
check('contract_guarantees: มีคอลัมน์ครบ', count(array_diff(
    ['id','doc_no','contract_id','guarantee_kind','amount','issuer','reference_no',
     'received_date','expiry_date','return_date','forfeit_reason','status','created_by','created_at'],
    $col
)) === 0);

$returnedNoDate = (int)$pdo->query(
    "SELECT COUNT(*) FROM contract_guarantees WHERE status = 'returned' AND return_date IS NULL"
)->fetchColumn();
check('contract_guarantees: ทุกรายการที่ returned ต้องมี return_date แล้ว', $returnedNoDate === 0);

$forfeitedNoReason = (int)$pdo->query(
    "SELECT COUNT(*) FROM contract_guarantees WHERE status = 'forfeited' AND (forfeit_reason IS NULL OR forfeit_reason = '')"
)->fetchColumn();
check('contract_guarantees: ทุกรายการที่ forfeited ต้องมี forfeit_reason แล้ว', $forfeitedNoReason === 0);

// ---------- ตรวจรับพัสดุ (E03 — เฟส 4) ----------
$col = $pdo->query("SHOW COLUMNS FROM inspections")->fetchAll(PDO::FETCH_COLUMN);
check('inspections: มีคอลัมน์ครบ', count(array_diff(
    ['id','doc_no','fiscal_year_id','contract_id','committee_id','delivery_note_no','invoice_no',
     'inspection_date','result','status','created_by','created_at','finalized_at'],
    $col
)) === 0);

$col = $pdo->query("SHOW COLUMNS FROM inspection_items")->fetchAll(PDO::FETCH_COLUMN);
check('inspection_items: มีคอลัมน์ครบ', count(array_diff(
    ['id','inspection_id','item_no','target_type','material_id','asset_name','asset_category_id',
     'qty','unit_cost','note','target_id','registered_at'],
    $col
)) === 0);

$col = $pdo->query("SHOW COLUMNS FROM inspection_committee_signoffs")->fetchAll(PDO::FETCH_COLUMN);
check('inspection_committee_signoffs: มีคอลัมน์ครบ', count(array_diff(
    ['id','inspection_id','committee_member_id','decision','note','signed_at'],
    $col
)) === 0);

$finalizedNoDoc = (int)$pdo->query(
    "SELECT COUNT(*) FROM inspections WHERE status = 'finalized' AND (doc_no IS NULL OR finalized_at IS NULL OR result = 'pending')"
)->fetchColumn();
check('inspections: ทุกใบที่ finalized ต้องมี doc_no/finalized_at/result ที่ไม่ใช่ pending แล้ว', $finalizedNoDoc === 0);

$registeredNoTarget = (int)$pdo->query(
    "SELECT COUNT(*) FROM inspection_items WHERE registered_at IS NOT NULL AND target_id IS NULL"
)->fetchColumn();
check('inspection_items: ทุกรายการที่ registered_at แล้วต้องมี target_id แล้ว', $registeredNoTarget === 0);

$materialWithoutMatId = (int)$pdo->query(
    "SELECT COUNT(*) FROM inspection_items WHERE target_type = 'material' AND material_id IS NULL"
)->fetchColumn();
check('inspection_items: รายการ material ทุกแถวต้องมี material_id', $materialWithoutMatId === 0);

$assetWithoutName = (int)$pdo->query(
    "SELECT COUNT(*) FROM inspection_items WHERE target_type = 'asset' AND (asset_name IS NULL OR asset_category_id IS NULL)"
)->fetchColumn();
check('inspection_items: รายการ asset ทุกแถวต้องมี asset_name และ asset_category_id', $assetWithoutName === 0);

// ---------- ตั้งเบิก (E04 — เฟส 4, แผนสุดท้ายของเฟส) ----------
$col = $pdo->query("SHOW COLUMNS FROM disbursements")->fetchAll(PDO::FETCH_COLUMN);
check('disbursements: มีคอลัมน์ครบ', count(array_diff(
    ['id','doc_no','contract_id','contract_milestone_id','amount','wht_amount','fine_amount',
     'net_amount','disbursement_date','note','created_by','created_at'],
    $col
)) === 0);

$badNet = (int)$pdo->query(
    "SELECT COUNT(*) FROM disbursements WHERE net_amount <> (amount - wht_amount - fine_amount)"
)->fetchColumn();
check('disbursements: net_amount = amount - wht_amount - fine_amount เสมอ', $badNet === 0);

$negativeNet = (int)$pdo->query(
    "SELECT COUNT(*) FROM disbursements WHERE net_amount < 0"
)->fetchColumn();
check('disbursements: net_amount ต้องไม่ติดลบ', $negativeNet === 0);

// ---------- แม่แบบเอกสาร (F01 — เฟส 5 ส่วนที่ 1) ----------
$col = $pdo->query("SHOW COLUMNS FROM doc_templates")->fetchAll(PDO::FETCH_COLUMN);
check('doc_templates: มีคอลัมน์ครบ', count(array_diff(
    ['id','code','name_th','body_html','paper_size','version','is_active','created_by','created_at','updated_at'],
    $col
)) === 0);

$col = $pdo->query("SHOW COLUMNS FROM doc_template_fields")->fetchAll(PDO::FETCH_COLUMN);
check('doc_template_fields: มีคอลัมน์ครบ', count(array_diff(
    ['id','template_id','field_key','label_th','is_loop','sort_order'],
    $col
)) === 0);

$zeroVersion = (int)$pdo->query("SELECT COUNT(*) FROM doc_templates WHERE version < 1")->fetchColumn();
check('doc_templates: version ต้องไม่ต่ำกว่า 1 เสมอ', $zeroVersion === 0);

// ---------- ออกเอกสาร (F02 — เฟส 5 ส่วนที่ 1) ----------
$col = $pdo->query("SHOW COLUMNS FROM generated_documents")->fetchAll(PDO::FETCH_COLUMN);
check('generated_documents: มีคอลัมน์ครบ', count(array_diff(
    ['id','template_id','template_version','source_type','source_id','content_hash','generated_by','generated_at'],
    $col
)) === 0);

$col = $pdo->query("SHOW COLUMNS FROM generated_document_bodies")->fetchAll(PDO::FETCH_COLUMN);
check('generated_document_bodies: มีคอลัมน์ครบ', count(array_diff(['id', 'body_html'], $col)) === 0);

$badHashLen = (int)$pdo->query(
    "SELECT COUNT(*) FROM generated_documents WHERE CHAR_LENGTH(content_hash) <> 64"
)->fetchColumn();
check('generated_documents: content_hash ต้องยาว 64 ตัวอักษรเสมอ (SHA-256 hex)', $badHashLen === 0);

$mismatchCount = (int)$pdo->query(
    "SELECT COUNT(*) FROM generated_documents gd
     LEFT JOIN generated_document_bodies gdb ON gdb.id = gd.id
     WHERE gdb.id IS NULL"
)->fetchColumn();
check('generated_documents: ทุกแถวต้องมี generated_document_bodies คู่กันเสมอ (1:1)', $mismatchCount === 0);

// ---------- ชุดตรวจ สตง./ว.804 (G01 — เฟส 5 ส่วนที่สอง) ----------
$col = $pdo->query("SHOW COLUMNS FROM audit_checklist")->fetchAll(PDO::FETCH_COLUMN);
check('audit_checklist: มีคอลัมน์ครบ', count(array_diff(
    ['id','category','code','question_th','sort_order','is_active','created_at'],
    $col
)) === 0);

$col = $pdo->query("SHOW COLUMNS FROM audit_checklist_results")->fetchAll(PDO::FETCH_COLUMN);
check('audit_checklist_results: มีคอลัมน์ครบ', count(array_diff(
    ['id','checklist_id','fiscal_year_id','result','note','checked_by','checked_at'],
    $col
)) === 0);

$dupResults = (int)$pdo->query(
    "SELECT COUNT(*) FROM (
        SELECT checklist_id, fiscal_year_id FROM audit_checklist_results
        GROUP BY checklist_id, fiscal_year_id HAVING COUNT(*) > 1
    ) t"
)->fetchColumn();
check('audit_checklist_results: ไม่มีผลตรวจซ้ำต่อ (ข้อตรวจ, ปีงบ) เดียวกัน', $dupResults === 0);

echo "\nschema เฟส 0 ผ่านการตรวจสอบ\n";
exit(0);
