<?php
// =============================================================================
// public/repair_list.php — โต๊ะปฏิบัติการงานช่างแบบครบวงจร (Technician Closed-Loop Workbench)
// รองรับ: งานค้างไม่หล่นข้ามเดือน | สลับโหมด ตาราง / Kanban | ไทม์ไลน์ + รูปแนบ | 3 ถังต้นทุน + Cost Guard ประกัน/MA
// กฎเหล็ก: 0 Unicode Emojis — ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM Semantic Tokens
// =============================================================================
$pageTitle = 'โต๊ะปฏิบัติการงานซ่อม (Technician Workbench)';
require_once __DIR__ . '/../src/init.php';

requirePermission('repair.repair.manage');

require_once __DIR__ . '/../src/modules/repairs/repairs.php';
require_once __DIR__ . '/../src/modules/shared/attachments.php';

function rlEsc(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$currentUserId = (int)$_SESSION['user_id'];
$canReqParts   = can('inventory.requisition.create');

// =============================================================================
// AJAX: ดึงข้อมูลใบงานซ่อมครบชุดสำหรับเปิดใน Drawer (<dialog>)
// =============================================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'detail') {
    header('Content-Type: application/json; charset=UTF-8');
    $rid = (int)($_GET['id'] ?? 0);
    $row = $rid > 0 ? repairGet($rid) : null;
    if ($row === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'ไม่พบใบแจ้งซ่อม'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['ok' => true, 'repair' => $row], JSON_UNESCAPED_UNICODE);
    exit;
}

$_validDate = function (?string $d): ?string {
    if (!$d) return null;
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return ($dt && $dt->format('Y-m-d') === $d) ? $d : null;
};

$validStatuses  = repairStatuses(true);
$validUrgencies = ['ปกติ', 'ด่วน', 'ด่วนมาก'];
$validTypes     = ['asset', 'facility', 'it_service', 'pm_followup'];

