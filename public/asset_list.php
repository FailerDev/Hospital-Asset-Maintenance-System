<?php
// public/asset_list.php — ทะเบียนครุภัณฑ์หลักทั้งโรงพยาบาล (FL-CLAIM Unified Layout + Smart Exception Pills + Batch QR/Transfer)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'ทะเบียนครุภัณฑ์';
require_once __DIR__ . '/../src/init.php';

requirePermission('asset.asset.view');

require_once __DIR__ . '/../src/modules/assets/registry.php';
require_once __DIR__ . '/../src/modules/assets/disposals.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$canAssetManage = can('asset.asset.manage');
$canExport      = can('report.dashboard.view');

$success_message = $_SESSION['success'] ?? '';
$error_message   = $_SESSION['error'] ?? '';
$warning_message = $_SESSION['warning'] ?? '';
unset($_SESSION['success'], $_SESSION['error'], $_SESSION['warning']);

// POST: delete asset (soft-delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && (($_POST['action'] ?? '') === 'delete')
    && !empty($_POST['id'])) {

    requirePermission('asset.asset.manage');

    if (!verifyCsrfToken()) {
        $_SESSION['error'] = 'Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่';
        header('Location: asset_list');
        exit;
    }

    $id = (int)$_POST['id'];
    try {
        $pdo->beginTransaction();

        $assetStmt = $pdo->prepare("SELECT id, name, status, loan_status FROM assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $assetStmt->execute([$id]);
        $assetRow = $assetStmt->fetch(PDO::FETCH_ASSOC);

        if (!$assetRow) {
            $pdo->rollBack();
            $_SESSION['error'] = 'ไม่พบข้อมูลครุภัณฑ์ที่ต้องการลบ';
            header('Location: asset_list');
            exit;
        }

        if ($assetRow['status'] === 'จำหน่าย') {
            $pdo->rollBack();
            $_SESSION['warning'] = 'ไม่สามารถลบครุภัณฑ์ที่จำหน่ายแล้วได้ (ต้องเก็บไว้เป็นหลักฐานทางบัญชี)';
            header('Location: asset_list');
            exit;
        }

        if (($assetRow['loan_status'] ?? 'none') !== 'none') {
            $pdo->rollBack();
            $_SESSION['warning'] = 'ไม่สามารถลบครุภัณฑ์ที่กำลังอยู่ระหว่างให้ยืมได้ กรุณารับคืนครุภัณฑ์ก่อน';
            header('Location: asset_list');
            exit;
        }

        $checkDisp = $pdo->prepare(
            "SELECT COUNT(*) FROM asset_disposal_items adi
             JOIN asset_disposals ad ON ad.id = adi.disposal_id
             WHERE adi.asset_id = ? AND ad.status = 'pending'"
        );
        $checkDisp->execute([$id]);
        if ((int)$checkDisp->fetchColumn() > 0) {
            $pdo->rollBack();
            $_SESSION['warning'] = 'ไม่สามารถลบได้ — ครุภัณฑ์นี้มีคำขอจำหน่ายพัสดุที่รออนุมัติอยู่';
            header('Location: asset_list');
            exit;
        }

        $checkRepair = $pdo->prepare("SELECT COUNT(*) FROM repairs WHERE asset_id = ? AND status NOT IN ('ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก')");
        $checkRepair->execute([$id]);
        $activeRepairs = (int)$checkRepair->fetchColumn();

        if ($activeRepairs > 0) {
            $stmt = $pdo->prepare("UPDATE assets SET status = 'ชำรุด' WHERE id = ? AND deleted_at IS NULL");
            $stmt->execute([$id]);
            $pdo->commit();
            $_SESSION['warning'] = "ไม่สามารถลบได้ — มีงานซ่อมที่ยังไม่เสร็จ {$activeRepairs} รายการ · ได้เปลี่ยนสถานะเป็น 'ชำรุด' แทน";
        } else {
            $stmt = $pdo->prepare("UPDATE assets SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL");
            $stmt->execute([$id]);
            $affected = $stmt->rowCount();
            $pdo->commit();
            if ($affected > 0) {
                logAudit('delete_asset', 'asset', $id, 'ลบครุภัณฑ์ (soft delete): ' . $assetRow['name']);
            }
            $_SESSION[$affected > 0 ? 'success' : 'error'] = $affected > 0 ? 'ลบข้อมูลครุภัณฑ์เรียบร้อยแล้ว' : 'ไม่พบข้อมูลครุภัณฑ์ที่ต้องการลบ';
        }
        header('Location: asset_list');
        exit;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Delete asset error: ' . $e->getMessage());
        $_SESSION['error'] = 'ไม่สามารถลบข้อมูลได้ กรุณาลองใหม่อีกครั้ง';
        header('Location: asset_list');
        exit;
    }
}

// Filters — รองรับทั้ง $_GET['search'] และ $_GET['q'] (ให้ลิงก์จาก Dashboard ทำงานตรงกัน 100%)
$validCategories = array_keys(assetCategories());
$validStatuses   = assetStatuses();
$departments     = getActiveDepartments();
$validDeptIds    = array_map(fn($d) => (string)$d['id'], $departments);

$rawSearch = isset($_GET['search']) && $_GET['search'] !== ''
    ? (string)$_GET['search']
    : (string)($_GET['q'] ?? '');
$search = trim($rawSearch);
if (mb_strlen($search) > 100) {
    $search = mb_substr($search, 0, 100);
}

$category_filter = in_array($_GET['category'] ?? '', $validCategories, true) ? (string)$_GET['category'] : 'all';
$status_filter   = in_array($_GET['status']   ?? '', $validStatuses,   true) ? (string)$_GET['status']   : 'all';
$dept_raw        = (string)($_GET['dept'] ?? '');
$dept_filter     = ($dept_raw === 'unassigned' || in_array($dept_raw, $validDeptIds, true)) ? $dept_raw : 'all';

$validExceptions = ['all', 'warranty_expiring', 'ber_high', 'pm_cal_due', 'low_value', 'loaned', 'grouped_only'];
$exception_filter = in_array($_GET['exc'] ?? '', $validExceptions, true) ? (string)$_GET['exc'] : 'all';

$page     = max(1, (int)($_GET['page'] ?? 1));
$per_page = 20;

// คำนวณชุด ID ของ BER >= 50% / ซ่อมบ่อย จาก lemonAssetCandidates()
$berCandidateMap = [];
try {
    foreach (lemonAssetCandidates(50.0, 5) as $lc) {
        $berCandidateMap[(int)$lc['id']] = $lc;
    }
} catch (Throwable $e) {
    error_log('asset_list.php (lemonAssetCandidates): ' . $e->getMessage());
}

// ดึงรายการครุภัณฑ์ผ่าน assetListEnhanced() แล้วกรองเงื่อนไขพิเศษ + แบ่งหน้าอย่างแม่นยำ
$enhancedFilters = [];
if ($category_filter !== 'all') {
    $enhancedFilters['category'] = $category_filter;
}
if ($status_filter !== 'all') {
    $enhancedFilters['status'] = $status_filter;
}
if ($dept_filter !== 'all' && $dept_filter !== 'unassigned') {
    $enhancedFilters['department_id'] = (int)$dept_filter;
}
if ($search !== '') {
    $enhancedFilters['search'] = $search;
}
if ($exception_filter === 'warranty_expiring') {
    $enhancedFilters['warranty_expiring_days'] = 60;
} elseif ($exception_filter === 'low_value') {
    $enhancedFilters['asset_class'] = 'low_value';
} elseif ($exception_filter === 'grouped_only') {
    $enhancedFilters['grouped_only'] = true;
}

$allMatched = assetListEnhanced($enhancedFilters);

// กรองเงื่อนไขเพิ่มเติมระดับแอปพลิเคชัน (unassigned, ber_high, pm_cal_due, loaned)
$todayStr = date('Y-m-d');
$in30dStr = date('Y-m-d', strtotime('+30 days'));
$in60dStr = date('Y-m-d', strtotime('+60 days'));

$filteredRows = [];
foreach ($allMatched as $row) {
    $aid = (int)$row['id'];
    if ($dept_filter === 'unassigned' && $row['department_id'] !== null) {
        continue;
    }
    if ($exception_filter === 'ber_high' && !isset($berCandidateMap[$aid])) {
        continue;
    }
    if ($exception_filter === 'loaned' && (($row['loan_status'] ?? 'none') === 'none')) {
        continue;
    }
    if ($exception_filter === 'pm_cal_due') {
        $nextCal = $row['next_calibration'] ?? null;
        if (empty($nextCal) || $nextCal > $in30dStr || $row['status'] === 'จำหน่าย') {
            continue;
        }
    }
    $filteredRows[] = $row;
}

$total       = count($filteredRows);
$total_pages = max(1, (int)ceil($total / $per_page));
if ($page > $total_pages) {
    $page = $total_pages;
}
$offset = ($page - 1) * $per_page;
$assets = array_slice($filteredRows, $offset, $per_page);

// Batch query นับงานซ่อมที่ยังไม่เสร็จเฉพาะของแถวที่แสดงในหน้านี้ (Zero N+1)
$activeRepairsByAsset = [];
if (!empty($assets)) {
    $pageIds = array_map(fn($x) => (int)$x['id'], $assets);
    $ph      = implode(',', array_fill(0, count($pageIds), '?'));
    $rStmt   = $pdo->prepare(
        "SELECT asset_id, COUNT(*) AS cnt
         FROM `repairs`
         WHERE asset_id IN ($ph) AND status NOT IN ('ซ่อมเสร็จ','ซ่อมไม่ได้','ยกเลิก')
         GROUP BY asset_id"
    );
    $rStmt->execute($pageIds);
    foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $rr) {
        $activeRepairsByAsset[(int)$rr['asset_id']] = (int)$rr['cnt'];
    }
}

