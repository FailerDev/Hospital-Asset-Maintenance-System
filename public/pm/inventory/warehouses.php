<?php
// public/pm/inventory/warehouses.php — ตั้งค่าคลังวัสดุ (คลังใหญ่ 7 คลัง + คลังย่อย/รพ.สต.) และกำหนดสิทธิ์เจ้าหน้าที่ประจำคลัง (Warehouse RBAC)
// กฎเหล็ก: ห้ามมีอักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'ตั้งค่าคลังวัสดุ';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.material.manage');

require_once __DIR__ . '/_warehouse_bar.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * ไอคอน Font Awesome มาตรฐานสำหรับให้เลือกประจำคลัง (ห้ามใช้ Emoji)
 */
function whCuratedIcons(): array
{
    return [
        'fa-solid fa-boxes-stacked'               => 'คลังพัสดุกลาง / กล่องพัสดุ',
        'fa-solid fa-pills'                       => 'คลังยาเวชภัณฑ์ (เม็ดยา)',
        'fa-solid fa-capsules'                    => 'คลังยา (แคปซูล)',
        'fa-solid fa-flask-vial'                  => 'คลัง Lab / วิทยาศาสตร์การแพทย์',
        'fa-solid fa-vials'                       => 'หลอดทดลอง / น้ำยาตรวจ',
        'fa-solid fa-kit-medical'                 => 'คลังเวชภัณฑ์มิใช่ยา / จ่ายกลาง',
        'fa-solid fa-syringe'                     => 'วัสดุทางการแพทย์ / วัคซีน',
        'fa-solid fa-tooth'                       => 'คลังทันตกรรม',
        'fa-solid fa-computer'                    => 'คลังคอมพิวเตอร์และ IT',
        'fa-solid fa-screwdriver-wrench'          => 'คลังช่างและซ่อมบำรุง',
        'fa-solid fa-prescription-bottle-medical' => 'ห้องจ่ายยา OPD / IPD / ER',
        'fa-solid fa-bed-pulse'                   => 'คลังย่อยหอผู้ป่วยใน (Ward)',
        'fa-solid fa-house-medical'               => 'คลัง รพ.สต. เครือข่าย CUP',
        'fa-solid fa-hospital'                    => 'อาคารโรงพยาบาล',
        'fa-solid fa-warehouse'                   => 'อาคารคลังสินค้า',
        'fa-solid fa-truck-medical'               => 'หน่วยบริการฉุกเฉิน / รถพยาบาล',
    ];
}

$actorId    = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$manageWhId = isset($_GET['manage_wh']) ? (int)$_GET['manage_wh'] : (isset($_POST['manage_wh']) ? (int)$_POST['manage_wh'] : 0);
$activeView = isset($_GET['view']) && $_GET['view'] === 'users' ? 'users' : 'list';

// เฉพาะผู้ดูแลระดับทั่วทั้งโรงพยาบาล (admin / supply_head) หรือหัวหน้าคลังระดับ manager ประจำคลังนั้นเท่านั้น
$isGlobalManager = hasGlobalWarehouseAccess($actorId) || isAdmin();
$actorGrants     = userWarehouseGrants($actorId);
$isWarehouseManager = function (int $wid) use ($isGlobalManager, $actorGrants): bool {
    if ($wid <= 0) {
        return false;
    }
    if ($isGlobalManager) {
        return true;
    }
    return isset($actorGrants[$wid]) && (string)($actorGrants[$wid]['access_level'] ?? '') === 'manager';
};

$allowedManageWarehouses = $isGlobalManager
    ? warehouseList()
    : array_values(array_filter(warehouseList(), fn($w) => $isWarehouseManager((int)$w['id'])));
$noWarehouseAccess = !$isGlobalManager && empty($allowedManageWarehouses);