// โหมดขอบเขตเริ่มต้น: 'backlog' (งานค้างทั้งหมดไม่จำกัดเดือน + งานที่แจ้งในเดือนนี้) เพื่อไม่ให้งานค้างข้ามเดือนหาย
$scope       = in_array($_GET['scope'] ?? '', ['backlog', 'mine', 'sla', 'daterange'], true) ? $_GET['scope'] : 'backlog';
$viewMode    = ($_GET['view'] ?? 'table') === 'kanban' ? 'kanban' : 'table';
$dateFromGet = $_validDate($_GET['date_from'] ?? ($_GET['start_date'] ?? null));
$dateToGet   = $_validDate($_GET['date_to']   ?? ($_GET['end_date'] ?? null));
if ($dateFromGet !== null || $dateToGet !== null) {
    if (($_GET['scope'] ?? '') === '') {
        $scope = 'daterange';
    }
}
$dateFrom = $dateFromGet ?: date('Y-m-01');
$dateTo   = $dateToGet   ?: date('Y-m-t');
if ($dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

$statusFilter = (($_GET['status'] ?? '') === 'open' || in_array($_GET['status'] ?? '', $validStatuses, true))
    ? $_GET['status'] : 'all';
$urgencyFilter = in_array($_GET['urgency'] ?? '', $validUrgencies, true) ? $_GET['urgency'] : 'all';
$typeFilter    = in_array($_GET['type'] ?? '', $validTypes, true) ? $_GET['type'] : 'all';
$deptFilter    = isset($_GET['dept']) && ctype_digit((string)$_GET['dept']) ? (int)$_GET['dept'] : 0;
$search        = trim((string)($_GET['q'] ?? ''));

$buildSelfUrl = function (array $overrides = []) use ($scope, $viewMode, $dateFrom, $dateTo, $statusFilter, $urgencyFilter, $typeFilter, $deptFilter, $search): string {
    $base = [
        'scope'     => $scope !== 'backlog' ? $scope : '',
        'view'      => $viewMode !== 'table' ? $viewMode : '',
        'date_from' => $scope === 'daterange' ? $dateFrom : '',
        'date_to'   => $scope === 'daterange' ? $dateTo : '',
        'status'    => $statusFilter !== 'all' ? $statusFilter : '',
        'urgency'   => $urgencyFilter !== 'all' ? $urgencyFilter : '',
        'type'      => $typeFilter !== 'all' ? $typeFilter : '',
        'dept'      => $deptFilter > 0 ? $deptFilter : '',
        'q'         => $search,
    ];
    $merged = array_merge($base, $overrides);
    $clean  = array_filter($merged, fn($v) => $v !== '' && $v !== null && $v !== 0);
    return 'repair_list' . ($clean ? ('?' . http_build_query($clean)) : '');
};

// =============================================================================
// POST: อัปเดตสถานะ มอบหมายช่าง บันทึก 3 ถังต้นทุน + แนบรูป/ใบส่งของหลังซ่อม
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    if (!verifyCsrfToken()) {
        $_SESSION['error'] = 'Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่';
        header('Location: ' . $buildSelfUrl());
        exit;
    }

    $repairId = (int)($_POST['repair_id'] ?? 0);
    $oldRow   = $repairId > 0 ? repairGet($repairId) : null;

    try {
        if ($oldRow === null) {
            throw new InvalidArgumentException('ไม่พบใบแจ้งซ่อมที่ต้องการอัปเดต');
        }

        updateRepairStatus($repairId, [
            'status'                         => $_POST['status'] ?? '',
            'assigned_user_id'               => !empty($_POST['assigned_user_id']) ? (int)$_POST['assigned_user_id'] : null,
            'assigned_to'                    => trim((string)($_POST['assigned_to'] ?? '')),
            'vendor_id'                      => !empty($_POST['vendor_id']) ? (int)$_POST['vendor_id'] : null,
            'external_vendor'                => trim((string)($_POST['external_vendor'] ?? '')),
            'is_warranty_claim'              => !empty($_POST['is_warranty_claim']) ? 1 : 0,
            'confirm_override_warranty_cost' => !empty($_POST['confirm_override_warranty_cost']) ? 1 : 0,
            'estimated_cost'                 => $_POST['estimated_cost'] ?? '',
            'external_labor_cost'            => $_POST['external_labor_cost'] ?? '',
            'external_parts_cost'            => $_POST['external_parts_cost'] ?? '',
            'root_cause'                     => trim((string)($_POST['root_cause'] ?? '')),
            'repair_notes'                   => trim((string)($_POST['repair_notes'] ?? '')),
            'timeline_note'                  => trim((string)($_POST['timeline_note'] ?? '')),
        ], $currentUserId);

        if (!empty($_FILES['tech_attachment']) && (int)($_FILES['tech_attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            attachFile('repair', $repairId, $_FILES['tech_attachment'], $currentUserId);
        }

        $newRow = repairGet($repairId);
        if ($newRow !== null && $oldRow['status'] !== $newRow['status'] && function_exists('sendRepairStatusUpdate')) {
            try {
                sendRepairStatusUpdate($newRow, $oldRow['status']);
            } catch (Throwable $ne) {
                error_log('Status update notification error: ' . $ne->getMessage());
            }
        }

        $docLabel = $newRow['doc_no'] ?: ('#R' . str_pad((string)$repairId, 4, '0', STR_PAD_LEFT));
        $_SESSION['success'] = "บันทึกผลการดำเนินงาน {$docLabel} (สถานะ: {$newRow['status']}) เรียบร้อยแล้ว";
    } catch (PDOException $e) {
        error_log('repair_list update error: ' . $e->getMessage());
        $_SESSION['error'] = 'เกิดข้อผิดพลาดในฐานข้อมูล กรุณาลองใหม่อีกครั้ง';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['error'] = $e->getMessage();
    }

    header('Location: ' . $buildSelfUrl());
    exit;
}

// =============================================================================
// ดึงรายการงานซ่อมแบบ Zero N+1 ผ่าน repairList()
// =============================================================================
$listFilters = [
    'status'           => $statusFilter !== 'all' ? $statusFilter : null,
    'repair_type'      => $typeFilter !== 'all' ? $typeFilter : null,
    'urgency'          => $urgencyFilter !== 'all' ? $urgencyFilter : null,
    'department_id'    => $deptFilter > 0 ? $deptFilter : null,
    'assigned_user_id' => $scope === 'mine' ? $currentUserId : null,
    'date_from'        => $scope === 'daterange' ? $dateFrom : null,
    'date_to'          => $scope === 'daterange' ? $dateTo : null,
    'search'           => $search !== '' ? $search : null,
];

$rawList = repairList($listFilters);

// กรองตาม scope พิเศษ (backlog: งานค้างทุกเดือน + งานที่ปิดในเดือนนี้ / sla: งานค้างเกิน SLA หรือกระทบผู้ป่วยวิกฤต)
$thisMonthPrefix = date('Y-m');
$filteredRepairs = array_values(array_filter($rawList, function (array $r) use ($scope, $statusFilter, $thisMonthPrefix): bool {
    $isClosed = in_array($r['status'], ['ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก'], true);
    if ($scope === 'backlog' && $statusFilter === 'all') {
        if (!$isClosed) return true;
        $refDate = (string)($r['completed_at'] ?: $r['created_at']);
        return strncmp($refDate, $thisMonthPrefix, 7) === 0;
    }
    if ($scope === 'sla') {
        if ($isClosed) return false;
        $hrs = (int)($r['age_hours'] ?? 0);
        $breached = ($r['urgency'] === 'ด่วนมาก' && $hrs > 4)
            || ($r['urgency'] === 'ด่วน' && $hrs > 24)
            || ($r['urgency'] === 'ปกติ' && $hrs > 72);
        return $breached || ($r['clinical_impact'] ?? '') === 'patient_critical';
    }
    return true;
}));

// นับจำนวนต่อสถานะสำหรับแถบแท็บ
$statusCounts = [];
foreach ($validStatuses as $st) {
    $statusCounts[$st] = 0;
}
$allForCounts = repairList([
    'date_from' => $scope === 'daterange' ? $dateFrom : null,
    'date_to'   => $scope === 'daterange' ? $dateTo : null,
]);
foreach ($allForCounts as $cr) {
    $st = (string)$cr['status'];
    if ($scope === 'backlog' && in_array($st, ['ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก'], true)) {
        $refDate = (string)($cr['completed_at'] ?: $cr['created_at']);
        if (strncmp($refDate, $thisMonthPrefix, 7) !== 0) {
            continue;
        }
    }
    $statusCounts[$st] = ($statusCounts[$st] ?? 0) + 1;
}

$slaMetrics = repairSlaAndMttrMetrics($scope === 'daterange' ? ['date_from' => $dateFrom, 'date_to' => $dateTo] : []);

// ข้อมูลช่าง/ผู้รับผิดชอบ และทะเบียนผู้ขายสำหรับ Drawer
$techUsers = $pdo->query("
    SELECT id, fullname, position FROM users
    WHERE status = 'active' ORDER BY fullname ASC
")->fetchAll(PDO::FETCH_ASSOC);

$vendors = $pdo->query("
    SELECT id, vendor_code, name, phone FROM vendors
    WHERE is_active = 1 ORDER BY name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$departments = getActiveDepartments();

$perPage     = 25;
$totalItems  = count($filteredRepairs);
$totalPages  = max(1, (int)ceil($totalItems / $perPage));
$currentPage = min($totalPages, max(1, (int)($_GET['page'] ?? 1)));
$pagedItems  = $viewMode === 'kanban'
    ? array_slice($filteredRepairs, 0, 120)
    : array_slice($filteredRepairs, ($currentPage - 1) * $perPage, $perPage);

$repairToneMap = [
    'รอดำเนินการ'  => 'fl-tone-warn',
    'รับงานแล้ว'   => 'fl-tone-info',
    'กำลังซ่อม'    => 'fl-tone-brand',
    'รออะไหล่'     => 'fl-tone-warn',
    'ส่งต่อภายนอก' => 'fl-tone-info',
    'รอตรวจรับงาน' => 'fl-tone-info',
    'ซ่อมเสร็จ'    => 'fl-tone-ok',
    'ซ่อมไม่ได้'   => 'fl-tone-bad',
    'ยกเลิก'       => 'fl-tone-neutral',
];
$urgencyToneMap = [
    'ปกติ'    => 'fl-tone-ok',
    'ด่วน'    => 'fl-tone-warn',
    'ด่วนมาก' => 'fl-tone-bad',
];
$typeLabelMap = [
    'asset'       => 'ครุภัณฑ์',
    'facility'    => 'อาคาร/สาธารณูปโภค',
    'it_service'  => 'บริการ IT',
    'pm_followup' => 'ต่อเนื่องจาก PM/สอบเทียบ',
];

$flashSuccess = $_SESSION['success'] ?? '';
$flashError   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

include __DIR__ . '/../src/header.php';
?>

<style>
.rl-page {
    --fl-accent: var(--from);
    --fl-accent-2: var(--to);
    --fl-surface: var(--surface);
    --fl-sunken: var(--sunken);
    --fl-border: var(--border);
    --fl-text: var(--ink-strong);
    --fl-text-body: var(--ink);
    --fl-text-sub: var(--ink-subtle);
}

.rl-ne-arrow {
    display: inline-block;
    transform: rotate(-45deg);
    font-size: 11px;
    transition: transform 0.18s ease;
}

/* Header & Uniform Action Toolbar */
.rl-hdr-bar {
    display: flex;
    flex-direction: column;
    gap: 14px;
}
@media (min-width: 1080px) {
    .rl-hdr-bar {
        flex-direction: row;
        align-items: center;
        justify-content: space-between;
    }
}
.rl-tool-btn {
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
.rl-tool-btn:hover {
    background: color-mix(in srgb, var(--fl-sunken) 65%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    color: var(--fl-text);
}
.rl-tool-btn.is-primary {
    border-color: transparent;
    background: linear-gradient(130deg, var(--fl-accent), var(--fl-accent-2));
    color: var(--on-grad, #FFFFFF);
    box-shadow: var(--brand-shadow);
}
.rl-tool-btn.is-primary:hover {
    filter: brightness(1.04);
    transform: translateY(-0.5px);
}

/* 1) Top 4-Card Seamless Executive Bento KPI Strip */
.rl-kpi-bento {
    border-radius: 22px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
    overflow: hidden;
    display: grid;
    grid-template-columns: 1fr;
}
@media (min-width: 600px) {
    .rl-kpi-bento { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (min-width: 1120px) {
    .rl-kpi-bento { grid-template-columns: repeat(4, minmax(0, 1fr)); }
}
.rl-kpi-cell {
    position: relative;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 24px;
    min-height: 142px;
    padding: 20px 24px;
    background: var(--fl-surface);
    color: var(--fl-text);
    text-decoration: none;
    border-bottom: 1px solid var(--fl-border);
    transition: background-color 0.18s ease;
}
.rl-kpi-cell:last-child { border-bottom: 0; }
@media (min-width: 600px) and (max-width: 1119px) {
    .rl-kpi-cell:nth-child(odd) { border-right: 1px solid var(--fl-border); }
    .rl-kpi-cell:nth-child(n+3) { border-bottom: 0; }
}
@media (min-width: 1120px) {
    .rl-kpi-cell {
        border-bottom: 0;
        border-right: 1px solid var(--fl-border);
    }
    .rl-kpi-cell:last-child { border-right: 0; }
}
@media (max-width: 480px) {
    .rl-kpi-cell { padding: 18px 16px; }
}
a.rl-kpi-cell:hover:not(.is-hero) {
    background: color-mix(in srgb, var(--fl-sunken) 46%, var(--fl-surface));
}
a.rl-kpi-cell:hover .rl-ne-arrow {
    transform: rotate(-45deg) translate(1.5px, -1.5px);
}
.rl-kpi-cell.is-hero {
    background:
        radial-gradient(125% 115% at 96% 100%, color-mix(in srgb, var(--fl-accent) 26%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 12%, transparent) 48%, transparent 80%),
        linear-gradient(145deg, var(--fl-surface) 14%, color-mix(in srgb, var(--t-brand) 78%, var(--fl-surface)) 100%);
}
.dark .rl-kpi-cell.is-hero {
    background:
        radial-gradient(130% 120% at 96% 100%, color-mix(in srgb, var(--fl-accent) 46%, transparent) 0%, color-mix(in srgb, var(--fl-accent-2) 22%, transparent) 50%, transparent 82%),
        linear-gradient(148deg, var(--fl-surface) 10%, color-mix(in srgb, var(--fl-accent) 25%, var(--fl-surface)) 100%);
}
.rl-kpi-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.rl-kpi-title {
    font-size: 13px;
    font-weight: 500;
    color: var(--fl-text-body);
}
.rl-kpi-cell.is-hero .rl-kpi-title {
    color: var(--fl-text);
    font-weight: 600;
}
.rl-arrow-circle {
    width: 34px;
    height: 34px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    border: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 52%, var(--fl-surface));
    color: var(--fl-text);
    transition: background-color 0.16s ease, border-color 0.16s ease;
}
a.rl-kpi-cell:hover .rl-arrow-circle:not(.is-solid) {
    border-color: color-mix(in srgb, var(--fl-accent) 45%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-accent) 12%, var(--fl-surface));
}
.rl-arrow-circle.is-solid {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
    box-shadow: 0 6px 16px -6px rgba(0, 0, 0, 0.28);
}
.rl-kpi-metric {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 8px 10px;
}
.rl-kpi-num {
    font-size: 40px;
    font-weight: 600;
    line-height: 1;
    letter-spacing: -0.035em;
    color: var(--fl-text);
}
.rl-kpi-sub {
    font-size: 12px;
    font-weight: 500;
    color: var(--fl-text-sub);
    line-height: 1.3;
}
.rl-kpi-cell.is-hero .rl-kpi-sub {
    color: var(--fl-text-body);
}

/* 2) Unified Executive Workspace Card */
.rl-workspace-card {
    border-radius: 20px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
    overflow: hidden;
}
.rl-ws-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px 16px;
    padding: 14px 20px;
    border-bottom: 1px solid var(--fl-border);
    background: var(--fl-surface);
}
.rl-ws-filters {
    padding: 14px 20px;
    border-bottom: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 32%, var(--fl-surface));
}
.rl-filter-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 10px;
    align-items: end;
}
@media (min-width: 640px) {
    .rl-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .rl-filter-search-col { grid-column: span 2 / span 2; }
}
@media (min-width: 1120px) {
    .rl-filter-grid {
        grid-template-columns: minmax(240px, 2.1fr) minmax(150px, 1fr) minmax(140px, 0.95fr) minmax(165px, 1.1fr) auto;
    }
    .rl-filter-search-col { grid-column: span 1 / span 1; }
}
.rl-field-lbl {
    display: block;
    margin-bottom: 4px;
    font-size: 11.5px;
    font-weight: 600;
    color: var(--fl-text-sub);
}
.rl-search-wrap { position: relative; }
.rl-search-wrap > i {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    font-size: 12.5px;
    color: var(--fl-text-sub);
    pointer-events: none;
}
.rl-search-wrap .cc-input { padding-left: 34px; }
.rl-reset-btn {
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
.rl-reset-btn:hover {
    background: var(--fl-sunken);
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    color: var(--fl-text);
}

.rl-ws-pills {
    padding: 12px 20px;
    border-bottom: 1px solid var(--fl-border);
    background: var(--fl-surface);
}
@media (max-width: 480px) {
    .rl-ws-top,
    .rl-ws-filters,
    .rl-ws-pills,
    .rl-ws-foot {
        padding-left: 14px;
        padding-right: 14px;
    }
}

/* Scrollbar-Free Executive Status Pill Strip */
.rl-pill-strip {
    display: flex;
    align-items: center;
    gap: 7px;
    overflow-x: auto;
    max-width: 100%;
    padding: 1px;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: none;
    -ms-overflow-style: none;
}
.rl-pill-strip::-webkit-scrollbar {
    display: none;
    width: 0;
    height: 0;
}
@media (min-width: 1220px) {
    .rl-pill-strip {
        flex-wrap: wrap;
        overflow-x: visible;
    }
}
.rl-status-pill {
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
.rl-status-pill:hover:not(.is-active) {
    border-color: color-mix(in srgb, var(--fl-accent) 45%, var(--fl-border));
    background: color-mix(in srgb, var(--fl-sunken) 58%, transparent);
    color: var(--fl-text);
}
.rl-status-badge {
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
.dark .rl-status-badge {
    background: var(--fl-text);
    color: var(--page);
}
.rl-status-pill.is-active {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
    font-weight: 600;
    box-shadow: 0 6px 16px -8px rgba(0, 0, 0, 0.30);
}
.rl-status-pill.is-active .rl-status-badge {
    background: var(--fl-surface);
    color: var(--fl-text);
}
.dark .rl-status-pill.is-active .rl-status-badge {
    background: var(--page);
    color: var(--fl-text);
}

/* Calm Executive Row Action Buttons (Replaces 25 Heavy Solid Teal Buttons) */
.rl-actions-group {
    display: inline-flex;
    align-items: center;
    justify-content: flex-end;
    gap: 5px;
}
.rl-row-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 32px;
    padding: 0 11px;
    border-radius: 9px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    color: var(--fl-text);
    font-size: 12px;
    font-weight: 600;
    font-family: inherit;
    cursor: pointer;
    white-space: nowrap;
    transition: background-color 0.14s ease, border-color 0.14s ease, color 0.14s ease;
}
.rl-row-btn:hover {
    background: color-mix(in srgb, var(--fl-accent) 12%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--fl-accent) 45%, var(--fl-border));
    color: var(--heading, var(--fl-text));
}
.rl-icon-btn {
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
    flex-shrink: 0;
    transition: background-color 0.14s ease, border-color 0.14s ease, color 0.14s ease;
}
.rl-icon-btn:hover {
    background: color-mix(in srgb, var(--fl-accent) 12%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--fl-accent) 45%, var(--fl-border));
    color: var(--heading, var(--fl-text));
}

/* Mobile Ticket Cards (< 768px) */
.rl-mob-wrap {
    padding: 12px;
}
.rl-mob-card {
    border-radius: 15px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    padding: 14px 15px;
    min-width: 0;
}
.rl-mob-card + .rl-mob-card {
    margin-top: 10px;
}
.rl-code-pill {
    display: inline-flex;
    align-items: center;
    padding: 2px 8px;
    border-radius: 7px;
    border: 1px solid color-mix(in srgb, var(--fl-border) 85%, transparent);
    background: color-mix(in srgb, var(--fl-sunken) 65%, var(--fl-surface));
    color: var(--fl-text);
    font-size: 11.5px;
    font-weight: 700;
    white-space: nowrap;
}
.rl-mob-symptom {
    margin-top: 8px;
    padding: 9px 11px;
    border-radius: 11px;
    border: 1px solid color-mix(in srgb, var(--fl-border) 72%, transparent);
    background: color-mix(in srgb, var(--fl-sunken) 52%, var(--fl-surface));
    color: var(--fl-text-body);
    font-size: 12.5px;
    line-height: 1.5;
    word-break: break-word;
    overflow-wrap: anywhere;
}
.rl-mob-iconbtn {
    width: 34px;
    height: 34px;
    border-radius: 10px;
    border: 1px solid var(--fl-border);
    background: var(--fl-surface);
    color: var(--fl-text-body);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    text-decoration: none;
    flex-shrink: 0;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}
.rl-mob-iconbtn:hover {
    background: color-mix(in srgb, var(--fl-accent) 12%, var(--fl-surface));
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    color: var(--fl-text);
}

/* Card Footer Pagination */
.rl-ws-foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px 16px;
    padding: 13px 20px;
    border-top: 1px solid var(--fl-border);
    background: color-mix(in srgb, var(--fl-sunken) 28%, var(--fl-surface));
}
.rl-page-btn {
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
.rl-page-btn:hover:not(.is-active):not(.is-disabled) {
    background: var(--fl-sunken);
    border-color: color-mix(in srgb, var(--fl-accent) 42%, var(--fl-border));
    color: var(--fl-text);
}
.rl-page-btn.is-active {
    background: var(--fl-text);
    border-color: var(--fl-text);
    color: var(--fl-surface);
}
.rl-page-btn.is-disabled {
    opacity: 0.38;
    pointer-events: none;
}

@media (max-width: 480px) {
    #drwActionForm {
        padding: 12px !important;
    }
}

.rl-kanban { display: grid; grid-template-columns: repeat(1, minmax(0, 1fr)); gap: 12px; align-items: start; }
@media (min-width: 768px) { .rl-kanban { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (min-width: 1280px) { .rl-kanban { grid-template-columns: repeat(6, minmax(0, 1fr)); } }
.rl-kcol { background: var(--sunken); border: 1px solid var(--border); border-radius: 14px; padding: 10px; min-height: 220px; }
.rl-kcard {
    background: var(--surface); border: 1px solid var(--border); border-radius: 11px;
    padding: 10px; cursor: pointer; transition: transform .12s ease, box-shadow .12s ease, border-color .12s ease;
}
.rl-kcard:hover { transform: translateY(-1px); border-color: var(--from); box-shadow: var(--shadow-hover); }
.rl-tl-list { padding-left: 18px; padding-top: 4px; padding-bottom: 4px; }
.rl-tl-item { position: relative; padding-left: 16px; padding-bottom: 14px; border-left: 2px solid var(--border); line-height: 1.5; }
.rl-tl-item:last-child { border-left-color: transparent; padding-bottom: 2px; }
.rl-tl-dot {
    position: absolute; left: -6px; top: 4px; width: 10px; height: 10px;
    border-radius: 999px; background: var(--from); box-shadow: 0 0 0 3px var(--surface);
}
#drwSummaryBox {
    padding: 14px 16px;
    line-height: 1.65;
    overflow: visible;
    word-break: break-word;
}
.rl-portal-pop {
    position: fixed; z-index: 99999; background: var(--surface);
    border: 1px solid var(--border-strong, var(--border)); border-radius: 12px;
    box-shadow: var(--shadow-hover, 0 16px 36px rgba(15,23,42,.2));
    overflow-y: auto; max-height: 240px;
}
.rl-portal-pop[hidden] { display: none !important; }
.rl-combo-opt { padding: 8px 12px; cursor: pointer; border-bottom: 1px solid var(--border); font-size: 12.5px; }
.rl-combo-opt:last-child { border-bottom: 0; }
.rl-combo-opt:hover, .rl-combo-opt.is-active { background: var(--t-brand); }
</style>

<div class="pm-th rl-page max-w-7xl mx-auto space-y-4">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม'],
        ['label' => 'โต๊ะปฏิบัติการงานซ่อม'],
    ]); ?>

    <!-- Header & Cohesive Action Toolbar -->
    <div class="rl-hdr-bar">
        <div>
            <h1 class="text-xl font-bold fl-t-strong tracking-tight" style="margin:0;">โต๊ะปฏิบัติการงานซ่อม (Technician Workbench)</h1>
            <p class="text-xs fl-t-sub mt-1">
                แสดง <strong class="fl-t-strong pm-num"><?php echo number_format($totalItems); ?></strong> รายการ · โหมดเริ่มต้นรวมงานค้างทุกเดือนไม่ให้ตกหล่น
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <div class="fl-segmented" role="tablist" aria-label="รูปแบบมุมมอง">
                <a href="<?php echo rlEsc($buildSelfUrl(['view' => 'table'])); ?>" class="<?php echo $viewMode === 'table' ? 'fl-on' : ''; ?>">
                    <i class="fa-solid fa-table-list text-xs" aria-hidden="true"></i> ตาราง
                </a>
                <a href="<?php echo rlEsc($buildSelfUrl(['view' => 'kanban'])); ?>" class="<?php echo $viewMode === 'kanban' ? 'fl-on' : ''; ?>">
                    <i class="fa-solid fa-table-columns text-xs" aria-hidden="true"></i> Kanban บอร์ดช่าง
                </a>
            </div>
            <a href="repair_cost_report?export=csv" class="rl-tool-btn">
                <i class="fa-solid fa-file-csv text-xs" aria-hidden="true"></i>
                <span>ส่งออก TCO CSV</span>
            </a>
            <a href="repair" class="rl-tool-btn is-primary">
                <i class="fa-solid fa-plus text-xs" aria-hidden="true"></i>
                <span>เปิดใบแจ้งซ่อม</span>
            </a>
        </div>
    </div>

    <?php if ($flashSuccess !== '') echo renderFlash('ok', $flashSuccess); ?>
    <?php if ($flashError !== '') echo renderFlash('bad', $flashError); ?>

    <!-- 1) Top 4-Card Seamless Executive Bento KPI Strip -->
    <?php
    $mttrStr = (float)$slaMetrics['avg_mttr_hours'] > 0
        ? (number_format((float)$slaMetrics['avg_mttr_hours'], 1) . ' ชม.')
        : '-';
    $mttaStr = number_format((float)$slaMetrics['avg_mtta_hours'], 1) . ' ชม.';
    $satStr  = (float)$slaMetrics['avg_satisfaction_score'] > 0
        ? (number_format((float)$slaMetrics['avg_satisfaction_score'], 2) . '/5')
        : 'รอผลประเมิน';
    $rlTopKpis = [
        [
            'hero'  => true,
            'title' => 'รอรับงานใหม่',
            'value' => number_format((int)$slaMetrics['pending_new_count']),
            'sub'   => 'กำลังดำเนินการ ' . number_format((int)$slaMetrics['in_progress_count']) . ' งาน',
            'href'  => $buildSelfUrl(['scope' => 'backlog', 'status' => 'รอดำเนินการ', 'page' => '']),
        ],
        [
            'hero'  => false,
            'title' => 'เกิน SLA / วิกฤตผู้ป่วย',
            'value' => number_format((int)$slaMetrics['open_sla_breached_count']),
            'sub'   => 'วิกฤตผู้ป่วย ' . number_format((int)$slaMetrics['open_critical_count']) . ' · SLA ผ่าน ' . number_format((float)$slaMetrics['sla_pass_percent'], 1) . '%',
            'href'  => $buildSelfUrl(['scope' => 'sla', 'status' => 'all', 'page' => '']),
        ],
        [
            'hero'  => false,
            'title' => 'รอผู้แจ้งตรวจรับคืน',
            'value' => number_format((int)$slaMetrics['waiting_handover_count']),
            'sub'   => 'ซ่อมเสร็จสะสม ' . number_format((int)$slaMetrics['completed_count']) . ' งาน',
            'href'  => $buildSelfUrl(['scope' => 'backlog', 'status' => 'รอตรวจรับงาน', 'page' => '']),
        ],
        [
            'hero'  => false,
            'title' => 'เวลาซ่อมเสร็จเฉลี่ย (MTTR)',
            'value' => $mttrStr,
            'sub'   => 'รับงาน MTTA ' . $mttaStr . ' · ' . $satStr,
            'href'  => 'repair_cost_report',
        ],
    ];
    $hasActiveFilter = ($scope !== 'backlog' || $statusFilter !== 'all' || $urgencyFilter !== 'all' || $typeFilter !== 'all' || $deptFilter > 0 || $search !== '');
    $rlShowFrom = $totalItems > 0 ? (($currentPage - 1) * $perPage + 1) : 0;
    $rlShowTo   = min($totalItems, ($currentPage - 1) * $perPage + count($pagedItems));
    ?>
    <section class="rl-kpi-bento" aria-label="ตัวชี้วัดงานซ่อมและ SLA">
        <?php foreach ($rlTopKpis as $kpi):
            $kCls = 'rl-kpi-cell' . ($kpi['hero'] ? ' is-hero' : '');
        ?>
        <a href="<?php echo rlEsc($kpi['href']); ?>" class="<?php echo $kCls; ?>">
            <div class="rl-kpi-top">
                <span class="rl-kpi-title"><?php echo rlEsc($kpi['title']); ?></span>
                <span class="rl-arrow-circle<?php echo $kpi['hero'] ? ' is-solid' : ''; ?>" aria-hidden="true">
                    <i class="fa-solid fa-arrow-right rl-ne-arrow"></i>
                </span>
            </div>
            <div class="rl-kpi-metric">
                <strong class="rl-kpi-num pm-num"><?php echo rlEsc($kpi['value']); ?></strong>
                <span class="rl-kpi-sub pm-num"><?php echo rlEsc($kpi['sub']); ?></span>
            </div>
        </a>
        <?php endforeach; ?>
    </section>

    <!-- 2) Unified Executive Workspace Card (Scope + Filters + Status Pills + Table/Kanban + Pagination) -->
    <section class="rl-workspace-card" aria-label="ตารางจัดการใบงานซ่อมและตัวกรอง">
        <!-- Band 1: Quick Scope Strip + Result Count -->
        <div class="rl-ws-top">
            <div class="fl-segmented overflow-x-auto" style="max-width: 100%;">
                <a href="<?php echo rlEsc($buildSelfUrl(['scope' => 'backlog', 'page' => ''])); ?>" class="whitespace-nowrap <?php echo $scope === 'backlog' ? 'fl-on' : ''; ?>">
                    <i class="fa-solid fa-inbox text-xs" aria-hidden="true"></i> งานค้างทุกเดือน + เดือนนี้
                </a>
                <a href="<?php echo rlEsc($buildSelfUrl(['scope' => 'mine', 'page' => ''])); ?>" class="whitespace-nowrap <?php echo $scope === 'mine' ? 'fl-on' : ''; ?>">
                    <i class="fa-solid fa-user-gear text-xs" aria-hidden="true"></i> งานที่มอบหมายฉัน
                </a>
                <a href="<?php echo rlEsc($buildSelfUrl(['scope' => 'sla', 'page' => ''])); ?>" class="whitespace-nowrap <?php echo $scope === 'sla' ? 'fl-on' : ''; ?>">
                    <i class="fa-solid fa-triangle-exclamation text-xs" aria-hidden="true"></i> เกิน SLA / กระทบผู้ป่วย
                </a>
                <a href="<?php echo rlEsc($buildSelfUrl(['scope' => 'daterange', 'page' => ''])); ?>" class="whitespace-nowrap <?php echo $scope === 'daterange' ? 'fl-on' : ''; ?>">
                    <i class="fa-solid fa-calendar-days text-xs" aria-hidden="true"></i> กรองตามช่วงวันที่
                </a>
            </div>
            <div class="flex items-center gap-2 text-xs fl-t-sub pm-num shrink-0">
                <span>พบ <strong class="fl-t-strong"><?php echo number_format($totalItems); ?></strong> รายการ · หน้า <?php echo $currentPage; ?>/<?php echo max(1, $totalPages); ?></span>
                <?php if ($hasActiveFilter): ?>
                <a href="repair_list?view=<?php echo rlEsc($viewMode); ?>" class="font-semibold fl-t-brand hover:underline">ล้างตัวกรอง</a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Band 2: 1-Row Search & Filter Toolbar -->
        <div class="rl-ws-filters">
            <form method="GET" id="rlFilterForm" class="space-y-2.5">
                <input type="hidden" name="view" value="<?php echo rlEsc($viewMode); ?>">
                <input type="hidden" name="scope" value="<?php echo rlEsc($scope); ?>">
                <?php if ($statusFilter !== 'all'): ?><input type="hidden" name="status" value="<?php echo rlEsc($statusFilter); ?>"><?php endif; ?>

                <div class="rl-filter-grid">
                    <div class="rl-filter-search-col">
                        <label for="rl_q" class="rl-field-lbl">ค้นหาใบงาน</label>
                        <div class="rl-search-wrap">
                            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                            <input type="search" id="rl_q" name="q" value="<?php echo rlEsc($search); ?>" placeholder="เลขที่ ซบ. / รหัสครุภัณฑ์ / อาการ / ผู้แจ้ง..." class="cc-input">
                        </div>
                    </div>
                    <div>
                        <label for="rl_type" class="rl-field-lbl">ประเภทงาน</label>
                        <select id="rl_type" name="type" class="cc-select rl-auto-submit">
                            <option value="all">ทุกประเภท</option>
                            <?php foreach ($typeLabelMap as $tk => $tl): ?>
                            <option value="<?php echo rlEsc($tk); ?>" <?php echo $typeFilter === $tk ? 'selected' : ''; ?>><?php echo rlEsc($tl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="rl_urg" class="rl-field-lbl">ความเร่งด่วน</label>
                        <select id="rl_urg" name="urgency" class="cc-select rl-auto-submit">
                            <option value="all">ทุกระดับ</option>
                            <?php foreach ($validUrgencies as $u): ?>
                            <option value="<?php echo rlEsc($u); ?>" <?php echo $urgencyFilter === $u ? 'selected' : ''; ?>><?php echo rlEsc($u); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="rl_dept" class="rl-field-lbl">หน่วยงาน</label>
                        <select id="rl_dept" name="dept" class="cc-select rl-auto-submit">
                            <option value="0">ทุกหน่วยงาน</option>
                            <?php foreach ($departments as $d): ?>
                            <option value="<?php echo (int)$d['id']; ?>" <?php echo $deptFilter === (int)$d['id'] ? 'selected' : ''; ?>><?php echo rlEsc($d['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <button type="submit" class="cc-btn cc-btn-primary">
                            <i class="fa-solid fa-magnifying-glass text-xs" aria-hidden="true"></i>
                            <span>ค้นหา</span>
                        </button>
                        <a href="repair_list?view=<?php echo rlEsc($viewMode); ?>" class="rl-reset-btn" title="ล้างตัวกรองทั้งหมด" aria-label="ล้างตัวกรองทั้งหมด">
                            <i class="fa-solid fa-rotate-left text-xs"></i>
                        </a>
                    </div>
                </div>

                <?php if ($scope === 'daterange'): ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-1">
                    <div>
                        <label for="rl_date_from" class="rl-field-lbl">ตั้งแต่วันที่ (พ.ศ.)</label>
                        <input type="date" id="rl_date_from" name="date_from" value="<?php echo rlEsc($dateFrom); ?>" class="cc-input pm-num">
                    </div>
                    <div>
                        <label for="rl_date_to" class="rl-field-lbl">ถึงวันที่ (พ.ศ.)</label>
                        <input type="date" id="rl_date_to" name="date_to" value="<?php echo rlEsc($dateTo); ?>" class="cc-input pm-num">
                    </div>
                </div>
                <?php endif; ?>
            </form>
        </div>

        <!-- Band 3: Scrollbar-Free Status Pipeline Pills -->
        <div class="rl-ws-pills">
            <div class="rl-pill-strip" role="tablist" aria-label="กรองตามสถานะงานซ่อม">
                <?php $isAllSt = ($statusFilter === 'all'); ?>
                <a href="<?php echo rlEsc($buildSelfUrl(['status' => 'all', 'page' => ''])); ?>"
                   class="rl-status-pill <?php echo $isAllSt ? 'is-active' : ''; ?>"
                   role="tab" aria-selected="<?php echo $isAllSt ? 'true' : 'false'; ?>">
                    <i class="fa-solid fa-layer-group text-xs" aria-hidden="true"></i>
                    <span>ทั้งหมด</span>
                    <span class="rl-status-badge pm-num"><?php echo number_format(array_sum($statusCounts)); ?></span>
                </a>
                <?php foreach ($validStatuses as $stKey):
                    $stMeta = repairStatusMeta($stKey);
                    $cnt    = (int)($statusCounts[$stKey] ?? 0);
                    $isStOn = ($statusFilter === $stKey);
                ?>
                <a href="<?php echo rlEsc($buildSelfUrl(['status' => $stKey, 'page' => ''])); ?>"
                   class="rl-status-pill <?php echo $isStOn ? 'is-active' : ''; ?>"
                   role="tab" aria-selected="<?php echo $isStOn ? 'true' : 'false'; ?>">
                    <i class="fa-solid <?php echo $stMeta['icon']; ?> text-xs" aria-hidden="true"></i>
                    <span><?php echo rlEsc($stMeta['label']); ?></span>
                    <span class="rl-status-badge pm-num"><?php echo number_format($cnt); ?></span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($viewMode === 'kanban'):
            $kanbanCols = [
                ['title' => 'รอรับงาน',          'tone' => 'fl-tone-warn',  'statuses' => ['รอดำเนินการ']],
                ['title' => 'รับงานแล้ว',        'tone' => 'fl-tone-info',  'statuses' => ['รับงานแล้ว']],
                ['title' => 'กำลังซ่อม',         'tone' => 'fl-tone-brand', 'statuses' => ['กำลังซ่อม']],
                ['title' => 'รออะไหล่ / ส่งนอก', 'tone' => 'fl-tone-warn',  'statuses' => ['รออะไหล่', 'ส่งต่อภายนอก']],
                ['title' => 'รอตรวจรับคืน',      'tone' => 'fl-tone-info',  'statuses' => ['รอตรวจรับงาน']],
                ['title' => 'ปิดงานแล้ว',        'tone' => 'fl-tone-ok',    'statuses' => ['ซ่อมเสร็จ', 'ซ่อมไม่ได้']],
            ];
        ?>
        <!-- ============= Band 4 (Kanban View) ============= -->
        <div class="p-4">
            <div class="rl-kanban">
                <?php foreach ($kanbanCols as $col):
                    $colItems = array_values(array_filter($pagedItems, fn($x) => in_array($x['status'], $col['statuses'], true)));
                ?>
                <div class="rl-kcol space-y-2.5">
                    <div class="flex items-center justify-between px-1">
                        <span class="text-xs font-bold fl-t-strong"><?php echo rlEsc($col['title']); ?></span>
                        <span class="fl-status <?php echo $col['tone']; ?> pm-num text-[11px]"><?php echo count($colItems); ?></span>
                    </div>
                    <?php if (empty($colItems)): ?>
                        <div class="text-center py-8 text-xs fl-t-sub">ไม่มีใบงาน</div>
                    <?php else: foreach ($colItems as $item):
                        $docNo = !empty($item['doc_no']) ? $item['doc_no'] : ('#R' . str_pad((string)$item['id'], 4, '0', STR_PAD_LEFT));
                        $uTone = $urgencyToneMap[$item['urgency']] ?? 'fl-tone-neutral';
                        $hrs   = (int)($item['age_hours'] ?? 0);
                        $isClosed = in_array($item['status'], ['ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก'], true);
                        $slaOver  = !$isClosed && (($item['urgency'] === 'ด่วนมาก' && $hrs > 4) || ($item['urgency'] === 'ด่วน' && $hrs > 24) || ($item['urgency'] === 'ปกติ' && $hrs > 72));
                    ?>
                    <div class="rl-kcard space-y-1.5" onclick="openRepairDrawer(<?php echo (int)$item['id']; ?>)">
                        <div class="flex items-center justify-between gap-1">
                            <span class="text-[11px] font-mono font-bold fl-t-brand"><?php echo rlEsc($docNo); ?></span>
                            <span class="fl-status <?php echo $uTone; ?> text-[10px]"><?php echo rlEsc($item['urgency']); ?></span>
                        </div>
                        <p class="text-xs font-bold fl-t-strong line-clamp-2"><?php echo rlEsc($item['model']); ?></p>
                        <p class="text-[11px] fl-t-sub line-clamp-2"><?php echo rlEsc($item['problem_description']); ?></p>
                        <div class="flex flex-wrap items-center justify-between gap-1 pt-1 border-t fl-bd text-[11px] fl-t-sub">
                            <span class="truncate max-w-[9rem]"><?php echo rlEsc($item['effective_assigned_to'] ?: 'ยังไม่ระบุช่าง'); ?></span>
                            <?php if ($slaOver): ?>
                            <span class="fl-status fl-tone-bad text-[10px] pm-num">เกิน SLA (<?php echo $hrs; ?>ชม.)</span>
                            <?php else: ?>
                            <span class="pm-num"><?php echo $hrs; ?> ชม.</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <?php else: ?>
        <!-- ============= Band 4A: Desktop Table View (md+) ============= -->
        <div id="rlDesktopTableBox" class="hidden md:block fl-box" style="border:0;border-radius:0;box-shadow:none;background:transparent;">
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[980px]">
                    <thead>
                        <tr>
                            <th>เลขที่ / เวลาแจ้ง</th>
                            <th>รายการ / จุดติดตั้ง</th>
                            <th>อาการ &amp; ช่างผู้รับผิดชอบ</th>
                            <th class="fl-num">ต้นทุนจริง (TCO)</th>
                            <th>ความเร่งด่วน / SLA</th>
                            <th>สถานะ</th>
                            <th class="text-right">จัดการใบงาน</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pagedItems)): ?>
                        <tr>
                            <td colspan="7">
                                <div class="fl-empty py-10">
                                    <i class="fa-regular fa-folder-open"></i>
                                    <b>ไม่พบรายการงานซ่อมตามตัวกรองที่เลือก</b>
                                </div>
                            </td>
                        </tr>
                        <?php else: foreach ($pagedItems as $r):
                            $sm       = repairStatusMeta($r['status']);
                            $um       = repairUrgencyMeta($r['urgency']);
                            $sTone    = $repairToneMap[$r['status']] ?? 'fl-tone-neutral';
                            $uTone    = $urgencyToneMap[$r['urgency']] ?? 'fl-tone-neutral';
                            $docNo    = !empty($r['doc_no']) ? $r['doc_no'] : ('#R' . str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT));
                            $hrs      = (int)($r['age_hours'] ?? 0);
                            $isClosed = in_array($r['status'], ['ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก'], true);
                            $slaOver  = !$isClosed && (($r['urgency'] === 'ด่วนมาก' && $hrs > 4) || ($r['urgency'] === 'ด่วน' && $hrs > 24) || ($r['urgency'] === 'ปกติ' && $hrs > 72));
                            $trueCost = (float)($r['true_repair_cost'] ?? 0);
                            $partsCost= (float)($r['actual_parts_cost'] ?? 0);
                            $snClean  = trim((string)($r['serial_number'] ?? ''));
                            if ($snClean === '-' || $snClean === '—') $snClean = '';
                            $locClean = trim((string)($r['repair_location'] ?? ''));
                            if ($locClean === '-' || $locClean === '—') $locClean = '';
                            $deptClean= trim((string)($r['effective_department_name'] ?? ''));
                            if ($deptClean === '-' || $deptClean === '—') $deptClean = '';
                        ?>
                        <tr>
                            <td class="whitespace-nowrap">
                                <span class="rl-code-pill font-mono pm-num"><?php echo rlEsc($docNo); ?></span>
                                <p class="text-xs fl-t-sub mt-1 pm-num"><?php echo rlEsc(thaiDate($r['created_at'], true)); ?></p>
                                <span class="text-[11px] fl-t-sub"><?php echo rlEsc($typeLabelMap[$r['repair_type'] ?? 'asset'] ?? 'ครุภัณฑ์'); ?></span>
                            </td>
                            <td>
                                <p class="text-sm font-semibold fl-t-strong"><?php echo rlEsc($r['model']); ?></p>
                                <?php if ($snClean !== '' || $locClean !== ''): ?>
                                <p class="text-xs fl-t-sub mt-0.5">
                                    <?php if ($snClean !== ''): ?><span class="font-mono pm-num"><?php echo rlEsc($snClean); ?></span><?php echo $locClean !== '' ? ' · ' : ''; ?><?php endif; ?>
                                    <?php echo rlEsc($locClean); ?>
                                </p>
                                <?php endif; ?>
                                <p class="text-[11px] fl-t-sub mt-0.5">ผู้แจ้ง: <?php echo rlEsc($r['staff_name']); ?><?php echo $deptClean !== '' ? (' (' . rlEsc($deptClean) . ')') : ''; ?></p>
                            </td>
                            <td class="max-w-xs">
                                <p class="text-xs fl-t-strong truncate" title="<?php echo rlEsc($r['problem_description']); ?>"><?php echo rlEsc($r['problem_description']); ?></p>
                                <div class="flex flex-wrap items-center gap-1.5 mt-1">
                                    <?php if (!empty($r['effective_assigned_to'])): ?>
                                    <span class="fl-status fl-tone-neutral text-[11px]"><i class="fa-solid fa-user-gear text-[9px]"></i> <?php echo rlEsc($r['effective_assigned_to']); ?></span>
                                    <?php endif; ?>
                                    <?php if ((int)($r['is_warranty_claim'] ?? 0) === 1): ?>
                                    <span class="fl-status fl-tone-ok text-[11px]"><i class="fa-solid fa-shield-halved text-[9px]"></i> เคลมประกัน/MA</span>
                                    <?php endif; ?>
                                    <?php foreach (($r['parts_requisitions'] ?? []) as $prq): ?>
                                    <a href="<?php echo rlEsc(publicUrl('pm/inventory/requisition_view?id=' . (int)$prq['requisition_id'])); ?>" class="fl-status fl-tone-info text-[11px] pm-num hover:underline">
                                        <i class="fa-solid fa-boxes-packing text-[9px]"></i> <?php echo rlEsc($prq['doc_no'] ?: ('#' . $prq['requisition_id'])); ?>
                                    </a>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td class="pm-num-r whitespace-nowrap">
                                <?php if ($trueCost > 0): ?>
                                    <p class="text-xs font-bold fl-t-strong"><?php echo number_format($trueCost, 2); ?> บ.</p>
                                    <?php if ($partsCost > 0): ?>
                                    <p class="text-[11px] fl-t-brand">อะไหล่ <?php echo number_format($partsCost, 2); ?></p>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="text-xs fl-t-sub">0.00</span>
                                <?php endif; ?>
                            </td>
                            <td class="whitespace-nowrap">
                                <span class="fl-status <?php echo $uTone; ?>">
                                    <i class="fa-solid <?php echo $um['icon']; ?> text-[9px]"></i> <?php echo rlEsc($um['label']); ?>
                                </span>
                                <div class="mt-1">
                                    <?php if ($slaOver): ?>
                                    <span class="fl-status fl-tone-bad text-[10px] pm-num"><i class="fa-solid fa-fire"></i> เกิน SLA (<?php echo $hrs; ?> ชม.)</span>
                                    <?php elseif (($r['clinical_impact'] ?? '') === 'patient_critical' && !$isClosed): ?>
                                    <span class="fl-status fl-tone-bad text-[10px]"><i class="fa-solid fa-heart-pulse"></i> กระทบผู้ป่วยวิกฤต</span>
                                    <?php else: ?>
                                    <span class="text-[11px] fl-t-sub pm-num">ใช้เวลา <?php echo $hrs; ?> ชม.</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="whitespace-nowrap">
                                <span class="fl-status <?php echo $sTone; ?>">
                                    <i class="fa-solid <?php echo $sm['icon']; ?> text-[9px]"></i> <?php echo rlEsc($sm['label']); ?>
                                </span>
                            </td>
                            <td class="text-right whitespace-nowrap">
                                <div class="rl-actions-group">
                                    <button type="button" onclick="openRepairDrawer(<?php echo (int)$r['id']; ?>)" class="rl-row-btn" title="จัดการสถานะและไทม์ไลน์งานซ่อม">
                                        <i class="fa-solid fa-sliders text-[11px]" aria-hidden="true"></i>
                                        <span>จัดการ</span>
                                    </button>
                                    <a href="repair_print?id=<?php echo (int)$r['id']; ?>" target="_blank" class="rl-icon-btn" title="พิมพ์ใบงานขอซ่อม" aria-label="พิมพ์ใบงานขอซ่อม">
                                        <i class="fa-solid fa-print"></i>
                                    </a>
                                    <a href="repair_print_external?id=<?php echo (int)$r['id']; ?>" target="_blank" class="rl-icon-btn" title="พิมพ์ใบส่งซ่อมภายนอก" aria-label="พิมพ์ใบส่งซ่อมภายนอก">
                                        <i class="fa-solid fa-file-export"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- ============= Band 4B: Dedicated Mobile Ticket Card List (< md) ============= -->
        <div id="rlMobileCardList" class="md:hidden rl-mob-wrap">
            <?php if (empty($pagedItems)): ?>
            <div class="fl-empty py-8">
                <i class="fa-regular fa-folder-open"></i>
                <b>ไม่พบรายการงานซ่อมตามตัวกรองที่เลือก</b>
            </div>
            <?php else: foreach ($pagedItems as $r):
                $sm       = repairStatusMeta($r['status']);
                $um       = repairUrgencyMeta($r['urgency']);
                $sTone    = $repairToneMap[$r['status']] ?? 'fl-tone-neutral';
                $uTone    = $urgencyToneMap[$r['urgency']] ?? 'fl-tone-neutral';
                $docNo    = !empty($r['doc_no']) ? $r['doc_no'] : ('#R' . str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT));
                $hrs      = (int)($r['age_hours'] ?? 0);
                $isClosed = in_array($r['status'], ['ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก'], true);
                $slaOver  = !$isClosed && (($r['urgency'] === 'ด่วนมาก' && $hrs > 4) || ($r['urgency'] === 'ด่วน' && $hrs > 24) || ($r['urgency'] === 'ปกติ' && $hrs > 72));
                $trueCost = (float)($r['true_repair_cost'] ?? 0);

                $snClean   = trim((string)($r['serial_number'] ?? ''));
                if ($snClean === '-' || $snClean === '—') $snClean = '';
                $locClean  = trim((string)($r['repair_location'] ?? ''));
                if ($locClean === '-' || $locClean === '—') $locClean = '';
                $deptClean = trim((string)($r['effective_department_name'] ?? ''));
                if ($deptClean === '-' || $deptClean === '—') $deptClean = '';
                $metaLocParts = array_values(array_filter([$locClean, $deptClean]));
            ?>
            <article class="rl-mob-card">
                <div class="flex flex-wrap items-center justify-between gap-1.5">
                    <div class="flex items-center gap-1.5 min-w-0">
                        <span class="rl-code-pill font-mono pm-num"><?php echo rlEsc($docNo); ?></span>
                        <span class="text-[11px] fl-t-sub truncate"><?php echo rlEsc($typeLabelMap[$r['repair_type'] ?? 'asset'] ?? 'ครุภัณฑ์'); ?></span>
                    </div>
                    <div class="flex flex-wrap items-center gap-1">
                        <span class="fl-status <?php echo $uTone; ?> text-[11px]">
                            <i class="fa-solid <?php echo $um['icon']; ?> text-[9px]" aria-hidden="true"></i>
                            <span><?php echo rlEsc($um['label']); ?></span>
                        </span>
                        <span class="fl-status <?php echo $sTone; ?> text-[11px]">
                            <i class="fa-solid <?php echo $sm['icon']; ?> text-[9px]" aria-hidden="true"></i>
                            <span><?php echo rlEsc($sm['label']); ?></span>
                        </span>
                    </div>
                </div>

                <div class="mt-2.5 min-w-0">
                    <h3 class="text-sm font-bold fl-t-strong" style="margin:0;word-break:break-word;"><?php echo rlEsc($r['model']); ?></h3>
                    <?php if ($snClean !== '' || !empty($metaLocParts)): ?>
                    <p class="text-xs fl-t-sub mt-0.5" style="word-break:break-word;">
                        <?php if ($snClean !== ''): ?>
                        <span class="font-mono pm-num"><?php echo rlEsc($snClean); ?></span><?php echo !empty($metaLocParts) ? ' · ' : ''; ?>
                        <?php endif; ?>
                        <?php echo rlEsc(implode(' · ', $metaLocParts)); ?>
                    </p>
                    <?php endif; ?>
                    <div class="rl-mob-symptom"><?php echo rlEsc($r['problem_description'] ?: 'ไม่ระบุรายละเอียดอาการ'); ?></div>
                </div>

                <div class="flex flex-wrap items-center gap-1.5 mt-2.5">
                    <span class="fl-status fl-tone-neutral text-[11px]">
                        <i class="fa-solid fa-user-gear text-[9px]" aria-hidden="true"></i>
                        <span><?php echo rlEsc(!empty($r['effective_assigned_to']) ? $r['effective_assigned_to'] : 'ยังไม่มอบหมายช่าง'); ?></span>
                    </span>
                    <?php if ($slaOver): ?>
                    <span class="fl-status fl-tone-bad text-[11px] pm-num">
                        <i class="fa-solid fa-fire text-[9px]" aria-hidden="true"></i>
                        <span>เกิน SLA (<?php echo $hrs; ?> ชม.)</span>
                    </span>
                    <?php elseif (($r['clinical_impact'] ?? '') === 'patient_critical' && !$isClosed): ?>
                    <span class="fl-status fl-tone-bad text-[11px]">
                        <i class="fa-solid fa-heart-pulse text-[9px]" aria-hidden="true"></i>
                        <span>กระทบผู้ป่วยวิกฤต</span>
                    </span>
                    <?php else: ?>
                    <span class="fl-status fl-tone-info text-[11px] pm-num">
                        <i class="fa-regular fa-clock text-[9px]" aria-hidden="true"></i>
                        <span><?php echo $hrs; ?> ชม.</span>
                    </span>
                    <?php endif; ?>
                    <?php if ((int)($r['is_warranty_claim'] ?? 0) === 1): ?>
                    <span class="fl-status fl-tone-ok text-[11px]">
                        <i class="fa-solid fa-shield-halved text-[9px]" aria-hidden="true"></i>
                        <span>เคลมประกัน/MA</span>
                    </span>
                    <?php endif; ?>
                    <?php if ($trueCost > 0): ?>
                    <span class="fl-status fl-tone-brand text-[11px] pm-num">
                        <i class="fa-solid fa-coins text-[9px]" aria-hidden="true"></i>
                        <span><?php echo number_format($trueCost, 2); ?> บ.</span>
                    </span>
                    <?php endif; ?>
                </div>

                <p class="text-[11px] fl-t-sub mt-2 pm-num" style="word-break:break-word;">
                    ผู้แจ้ง: <?php echo rlEsc($r['staff_name'] ?: '-'); ?> · <?php echo rlEsc(thaiDate($r['created_at'], true)); ?>
                </p>

                <div class="flex items-center gap-1.5 pt-2 mt-2.5 border-t fl-bd">
                    <button type="button" onclick="openRepairDrawer(<?php echo (int)$r['id']; ?>)" class="rl-row-btn flex-1 justify-center rl-mob-manage-btn" style="height:34px;">
                        <i class="fa-solid fa-sliders text-xs" aria-hidden="true"></i>
                        <span>จัดการงานซ่อม</span>
                    </button>
                    <a href="repair_print?id=<?php echo (int)$r['id']; ?>" target="_blank" class="rl-mob-iconbtn" title="พิมพ์ใบงานขอซ่อม" aria-label="พิมพ์ใบงานขอซ่อม">
                        <i class="fa-solid fa-print"></i>
                    </a>
                    <a href="repair_print_external?id=<?php echo (int)$r['id']; ?>" target="_blank" class="rl-mob-iconbtn" title="พิมพ์ใบส่งซ่อมภายนอก" aria-label="พิมพ์ใบส่งซ่อมภายนอก">
                        <i class="fa-solid fa-file-export"></i>
                    </a>
                </div>
            </article>
            <?php endforeach; endif; ?>
        </div>
        <?php endif; ?>

        <!-- Band 5: Docked Card Footer Pagination -->
        <div class="rl-ws-foot">
            <p class="text-xs fl-t-sub pm-num">
                <?php if ($totalItems > 0): ?>
                แสดง <strong class="fl-t-strong"><?php echo number_format($rlShowFrom); ?>-<?php echo number_format($rlShowTo); ?></strong> จาก <strong class="fl-t-strong"><?php echo number_format($totalItems); ?></strong> รายการ (หน้า <?php echo $currentPage; ?> / <?php echo max(1, $totalPages); ?>)
                <?php else: ?>
                พบ 0 รายการ
                <?php endif; ?>
            </p>
            <?php if ($totalPages > 1): ?>
            <nav class="inline-flex flex-wrap items-center gap-1" aria-label="เปลี่ยนหน้ารายการงานซ่อม">
                <a href="<?php echo $currentPage > 1 ? rlEsc($buildSelfUrl(['page' => $currentPage - 1 > 1 ? $currentPage - 1 : ''])) : '#'; ?>"
                   class="rl-page-btn <?php echo $currentPage > 1 ? '' : 'is-disabled'; ?>" aria-label="หน้าก่อนหน้า">
                    <i class="fa-solid fa-chevron-left text-[10px]"></i>
                </a>
                <?php
                $startP = max(1, $currentPage - 2);
                $endP   = min($totalPages, $currentPage + 2);
                if ($startP > 1) {
                    echo '<a href="' . rlEsc($buildSelfUrl(['page' => ''])) . '" class="rl-page-btn pm-num">1</a>';
                    if ($startP > 2) {
                        echo '<span class="px-1 text-xs fl-t-sub">...</span>';
                    }
                }
                for ($p = $startP; $p <= $endP; $p++):
                ?>
                <a href="<?php echo rlEsc($buildSelfUrl(['page' => $p > 1 ? $p : ''])); ?>"
                   class="rl-page-btn pm-num <?php echo $p === $currentPage ? 'is-active' : ''; ?>"
                   <?php echo $p === $currentPage ? 'aria-current="page"' : ''; ?>><?php echo $p; ?></a>
                <?php endfor; ?>
                <?php if ($endP < $totalPages) {
                    if ($endP < $totalPages - 1) {
                        echo '<span class="px-1 text-xs fl-t-sub">...</span>';
                    }
                    echo '<a href="' . rlEsc($buildSelfUrl(['page' => $totalPages])) . '" class="rl-page-btn pm-num">' . $totalPages . '</a>';
                } ?>
                <a href="<?php echo $currentPage < $totalPages ? rlEsc($buildSelfUrl(['page' => $currentPage + 1])) : '#'; ?>"
                   class="rl-page-btn <?php echo $currentPage < $totalPages ? '' : 'is-disabled'; ?>" aria-label="หน้าถัดไป">
                    <i class="fa-solid fa-chevron-right text-[10px]"></i>
                </a>
            </nav>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ============= Top-Layer Repair Detail & Technician Action Drawer ============= -->