// ตัวเลขสรุปสำหรับ Filter Tabs และ Smart Exception Pills
$cat_counts      = $pdo->query("SELECT category, COUNT(*) AS count FROM assets WHERE deleted_at IS NULL GROUP BY category")->fetchAll(PDO::FETCH_KEY_PAIR);
$status_counts   = $pdo->query("SELECT status, COUNT(*) AS count FROM assets WHERE deleted_at IS NULL GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$dept_counts     = [];
$unassignedCount = 0;
foreach ($pdo->query("SELECT department_id, COUNT(*) AS c FROM assets WHERE deleted_at IS NULL GROUP BY department_id") as $r) {
    if ($r['department_id'] === null) {
        $unassignedCount = (int)$r['c'];
    } else {
        $dept_counts[(int)$r['department_id']] = (int)$r['c'];
    }
}

$pillStats = $pdo->query(
    "SELECT
        COUNT(*) AS total_all,
        SUM(CASE WHEN status != 'จำหน่าย' AND warranty_expiry IS NOT NULL AND warranty_expiry BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 60 DAY) THEN 1 ELSE 0 END) AS warranty_60d,
        SUM(CASE WHEN asset_class = 'low_value' THEN 1 ELSE 0 END) AS low_value_cnt,
        SUM(CASE WHEN loan_status != 'none' THEN 1 ELSE 0 END) AS loaned_cnt,
        SUM(CASE WHEN quantity > 1 AND status != 'จำหน่าย' THEN 1 ELSE 0 END) AS grouped_cnt
     FROM `assets` WHERE deleted_at IS NULL"
)->fetch(PDO::FETCH_ASSOC);

$calDueCnt = (int)$pdo->query(
    "SELECT COUNT(*) FROM `assets` a
     JOIN `medical_specs` ms ON ms.asset_id = a.id
     WHERE a.deleted_at IS NULL AND a.status != 'จำหน่าย'
       AND ms.next_calibration IS NOT NULL AND ms.next_calibration <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)"
)->fetchColumn();

$totalAll = (int)($pillStats['total_all'] ?? 0);

$active_filters = (int)($category_filter !== 'all')
                + (int)($status_filter !== 'all')
                + (int)($dept_filter !== 'all')
                + (int)($exception_filter !== 'all')
                + (int)($search !== '');

$assetToneMap = [
    'ใช้งานได้' => 'fl-tone-ok',
    'ส่งซ่อม'   => 'fl-tone-warn',
    'ชำรุด'    => 'fl-tone-bad',
    'จำหน่าย'  => 'fl-tone-neutral',
];

$riskBadgeMap = [
    'high'   => ['label' => 'ความเสี่ยงสูง (High)', 'tone' => 'fl-tone-bad'],
    'medium' => ['label' => 'ความเสี่ยงกลาง',      'tone' => 'fl-tone-warn'],
    'low'    => ['label' => 'ความเสี่ยงต่ำ',       'tone' => 'fl-tone-info'],
];

$loanBadgeMap = [
    'loaned_ward'    => ['label' => 'ยืมข้ามแผนก',      'tone' => 'fl-tone-info'],
    'backup_in_use'  => ['label' => 'เครื่องสำรองซ่อม',  'tone' => 'fl-tone-warn'],
    'loaned_patient' => ['label' => 'ผู้ป่วย Home-Ward', 'tone' => 'fl-tone-ok'],
];

$buildFilterUrl = function (array $overrides = []) use ($search, $category_filter, $status_filter, $dept_filter, $exception_filter): string {
    $merged = array_merge([
        'search'   => $search,
        'category' => $category_filter !== 'all' ? $category_filter : '',
        'status'   => $status_filter !== 'all' ? $status_filter : '',
        'dept'     => $dept_filter !== 'all' ? $dept_filter : '',
        'exc'      => $exception_filter !== 'all' ? $exception_filter : '',
    ], $overrides);
    $clean = array_filter($merged, fn($v) => $v !== '' && $v !== null && $v !== 'all');
    return 'asset_list' . ($clean ? '?' . http_build_query($clean) : '');
};

include __DIR__ . '/../src/header.php';
?>
<style>
.al-page {
    --fl-accent: var(--from);
    --fl-accent-2: var(--to);
    --fl-surface: var(--surface);
    --fl-sunken: var(--sunken);
    --fl-border: var(--border);
    --fl-text: var(--ink-strong);
    --fl-text-body: var(--ink);
    --fl-text-sub: var(--ink-subtle);
}

/* 1) Header & Uniform Action Toolbar */
.al-hdr-bar {
    display: flex;
    flex-direction: column;
    gap: 14px;
}
@media (min-width: 1080px) {
    .al-hdr-bar {
        flex-direction: row;
        align-items: center;
        justify-content: space-between;
    }
}
.al-toolbar-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}
.al-tool-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    height: 38px;
    padding: 0 14px;
    border-radius: 11px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    color: var(--fl-text-body);
    font-size: 13px;
    font-weight: 600;
    text-decoration: none;
    white-space: nowrap;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
}
.al-tool-btn:hover {
    background: color-mix(in srgb, var(--fl-sunken) 65%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    color: var(--fl-text);
}
.al-tool-btn.is-primary {
    border-color: transparent;
    background: linear-gradient(130deg, var(--fl-accent), var(--fl-accent-2));
    color: var(--on-grad, #FFFFFF);
    box-shadow: var(--brand-shadow);
}
.al-tool-btn.is-primary:hover {
    filter: brightness(1.04);
    transform: translateY(-0.5px);
}

/* 2) Unified Executive Workspace Card */
.al-workspace-card {
    border-radius: 20px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    box-shadow: var(--shadow-card);
    overflow: hidden;
}

/* Band 1: Exception / Smart-View Horizontal Pill Strip */
.al-ws-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px 16px;
    padding: 15px 20px;
    border-bottom: 1px solid var(--fl-border);
    background: var(--fl-surface);
}
.al-pill-strip {
    display: flex;
    align-items: center;
    gap: 7px;
    overflow-x: auto;
    max-width: 100%;
    padding-bottom: 2px;
    scrollbar-width: thin;
}
.al-exc-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    height: 34px;
    padding: 0 5px 0 13px;
    border-radius: 999px;
    border: 1px solid var(--fl-border);
    background: transparent;
    color: var(--fl-text-body);
    font-size: 12.5px;
    font-weight: 500;
    text-decoration: none;
    white-space: nowrap;
    flex-shrink: 0;
    transition: all 0.16s ease;
}
.al-exc-pill:hover:not(.is-active) {
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-sunken) 58%, transparent);
    color: var(--fl-text);
}
.al-exc-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 24px;
    height: 24px;
    padding: 0 7px;
    border-radius: 999px;
    background: color-mix(in srgb, var(--fl-accent) 14%, var(--fl-sunken));
    color: var(--fl-text);
    font-size: 11px;
    font-weight: 700;
    line-height: 1;
}
.dark .al-exc-badge {
    background: var(--fl-text);
    color: var(--page);
}
.al-exc-pill.is-active {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
    font-weight: 600;
    box-shadow: 0 6px 16px -8px rgba(0, 0, 0, 0.30);
}
.al-exc-pill.is-active .al-exc-badge {
    background: var(--fl-surface);
    color: var(--fl-text);
}
.dark .al-exc-pill.is-active .al-exc-badge {
    background: var(--page);
    color: var(--fl-text);
}