// ---------------------------------------------------------------------------
// POST: สร้างคลัง / แก้ไขคลัง / มอบสิทธิ์เจ้าหน้าที่ประจำคลัง / เพิกถอนสิทธิ์
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $redirView = in_array($action, ['assign_user', 'revoke_user'], true) ? 'users' : 'list';
    $redirectUrl = publicUrl('pm/inventory/warehouses?view=' . $redirView . '&manage_wh=' . max(1, $manageWhId));

    if (!verifyCsrfToken()) {
        $_SESSION['wh_err'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        header('Location: ' . $redirectUrl);
        exit;
    }

    try {
        if ($action === 'create_wh' || $action === 'update_wh') {
            $whId = (int)($_POST['id'] ?? 0);
            if ($action === 'create_wh' && !$isGlobalManager) {
                throw new RuntimeException('เฉพาะผู้ดูแลระบบหรือหัวหน้าพัสดุเท่านั้นที่สามารถสร้างคลังวัสดุใหม่ได้');
            }
            if ($action === 'update_wh' && !$isWarehouseManager($whId)) {
                throw new RuntimeException('เฉพาะผู้ดูแลระบบ หัวหน้าพัสดุ หรือหัวหน้าคลัง (Manager) ประจำคลังนี้เท่านั้นที่แก้ไขการตั้งค่าคลังได้');
            }

            $catIds = is_array($_POST['category_ids'] ?? null) ? array_map('intval', $_POST['category_ids']) : [];
            $iconIn = trim((string)($_POST['icon'] ?? 'fa-solid fa-warehouse'));
            if (!array_key_exists($iconIn, whCuratedIcons())) {
                $iconIn = 'fa-solid fa-warehouse';
            }

            $payload = [
                'code'                          => trim((string)($_POST['code'] ?? '')),
                'name_th'                       => trim((string)($_POST['name_th'] ?? '')),
                'warehouse_kind'                => trim((string)($_POST['warehouse_kind'] ?? 'main')),
                'profile_type'                  => trim((string)($_POST['profile_type'] ?? 'general')),
                'parent_warehouse_id'           => trim((string)($_POST['parent_warehouse_id'] ?? '')),
                'department_id'                 => trim((string)($_POST['department_id'] ?? '')),
                'doc_prefix'                    => trim((string)($_POST['doc_prefix'] ?? '')),
                'require_lot_no'                => !empty($_POST['require_lot_no']) ? 1 : 0,
                'require_expiry_date'           => !empty($_POST['require_expiry_date']) ? 1 : 0,
                'default_quarantine_on_receive' => !empty($_POST['default_quarantine_on_receive']) ? 1 : 0,
                'block_expired_issue'           => !empty($_POST['block_expired_issue']) ? 1 : 0,
                'expiry_warn_days_critical'     => (int)($_POST['expiry_warn_days_critical'] ?? 30),
                'expiry_warn_days_warn'         => (int)($_POST['expiry_warn_days_warn'] ?? 90),
                'expiry_warn_days_notice'       => (int)($_POST['expiry_warn_days_notice'] ?? 180),
                'icon'                          => $iconIn,
                'theme_tone'                    => trim((string)($_POST['theme_tone'] ?? 'brand')),
                'sort_order'                    => (int)($_POST['sort_order'] ?? 50),
                'is_active'                     => !empty($_POST['is_active']) ? 1 : 0,
                'note'                          => trim((string)($_POST['note'] ?? '')),
                'category_ids'                  => $catIds,
            ];

            if ($action === 'create_wh') {
                $createdId = warehouseCreate($payload, $actorId);
                $_SESSION['wh_ok'] = 'สร้างคลังวัสดุใหม่เรียบร้อยแล้ว';
                $redirectUrl = publicUrl('pm/inventory/warehouses?manage_wh=' . $createdId);
            } else {
                if ($whId <= 0 || !warehouseUpdate($whId, $payload, $actorId)) {
                    throw new InvalidArgumentException('ไม่พบคลังวัสดุที่ต้องการแก้ไข');
                }
                $_SESSION['wh_ok'] = 'บันทึกการตั้งค่าคลังวัสดุเรียบร้อยแล้ว';
                $redirectUrl = publicUrl('pm/inventory/warehouses?manage_wh=' . $whId);
            }
        } elseif ($action === 'assign_user') {
            $targetWhId   = (int)($_POST['warehouse_id'] ?? 0);
            $targetUserId = (int)($_POST['target_user_id'] ?? 0);
            if (!$isWarehouseManager($targetWhId)) {
                throw new RuntimeException('เฉพาะผู้ดูแลระบบ หัวหน้าพัสดุ หรือหัวหน้าคลัง (Manager) ประจำคลังนี้เท่านั้นที่กำหนดสิทธิ์เจ้าหน้าที่ได้');
            }
            if (!$isGlobalManager && $actorId !== null && $targetUserId === $actorId) {
                throw new RuntimeException('ไม่อนุญาตให้แก้ไขหรือยกระดับสิทธิ์ประจำคลังของตนเอง');
            }
            if ($targetUserId <= 0) {
                throw new InvalidArgumentException('กรุณาเลือกเจ้าหน้าที่ที่ต้องการกำหนดสิทธิ์');
            }
            userWarehouseAssign($targetUserId, $targetWhId, [
                'access_level'     => trim((string)($_POST['access_level'] ?? 'operator')),
                'can_receive'      => !empty($_POST['can_receive']) ? 1 : 0,
                'can_issue'        => !empty($_POST['can_issue']) ? 1 : 0,
                'can_approve'      => !empty($_POST['can_approve']) ? 1 : 0,
                'can_count'        => !empty($_POST['can_count']) ? 1 : 0,
                'can_close_period' => !empty($_POST['can_close_period']) ? 1 : 0,
                'is_default'       => !empty($_POST['is_default']) ? 1 : 0,
            ], $actorId);
            $_SESSION['wh_ok'] = 'บันทึกสิทธิ์เจ้าหน้าที่ประจำคลังเรียบร้อยแล้ว';
            $redirectUrl = publicUrl('pm/inventory/warehouses?view=users&manage_wh=' . $targetWhId);
        } elseif ($action === 'revoke_user') {
            $targetWhId   = (int)($_POST['warehouse_id'] ?? 0);
            $targetUserId = (int)($_POST['target_user_id'] ?? 0);
            if (!$isWarehouseManager($targetWhId)) {
                throw new RuntimeException('เฉพาะผู้ดูแลระบบ หัวหน้าพัสดุ หรือหัวหน้าคลัง (Manager) ประจำคลังนี้เท่านั้นที่เพิกถอนสิทธิ์เจ้าหน้าที่ได้');
            }
            if (!$isGlobalManager && $actorId !== null && $targetUserId === $actorId) {
                throw new RuntimeException('ไม่อนุญาตให้เพิกถอนสิทธิ์ประจำคลังของตนเอง');
            }
            userWarehouseRevoke($targetUserId, $targetWhId, $actorId);
            $_SESSION['wh_ok'] = 'เพิกถอนสิทธิ์เจ้าหน้าที่ออกจากคลังนี้เรียบร้อยแล้ว';
            $redirectUrl = publicUrl('pm/inventory/warehouses?view=users&manage_wh=' . $targetWhId);
        } else {
            $_SESSION['wh_err'] = 'คำสั่งไม่ถูกต้อง';
        }
    } catch (PDOException $e) {
        error_log('warehouses.php (' . $action . '): ' . $e->getMessage());
        $_SESSION['wh_err'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['wh_err'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('warehouses.php (' . $action . '): ' . $e->getMessage());
        $_SESSION['wh_err'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    }

    header('Location: ' . $redirectUrl);
    exit;
}

$flashOk  = $_SESSION['wh_ok'] ?? null;
$flashErr = $_SESSION['wh_err'] ?? null;
unset($_SESSION['wh_ok'], $_SESSION['wh_err']);

// ---------------------------------------------------------------------------
// GET: โหลดข้อมูลคลัง หมวดวัสดุ แผนก และรายชื่อผู้ใช้
// ---------------------------------------------------------------------------
$warehouses     = $allowedManageWarehouses;
$mainWarehouses = array_values(array_filter($warehouses, fn($w) => ($w['warehouse_kind'] ?? 'main') === 'main'));
$subWarehouses  = array_values(array_filter($warehouses, fn($w) => ($w['warehouse_kind'] ?? 'main') !== 'main'));
$categories     = masterList('material_categories', true);
$departments    = getActiveDepartments();
$curatedIcons   = whCuratedIcons();

if (empty($warehouses)) {
    $manageWarehouse = null;
} else {
    $manageWarehouse = null;
    foreach ($warehouses as $w) {
        if ((int)$w['id'] === $manageWhId) {
            $manageWarehouse = $w;
            break;
        }
    }
    if ($manageWarehouse === null) {
        $manageWarehouse = $warehouses[0];
        $manageWhId = (int)$manageWarehouse['id'];
    }
}

$assignedUsers = $manageWarehouse !== null ? warehouseUsersList($manageWhId) : [];

$staffCountByWh = [];
try {
    foreach ($pdo->query("SELECT warehouse_id, COUNT(*) AS cnt FROM `user_warehouses` GROUP BY warehouse_id")->fetchAll(PDO::FETCH_ASSOC) as $sc) {
        $staffCountByWh[(int)$sc['warehouse_id']] = (int)$sc['cnt'];
    }
} catch (Throwable $e) {
    // ignore
}

$activeSystemUsers = [];
try {
    $activeSystemUsers = $pdo->query(
        "SELECT u.id, u.username, u.fullname, u.position, d.name AS department_name
         FROM `users` u
         LEFT JOIN `departments` d ON d.id = u.department_id
         WHERE u.status = 'active'
         ORDER BY u.fullname ASC, u.username ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    // ignore
}

$levelLabels = [
    'manager'  => 'หัวหน้าคลัง (Manager — ทุกสิทธิ์รวมปิดงวด)',
    'approver' => 'ผู้อนุมัติประจำคลัง (Approver)',
    'operator' => 'เจ้าหน้าที่ปฏิบัติการคลัง (Operator — รับ/จ่าย/นับ)',
    'viewer'   => 'ผู้เข้าดูข้อมูลคลัง (Viewer)',
];

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .wh-icon-choice {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 8px 10px;
        border-radius: 10px;
        border: 1px solid var(--border);
        background: var(--surface);
        cursor: pointer;
        font-size: 12px;
        transition: border-color 0.15s, background-color 0.15s;
    }
    .wh-icon-choice:hover { background: var(--sunken); }
    .wh-icon-choice.is-picked {
        border-color: var(--from);
        background: var(--t-brand);
        color: var(--k-brand);
        font-weight: 600;
    }
</style>

<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
        ['label' => 'ตั้งค่าคลังวัสดุ & สิทธิ์ประจำคลัง'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ตั้งค่าคลังวัสดุ &amp; สิทธิ์เจ้าหน้าที่ประจำคลัง</h2>
            <p class="text-sm fl-t-sub mt-0.5">
                กำหนดโครงสร้างคลังใหญ่ คลังย่อย รพ.สต. เครือข่าย กติกาบังคับล็อต/วันหมดอายุ/Lot QC และมอบหมายเจ้าหน้าที่ผู้รับผิดชอบแต่ละคลัง
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($isGlobalManager): ?>
            <button type="button" onclick="whOpenCreateModal()" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-plus"></i> เพิ่มคลังวัสดุใหม่
            </button>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกคลังวัสดุ
            </a>
        </div>
    </div>

    <?php if ($flashOk !== null): ?>
        <?php echo renderFlash('ok', $flashOk); ?>
    <?php endif; ?>
    <?php if ($flashErr !== null): ?>
        <?php echo renderFlash('bad', $flashErr); ?>
    <?php endif; ?>

    <?php if ($noWarehouseAccess): ?>
    <section class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-warehouse"></i>
            <b>ยังไม่ได้รับมอบสิทธิ์ประจำคลังวัสดุ</b>
            <p>บัญชีของคุณยังไม่ได้รับมอบหมายเป็นหัวหน้าคลังวัสดุ (Manager) หรือผู้ดูแลระบบ กรุณาติดต่อหัวหน้าพัสดุหรือผู้ดูแลระบบ</p>
        </div>
    </section>
    <?php else: ?>
    <!-- ============= KPI สรุปโครงสร้างคลัง ============= -->
    <div class="fl-kpis">
        <div class="fl-kpi fl-tone-brand">
            <div class="fl-tile"><i class="fa-solid fa-warehouse"></i></div>
            <div class="fl-kpi-body">
                <small>คลังวัสดุทั้งหมด</small>
                <b class="pm-num"><?php echo count($warehouses); ?></b>
                <em>คลังในระบบ</em>
            </div>
        </div>
        <div class="fl-kpi fl-tone-ok">
            <div class="fl-tile"><i class="fa-solid fa-building-shield"></i></div>
            <div class="fl-kpi-body">
                <small>คลังใหญ่ (Main Warehouses)</small>
                <b class="pm-num"><?php echo count($mainWarehouses); ?></b>
                <em>รับของจัดซื้อ / ปิดงวดบัญชีหลัก</em>
            </div>
        </div>
        <div class="fl-kpi fl-tone-info">
            <div class="fl-tile"><i class="fa-solid fa-house-medical"></i></div>
            <div class="fl-kpi-body">
                <small>คลังย่อย &amp; รพ.สต. เครือข่าย</small>
                <b class="pm-num"><?php echo count($subWarehouses); ?></b>
                <em>รับโอนเติมสต็อกจากคลังใหญ่</em>
            </div>
        </div>
    </div>

    <!-- ============= แท็บสลับมุมมอง: ทะเบียนคลังวัสดุ vs สิทธิ์เจ้าหน้าที่ประจำคลัง ============= -->
    <div class="fl-tabs">
        <a href="<?php echo h(publicUrl('pm/inventory/warehouses?view=list&manage_wh=' . $manageWhId)); ?>"
           class="<?php echo $activeView === 'list' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-warehouse"></i> ทะเบียนคลังและกติกาควบคุมล็อต (<?php echo count($warehouses); ?>)
        </a>
        <a href="<?php echo h(publicUrl('pm/inventory/warehouses?view=users&manage_wh=' . $manageWhId)); ?>"
           class="<?php echo $activeView === 'users' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-user-shield"></i> กำหนดเจ้าหน้าที่ผู้รับผิดชอบประจำคลัง
        </a>
    </div>

    <?php if ($activeView === 'list'): ?>
    <!-- ============= SECTION A: ตารางทะเบียนคลังวัสดุ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-list-check fl-t-brand"></i> รายการคลังวัสดุทั้งหมด</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[960px]">
                <thead>
                    <tr>
                        <th>รหัส / ชื่อคลังวัสดุ</th>
                        <th>ระดับ / โปรไฟล์</th>
                        <th>หน่วยงานดูแล / คลังแม่</th>
                        <th>กติกาควบคุมล็อต &amp; วันหมดอายุ</th>
                        <th>หมวดวัสดุที่ผูกไว้</th>
                        <th class="text-center">ผู้ดูแล</th>
                        <th class="text-center">สถานะ</th>
                        <th class="text-right">จัดการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($warehouses as $w):
                        $wid     = (int)$w['id'];
                        $toneCls = whToneClass($w['theme_tone'] ?? 'brand');
                        $active  = (int)$w['is_active'] === 1;
                        $canEditThis = $isWarehouseManager($wid);
                    ?>
                    <tr>
                        <td>
                            <div class="flex items-center gap-2.5">
                                <span class="fl-tile <?php echo h($toneCls); ?>" style="width:36px;height:36px;font-size:15px;">
                                    <i class="<?php echo h($w['icon'] ?: 'fa-solid fa-warehouse'); ?>"></i>
                                </span>
                                <div>
                                    <span class="font-mono text-xs font-bold fl-t-sub pm-num block"><?php echo h($w['code']); ?></span>
                                    <strong class="fl-t-strong"><?php echo h($w['name_th']); ?></strong>
                                </div>
                            </div>
                        </td>
                        <td class="text-xs">
                            <span class="fl-status <?php echo h($toneCls); ?>"><?php echo h(whProfileLabel($w['profile_type'])); ?></span>
                            <span class="block fl-t-sub mt-1"><?php echo h(whKindLabel($w['warehouse_kind'])); ?></span>
                        </td>
                        <td class="text-xs">
                            <span class="block fl-t-strong"><?php echo h($w['department_name'] ?? '-'); ?></span>
                            <?php if (!empty($w['parent_warehouse_name'])): ?>
                                <span class="block fl-t-sub">คลังแม่: <?php echo h($w['parent_warehouse_name']); ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="flex flex-wrap items-center gap-1">
                                <?php if ((int)$w['require_lot_no'] === 1): ?>
                                    <span class="fl-status fl-tone-info">บังคับ Lot</span>
                                <?php endif; ?>
                                <?php if ((int)$w['require_expiry_date'] === 1): ?>
                                    <span class="fl-status fl-tone-warn">บังคับวันหมดอายุ</span>
                                <?php endif; ?>
                                <?php if ((int)$w['default_quarantine_on_receive'] === 1): ?>
                                    <span class="fl-status fl-tone-bad">กักกัน Lot QC</span>
                                <?php endif; ?>
                                <?php if ((int)$w['block_expired_issue'] === 1): ?>
                                    <span class="fl-status fl-tone-ok">บล็อกหมดอายุ</span>
                                <?php endif; ?>
                            </div>
                            <span class="block text-[11px] fl-t-sub mt-1 pm-num">
                                เตือนหมดอายุ: วิกฤต <?php echo (int)$w['expiry_warn_days_critical']; ?> / เตือน <?php echo (int)$w['expiry_warn_days_warn']; ?> / ล่วงหน้า <?php echo (int)$w['expiry_warn_days_notice']; ?> วัน
                            </span>
                        </td>
                        <td class="text-xs">
                            <?php if (empty($w['categories'])): ?>
                                <span class="fl-t-sub">ไม่จำกัดหมวด</span>
                            <?php else: ?>
                                <div class="flex flex-wrap gap-1 max-w-[210px]">
                                    <?php foreach ($w['categories'] as $cat): ?>
                                        <span class="fl-status fl-tone-neutral"><?php echo h($cat['name_th']); ?></span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <a href="<?php echo h(publicUrl('pm/inventory/warehouses?view=users&manage_wh=' . $wid)); ?>"
                               class="fl-status fl-tone-brand hover:underline pm-num">
                                <i class="fa-solid fa-users"></i> <?php echo (int)($staffCountByWh[$wid] ?? 0); ?> คน
                            </a>
                        </td>
                        <td class="text-center">
                            <?php if ($active): ?>
                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> เปิดใช้</span>
                            <?php else: ?>
                                <span class="fl-status fl-tone-neutral"><i class="fa-solid fa-pause"></i> ปิด</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <div class="inline-flex items-center gap-1.5">
                                <a href="<?php echo h(publicUrl('pm/inventory/warehouses?view=users&manage_wh=' . $wid)); ?>"
                                   class="cc-btn cc-btn-ghost cc-btn-sm" title="จัดการเจ้าหน้าที่ประจำคลังนี้">
                                    <i class="fa-solid fa-user-shield"></i> สิทธิ์ผู้ใช้
                                </a>
                                <?php if ($canEditThis): ?>
                                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm"
                                        data-wh="<?php echo h(json_encode($w, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)); ?>"
                                        onclick="whOpenEditModal(JSON.parse(this.dataset.wh))">
                                    <i class="fa-solid fa-pen"></i> แก้ไข
                                </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php else: ?>
    <!-- ============= SECTION B: กำหนดสิทธิ์เจ้าหน้าที่ประจำคลัง (user_warehouses) ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div class="flex flex-wrap items-center gap-2.5">
                <h3><i class="fa-solid fa-user-shield fl-t-brand"></i> เจ้าหน้าที่ผู้รับผิดชอบประจำคลัง:</h3>
                <form method="GET" action="<?php echo h(publicUrl('pm/inventory/warehouses')); ?>" class="inline-flex items-center gap-2">
                    <input type="hidden" name="view" value="users">
                    <select name="manage_wh" onchange="this.form.submit()" class="cc-select" style="width: auto; min-width: 250px;">
                        <?php foreach ($warehouses as $w): ?>
                        <option value="<?php echo (int)$w['id']; ?>" <?php echo ((int)$w['id'] === $manageWhId) ? 'selected' : ''; ?>>
                            <?php echo h($w['code'] . ' — ' . $w['name_th']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
        </div>

        <?php if ($manageWarehouse !== null):
            $canAssignHere = $isWarehouseManager($manageWhId);
        ?>
        <div class="fl-box-body space-y-6">
            <?php if ($canAssignHere): ?>
            <form method="POST" action="<?php echo h(publicUrl('pm/inventory/warehouses')); ?>" class="p-4 rounded-xl border fl-bd fl-bg-sunken space-y-4">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="assign_user">
                <input type="hidden" name="manage_wh" value="<?php echo (int)$manageWhId; ?>">
                <input type="hidden" name="warehouse_id" value="<?php echo (int)$manageWhId; ?>">

                <h4 class="text-sm font-bold fl-t-strong flex items-center gap-2">
                    <i class="fa-solid fa-user-plus fl-t-brand"></i>
                    เพิ่มหรือปรับปรุงสิทธิ์เจ้าหน้าที่ในคลัง <?php echo h($manageWarehouse['name_th']); ?>
                </h4>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div class="fl-field">
                        <label for="f_target_user_id" class="cc-label">เลือกเจ้าหน้าที่ <span class="text-rose-500">*</span></label>
                        <select id="f_target_user_id" name="target_user_id" required class="cc-select">
                            <option value="">— เลือกเจ้าหน้าที่ในระบบ —</option>
                            <?php foreach ($activeSystemUsers as $su): ?>
                            <option value="<?php echo (int)$su['id']; ?>">
                                <?php echo h($su['fullname'] . ' (' . $su['username'] . ')' . (!empty($su['department_name']) ? ' · ' . $su['department_name'] : '')); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label for="f_access_level" class="cc-label">ระดับหน้าที่ประจำคลัง</label>
                        <select id="f_access_level" name="access_level" onchange="whSyncLevelPresets(this.value)" class="cc-select">
                            <?php foreach ($levelLabels as $lk => $ll): ?>
                            <option value="<?php echo h($lk); ?>" <?php echo $lk === 'operator' ? 'selected' : ''; ?>><?php echo h($ll); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-5 pt-1">
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t cursor-pointer">
                        <input type="checkbox" id="p_can_receive" name="can_receive" value="1" checked class="w-4 h-4 rounded">
                        <span>รับของเข้าคลัง / ตรวจ Lot QC</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t cursor-pointer">
                        <input type="checkbox" id="p_can_issue" name="can_issue" value="1" checked class="w-4 h-4 rounded">
                        <span>จ่ายของตามใบเบิก / โอนออก</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t cursor-pointer">
                        <input type="checkbox" id="p_can_approve" name="can_approve" value="1" class="w-4 h-4 rounded">
                        <span>อนุมัติใบเบิกประจำคลัง</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t cursor-pointer">
                        <input type="checkbox" id="p_can_count" name="can_count" value="1" checked class="w-4 h-4 rounded">
                        <span>ตรวจนับสต็อก / แก้ไขทะเบียน</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t cursor-pointer">
                        <input type="checkbox" id="p_can_close" name="can_close_period" value="1" class="w-4 h-4 rounded">
                        <span>ปิดงวดบัญชีรายเดือน</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t-brand cursor-pointer">
                        <input type="checkbox" id="p_is_default" name="is_default" value="1" checked class="w-4 h-4 rounded">
                        <span>ตั้งเป็นคลังหลักเริ่มต้นเมื่อเข้าสู่ระบบ</span>
                    </label>
                </div>

                <div>
                    <button type="submit" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk"></i> บันทึกสิทธิ์ประจำคลัง
                    </button>
                </div>
            </form>
            <?php endif; ?>

            <div class="fl-table-wrap rounded-xl border fl-bd">
                <table class="fl-table min-w-[760px]">
                    <thead>
                        <tr>
                            <th>ชื่อ-สกุล / ชื่อผู้ใช้</th>
                            <th>แผนก / ตำแหน่ง</th>
                            <th>ระดับหน้าที่</th>
                            <th>สิทธิ์ปฏิบัติการในคลังนี้</th>
                            <th class="text-center">คลังหลัก</th>
                            <th class="text-right">จัดการ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($assignedUsers)): ?>
                        <tr><td colspan="6">
                            <div class="fl-empty">
                                <i class="fa-solid fa-users-slash"></i>
                                <b>ยังไม่ได้กำหนดเจ้าหน้าที่เฉพาะเจาะจงในคลังนี้</b>
                                <p>ผู้ดูแลระบบและหัวหน้าพัสดุ (Supply Head) สามารถเข้าดูแลได้ทุกคลังโดยอัตโนมัติ</p>
                            </div>
                        </td></tr>
                        <?php else: foreach ($assignedUsers as $au): ?>
                        <tr>
                            <td>
                                <strong class="fl-t-strong"><?php echo h($au['fullname']); ?></strong>
                                <span class="block text-xs font-mono fl-t-sub"><?php echo h($au['username']); ?></span>
                            </td>
                            <td class="text-xs">
                                <span class="block fl-t"><?php echo h($au['department_name'] ?? ($au['department'] ?? '-')); ?></span>
                                <span class="fl-t-sub"><?php echo h($au['position'] ?? ''); ?></span>
                            </td>
                            <td>
                                <span class="fl-status fl-tone-brand"><?php echo h(ucfirst((string)$au['access_level'])); ?></span>
                            </td>
                            <td>
                                <div class="flex flex-wrap gap-1">
                                    <?php if ((int)$au['can_receive'] === 1): ?><span class="fl-status fl-tone-ok">รับเข้า/QC</span><?php endif; ?>
                                    <?php if ((int)$au['can_issue'] === 1): ?><span class="fl-status fl-tone-info">จ่าย/โอน</span><?php endif; ?>
                                    <?php if ((int)$au['can_approve'] === 1): ?><span class="fl-status fl-tone-warn">อนุมัติ</span><?php endif; ?>
                                    <?php if ((int)$au['can_count'] === 1): ?><span class="fl-status fl-tone-neutral">ตรวจนับ</span><?php endif; ?>
                                    <?php if ((int)$au['can_close_period'] === 1): ?><span class="fl-status fl-tone-bad">ปิดงวด</span><?php endif; ?>
                                </div>
                            </td>
                            <td class="text-center">
                                <?php if ((int)$au['is_default'] === 1): ?>
                                    <span class="fl-status fl-tone-ok"><i class="fa-solid fa-star"></i> คลังหลัก</span>
                                <?php else: ?>
                                    <span class="text-xs fl-t-sub">-</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right">
                                <?php if ($canAssignHere): ?>
                                <form method="POST" action="<?php echo h(publicUrl('pm/inventory/warehouses')); ?>" class="inline wh-revoke-form" data-user="<?php echo h($au['fullname']); ?>">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="action" value="revoke_user">
                                    <input type="hidden" name="manage_wh" value="<?php echo (int)$manageWhId; ?>">
                                    <input type="hidden" name="warehouse_id" value="<?php echo (int)$manageWhId; ?>">
                                    <input type="hidden" name="target_user_id" value="<?php echo (int)$au['user_id']; ?>">
                                    <button type="submit" class="cc-btn cc-btn-danger cc-btn-sm">
                                        <i class="fa-solid fa-user-minus"></i> เพิกถอน
                                    </button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</div>

<!-- ============= MODAL เพิ่ม / แก้ไขคลังวัสดุ ============= -->
<dialog id="whModal" class="fl-modal fl-modal-lg" aria-labelledby="whModalTitle">
    <form method="POST" id="whForm" action="<?php echo h(publicUrl('pm/inventory/warehouses')); ?>" class="fl-modal-shell">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" id="whFormAction" value="create_wh">
        <input type="hidden" name="id" id="whId" value="0">
        <input type="hidden" name="manage_wh" value="<?php echo (int)$manageWhId; ?>">

        <div class="fl-modal-head">
            <span id="whModalTitle"><i class="fa-solid fa-warehouse fl-t-brand"></i> ตั้งค่าคลังวัสดุ</span>
            <button type="button" onclick="document.getElementById('whModal').close()" class="fl-iconbtn" style="width:32px;height:32px;" aria-label="ปิด">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="fl-modal-body space-y-5">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                <div class="fl-field">
                    <label for="wh_code" class="cc-label">รหัสคลังวัสดุ <span class="text-rose-500">*</span></label>
                    <input type="text" id="wh_code" name="code" maxlength="30" required class="cc-input font-mono uppercase" placeholder="เช่น WH-DRUG, SUB-ER">
                </div>
                <div class="fl-field sm:col-span-2">
                    <label for="wh_name_th" class="cc-label">ชื่อคลังวัสดุ (ภาษาไทย) <span class="text-rose-500">*</span></label>
                    <input type="text" id="wh_name_th" name="name_th" maxlength="150" required class="cc-input" placeholder="เช่น คลังยาเวชภัณฑ์, คลังย่อยห้องฉุกเฉิน ER">
                </div>

                <div class="fl-field">
                    <label for="wh_kind" class="cc-label">ระดับคลัง</label>
                    <select id="wh_kind" name="warehouse_kind" class="cc-select">
                        <option value="main">คลังใหญ่ (Main Warehouse)</option>
                        <option value="sub">คลังย่อยภายในโรงพยาบาล (Sub-Warehouse)</option>
                        <option value="pcu">คลัง รพ.สต. เครือข่าย (PCU / CUP)</option>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="wh_profile" class="cc-label">โปรไฟล์วิชาชีพคลัง</label>
                    <select id="wh_profile" name="profile_type" onchange="whApplyProfileDefaults(this.value)" class="cc-select">
                        <option value="general">พัสดุทั่วไป / สำนักงาน</option>
                        <option value="pharmacy">คลังยา (GSP / FEFO)</option>
                        <option value="lab">คลัง Lab (ISO 15189)</option>
                        <option value="medical_supply">เวชภัณฑ์มิใช่ยา / จ่ายกลาง</option>
                        <option value="dental">คลังทันตกรรม</option>
                        <option value="computer">คลังคอมพิวเตอร์และ IT</option>
                        <option value="maintenance">คลังช่างและซ่อมบำรุง</option>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="wh_parent" class="cc-label">คลังแม่ต้นสังกัด (สำหรับคลังย่อย/รพ.สต.)</label>
                    <select id="wh_parent" name="parent_warehouse_id" class="cc-select">
                        <option value="">— ไม่มี (เป็นคลังใหญ่) —</option>
                        <?php foreach ($mainWarehouses as $mw): ?>
                        <option value="<?php echo (int)$mw['id']; ?>"><?php echo h($mw['code'] . ' — ' . $mw['name_th']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="fl-field">
                    <label for="wh_dept" class="cc-label">แผนก/กลุ่มงานผู้รับผิดชอบ</label>
                    <select id="wh_dept" name="department_id" class="cc-select">
                        <option value="">— ไม่ระบุ —</option>
                        <?php foreach ($departments as $d): ?>
                        <option value="<?php echo (int)$d['id']; ?>"><?php echo h($d['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="wh_tone" class="cc-label">โทนสีป้ายคลัง (Theme Tone)</label>
                    <select id="wh_tone" name="theme_tone" class="cc-select">
                        <option value="brand">Brand (ฟ้าน้ำทะเล / สีหลัก รพ.)</option>
                        <option value="ok">Emerald (เขียวมรกต — คลังยา)</option>
                        <option value="info">Ocean (ฟ้าน้ำเงิน — คลัง Lab)</option>
                        <option value="warn">Amber (เหลืองอำพัน — คลังช่าง)</option>
                        <option value="bad">Rose (ชมพูแดง — เวชภัณฑ์/ฉุกเฉิน)</option>
                        <option value="neutral">Slate (เทาสุภาพ — คอมพิวเตอร์)</option>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="wh_sort" class="cc-label">ลำดับการแสดงผล</label>
                    <input type="number" id="wh_sort" name="sort_order" value="50" min="1" max="999" class="cc-input pm-num-r">
                </div>
            </div>

            <!-- FONT AWESOME ICON PICKER -->
            <div>
                <label class="cc-label">ไอคอนประจำคลัง (Font Awesome — มาตรฐานระบบ)</label>
                <input type="hidden" id="wh_icon" name="icon" value="fa-solid fa-warehouse">
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 mt-1" id="whIconGrid">
                    <?php foreach ($curatedIcons as $icCls => $icName): ?>
                    <button type="button" class="wh-icon-choice" data-icon="<?php echo h($icCls); ?>" onclick="whPickIcon('<?php echo h($icCls); ?>')">
                        <i class="<?php echo h($icCls); ?> text-sm shrink-0"></i>
                        <span class="truncate"><?php echo h($icName); ?></span>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- LOT / EXPIRY / QC GOVERNANCE RULES -->
            <div class="p-4 rounded-xl border fl-bd fl-bg-sunken space-y-3">
                <h4 class="text-xs font-bold fl-t-strong">กติกาการควบคุมล็อต วันหมดอายุ และคุณภาพ (Governance Rules)</h4>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t cursor-pointer">
                        <input type="checkbox" id="wh_req_lot" name="require_lot_no" value="1" class="w-4 h-4 rounded">
                        <span>บังคับระบุเลขล็อต (Lot No.) ทุกครั้งที่รับของเข้าคลัง</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t cursor-pointer">
                        <input type="checkbox" id="wh_req_exp" name="require_expiry_date" value="1" class="w-4 h-4 rounded">
                        <span>บังคับระบุวันหมดอายุ (Expiry Date) เพื่อเรียง FEFO</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t cursor-pointer">
                        <input type="checkbox" id="wh_def_quar" name="default_quarantine_on_receive" value="1" class="w-4 h-4 rounded">
                        <span>กักกันล็อตใหม่อัตโนมัติเพื่อรอผลตรวจ Lot QC (ISO 15189 Lab)</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs font-semibold fl-t cursor-pointer">
                        <input type="checkbox" id="wh_blk_exp" name="block_expired_issue" value="1" checked class="w-4 h-4 rounded">
                        <span>บล็อกห้ามตัดจ่ายล็อตที่หมดอายุแล้วโดยอัตโนมัติ</span>
                    </label>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-2">
                    <div class="fl-field">
                        <label for="wh_warn_crit" class="cc-label">เตือนหมดอายุระดับวิกฤต (วัน)</label>
                        <input type="number" id="wh_warn_crit" name="expiry_warn_days_critical" min="1" value="30" class="cc-input pm-num-r">
                    </div>
                    <div class="fl-field">
                        <label for="wh_warn_warn" class="cc-label">เตือนหมดอายุระดับเฝ้าระวัง (วัน)</label>
                        <input type="number" id="wh_warn_warn" name="expiry_warn_days_warn" min="1" value="90" class="cc-input pm-num-r">
                    </div>
                    <div class="fl-field">
                        <label for="wh_warn_note" class="cc-label">แจ้งทราบล่วงหน้า (วัน)</label>
                        <input type="number" id="wh_warn_note" name="expiry_warn_days_notice" min="1" value="180" class="cc-input pm-num-r">
                    </div>
                </div>
            </div>

            <!-- MAPPED MATERIAL CATEGORIES -->
            <div>
                <label class="cc-label">หมวดวัสดุที่จัดเก็บในคลังนี้ (ใช้กรองรายการวัสดุเริ่มต้น)</label>
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 mt-1 p-3 rounded-xl border fl-bd">
                    <?php foreach ($categories as $cat): ?>
                    <label class="inline-flex items-center gap-2 text-xs fl-t cursor-pointer">
                        <input type="checkbox" name="category_ids[]" value="<?php echo (int)$cat['id']; ?>" class="wh-cat-cb w-4 h-4 rounded">
                        <span><?php echo h($cat['name_th']); ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-center">
                <div class="fl-field sm:col-span-2">
                    <label for="wh_note" class="cc-label">หมายเหตุประจำคลัง</label>
                    <input type="text" id="wh_note" name="note" maxlength="500" class="cc-input">
                </div>
                <label class="inline-flex items-center gap-2 text-sm font-semibold fl-t cursor-pointer pt-4">
                    <input type="checkbox" id="wh_active" name="is_active" value="1" checked class="w-4 h-4 rounded">
                    <span>เปิดใช้งานคลังนี้</span>
                </label>
            </div>
        </div>

        <div class="fl-modal-foot">
            <button type="button" onclick="document.getElementById('whModal').close()" class="cc-btn cc-btn-ghost">ยกเลิก</button>
            <button type="submit" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-floppy-disk"></i>
                <span id="whSubmitLabel">บันทึกคลังวัสดุ</span>
            </button>
        </div>
    </form>
</dialog>

<script>
function whPickIcon(iconCls) {
    document.getElementById('wh_icon').value = iconCls;
    document.querySelectorAll('#whIconGrid .wh-icon-choice').forEach(function (btn) {
        btn.classList.toggle('is-picked', btn.getAttribute('data-icon') === iconCls);
    });
}

function whApplyProfileDefaults(profile) {
    if (document.getElementById('whFormAction').value !== 'create_wh') return;
    if (profile === 'pharmacy') {
        document.getElementById('wh_req_lot').checked = true;
        document.getElementById('wh_req_exp').checked = true;
        document.getElementById('wh_def_quar').checked = false;
        document.getElementById('wh_blk_exp').checked = true;
        document.getElementById('wh_warn_crit').value = 90;
        document.getElementById('wh_warn_warn').value = 180;
        document.getElementById('wh_warn_note').value = 365;
        whPickIcon('fa-solid fa-pills');
    } else if (profile === 'lab') {
        document.getElementById('wh_req_lot').checked = true;
        document.getElementById('wh_req_exp').checked = true;
        document.getElementById('wh_def_quar').checked = true;
        document.getElementById('wh_blk_exp').checked = true;
        document.getElementById('wh_warn_crit').value = 30;
        document.getElementById('wh_warn_warn').value = 90;
        document.getElementById('wh_warn_note').value = 180;
        whPickIcon('fa-solid fa-flask-vial');
    }
}

function whOpenCreateModal() {
    var f = document.getElementById('whForm');
    f.reset();
    document.getElementById('whFormAction').value = 'create_wh';
    document.getElementById('whId').value = '0';
    document.getElementById('whModalTitle').innerHTML = '<i class="fa-solid fa-plus fl-t-brand"></i> เพิ่มคลังวัสดุใหม่';
    document.getElementById('whSubmitLabel').textContent = 'สร้างคลังวัสดุ';
    document.querySelectorAll('.wh-cat-cb').forEach(function (cb) { cb.checked = false; });
    whPickIcon('fa-solid fa-warehouse');
    document.getElementById('whModal').showModal();
}

function whOpenEditModal(w) {
    document.getElementById('whFormAction').value = 'update_wh';
    document.getElementById('whId').value = w.id;
    document.getElementById('whModalTitle').innerHTML = '<i class="fa-solid fa-pen fl-t-brand"></i> แก้ไขคลังวัสดุ: ' + (w.code || '');
    document.getElementById('whSubmitLabel').textContent = 'บันทึกการแก้ไข';

    document.getElementById('wh_code').value = w.code || '';
    document.getElementById('wh_name_th').value = w.name_th || '';
    document.getElementById('wh_kind').value = w.warehouse_kind || 'main';
    document.getElementById('wh_profile').value = w.profile_type || 'general';
    document.getElementById('wh_parent').value = w.parent_warehouse_id || '';
    document.getElementById('wh_dept').value = w.department_id || '';
    document.getElementById('wh_tone').value = w.theme_tone || 'brand';
    document.getElementById('wh_sort').value = w.sort_order ?? 50;
    document.getElementById('wh_req_lot').checked = parseInt(w.require_lot_no || 0, 10) === 1;
    document.getElementById('wh_req_exp').checked = parseInt(w.require_expiry_date || 0, 10) === 1;
    document.getElementById('wh_def_quar').checked = parseInt(w.default_quarantine_on_receive || 0, 10) === 1;
    document.getElementById('wh_blk_exp').checked = parseInt(w.block_expired_issue || 0, 10) === 1;
    document.getElementById('wh_warn_crit').value = w.expiry_warn_days_critical ?? 30;
    document.getElementById('wh_warn_warn').value = w.expiry_warn_days_warn ?? 90;
    document.getElementById('wh_warn_note').value = w.expiry_warn_days_notice ?? 180;
    document.getElementById('wh_note').value = w.note || '';
    document.getElementById('wh_active').checked = parseInt(w.is_active || 0, 10) === 1;

    var cids = (w.category_ids || []).map(function (x) { return parseInt(x, 10); });
    document.querySelectorAll('.wh-cat-cb').forEach(function (cb) {
        cb.checked = cids.indexOf(parseInt(cb.value, 10)) !== -1;
    });
    whPickIcon(w.icon || 'fa-solid fa-warehouse');
    document.getElementById('whModal').showModal();
}

function whSyncLevelPresets(level) {
    var rcv = document.getElementById('p_can_receive');
    var iss = document.getElementById('p_can_issue');
    var app = document.getElementById('p_can_approve');
    var cnt = document.getElementById('p_can_count');
    var cls = document.getElementById('p_can_close');
    if (!rcv) return;
    if (level === 'manager') {
        rcv.checked = iss.checked = app.checked = cnt.checked = cls.checked = true;
    } else if (level === 'approver') {
        app.checked = true; rcv.checked = iss.checked = cnt.checked = true; cls.checked = false;
    } else if (level === 'operator') {
        rcv.checked = iss.checked = cnt.checked = true; app.checked = cls.checked = false;
    } else {
        rcv.checked = iss.checked = app.checked = cnt.checked = cls.checked = false;
    }
}

document.querySelectorAll('.wh-revoke-form').forEach(function (f) {
    f.addEventListener('submit', function (e) {
        if (f.dataset.confirmed === '1') return;
        e.preventDefault();
        var uname = f.getAttribute('data-user') || 'ผู้ใช้คนนี้';
        window.pmConfirm('ยืนยันเพิกถอนสิทธิ์ "' + uname + '" ออกจากคลังวัสดุนี้?', {
            title: 'ยืนยันเพิกถอนสิทธิ์ประจำคลัง',
            confirmText: 'เพิกถอนสิทธิ์',
            danger: true
        }).then(function (ok) {
            if (ok) { f.dataset.confirmed = '1'; f.submit(); }
        });
    });
});
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