<dialog id="repairDrawerDialog" class="fl-modal fl-modal-xl">
    <div class="fl-modal-shell">
        <div class="fl-modal-head">
            <div>
                <h3 id="drwTitle" class="text-base font-bold fl-t-strong">ใบงานซ่อม</h3>
                <p id="drwSub" class="text-xs fl-t-sub mt-0.5"></p>
            </div>
            <button type="button" onclick="closeRepairDrawer()" class="fl-iconbtn" aria-label="ปิด">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="fl-modal-body">
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
                <!-- ซ้าย: ข้อมูลใบงาน + ประกัน/MA + รูปถ่าย + ไทม์ไลน์ -->
                <div class="lg:col-span-5 space-y-4 min-w-0">
                    <div id="drwSummaryBox" class="p-4 rounded-xl fl-bg-sunken border fl-bd text-xs space-y-2"></div>

                    <div id="drwWarrantyAlert" class="hidden fl-flash fl-flash-ok text-xs" style="margin:0;" hidden></div>

                    <div class="flex flex-wrap gap-2">
                        <?php if ($canReqParts): ?>
                        <a href="#" id="drwReqPartsBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-boxes-packing text-xs"></i> เบิกอะไหล่คลังช่าง (WH-MAINT)
                        </a>
                        <?php endif; ?>
                        <a href="#" id="drwLoanBackupBtn" class="hidden cc-btn cc-btn-ghost cc-btn-sm" hidden>
                            <i class="fa-solid fa-hand-holding-medical text-xs"></i> จ่ายเครื่องสำรองให้หอผู้ป่วย
                        </a>
                    </div>

                    <div id="drwAttachmentsSection" class="hidden space-y-1.5" hidden>
                        <p class="text-xs font-bold fl-t-strong"><i class="fa-solid fa-paperclip fl-t-brand mr-1"></i>รูปถ่ายอาการ / ใบตรวจซ่อม</p>
                        <div id="drwAttachmentsList" class="flex flex-wrap gap-1.5"></div>
                    </div>

                    <div>
                        <p class="text-xs font-bold fl-t-strong mb-2"><i class="fa-solid fa-clock-rotate-left fl-t-brand mr-1"></i>ไทม์ไลน์การดำเนินงาน (SLA Log)</p>
                        <div id="drwTimelineList" class="rl-tl-list max-h-64 overflow-y-auto scroll-clean"></div>
                    </div>
                </div>

                <!-- ขวา: ฟอร์มปฏิบัติการช่าง + 3 ถังต้นทุน + Cost Guard -->
                <div class="lg:col-span-7 min-w-0">
                    <form method="POST" id="drwActionForm" enctype="multipart/form-data" class="space-y-4 p-4 rounded-xl border fl-bd" style="background: var(--surface);">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="repair_id" id="f_drw_repair_id" value="">

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label for="f_drw_status" class="cc-label">สถานะการดำเนินงาน <span style="color: var(--danger-soft-ink);">*</span></label>
                                <select name="status" id="f_drw_status" required class="cc-select">
                                    <?php foreach ($validStatuses as $s): ?>
                                    <option value="<?php echo rlEsc($s); ?>"><?php echo rlEsc($s); ?><?php echo $s === 'รอตรวจรับงาน' ? ' (ส่งให้ผู้แจ้งกดรับคืน)' : ''; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label for="f_drw_assigned_user" class="cc-label">ช่างผู้รับผิดชอบหลัก</label>
                                <select name="assigned_user_id" id="f_drw_assigned_user" class="cc-select">
                                    <option value="">-- เลือกช่างผู้รับผิดชอบ --</option>
                                    <?php foreach ($techUsers as $tu): ?>
                                    <option value="<?php echo (int)$tu['id']; ?>"><?php echo rlEsc($tu['fullname'] . (!empty($tu['position']) ? ' (' . $tu['position'] . ')' : '')); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <input type="hidden" name="assigned_to" id="f_drw_assigned_to" value="">
                            </div>
                        </div>

                        <!-- ผู้ขาย/บริษัทซ่อมภายนอก (Body/Dialog-Portaled Combobox) + Warranty Cost Guard -->
                        <div class="p-4 rounded-xl fl-bg-sunken border fl-bd space-y-3">
                            <div class="flex items-center justify-between gap-2 flex-wrap">
                                <span class="text-xs font-bold fl-t-strong"><i class="fa-solid fa-shield-halved fl-t-brand mr-1"></i>การเคลมประกัน &amp; ผู้ให้บริการซ่อมภายนอก</span>
                                <label class="inline-flex items-center gap-1.5 text-xs font-semibold cursor-pointer">
                                    <input type="checkbox" name="is_warranty_claim" id="f_drw_warranty_claim" value="1">
                                    <span>งานเคลมในระยะรับประกัน / สัญญา MA</span>
                                </label>
                            </div>

                            <div class="relative">
                                <label for="drwVendorCombo" class="cc-label">บริษัทซ่อมภายนอก / คู่สัญญา MA (ค้นหาทะเบียนผู้ขาย หรือพิมพ์ระบุ)</label>
                                <input type="hidden" name="vendor_id" id="f_drw_vendor_id" value="">
                                <input type="text" name="external_vendor" id="drwVendorCombo" autocomplete="off" maxlength="255"
                                       placeholder="พิมพ์ค้นหาผู้ขายในระบบ หรือระบุชื่อร้านซ่อม..." class="cc-input">
                            </div>

                            <div id="drwCostGuardWarn" class="hidden fl-flash fl-flash-warn text-xs flex-col items-start gap-1.5" style="margin:0;" hidden>
                                <span><strong>ระบบป้องกันจ่ายซ้ำซ้อน (Warranty Cost Guard):</strong> ใบงานนี้ติ๊กเป็นงานเคลมประกัน/MA แต่มีการกรอกค่าซ่อมภายนอกมากกว่า 0 บาท</span>
                                <label class="inline-flex items-center gap-2 font-semibold cursor-pointer">
                                    <input type="checkbox" name="confirm_override_warranty_cost" id="f_drw_override_guard" value="1">
                                    <span>ยืนยันว่าเป็นค่าใช้จ่ายส่วนเกินนอกเงื่อนไขรับประกัน (อนุญาตให้บันทึกยอดเงิน)</span>
                                </label>
                            </div>
                        </div>

                        <!-- โครงสร้างต้นทุนซ่อม (True TCO) แบบตาราง 2x2 อ่านง่ายไม่เบียด -->
                        <div id="drwTcoBox" class="p-4 rounded-xl fl-bg-sunken border fl-bd space-y-3">
                            <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                                <span class="text-xs font-bold fl-t-strong"><i class="fa-solid fa-coins fl-t-brand mr-1"></i>โครงสร้างต้นทุนซ่อม (True TCO)</span>
                                <span class="text-xs font-bold fl-t-brand pm-num" id="drwTrueTcoPreview">ต้นทุนจริงรวม: 0.00 บาท</span>
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label for="f_drw_est_cost" class="cc-label">ราคาประเมินก่อนซ่อม (บาท)</label>
                                    <input type="number" step="0.01" min="0" name="estimated_cost" id="f_drw_est_cost" placeholder="0.00" class="cc-input pm-num">
                                </div>
                                <div>
                                    <label for="f_drw_wh_parts_ro" class="cc-label">ค่าอะไหล่เบิกคลังช่างจริง (บาท)</label>
                                    <input type="text" id="f_drw_wh_parts_ro" readonly value="0.00" class="cc-input pm-num" style="opacity:.85;">
                                </div>
                                <div>
                                    <label for="f_drw_ext_labor" class="cc-label">ค่าแรงซ่อมภายนอกจริง (บาท)</label>
                                    <input type="number" step="0.01" min="0" name="external_labor_cost" id="f_drw_ext_labor" placeholder="0.00" class="cc-input pm-num">
                                </div>
                                <div>
                                    <label for="f_drw_ext_parts" class="cc-label">ค่าอะไหล่ซื้อภายนอกจริง (บาท)</label>
                                    <input type="number" step="0.01" min="0" name="external_parts_cost" id="f_drw_ext_parts" placeholder="0.00" class="cc-input pm-num">
                                </div>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label for="f_drw_root_cause" class="cc-label">สาเหตุการชำรุด (Root Cause)</label>
                                <input type="text" name="root_cause" id="f_drw_root_cause" maxlength="255" placeholder="เช่น แบตเตอรี่หมดอายุ, ชุดจ่ายไฟช็อต..." class="cc-input">
                            </div>
                            <div>
                                <label for="f_drw_attachment" class="cc-label">แนบรูปหลังซ่อม / ใบเสนอราคา (ถ้ามี)</label>
                                <input type="file" name="tech_attachment" id="f_drw_attachment" accept="image/jpeg,image/png,image/webp,application/pdf" class="cc-input">
                            </div>
                        </div>

                        <div>
                            <label for="f_drw_notes" class="cc-label">รายละเอียดการซ่อม / ข้อความแจ้งผู้ขอซ่อม</label>
                            <textarea name="repair_notes" id="f_drw_notes" rows="2" maxlength="5000" placeholder="ระบุวิธีแก้ไข อะไหล่ที่เปลี่ยน หรือเหตุผลที่รออะไหล่..." class="cc-textarea"></textarea>
                        </div>

                        <div class="flex flex-wrap items-center justify-end gap-2 pt-2 border-t fl-bd">
                            <button type="button" onclick="closeRepairDrawer()" class="cc-btn cc-btn-ghost">ยกเลิก</button>
                            <button type="submit" name="update_status" id="drwSubmitBtn" class="cc-btn cc-btn-primary">
                                <i class="fa-solid fa-floppy-disk text-xs" id="drwSubmitIcon"></i>
                                <span id="drwSubmitText">บันทึกผลการดำเนินงาน</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</dialog>