/* Band 2: Unified 1-Row Search + Category + Dept + Status Toolbar */
.al-ws-filters {
    padding: 14px 20px;
    border-bottom: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 34%, var(--fl-surface));
}
.al-filter-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 10px;
    align-items: end;
}
@media (min-width: 640px) {
    .al-filter-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .al-filter-search-col {
        grid-column: span 2 / span 2;
    }
}
@media (min-width: 1120px) {
    .al-filter-grid {
        grid-template-columns: minmax(240px, 2.1fr) minmax(175px, 1.15fr) minmax(165px, 1.05fr) minmax(140px, 0.85fr) auto;
    }
    .al-filter-search-col {
        grid-column: span 1 / span 1;
    }
}
.al-field-lbl {
    display: block;
    margin-bottom: 4px;
    font-size: 11.5px;
    font-weight: 600;
    color: var(--fl-text-sub);
}
.al-search-wrap {
    position: relative;
}
.al-search-wrap > i {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    font-size: 12.5px;
    color: var(--fl-text-sub);
    pointer-events: none;
}
.al-search-wrap .cc-input {
    padding-left: 34px;
}
.al-reset-btn {
    width: 38px;
    height: 38px;
    border-radius: var(--radius-btn);
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    color: var(--fl-text-sub);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    flex-shrink: 0;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}
.al-reset-btn:hover {
    background: var(--fl-sunken);
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    color: var(--fl-text);
}

/* Band 3: Contextual Bulk Selection Bar */
.al-batch-strip {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px 16px;
    padding: 10px 20px;
    border-bottom: 1px solid color-mix(in srgb, var(--fl-accent) 32%, var(--fl-border));
    background: linear-gradient(90deg,
        color-mix(in srgb, var(--fl-accent) 12%, var(--fl-surface)) 0%,
        color-mix(in srgb, var(--fl-accent) 6%, var(--fl-surface)) 100%);
}
.al-batch-strip.hidden {
    display: none !important;
}

/* Band 4: Polished Executive Table */
.al-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
}
.al-table thead th {
    padding: 11px 16px;
    background: color-mix(in srgb, var(--fl-sunken) 52%, var(--fl-surface));
    border-bottom: 1px solid var(--fl-border);
    font-size: 11.5px;
    font-weight: 600;
    color: var(--fl-text-sub);
    text-align: left;
    white-space: nowrap;
}
.al-table thead th.al-th-right {
    text-align: right;
}
.al-table tbody td {
    padding: 12px 16px;
    border-bottom: 1px solid color-mix(in srgb, var(--fl-border) 62%, transparent);
    vertical-align: middle;
}
.al-table tbody tr:last-child td {
    border-bottom: 0;
}
.al-table tbody tr {
    transition: background-color 0.14s ease;
}
.al-table tbody tr:hover {
    background: color-mix(in srgb, var(--fl-accent) 6%, var(--fl-surface));
}
.dark .al-table tbody tr:hover {
    background: color-mix(in srgb, var(--fl-accent) 11%, var(--fl-surface));
}
.al-table tbody tr.is-checked {
    background: color-mix(in srgb, var(--fl-accent) 10%, var(--fl-surface));
}

.al-cat-tile {
    width: 34px;
    height: 34px;
    border-radius: 10px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    font-size: 13px;
    background: color-mix(in srgb, var(--fl-accent) 11%, var(--fl-sunken));
    border: 1px solid color-mix(in srgb, var(--fl-accent) 18%, transparent);
    color: var(--heading, var(--fl-accent));
}

.al-code-pill {
    display: inline-flex;
    align-items: center;
    padding: 3px 9px;
    border-radius: 7px;
    border: 1px solid color-mix(in srgb, var(--fl-border) 85%, transparent);
    background: color-mix(in srgb, var(--fl-sunken) 60%, var(--fl-surface));
    color: var(--fl-text);
    font-size: 12px;
    font-weight: 500;
    white-space: nowrap;
}

.al-dept-chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 2px 9px;
    border-radius: 999px;
    border: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 68%, var(--fl-surface));
    color: var(--fl-text);
    font-size: 11.5px;
    font-weight: 600;
    white-space: nowrap;
}
.al-dept-chip.is-unassigned {
    border-style: dashed;
    color: var(--fl-text-sub);
}

.al-micro-chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    height: 20px;
    padding: 0 7px;
    border-radius: 999px;
    font-size: 10.5px;
    font-weight: 600;
    text-decoration: none;
    white-space: nowrap;
    border: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 65%, var(--fl-surface));
    color: var(--fl-text-body);
}
.al-micro-chip.is-accent {
    background: color-mix(in srgb, var(--fl-accent) 14%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--fl-accent) 30%, transparent);
    color: var(--heading, var(--fl-text));
}
.al-micro-chip.is-warn {
    background: var(--warn-soft-bg);
    border-color: color-mix(in srgb, var(--warn-soft-ink) 24%, transparent);
    color: var(--warn-soft-ink);
}
.al-micro-chip.is-bad {
    background: var(--danger-soft-bg);
    border-color: color-mix(in srgb, var(--danger-soft-ink) 24%, transparent);
    color: var(--danger-soft-ink);
}

/* Calm Refined Status Capsules */
.al-status-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 26px;
    padding: 0 10px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 600;
    white-space: nowrap;
    border: 1px solid transparent;
}
.al-status-dot {
    width: 6px;
    height: 6px;
    border-radius: 999px;
    flex-shrink: 0;
}
.al-status-pill.st-ok {
    background: color-mix(in srgb, var(--ok-soft-bg) 75%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--ok-soft-ink) 22%, transparent);
    color: var(--ok-soft-ink);
}
.al-status-pill.st-ok .al-status-dot { background: var(--ok-soft-ink); }
.al-status-pill.st-warn {
    background: color-mix(in srgb, var(--warn-soft-bg) 78%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--warn-soft-ink) 24%, transparent);
    color: var(--warn-soft-ink);
}
.al-status-pill.st-warn .al-status-dot { background: var(--warn-soft-ink); }
.al-status-pill.st-bad {
    background: color-mix(in srgb, var(--danger-soft-bg) 78%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--danger-soft-ink) 24%, transparent);
    color: var(--danger-soft-ink);
}
.al-status-pill.st-bad .al-status-dot { background: var(--danger-soft-ink); }
.al-status-pill.st-muted {
    background: color-mix(in srgb, var(--fl-sunken) 82%, var(--fl-surface));
    border-color: var(--fl-border);
    color: var(--fl-text-sub);
}
.al-status-pill.st-muted .al-status-dot { background: var(--fl-text-sub); }