<div id="rlVendorPop" class="rl-portal-pop pm-th" hidden></div>

<script>
var RL_VENDORS = <?php echo json_encode($vendors, JSON_UNESCAPED_UNICODE); ?>;
var rlCurrentPartsCost = 0;

var RL_THAI_MONTHS_SHORT = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];

function rlFormatThaiDateTime(isoStr) {
    var s = String(isoStr == null ? '' : isoStr).trim();
    if (!s) return '-';
    var m = s.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::\d{2})?)?/);
    if (!m) return s;
    var y = parseInt(m[1], 10);
    var mo = parseInt(m[2], 10);
    var d = parseInt(m[3], 10);
    var be = y < 2400 ? (y + 543) : y;
    var mLabel = RL_THAI_MONTHS_SHORT[mo] || m[2];
    if (m[4] !== undefined && m[5] !== undefined) {
        return d + ' ' + mLabel + ' ' + be + ' ' + m[4] + ':' + m[5] + ' น.';
    }
    return d + ' ' + mLabel + ' ' + be;
}

function rlReplaceIsoDatesInText(txt) {
    return String(txt == null ? '' : txt).replace(/\b(\d{4})-(\d{2})-(\d{2})\b/g, function(full) {
        return rlFormatThaiDateTime(full);
    });
}

function rlSetHidden(el, hide) {
    if (!el) return;
    el.hidden = !!hide;
    el.classList.toggle('hidden', !!hide);
}

function rlEscHtml(s) {
    return String(s == null ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function closeRepairDrawer() {
    rlCloseVendorPop();
    var dlg = document.getElementById('repairDrawerDialog');
    if (dlg && dlg.open) dlg.close();
}

function rlRecalcTcoPreview() {
    var extL = parseFloat(document.getElementById('f_drw_ext_labor').value || '0') || 0;
    var extP = parseFloat(document.getElementById('f_drw_ext_parts').value || '0') || 0;
    var isClaim = document.getElementById('f_drw_warranty_claim').checked;
    var extSum = extL + extP;
    var total = rlCurrentPartsCost + extSum;
    document.getElementById('drwTrueTcoPreview').textContent = 'ต้นทุนจริงรวม: ' + total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' บาท';

    var warnBox = document.getElementById('drwCostGuardWarn');
    if (isClaim && extSum > 0) {
        rlSetHidden(warnBox, false);
    } else {
        rlSetHidden(warnBox, true);
        document.getElementById('f_drw_override_guard').checked = false;
    }
}

['f_drw_ext_labor', 'f_drw_ext_parts', 'f_drw_warranty_claim'].forEach(function(id) {
    var el = document.getElementById(id);
    if (el) {
        el.addEventListener('input', rlRecalcTcoPreview);
        el.addEventListener('change', rlRecalcTcoPreview);
    }
});

// ===== Dialog-Aware Portaled Vendor Combobox =====
var vInp = document.getElementById('drwVendorCombo');
var vPop = document.getElementById('rlVendorPop');

function rlMountAndPosVendorPop() {
    var host = vInp.closest('dialog[open]') || document.body;
    if (vPop.parentNode !== host) host.appendChild(vPop);
    var r = vInp.getBoundingClientRect();
    var vh = window.innerHeight || document.documentElement.clientHeight;
    vPop.style.width = Math.max(r.width, 260) + 'px';
    vPop.style.left  = Math.max(8, r.left) + 'px';
    if (vh - r.bottom < 180 && r.top > 200) {
        vPop.style.top = Math.max(8, r.top - vPop.offsetHeight - 4) + 'px';
    } else {
        vPop.style.top = (r.bottom + 4) + 'px';
    }
}

function rlRenderVendors(q) {
    var kw = String(q || '').trim().toLowerCase();
    var list = RL_VENDORS.filter(function(v) {
        if (!kw) return true;
        return ((v.vendor_code || '') + ' ' + v.name + ' ' + (v.phone || '')).toLowerCase().indexOf(kw) !== -1;
    }).slice(0, 25);
    if (!list.length) {
        vPop.hidden = true;
        return;
    }
    vPop.innerHTML = list.map(function(v, i) {
        return '<div class="rl-combo-opt' + (i === 0 ? ' is-active' : '') + '" data-vid="' + v.id + '" data-vname="' + rlEscHtml(v.name) + '">'
            + '<div class="font-semibold fl-t-strong">' + rlEscHtml(v.name) + '</div>'
            + '<div class="text-[11px] fl-t-sub">' + rlEscHtml(v.vendor_code || '-') + (v.phone ? (' · โทร ' + rlEscHtml(v.phone)) : '') + '</div>'
            + '</div>';
    }).join('');
    vPop.hidden = false;
    rlMountAndPosVendorPop();
}

function rlCloseVendorPop() {
    vPop.hidden = true;
}

vInp.addEventListener('focus', function() { rlRenderVendors(vInp.value); });
vInp.addEventListener('input', function() {
    document.getElementById('f_drw_vendor_id').value = '';
    rlRenderVendors(vInp.value);
});
vInp.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && !vPop.hidden) { e.preventDefault(); e.stopPropagation(); rlCloseVendorPop(); return; }
    if (vPop.hidden) return;
    var opts = Array.from(vPop.querySelectorAll('.rl-combo-opt'));
    if (!opts.length) return;
    var idx = opts.findIndex(function(o) { return o.classList.contains('is-active'); });
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (idx >= 0) opts[idx].classList.remove('is-active');
        idx = (idx + 1) % opts.length;
        opts[idx].classList.add('is-active');
        opts[idx].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (idx >= 0) opts[idx].classList.remove('is-active');
        idx = idx <= 0 ? opts.length - 1 : idx - 1;
        opts[idx].classList.add('is-active');
        opts[idx].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'Enter') {
        e.preventDefault();
        var pick = idx >= 0 ? opts[idx] : opts[0];
        if (pick) {
            document.getElementById('f_drw_vendor_id').value = pick.getAttribute('data-vid');
            vInp.value = pick.getAttribute('data-vname');
            rlCloseVendorPop();
        }
    }
});
vPop.addEventListener('mousedown', function(e) {
    var opt = e.target.closest('.rl-combo-opt');
    if (!opt) return;
    e.preventDefault();
    document.getElementById('f_drw_vendor_id').value = opt.getAttribute('data-vid');
    vInp.value = opt.getAttribute('data-vname');
    rlCloseVendorPop();
});
document.addEventListener('mousedown', function(e) {
    if (!vPop.hidden && !vPop.contains(e.target) && e.target !== vInp) rlCloseVendorPop();
});