/* Uniform 32x32 Row Action Icon Buttons (No Solid Maroon Delete Brick) */
.al-actions-group {
    display: inline-flex;
    align-items: center;
    justify-content: flex-end;
    gap: 5px;
}
.al-act-btn {
    width: 32px;
    height: 32px;
    border-radius: 9px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    color: var(--fl-text-body);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    text-decoration: none;
    cursor: pointer;
    flex-shrink: 0;
    transition: background-color 0.14s ease, border-color 0.14s ease, color 0.14s ease, transform 0.14s ease;
}
.al-act-btn:hover {
    background: color-mix(in srgb, var(--fl-accent) 12%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    color: var(--heading, var(--fl-text));
}
.al-act-btn.al-act-del:hover {
    background: var(--danger-soft-bg);
    border-color: color-mix(in srgb, var(--danger-soft-ink) 38%, var(--fl-border));
    color: var(--danger-soft-ink);
}

/* Mobile Cards inside Workspace */
.al-mob-list {
    padding: 12px;
}
.al-mob-card {
    padding: 14px;
    border-radius: 14px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
}
.al-mob-card + .al-mob-card {
    margin-top: 10px;
}

/* Band 5: Card Footer Pagination */
.al-ws-foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px 16px;
    padding: 13px 20px;
    border-top: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 28%, var(--fl-surface));
}
.al-page-btn {
    min-width: 32px;
    height: 32px;
    padding: 0 9px;
    border-radius: 9px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    color: var(--fl-text-body);
    font-size: 12px;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    transition: all 0.14s ease;
}
.al-page-btn:hover:not(.is-active):not(.is-disabled) {
    background: var(--fl-sunken);
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    color: var(--fl-text);
}
.al-page-btn.is-active {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
}
.al-page-btn.is-disabled {
    opacity: 0.38;
    pointer-events: none;
}

/* Symmetrical 12-Category Mini-Card Grid with Faint Watermark Icons */
.al-cat-sec-hdr {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 8px;
}
.al-cat-reset-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 28px;
    padding: 0 11px;
    border-radius: 999px;
    border: 1px solid color-mix(in srgb, var(--fl-accent) 36%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-accent) 10%, var(--fl-surface));
    color: var(--heading, var(--fl-text));
    font-size: 11.5px;
    font-weight: 600;
    text-decoration: none;
    transition: background-color 0.15s ease, border-color 0.15s ease;
}
.al-cat-reset-pill:hover {
    background: color-mix(in srgb, var(--fl-accent) 18%, var(--fl-surface));
    border-color: var(--fl-accent);
}
.al-cat-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
}
@media (min-width: 640px) {
    .al-cat-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}