// ===== Open Repair Drawer =====
function openRepairDrawer(id) {
    var dlg = document.getElementById('repairDrawerDialog');
    document.getElementById('drwTitle').textContent = 'กำลังโหลดใบงานซ่อม...';
    document.getElementById('drwSub').textContent = '';
    document.getElementById('drwSummaryBox').innerHTML = '';
    document.getElementById('drwTimelineList').innerHTML = '';
    rlSetHidden(document.getElementById('drwWarrantyAlert'), true);
    rlSetHidden(document.getElementById('drwLoanBackupBtn'), true);
    rlSetHidden(document.getElementById('drwAttachmentsSection'), true);
    rlSetHidden(document.getElementById('drwCostGuardWarn'), true);
    if (!dlg.open) dlg.showModal();

    fetch('repair_list?ajax=detail&id=' + encodeURIComponent(id), { credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(res) {
            if (!res.ok || !res.repair) return;
            var r = res.repair;
            var docNo = r.doc_no || ('#R' + String(r.id).padStart(4, '0'));
            document.getElementById('drwTitle').textContent = r.model || 'ใบงานซ่อม';
            document.getElementById('drwSub').textContent = docNo + ' · แจ้งเมื่อ ' + rlFormatThaiDateTime(r.created_at) + ' · ความเร่งด่วน: ' + r.urgency;

            document.getElementById('drwSummaryBox').innerHTML =
                '<div><strong>ผู้แจ้ง:</strong> ' + rlEscHtml(r.staff_name || '-') + (r.contact_phone ? (' (โทร ' + rlEscHtml(r.contact_phone) + ')') : '') + '</div>'
                + '<div><strong>สถานที่ / หน่วยงาน:</strong> ' + rlEscHtml(r.repair_location || '-') + ' · ' + rlEscHtml(r.department_ref_name || r.department || '-') + '</div>'
                + (r.asset_code || r.serial_number ? ('<div><strong>รหัสอ้างอิง:</strong> <span class="font-mono">' + rlEscHtml(r.asset_code || r.serial_number) + '</span></div>') : '')
                + '<div class="pt-0.5"><strong>อาการเสีย:</strong> ' + rlEscHtml(r.problem_description || '-') + '</div>'
                + (r.replacement_loan_doc_no ? ('<div><strong>เครื่องสำรองที่จ่ายให้ยืม:</strong> <span class="font-mono fl-t-brand">' + rlEscHtml(r.replacement_loan_doc_no) + ' (' + rlEscHtml(r.replacement_asset_code || '') + ')</span></div>') : '');

            var wAlert = document.getElementById('drwWarrantyAlert');
            if (r.warranty_coverage && r.warranty_coverage.is_covered) {
                wAlert.innerHTML = '<i class="fa-solid fa-shield-halved"></i><span><strong>อยู่ในประกัน/สัญญา MA:</strong> ' + rlEscHtml(rlReplaceIsoDatesInText(r.warranty_coverage.coverage_summary)) + '</span>';
                rlSetHidden(wAlert, false);
            } else {
                wAlert.innerHTML = '';
                rlSetHidden(wAlert, true);
            }

            var reqBtn = document.getElementById('drwReqPartsBtn');
            if (reqBtn) {
                reqBtn.href = <?php echo json_encode(publicUrl('pm/inventory/requisition?warehouse_id=7&repair_id=')); ?> + encodeURIComponent(r.id);
            }
            var loanBtn = document.getElementById('drwLoanBackupBtn');
            if (loanBtn) {
                if (r.asset_id) {
                    loanBtn.href = <?php echo json_encode(publicUrl('pm/asset/loan?loan_kind=repair_backup&linked_repair_id=')); ?> + encodeURIComponent(r.id);
                    rlSetHidden(loanBtn, false);
                } else {
                    rlSetHidden(loanBtn, true);
                }
            }

            var attSec  = document.getElementById('drwAttachmentsSection');
            var attList = document.getElementById('drwAttachmentsList');
            if (Array.isArray(r.attachments) && r.attachments.length > 0) {
                attList.innerHTML = r.attachments.map(function(a) {
                    return '<a href="pm/attachment?id=' + encodeURIComponent(a.id) + '" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm"><i class="fa-solid fa-paperclip text-xs"></i> ' + rlEscHtml(a.original_name) + '</a>';
                }).join('');
                rlSetHidden(attSec, false);
            } else {
                attList.innerHTML = '';
                rlSetHidden(attSec, true);
            }

            var tl = Array.isArray(r.timeline) ? r.timeline : [];
            document.getElementById('drwTimelineList').innerHTML = tl.length ? tl.map(function(t) {
                return '<div class="rl-tl-item">'
                    + '<span class="rl-tl-dot"></span>'
                    + '<div class="text-xs font-bold fl-t-strong">' + rlEscHtml(t.to_status) + ' <span class="font-normal fl-t-sub pm-num">· ' + rlEscHtml(rlFormatThaiDateTime(t.created_at)) + '</span></div>'
                    + (t.actor_name ? ('<div class="text-[11px] fl-t-sub">โดย ' + rlEscHtml(t.actor_name) + '</div>') : '')
                    + (t.note ? ('<div class="text-xs fl-t mt-0.5">' + rlEscHtml(t.note) + '</div>') : '')
                    + '</div>';
            }).join('') : '<p class="text-xs fl-t-sub">ยังไม่มีบันทึกไทม์ไลน์</p>';

            // Populate Form
            document.getElementById('f_drw_repair_id').value = r.id;
            document.getElementById('f_drw_status').value = r.status;
            document.getElementById('f_drw_assigned_user').value = r.assigned_user_id ? String(r.assigned_user_id) : '';
            document.getElementById('f_drw_assigned_to').value = r.assigned_to || '';
            document.getElementById('f_drw_warranty_claim').checked = parseInt(r.is_warranty_claim || 0, 10) === 1;
            document.getElementById('f_drw_vendor_id').value = r.vendor_id ? String(r.vendor_id) : '';
            vInp.value = r.vendor_ref_name || r.external_vendor || '';

            rlCurrentPartsCost = parseFloat(r.actual_parts_cost || '0') || 0;
            document.getElementById('f_drw_wh_parts_ro').value = rlCurrentPartsCost.toFixed(2);
            document.getElementById('f_drw_est_cost').value = r.estimated_cost != null ? r.estimated_cost : '';
            document.getElementById('f_drw_ext_labor').value = parseFloat(r.external_labor_cost || '0') > 0 ? r.external_labor_cost : '';
            document.getElementById('f_drw_ext_parts').value = parseFloat(r.external_parts_cost || '0') > 0 ? r.external_parts_cost : '';
            document.getElementById('f_drw_root_cause').value = r.root_cause || '';
            document.getElementById('f_drw_notes').value = r.repair_notes || '';
            document.getElementById('f_drw_attachment').value = '';
            document.getElementById('f_drw_override_guard').checked = false;

            rlRecalcTcoPreview();
        });
}

document.getElementById('f_drw_assigned_user').addEventListener('change', function() {
    var opt = this.options[this.selectedIndex];
    document.getElementById('f_drw_assigned_to').value = this.value ? opt.text.replace(/\s*\([^)]*\)$/, '') : '';
});

document.getElementById('drwActionForm').addEventListener('submit', function(e) {
    var extL = parseFloat(document.getElementById('f_drw_ext_labor').value || '0') || 0;
    var extP = parseFloat(document.getElementById('f_drw_ext_parts').value || '0') || 0;
    var isClaim = document.getElementById('f_drw_warranty_claim').checked;
    var isOver  = document.getElementById('f_drw_override_guard').checked;
    if (isClaim && (extL + extP) > 0 && !isOver) {
        e.preventDefault();
        window.pmAlert('ใบงานนี้เป็นการเคลมในระยะรับประกัน/สัญญา MA หากมีค่าซ่อมส่วนเกินนอกประกัน กรุณาติ๊กยืนยันการเบิกจ่ายนอกประกัน หรือปลดติ๊กเคลมประกันออกก่อนบันทึก', 'warning');
        return;
    }
    var btn = document.getElementById('drwSubmitBtn');
    document.getElementById('drwSubmitIcon').className = 'fa-solid fa-spinner fa-spin text-xs';
    document.getElementById('drwSubmitText').textContent = 'กำลังบันทึก...';
    setTimeout(function() { btn.disabled = true; }, 0);
});

Array.prototype.forEach.call(document.querySelectorAll('#rlFilterForm .rl-auto-submit'), function(sel) {
    sel.addEventListener('change', function() {
        var f = document.getElementById('rlFilterForm');
        if (f) f.submit();
    });
});
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