@media (min-width: 900px) {
    .al-cat-grid {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }
}
@media (min-width: 1280px) {
    .al-cat-grid {
        grid-template-columns: repeat(6, minmax(0, 1fr));
    }
}
.al-cat-card {
    position: relative;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 6px;
    min-height: 68px;
    padding: 11px 14px;
    border-radius: 14px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    color: var(--fl-text);
    text-decoration: none;
    box-shadow: var(--shadow-card);
    transition: border-color 0.18s ease, background 0.18s ease, box-shadow 0.18s ease, transform 0.18s ease;
}
.al-cat-card:hover {
    border-color: color-mix(in srgb, var(--fl-accent) 48%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-sunken) 36%, var(--fl-surface));
    transform: translateY(-1px);
    box-shadow: var(--shadow-hover);
}
.al-cat-card.is-active {
    border-color: var(--fl-accent);
    background:
        radial-gradient(120% 120% at 95% 100%, color-mix(in srgb, var(--fl-accent) 22%, transparent) 0%, transparent 76%),
        linear-gradient(145deg, var(--fl-surface) 18%, color-mix(in srgb, var(--t-brand) 75%, var(--fl-surface)) 100%);
    box-shadow: 0 8px 18px -12px color-mix(in srgb, var(--fl-accent) 50%, transparent);
}
.dark .al-cat-card.is-active {
    border-color: var(--fl-accent);
    background:
        radial-gradient(120% 120% at 95% 100%, color-mix(in srgb, var(--fl-accent) 36%, transparent) 0%, transparent 78%),
        linear-gradient(145deg, var(--fl-surface) 14%, color-mix(in srgb, var(--fl-accent) 22%, var(--fl-surface)) 100%);
}
.al-cat-wm {
    position: absolute;
    right: -6px;
    bottom: -10px;
    font-size: 46px;
    line-height: 1;
    opacity: 0.075;
    color: var(--fl-text);
    pointer-events: none;
    transition: transform 0.22s ease, opacity 0.22s ease, color 0.22s ease;
}
.al-cat-card:hover .al-cat-wm {
    opacity: 0.13;
    transform: scale(1.06) rotate(-4deg);
    color: var(--fl-accent);
}
.al-cat-card.is-active .al-cat-wm {
    opacity: 0.18;
    color: var(--fl-accent);
}
.al-cat-fg {
    position: relative;
    z-index: 1;
    min-width: 0;
}
.al-cat-name {
    display: block;
    font-size: 12px;
    font-weight: 600;
    line-height: 1.3;
    color: var(--fl-text-body);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.al-cat-card.is-active .al-cat-name {
    color: var(--fl-text);
    font-weight: 700;
}
.al-cat-count-row {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: baseline;
    gap: 5px;
}
.al-cat-num {
    font-size: 20px;
    font-weight: 800;
    line-height: 1.1;
    letter-spacing: -0.02em;
    color: var(--fl-text);
}
.al-cat-card.is-active .al-cat-num {
    color: var(--heading, var(--fl-accent));
}
.al-cat-unit {
    font-size: 11px;
    font-weight: 500;
    color: var(--fl-text-sub);
}
</style>

<?php
$statusPillClassMap = [
    'ใช้งานได้' => 'st-ok',
    'ส่งซ่อม'   => 'st-warn',
    'ชำรุด'    => 'st-bad',
    'จำหน่าย'  => 'st-muted',
];
$showFrom = $total > 0 ? ($offset + 1) : 0;
$showTo   = min($total, $offset + count($assets));
?>

<div class="pm-th al-page max-w-7xl mx-auto space-y-4">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ทะเบียนครุภัณฑ์'],
    ]); ?>

    <!-- 1) Balanced Executive Header & Cohesive Action Toolbar -->
    <div class="al-hdr-bar">
        <div>
            <h1 class="text-xl font-bold fl-t-strong tracking-tight" style="margin:0;">ทะเบียนครุภัณฑ์ทั้งโรงพยาบาล</h1>
            <p class="text-xs fl-t-sub mt-1">บริหารครุภัณฑ์ตามเกณฑ์บัญชีภาครัฐ มาตรฐานวิศวกรรมการแพทย์ (HA) โอนย้ายแผนก ยืม-คืน และพิมพ์สติกเกอร์ QR</p>
        </div>
        <div class="al-toolbar-actions">
            <?php if ($canAssetManage): ?>
            <a href="<?php echo h(publicUrl('pm/asset/transfer')); ?>" class="al-tool-btn">
                <i class="fa-solid fa-people-carry-box text-xs"></i>
                <span>โอนย้าย (อค.)</span>
            </a>
            <a href="<?php echo h(publicUrl('pm/asset/loan')); ?>" class="al-tool-btn">
                <i class="fa-solid fa-hand-holding-medical text-xs"></i>
                <span>ยืม-คืน</span>
            </a>
            <?php endif; ?>
            <?php if (!empty($assets)):
                $idsForQr = implode(',', array_map(fn($x) => (int)$x['id'], $assets));
            ?>
            <a href="asset_qr?ids=<?php echo h($idsForQr); ?>" target="_blank" class="al-tool-btn" title="พิมพ์สติกเกอร์ QR ของรายการในหน้านี้">
                <i class="fa-solid fa-qrcode text-xs"></i>
                <span class="pm-num">พิมพ์ QR (<?php echo count($assets); ?>)</span>
            </a>
            <?php endif; ?>
            <?php if ($canExport):
                $exportQs = http_build_query(array_filter([
                    'category' => $category_filter !== 'all' ? $category_filter : '',
                    'status'   => $status_filter   !== 'all' ? $status_filter   : '',
                    'dept'     => $dept_filter     !== 'all' ? $dept_filter     : '',
                    'search'   => $search,
                ], fn($v) => $v !== '' && $v !== null));
            ?>
            <a href="export<?php echo $exportQs !== '' ? '?' . h($exportQs) : ''; ?>" class="al-tool-btn">
                <i class="fa-solid fa-file-excel text-xs"></i>
                <span>ส่งออก Excel</span>
            </a>
            <?php endif; ?>
            <?php if ($canAssetManage): ?>
            <a href="asset_form" class="al-tool-btn is-primary">
                <i class="fa-solid fa-plus text-xs"></i>
                <span>เพิ่มครุภัณฑ์</span>
            </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($success_message)) echo renderFlash('ok', $success_message); ?>
    <?php if (!empty($error_message)) echo renderFlash('bad', $error_message); ?>
    <?php if (!empty($warning_message)) echo renderFlash('warn', $warning_message); ?>

    <?php if ($canAssetManage): ?>
    <form id="delete-form" method="POST" style="display:none">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" id="delete-form-id" value="">
        <?php echo csrfField(); ?>
    </form>
    <?php endif; ?>

    <!-- 1.5) Symmetrical 12-Category Mini-Card Grid with Faint Watermark Icons -->
    <?php
    $conciseCatNames = [
        'computer'         => 'คอมพิวเตอร์',
        'office'           => 'สำนักงาน',
        'vehicle'          => 'ยานพาหนะ',
        'medical'          => 'การแพทย์',
        'durable'          => 'งานบ้านทั่วไป',
        'structure'        => 'โรงงาน',
        'construction'     => 'ก่อสร้าง',
        'agriculture'      => 'การเกษตร',
        'electrical_radio' => 'ไฟฟ้าและวิทยุ',
        'kitchen'          => 'เครื่องครัว',
        'advertising'      => 'โฆษณาเผยแพร่',
        'other'            => 'อื่น ๆ',
    ];
    $allCatDefs = assetCategories();
    ?>
    <section aria-label="เลือกหมวดครุภัณฑ์">
        <div class="al-cat-sec-hdr">
            <div class="flex items-center gap-2 text-xs font-semibold fl-t-sub">
                <i class="fa-solid fa-grip fl-t-brand" aria-hidden="true"></i>
                <span>หมวดครุภัณฑ์ (<?php echo count($allCatDefs); ?> หมวด)</span>
            </div>
            <?php if ($category_filter !== 'all'): ?>
            <a href="<?php echo h($buildFilterUrl(['category' => '', 'page' => ''])); ?>" class="al-cat-reset-pill pm-num">
                <i class="fa-solid fa-xmark text-[10px]" aria-hidden="true"></i>
                <span>แสดงทั้งหมด (<?php echo number_format($totalAll); ?>)</span>
            </a>
            <?php endif; ?>
        </div>
        <div class="al-cat-grid">
            <?php foreach ($allCatDefs as $catKey => $catFullLabel):
                $cmCard       = assetCategoryMeta($catKey);
                $cardShort    = $conciseCatNames[$catKey] ?? $cmCard['label'];
                $cardCount    = (int)($cat_counts[$catKey] ?? 0);
                $isCardActive = ($category_filter === $catKey);
                $cardHref     = $buildFilterUrl([
                    'category' => $isCardActive ? '' : $catKey,
                    'page'     => '',
                ]);
            ?>
            <a href="<?php echo h($cardHref); ?>"
               class="al-cat-card <?php echo $isCardActive ? 'is-active' : ''; ?>"
               title="<?php echo h($cmCard['label'] . ' (' . number_format($cardCount) . ' รายการ)'); ?>"
               <?php echo $isCardActive ? 'aria-current="true"' : ''; ?>>
                <i class="fa-solid <?php echo h($cmCard['icon']); ?> al-cat-wm" aria-hidden="true"></i>
                <div class="al-cat-fg">
                    <span class="al-cat-name"><?php echo h($cardShort); ?></span>
                </div>
                <div class="al-cat-count-row">
                    <strong class="al-cat-num pm-num"><?php echo number_format($cardCount); ?></strong>
                    <span class="al-cat-unit">รายการ</span>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- 2) Unified Executive Workspace Card -->
    <section class="al-workspace-card" aria-label="ตารางทะเบียนครุภัณฑ์และตัวกรอง">
        <!-- Band 1: Single-Row Smart-View Exception Pills + Result Count -->
        <div class="al-ws-top">
            <div class="al-pill-strip" role="tablist" aria-label="มุมมองตรวจสอบครุภัณฑ์">
                <?php
                $excPills = [
                    ['key' => 'all',               'label' => 'ทั้งหมด',                'cnt' => $totalAll],
                    ['key' => 'warranty_expiring', 'label' => 'ใกล้หมดประกัน 60 วัน',    'cnt' => (int)($pillStats['warranty_60d'] ?? 0)],
                    ['key' => 'ber_high',          'label' => 'ไม่คุ้มซ่อม / BER >= 50%', 'cnt' => count($berCandidateMap)],
                    ['key' => 'pm_cal_due',        'label' => 'ครบสอบเทียบ 30 วัน',     'cnt' => $calDueCnt],
                    ['key' => 'low_value',         'label' => 'ต่ำกว่าเกณฑ์',            'cnt' => (int)($pillStats['low_value_cnt'] ?? 0)],
                    ['key' => 'loaned',            'label' => 'กำลังถูกยืมใช้งาน',        'cnt' => (int)($pillStats['loaned_cnt'] ?? 0)],
                ];
                if ((int)($pillStats['grouped_cnt'] ?? 0) > 0) {
                    $excPills[] = ['key' => 'grouped_only', 'label' => 'แถวรวมรอแตก /001..N', 'cnt' => (int)$pillStats['grouped_cnt']];
                }
                foreach ($excPills as $ep):
                    $isExcOn = ($exception_filter === $ep['key']);
                ?>
                <a href="<?php echo h($buildFilterUrl(['exc' => $ep['key'], 'page' => ''])); ?>"
                   class="al-exc-pill <?php echo $isExcOn ? 'is-active' : ''; ?>"
                   role="tab" aria-selected="<?php echo $isExcOn ? 'true' : 'false'; ?>">
                    <span><?php echo h($ep['label']); ?></span>
                    <span class="al-exc-badge pm-num"><?php echo number_format((int)$ep['cnt']); ?></span>
                </a>
                <?php endforeach; ?>
            </div>

            <div class="flex items-center gap-2 text-xs fl-t-sub pm-num flex-shrink-0">
                <span>พบ <strong class="fl-t-strong"><?php echo number_format($total); ?></strong> รายการ · หน้า <?php echo $page; ?>/<?php echo $total_pages; ?></span>
                <?php if ($active_filters > 0): ?>
                <span class="al-micro-chip is-accent"><?php echo $active_filters; ?> ตัวกรอง</span>
                <a href="asset_list" class="fl-t-brand font-semibold hover:underline">ล้าง</a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Band 2: Unified 1-Row Filter Bar (Search + Category Dropdown + Dept + Status + Actions) -->
        <div class="al-ws-filters">
            <form method="GET" action="asset_list" id="alFilterForm" class="al-filter-grid">
                <?php if ($exception_filter !== 'all'): ?>
                <input type="hidden" name="exc" value="<?php echo h($exception_filter); ?>">
                <?php endif; ?>

                <div class="al-filter-search-col">
                    <label for="asset_search" class="al-field-lbl">ค้นหาครุภัณฑ์</label>
                    <div class="al-search-wrap">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" name="search" id="asset_search" value="<?php echo h($search); ?>"
                               placeholder="ค้นหาชื่อ, เลขครุภัณฑ์, S/N, ยี่ห้อ, ผู้รับผิดชอบ..."
                               class="cc-input">
                    </div>
                </div>

                <div>
                    <label for="asset_category" class="al-field-lbl">หมวดครุภัณฑ์</label>
                    <select name="category" id="asset_category" class="cc-select al-auto-submit">
                        <option value="all" <?php echo $category_filter === 'all' ? 'selected' : ''; ?>>ทุกหมวด (<?php echo number_format($totalAll); ?>)</option>
                        <?php foreach (assetCategories() as $catKey => $catLabel):
                            $cmOpt = assetCategoryMeta($catKey);
                            $cCnt  = (int)($cat_counts[$catKey] ?? 0);
                        ?>
                        <option value="<?php echo h($catKey); ?>" <?php echo $category_filter === $catKey ? 'selected' : ''; ?>>
                            <?php echo h($cmOpt['label']); ?> (<?php echo number_format($cCnt); ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label for="asset_dept" class="al-field-lbl">แผนก / หน่วยงาน</label>
                    <select name="dept" id="asset_dept" class="cc-select al-auto-submit">
                        <option value="all" <?php echo $dept_filter === 'all' ? 'selected' : ''; ?>>ทุกแผนก</option>
                        <?php if ($unassignedCount > 0): ?>
                        <option value="unassigned" <?php echo $dept_filter === 'unassigned' ? 'selected' : ''; ?>>ยังไม่ระบุแผนก (<?php echo number_format($unassignedCount); ?>)</option>
                        <?php endif; ?>
                        <?php foreach ($departments as $d):
                            $dCnt = (int)($dept_counts[(int)$d['id']] ?? 0);
                        ?>
                        <option value="<?php echo (int)$d['id']; ?>" <?php echo $dept_filter === (string)$d['id'] ? 'selected' : ''; ?>>
                            <?php echo h($d['name']); ?> (<?php echo number_format($dCnt); ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label for="asset_status" class="al-field-lbl">สถานะ</label>
                    <select name="status" id="asset_status" class="cc-select al-auto-submit">
                        <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>ทุกสถานะ</option>
                        <?php foreach ($validStatuses as $s):
                            $sCnt = (int)($status_counts[$s] ?? 0);
                        ?>
                        <option value="<?php echo h($s); ?>" <?php echo $status_filter === $s ? 'selected' : ''; ?>>
                            <?php echo h($s); ?> (<?php echo number_format($sCnt); ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="flex items-center gap-1.5">
                    <button type="submit" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-magnifying-glass text-xs"></i>
                        <span>ค้นหา</span>
                    </button>
                    <a href="asset_list" class="al-reset-btn" title="ล้างตัวกรองทั้งหมด" aria-label="ล้างตัวกรองทั้งหมด">
                        <i class="fa-solid fa-rotate-left text-xs"></i>
                    </a>
                </div>
            </form>
        </div>

        <!-- Band 3: Contextual Bulk Action Bar (Shown Only When Rows Checked) -->
        <div id="astBatchBar" class="al-batch-strip hidden no-print" hidden>
            <div class="flex items-center gap-2.5 text-xs font-bold fl-t-strong">
                <span class="al-cat-tile" style="width:28px;height:28px;font-size:11px;"><i class="fa-solid fa-check-double"></i></span>
                <span>เลือกไว้ <strong id="astBatchCount" class="pm-num fl-t-brand text-sm">0</strong> รายการ</span>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" id="astBatchQrBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-qrcode text-xs"></i> พิมพ์สติกเกอร์ QR ที่เลือก
                </button>
                <?php if ($canAssetManage): ?>
                <button type="button" id="astBatchTransferBtn" class="cc-btn cc-btn-primary cc-btn-sm">
                    <i class="fa-solid fa-people-carry-box text-xs"></i> โอนย้ายแผนกที่เลือก (อค.)
                </button>
                <?php endif; ?>
                <button type="button" id="astBatchClearBtn" class="cc-btn cc-btn-ghost cc-btn-sm">ยกเลิก</button>
            </div>
        </div>

        <!-- Band 4A: Desktop Data Table (md+) -->
        <div class="hidden md:block fl-box" style="border:0;border-radius:0;box-shadow:none;background:transparent;">
            <div class="overflow-x-auto">
                <table class="al-table">
                    <thead>
                        <tr>
                            <th style="width:42px;">
                                <input type="checkbox" id="astCheckAllPage" title="เลือกรายการทั้งหน้านี้เพื่อพิมพ์ QR หรือโอนย้ายกลุ่ม">
                            </th>
                            <th>รายการครุภัณฑ์</th>
                            <th>เลขครุภัณฑ์</th>
                            <th>หน่วยงาน / ผู้ดูแล</th>
                            <th class="al-th-right">ราคาทุน / มูลค่าบัญชี</th>
                            <th>สถานะ</th>
                            <th class="al-th-right">การจัดการ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($assets)): ?>
                        <tr>
                            <td colspan="7">
                                <div class="fl-empty py-10">
                                    <i class="fa-regular fa-folder-open"></i>
                                    <?php if ($active_filters > 0): ?>
                                    <b>ไม่พบครุภัณฑ์ที่ตรงกับตัวกรอง</b>
                                    <a href="asset_list" class="cc-btn cc-btn-ghost cc-btn-sm mt-2">
                                        <i class="fa-solid fa-rotate-left text-xs"></i> ล้างตัวกรอง
                                    </a>
                                    <?php else: ?>
                                    <b>ยังไม่มีข้อมูลครุภัณฑ์ในระบบ</b>
                                    <?php if ($canAssetManage): ?>
                                    <a href="asset_form" class="cc-btn cc-btn-primary cc-btn-sm mt-2">
                                        <i class="fa-solid fa-plus text-xs"></i> เพิ่มครุภัณฑ์ตัวแรก
                                    </a>
                                    <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php else: foreach ($assets as $a):
                            $aid       = (int)$a['id'];
                            $cm        = assetCategoryMeta($a['category']);
                            $sm        = assetStatusMeta($a['status']);
                            $stPillCls = $statusPillClassMap[$a['status']] ?? 'st-muted';
                            $actReps   = (int)($activeRepairsByAsset[$aid] ?? 0);
                            $riskKey   = (string)($a['risk_level'] ?? 'non_medical');
                            $loanKey   = (string)($a['loan_status'] ?? 'none');
                            $wExp      = $a['warranty_expiry'] ?? null;
                            $inWarr    = (!empty($wExp) && $wExp >= $todayStr);
                            $wSoon     = ($inWarr && $wExp <= $in60dStr);
                            $berInfo   = $berCandidateMap[$aid] ?? null;

                            $codeClean = trim((string)($a['asset_code'] ?? ''));
                            if ($codeClean === '-' || $codeClean === '—') $codeClean = '';
                            $snClean   = trim((string)($a['serial_number'] ?? ''));
                            if ($snClean === '-' || $snClean === '—') $snClean = '';
                            $locClean  = trim((string)($a['location'] ?? ''));
                            if ($locClean === '-' || $locClean === '—') $locClean = '';
                            $respClean = trim((string)($a['responsible_person'] ?? ''));
                            if ($respClean === '-' || $respClean === '—') $respClean = '';
                        ?>
                        <tr>
                            <td>
                                <input type="checkbox" class="ast-row-cb" value="<?php echo $aid; ?>" data-status="<?php echo h($a['status']); ?>">
                            </td>
                            <td>
                                <div class="flex items-center gap-3 min-w-0">
                                    <span class="al-cat-tile" aria-hidden="true">
                                        <i class="fa-solid <?php echo h($cm['icon']); ?>"></i>
                                    </span>
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $aid)); ?>" class="text-sm font-semibold fl-t-strong hover:underline truncate max-w-xs">
                                                <?php echo h($a['name']); ?>
                                            </a>
                                            <?php if ((int)($a['quantity'] ?? 1) > 1): ?>
                                            <span class="al-micro-chip is-warn pm-num">รวม <?php echo (int)$a['quantity']; ?> ชิ้น</span>
                                            <?php endif; ?>
                                            <?php if ($actReps > 0):
                                                $repairLookupQ = $codeClean !== '' ? $codeClean : $a['name'];
                                            ?>
                                            <a href="repair_list?<?php echo h(http_build_query(['q' => $repairLookupQ])); ?>" class="al-micro-chip is-warn pm-num" title="คลิกเพื่อดูใบงานซ่อมที่ค้างอยู่">
                                                <i class="fa-solid fa-screwdriver-wrench text-[9px]"></i> ซ่อมค้าง <?php echo $actReps; ?>
                                            </a>
                                            <?php endif; ?>
                                            <?php if ($berInfo !== null && (float)$berInfo['ber_percent'] >= 50.0): ?>
                                            <span class="al-micro-chip is-bad pm-num">BER <?php echo h($berInfo['ber_percent']); ?>%</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="flex flex-wrap items-center gap-1.5 text-xs fl-t-sub mt-0.5">
                                            <span><?php echo h($cm['label']); ?></span>
                                            <?php if ($snClean !== ''): ?>
                                            <span>·</span>
                                            <span class="font-mono pm-num">S/N <?php echo h($snClean); ?></span>
                                            <?php endif; ?>
                                            <?php if (isset($riskBadgeMap[$riskKey])): ?>
                                            <span>·</span>
                                            <span class="al-micro-chip"><?php echo h($riskBadgeMap[$riskKey]['label']); ?></span>
                                            <?php endif; ?>
                                            <?php if (($a['asset_class'] ?? '') === 'low_value'): ?>
                                            <span>·</span>
                                            <span>ต่ำกว่าเกณฑ์</span>
                                            <?php endif; ?>
                                            <?php if ($inWarr): ?>
                                            <span>·</span>
                                            <span class="al-micro-chip <?php echo $wSoon ? 'is-warn' : 'is-accent'; ?> pm-num">
                                                <i class="fa-solid fa-shield-halved text-[9px]"></i> ประกัน <?php echo h(thaiDate($wExp, false)); ?>
                                            </span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td class="whitespace-nowrap">
                                <?php if ($codeClean !== ''): ?>
                                <span class="al-code-pill font-mono pm-num"><?php echo h($codeClean); ?></span>
                                <?php else: ?>
                                <span class="text-xs fl-t-sub">ไม่ระบุรหัส</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <?php if (!empty($a['department_name'])): ?>
                                    <span class="al-dept-chip">
                                        <i class="fa-solid fa-sitemap text-[10px] fl-t-sub"></i>
                                        <span><?php echo h($a['department_name']); ?></span>
                                    </span>
                                    <?php else: ?>
                                    <span class="al-dept-chip is-unassigned">ยังไม่ระบุแผนก</span>
                                    <?php endif; ?>
                                    <?php if ($locClean !== ''): ?>
                                    <span class="text-xs fl-t-strong"><?php echo h($locClean); ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($respClean !== ''): ?>
                                <p class="text-xs fl-t-sub mt-1 truncate max-w-xs"><?php echo h($respClean); ?></p>
                                <?php endif; ?>
                            </td>
                            <td class="pm-num-r whitespace-nowrap">
                                <?php if ($a['price'] !== null && (float)$a['price'] > 0): ?>
                                <div class="text-xs font-bold fl-t-strong"><?php echo number_format((float)$a['price'], 2); ?></div>
                                <div class="text-[11px] fl-t-sub mt-0.5">BV <?php echo number_format((float)$a['current_book_value'], 2); ?></div>
                                <?php else: ?>
                                <span class="text-xs fl-t-sub">ไม่ระบุราคา</span>
                                <?php endif; ?>
                            </td>
                            <td class="whitespace-nowrap">
                                <span class="al-status-pill <?php echo h($stPillCls); ?>">
                                    <span class="al-status-dot" aria-hidden="true"></span>
                                    <span><?php echo h($sm['label']); ?></span>
                                </span>
                                <?php if (isset($loanBadgeMap[$loanKey])): ?>
                                <div class="mt-1">
                                    <span class="al-micro-chip is-accent">
                                        <i class="fa-solid fa-hand-holding-medical text-[9px]"></i> <?php echo h($loanBadgeMap[$loanKey]['label']); ?>
                                    </span>
                                </div>
                                <?php endif; ?>
                            </td>
                            <td class="text-right whitespace-nowrap">
                                <div class="al-actions-group">
                                    <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $aid)); ?>" class="al-act-btn" title="ดูสมุดพกครุภัณฑ์ 360 องศา" aria-label="ดูสมุดพกครุภัณฑ์">
                                        <i class="fa-solid fa-book-medical"></i>
                                    </a>
                                    <?php if ($canAssetManage): ?>
                                    <a href="asset_form?action=edit&id=<?php echo $aid; ?>" class="al-act-btn" title="แก้ไขข้อมูลครุภัณฑ์" aria-label="แก้ไขครุภัณฑ์">
                                        <i class="fa-solid fa-pen"></i>
                                    </a>
                                    <?php endif; ?>
                                    <a href="asset_qr?id=<?php echo $aid; ?>" target="_blank" class="al-act-btn" title="พิมพ์สติกเกอร์ QR Code" aria-label="พิมพ์ QR Code">
                                        <i class="fa-solid fa-qrcode"></i>
                                    </a>
                                    <?php if ($a['status'] !== 'จำหน่าย' && can('repair.repair.create')): ?>
                                    <a href="repair?asset_id=<?php echo $aid; ?>" class="al-act-btn" title="แจ้งซ่อมครุภัณฑ์" aria-label="แจ้งซ่อม">
                                        <i class="fa-solid fa-screwdriver-wrench"></i>
                                    </a>
                                    <?php endif; ?>
                                    <?php if ($canAssetManage && $a['status'] !== 'จำหน่าย'): ?>
                                    <button type="button" class="delete-btn al-act-btn al-act-del"
                                            title="ลบครุภัณฑ์" aria-label="ลบครุภัณฑ์"
                                            data-asset-id="<?php echo $aid; ?>"
                                            data-asset-name="<?php echo h($a['name']); ?>"
                                            data-asset-code="<?php echo h($codeClean !== '' ? $codeClean : 'ไม่ระบุ'); ?>">
                                        <i class="fa-solid fa-trash-can"></i>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Band 4B: Mobile Card List (< md) -->
        <div class="md:hidden al-mob-list">
            <?php if (empty($assets)): ?>
            <div class="fl-empty py-8">
                <i class="fa-regular fa-folder-open"></i>
                <b>ไม่พบข้อมูลครุภัณฑ์</b>
            </div>
            <?php else: foreach ($assets as $a):
                $aid       = (int)$a['id'];
                $cm        = assetCategoryMeta($a['category']);
                $sm        = assetStatusMeta($a['status']);
                $stPillCls = $statusPillClassMap[$a['status']] ?? 'st-muted';
                $loanKey   = (string)($a['loan_status'] ?? 'none');
                $codeClean = trim((string)($a['asset_code'] ?? ''));
                if ($codeClean === '-' || $codeClean === '—') $codeClean = '';
                $locClean  = trim((string)($a['location'] ?? ''));
                if ($locClean === '-' || $locClean === '—') $locClean = '';
                $respClean = trim((string)($a['responsible_person'] ?? ''));
                if ($respClean === '-' || $respClean === '—') $respClean = '';
            ?>
            <div class="al-mob-card space-y-2.5">
                <div class="flex items-start gap-2.5">
                    <input type="checkbox" class="ast-row-cb mt-1" value="<?php echo $aid; ?>">
                    <span class="al-cat-tile" style="width:32px;height:32px;font-size:12px;" aria-hidden="true">
                        <i class="fa-solid <?php echo h($cm['icon']); ?>"></i>
                    </span>
                    <div class="flex-1 min-w-0">
                        <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $aid)); ?>" class="text-sm font-semibold fl-t-strong block truncate"><?php echo h($a['name']); ?></a>
                        <p class="text-xs fl-t-sub truncate">
                            <?php echo h($cm['label']); ?>
                            <?php if ($codeClean !== ''): ?> · <span class="font-mono pm-num"><?php echo h($codeClean); ?></span><?php endif; ?>
                        </p>
                    </div>
                    <span class="al-status-pill <?php echo h($stPillCls); ?>">
                        <span class="al-status-dot" aria-hidden="true"></span>
                        <span><?php echo h($sm['label']); ?></span>
                    </span>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2 text-xs fl-t-sub">
                    <div class="flex flex-wrap items-center gap-1.5 min-w-0">
                        <span class="al-dept-chip <?php echo empty($a['department_name']) ? 'is-unassigned' : ''; ?>">
                            <i class="fa-solid fa-sitemap text-[10px]"></i>
                            <span><?php echo h($a['department_name'] ?? 'ยังไม่ระบุแผนก'); ?></span>
                        </span>
                        <?php if ($locClean !== ''): ?>
                        <span class="fl-t-strong"><?php echo h($locClean); ?></span>
                        <?php endif; ?>
                        <?php if ($respClean !== ''): ?>
                        <span>· <?php echo h($respClean); ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($a['price'] !== null && (float)$a['price'] > 0): ?>
                    <strong class="fl-t-strong pm-num"><?php echo number_format((float)$a['price'], 2); ?> บ.</strong>
                    <?php endif; ?>
                </div>

                <?php if (isset($loanBadgeMap[$loanKey])): ?>
                <div>
                    <span class="al-micro-chip is-accent"><?php echo h($loanBadgeMap[$loanKey]['label']); ?></span>
                </div>
                <?php endif; ?>

                <div class="flex items-center justify-between gap-2 pt-2 border-t fl-bd">
                    <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $aid)); ?>" class="cc-btn cc-btn-ghost cc-btn-sm flex-1">
                        <i class="fa-solid fa-book-medical text-xs"></i> สมุดพก 360
                    </a>
                    <div class="al-actions-group">
                        <?php if ($canAssetManage): ?>
                        <a href="asset_form?action=edit&id=<?php echo $aid; ?>" class="al-act-btn" title="แก้ไข" aria-label="แก้ไข">
                            <i class="fa-solid fa-pen"></i>
                        </a>
                        <?php endif; ?>
                        <a href="asset_qr?id=<?php echo $aid; ?>" target="_blank" class="al-act-btn" title="พิมพ์ QR" aria-label="พิมพ์ QR">
                            <i class="fa-solid fa-qrcode"></i>
                        </a>
                        <?php if ($a['status'] !== 'จำหน่าย' && can('repair.repair.create')): ?>
                        <a href="repair?asset_id=<?php echo $aid; ?>" class="al-act-btn" title="แจ้งซ่อม" aria-label="แจ้งซ่อม">
                            <i class="fa-solid fa-screwdriver-wrench"></i>
                        </a>
                        <?php endif; ?>
                        <?php if ($canAssetManage && $a['status'] !== 'จำหน่าย'): ?>
                        <button type="button" class="delete-btn al-act-btn al-act-del"
                                title="ลบครุภัณฑ์" aria-label="ลบครุภัณฑ์"
                                data-asset-id="<?php echo $aid; ?>"
                                data-asset-name="<?php echo h($a['name']); ?>"
                                data-asset-code="<?php echo h($codeClean !== '' ? $codeClean : 'ไม่ระบุ'); ?>">
                            <i class="fa-solid fa-trash-can"></i>
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endforeach; endif; ?>
        </div>

        <!-- Band 5: Unified Card Footer Pagination -->
        <div class="al-ws-foot">
            <p class="text-xs fl-t-sub pm-num">
                <?php if ($total > 0): ?>
                แสดง <strong class="fl-t-strong"><?php echo number_format($showFrom); ?>–<?php echo number_format($showTo); ?></strong> จาก <strong class="fl-t-strong"><?php echo number_format($total); ?></strong> รายการ (หน้า <?php echo $page; ?> / <?php echo $total_pages; ?>)
                <?php else: ?>
                พบ 0 รายการ
                <?php endif; ?>
            </p>
            <?php if ($total_pages > 1): ?>
            <nav class="inline-flex flex-wrap items-center gap-1" aria-label="เปลี่ยนหน้าทะเบียนครุภัณฑ์">
                <?php $pageLink = fn(int $p): string => $buildFilterUrl(['page' => $p > 1 ? $p : '']); ?>
                <a href="<?php echo $page > 1 ? h($pageLink($page - 1)) : '#'; ?>"
                   class="al-page-btn <?php echo $page > 1 ? '' : 'is-disabled'; ?>" aria-label="หน้าก่อนหน้า">
                    <i class="fa-solid fa-chevron-left text-[10px]"></i>
                </a>
                <?php
                $startP = max(1, $page - 2);
                $endP   = min($total_pages, $page + 2);
                if ($startP > 1) {
                    echo '<a href="' . h($pageLink(1)) . '" class="al-page-btn pm-num">1</a>';
                    if ($startP > 2) { echo '<span class="px-1 text-xs fl-t-sub">...</span>'; }
                }
                for ($p = $startP; $p <= $endP; $p++):
                    $active = ($p === $page);
                ?>
                <a href="<?php echo h($pageLink($p)); ?>"
                   class="al-page-btn pm-num <?php echo $active ? 'is-active' : ''; ?>"
                   <?php echo $active ? 'aria-current="page"' : ''; ?>><?php echo $p; ?></a>
                <?php endfor; ?>
                <?php if ($endP < $total_pages) {
                    if ($endP < $total_pages - 1) { echo '<span class="px-1 text-xs fl-t-sub">...</span>'; }
                    echo '<a href="' . h($pageLink($total_pages)) . '" class="al-page-btn pm-num">' . $total_pages . '</a>';
                } ?>
                <a href="<?php echo $page < $total_pages ? h($pageLink($page + 1)) : '#'; ?>"
                   class="al-page-btn <?php echo $page < $total_pages ? '' : 'is-disabled'; ?>" aria-label="หน้าถัดไป">
                    <i class="fa-solid fa-chevron-right text-[10px]"></i>
                </a>
            </nav>
            <?php endif; ?>
        </div>
    </section>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Auto-submit filter dropdowns (หมวดครุภัณฑ์ / แผนก / สถานะ) for instant 1-click filtering
    var filterForm = document.getElementById('alFilterForm');
    if (filterForm) {
        filterForm.querySelectorAll('.al-auto-submit').forEach(function (sel) {
            sel.addEventListener('change', function () {
                filterForm.submit();
            });
        });
    }

    var deleteBtns = document.querySelectorAll('.delete-btn');
    var form = document.getElementById('delete-form');
    var idInput = document.getElementById('delete-form-id');
    if (form && idInput) {
        deleteBtns.forEach(function (btn) {
            btn.addEventListener('click', async function (e) {
                e.preventDefault();
                var id = btn.getAttribute('data-asset-id');
                var name = btn.getAttribute('data-asset-name') || '';
                var code = btn.getAttribute('data-asset-code') || 'ไม่ระบุ';
                var ok = await window.pmConfirm(
                    'คุณแน่ใจว่าต้องการลบครุภัณฑ์ "' + name + '" (เลขครุภัณฑ์: ' + code + ')?',
                    { title: 'ยืนยันการลบ', confirmText: 'ลบข้อมูล', cancelText: 'ยกเลิก', danger: true }
                );
                if (ok) {
                    idInput.value = id;
                    form.submit();
                }
            });
        });
    }

    var checkAll = document.getElementById('astCheckAllPage');
    var batchBar = document.getElementById('astBatchBar');
    var batchCnt = document.getElementById('astBatchCount');
    var qrBtn    = document.getElementById('astBatchQrBtn');
    var trnBtn   = document.getElementById('astBatchTransferBtn');
    var clrBtn   = document.getElementById('astBatchClearBtn');

    function selectedIds() {
        var set = {};
        document.querySelectorAll('.ast-row-cb:checked').forEach(function (cb) { set[cb.value] = true; });
        return Object.keys(set);
    }

    function syncBatchUi() {
        var ids = selectedIds();
        document.querySelectorAll('.al-table tbody tr').forEach(function (tr) {
            var cb = tr.querySelector('.ast-row-cb');
            if (cb) tr.classList.toggle('is-checked', cb.checked);
        });
        if (!batchBar || !batchCnt) { return; }
        batchCnt.textContent = String(ids.length);
        var hide = (ids.length === 0);
        batchBar.hidden = hide;
        batchBar.classList.toggle('hidden', hide);
    }

    document.querySelectorAll('.ast-row-cb').forEach(function (cb) {
        cb.addEventListener('change', function () {
            document.querySelectorAll('.ast-row-cb[value="' + cb.value + '"]').forEach(function (peer) {
                peer.checked = cb.checked;
            });
            syncBatchUi();
        });
    });

    if (checkAll) {
        checkAll.addEventListener('change', function () {
            document.querySelectorAll('.ast-row-cb').forEach(function (cb) { cb.checked = checkAll.checked; });
            syncBatchUi();
        });
    }

    if (clrBtn) {
        clrBtn.addEventListener('click', function () {
            if (checkAll) { checkAll.checked = false; }
            document.querySelectorAll('.ast-row-cb').forEach(function (cb) { cb.checked = false; });
            syncBatchUi();
        });
    }

    if (qrBtn) {
        qrBtn.addEventListener('click', function () {
            var ids = selectedIds();
            if (ids.length === 0) { return; }
            window.open('asset_qr?ids=' + encodeURIComponent(ids.join(',')), '_blank');
        });
    }

    if (trnBtn) {
        trnBtn.addEventListener('click', function () {
            var ids = selectedIds();
            if (ids.length === 0) { return; }
            window.location.href = '<?php echo h(publicUrl('pm/asset/transfer')); ?>?ids=' + encodeURIComponent(ids.join(','));
        });
    }
});
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
