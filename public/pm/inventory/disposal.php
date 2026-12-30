<?php
// public/pm/inventory/disposal.php — ระบบตัดจำหน่ายวัสดุเสื่อมสภาพ (จว.), Auto-PR (จจ.) และยืม-คืนเวชภัณฑ์ระหว่าง รพ. (ยค.) (Module E)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'ตัดจำหน่ายวัสดุ ยืม-คืน CUP และสร้างใบขอซื้ออัตโนมัติ';
require __DIR__ . '/../../../src/init.php';

if (!can('inventory.material.view') && !can('inventory.material.manage')) {
    $_SESSION['error'] = 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้';
    header('Location: ' . homeUrl());
    exit;
}

if (is_file(__DIR__ . '/_warehouse_bar.php')) {
    require_once __DIR__ . '/_warehouse_bar.php';
}
require_once __DIR__ . '/../../../src/modules/inventory/warehouses.php';
require_once __DIR__ . '/../../../src/modules/inventory/materials.php';
require_once __DIR__ . '/../../../src/modules/inventory/lots.php';
require_once __DIR__ . '/../../../src/modules/inventory/disposals_autopr.php';
require_once __DIR__ . '/../../../src/modules/procurement/committees.php';
require_once __DIR__ . '/../../../src/modules/shared/attachments.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId                  = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$isGlobalWh              = hasGlobalWarehouseAccess($userId);
$allowedViewWarehouses   = userAllowedWarehouses($userId, 'inventory.material.view');
$allowedManageWarehouses = userAllowedWarehouses($userId, 'inventory.material.manage');
$noWarehouseAccess       = !$isGlobalWh && empty($allowedViewWarehouses) && empty($allowedManageWarehouses);
$canManage               = can('inventory.material.manage');
$canAutoPr               = can('procurement.request.create');

$activeTab = (string)($_GET['tab'] ?? 'dispose');
if (!in_array($activeTab, ['dispose', 'autopr', 'loan'], true)) {
    $activeTab = 'dispose';
}

$viewDisposalId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$rawWh = $_GET['warehouse_id'] ?? ($_GET['switch_wh'] ?? null);
if ($rawWh !== null && $rawWh !== '' && $rawWh !== 'all' && ctype_digit((string)$rawWh) && (int)$rawWh > 0) {
    $candWhId = (int)$rawWh;
    if ($isGlobalWh || canOnWarehouse('inventory.material.view|inventory.material.manage', $candWhId, $userId)) {
        $selectedWhId = $candWhId;
        setActiveWarehouse($selectedWhId);
    } else {
        $selectedWhId = activeWarehouseSelection($userId, false);
    }
} else {
    $selectedWhId = activeWarehouseSelection($userId, true);
}
if ($noWarehouseAccess) {
    $selectedWhId = null;
} elseif (!$isGlobalWh) {
    if ($selectedWhId === null || $selectedWhId <= 0 || !canOnWarehouse('inventory.material.view|inventory.material.manage', $selectedWhId, $userId)) {
        $firstWh = !empty($allowedManageWarehouses) ? $allowedManageWarehouses[0] : $allowedViewWarehouses[0];
        $selectedWhId = (int)$firstWh['id'];
        setActiveWarehouse($selectedWhId);
    }
} elseif ($selectedWhId === 0) {
    $selectedWhId = null;
}

$reasonLabels = [
    'expired'   => 'หมดอายุตามฉลาก / หลังเปิดใช้',
    'damaged'   => 'ชำรุด / แตกหัก / เสื่อมสภาพ',
    'recalled'  => 'บริษัท/อย. เรียกคืนล็อต (Recall)',
    'qc_failed' => 'ไม่ผ่านการตรวจรับรองคุณภาพ (Lot QC Fail)',
    'obsolete'  => 'เลิกใช้งานในโรงพยาบาล',
];

$error   = null;
$success = $_SESSION['pm_inv_disp_ok'] ?? null;
unset($_SESSION['pm_inv_disp_ok']);

// =============================================================================
// ประมวลผล POST ทั้ง 3 แท็บ ก่อน include header.php เสมอ
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        http_response_code(400);
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } else {
        try {
            if ($action === 'create_disposal') {
                requirePermission('inventory.material.manage');
                $postWhId = (int)($_POST['warehouse_id'] ?? ($selectedWhId ?: 0));
                if ($postWhId <= 0 || !canOnWarehouse('inventory.material.manage', $postWhId, $userId)) {
                    throw new RuntimeException('คุณไม่มีสิทธิ์สร้างใบขอตัดจำหน่ายวัสดุในคลังที่เลือก');
                }
                $lotIds   = is_array($_POST['lot_ids'] ?? null) ? $_POST['lot_ids'] : [];
                $qtys     = is_array($_POST['lot_qty'] ?? null) ? $_POST['lot_qty'] : [];
                $notes    = is_array($_POST['lot_note'] ?? null) ? $_POST['lot_note'] : [];

                $items = [];
                foreach ($lotIds as $lidRaw) {
                    $lid = (int)$lidRaw;
                    if ($lid <= 0) {
                        continue;
                    }
                    $q = trim((string)($qtys[$lid] ?? ''));
                    if ($q === '' || (float)$q <= 0) {
                        continue;
                    }
                    $items[] = [
                        'lot_id' => $lid,
                        'qty'    => $q,
                        'note'   => trim((string)($notes[$lid] ?? '')),
                    ];
                }

                $newId = createStockDisposal([
                    'warehouse_id'    => $postWhId,
                    'disposal_date'   => $_POST['disposal_date'] ?? date('Y-m-d'),
                    'disposal_reason' => $_POST['disposal_reason'] ?? 'expired',
                    'committee_id'    => !empty($_POST['committee_id']) ? (int)$_POST['committee_id'] : null,
                    'note'            => $_POST['note'] ?? null,
                ], $items, $userId);

                if (!empty($_FILES['evidence_file']['name']) && (int)($_FILES['evidence_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    attachFile('stock_disposal', $newId, $_FILES['evidence_file'], $userId);
                }

                $_SESSION['pm_inv_disp_ok'] = 'สร้างใบขอตัดจำหน่ายวัสดุ (จว.) เรียบร้อยแล้ว รอผู้มีอำนาจพิจารณาอนุมัติ';
                header('Location: ' . publicUrl('pm/inventory/disposal?id=' . $newId));
                exit;
            } elseif ($action === 'decide_disposal') {
                $dispId   = (int)($_POST['disposal_id'] ?? 0);
                $viewDisposalId = $dispId;
                $decision = (string)($_POST['decision'] ?? '');
                $comment  = trim((string)($_POST['comment'] ?? ''));

                $targetDisp = $dispId > 0 ? stockDisposalGet($dispId) : null;
                if ($targetDisp === null) {
                    throw new InvalidArgumentException("ไม่พบใบตัดจำหน่ายวัสดุรหัส {$dispId}");
                }
                $dispWhId = (int)($targetDisp['warehouse_id'] ?? 0);
                $creatorId = $targetDisp['created_by'] !== null ? (int)$targetDisp['created_by'] : null;
                $hasApproverRole = canApprove('inventory.period.close', $creatorId, $userId)
                    || canApprove('asset.disposal.approve', $creatorId, $userId);
                if (!$hasApproverRole || (!$isGlobalWh && !canOnWarehouse('inventory.period.close', $dispWhId, $userId))) {
                    throw new RuntimeException('คุณไม่มีสิทธิ์พิจารณาอนุมัติใบตัดจำหน่ายวัสดุของคลังนี้');
                }

                decideStockDisposal($dispId, $decision, $comment !== '' ? $comment : null, $userId);
                $_SESSION['pm_inv_disp_ok'] = ($decision === 'approve')
                    ? 'อนุมัติใบตัดจำหน่ายวัสดุและตัดยอดล็อตผ่านสมุดบัญชีคลัง (dispose) เรียบร้อยแล้ว'
                    : 'บันทึกผลการไม่อนุมัติใบตัดจำหน่ายวัสดุเรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/inventory/disposal?id=' . $dispId));
                exit;
            } elseif ($action === 'generate_autopr') {
                if (!$canAutoPr) {
                    throw new RuntimeException('คุณไม่มีสิทธิ์สร้างรายงานขอซื้อขอจ้าง');
                }
                $activeTab = 'autopr';
                $prWhId    = !empty($_POST['warehouse_id']) ? (int)$_POST['warehouse_id'] : null;
                if (!$isGlobalWh && ($prWhId === null || !canOnWarehouse('inventory.material.view|inventory.material.manage', $prWhId, $userId))) {
                    throw new RuntimeException('คุณไม่มีสิทธิ์สร้างรายงานขอซื้อขอจ้างสำหรับคลังวัสดุนี้');
                }
                $matIds    = is_array($_POST['material_ids'] ?? null) ? array_map('intval', $_POST['material_ids']) : [];
                $repairId  = !empty($_POST['repair_id']) ? (int)$_POST['repair_id'] : null;

                $prId = generateAutoPrFromLowStock($prWhId, $matIds, $userId, $repairId);
                $_SESSION['pm_proc_req_success'] = 'สร้างรายงานขอซื้อขอจ้างอัตโนมัติ (จจ.) จากรายการต่ำกว่าจุดสั่งซื้อเรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/procurement/request?id=' . $prId));
                exit;
            } elseif ($action === 'create_stock_loan') {
                requirePermission('inventory.material.manage');
                $activeTab = 'loan';
                $loanWhId = (int)($_POST['warehouse_id'] ?? ($selectedWhId ?: 0));
                if ($loanWhId <= 0 || !canOnWarehouse('inventory.material.manage', $loanWhId, $userId)) {
                    throw new RuntimeException('คุณไม่มีสิทธิ์บันทึกรายการยืม-คืนเวชภัณฑ์ในคลังที่เลือก');
                }
                $loanId = createStockLoan([
                    'warehouse_id'     => $loanWhId,
                    'direction'        => $_POST['direction'] ?? 'lend_out',
                    'partner_hospital' => $_POST['partner_hospital'] ?? '',
                    'material_id'      => (int)($_POST['material_id'] ?? 0),
                    'source_lot_id'    => !empty($_POST['source_lot_id']) ? (int)$_POST['source_lot_id'] : null,
                    'qty'              => $_POST['qty'] ?? '',
                    'unit_cost'        => $_POST['unit_cost'] ?? '0',
                    'lot_no'           => $_POST['lot_no'] ?? null,
                    'expiry_date'      => $_POST['expiry_date'] ?? null,
                    'loan_date'        => $_POST['loan_date'] ?? date('Y-m-d'),
                    'due_date'         => $_POST['due_date'] ?? null,
                    'note'             => $_POST['note'] ?? null,
                ], $userId);

                $_SESSION['pm_inv_disp_ok'] = 'บันทึกใบยืม-คืนเวชภัณฑ์ระหว่างโรงพยาบาล (ยค.) และเดินบัญชีคลังเรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/inventory/disposal?tab=loan'));
                exit;
            } elseif ($action === 'settle_stock_loan') {
                requirePermission('inventory.material.manage');
                $activeTab = 'loan';
                $loanId = (int)($_POST['loan_id'] ?? 0);
                $lStmt = $pdo->prepare("SELECT warehouse_id FROM `stock_loans` WHERE id = ? LIMIT 1");
                $lStmt->execute([$loanId]);
                $loanWhId = (int)$lStmt->fetchColumn();
                if ($loanWhId <= 0 || !canOnWarehouse('inventory.material.manage', $loanWhId, $userId)) {
                    throw new RuntimeException('คุณไม่มีสิทธิ์ปิดบัญชีคืนเวชภัณฑ์ในคลังนี้');
                }
                settleStockLoan($loanId, [
                    'settled_date'  => $_POST['settled_date'] ?? date('Y-m-d'),
                    'lot_no'        => $_POST['lot_no'] ?? null,
                    'expiry_date'   => $_POST['expiry_date'] ?? null,
                    'return_lot_id' => !empty($_POST['return_lot_id']) ? (int)$_POST['return_lot_id'] : null,
                ], $userId);

                $_SESSION['pm_inv_disp_ok'] = 'ปิดบัญชีรับคืน/ส่งคืนเวชภัณฑ์ระหว่างโรงพยาบาลเรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/inventory/disposal?tab=loan'));
                exit;
            } else {
                http_response_code(400);
                $error = 'คำสั่งไม่ถูกต้อง';
            }
        } catch (PDOException $e) {
            error_log('pm/inventory/disposal.php (' . $action . '): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            http_response_code(400);
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('pm/inventory/disposal.php (' . $action . '): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
}

// =============================================================================
// โหลดข้อมูลแสดงผล ก่อน include header.php
// =============================================================================
$warehouses      = $allowedManageWarehouses;
$activeFormWhId  = 0;
if ($selectedWhId !== null && $selectedWhId > 0 && canOnWarehouse('inventory.material.manage', $selectedWhId, $userId)) {
    $activeFormWhId = $selectedWhId;
} elseif (!empty($allowedManageWarehouses)) {
    $activeFormWhId = (int)$allowedManageWarehouses[0]['id'];
}
$canManageActiveWh = !$noWarehouseAccess && $activeFormWhId > 0 && canOnWarehouse('inventory.material.manage', $activeFormWhId, $userId);
$disposalDetail  = null;
$forbidden       = false;
$disposalFiles   = [];
$canDecideDetail = false;
$disposableLots  = [];
$disposalsList   = [];
$committees      = [];
$autoPrItems     = [];
$stockLoans      = [];
$materialsJs     = [];
$availableLotsJs = [];
$loadError       = null;

try {
    if ($viewDisposalId > 0) {
        $disposalDetail = stockDisposalGet($viewDisposalId);
        if ($disposalDetail === null) {
            http_response_code(404);
        } elseif (!canOnWarehouse('inventory.material.view|inventory.material.manage', (int)($disposalDetail['warehouse_id'] ?? 0), $userId)) {
            http_response_code(403);
            $forbidden = true;
            $disposalDetail = null;
        } else {
            $disposalFiles = listAttachments('stock_disposal', $viewDisposalId);
            $creatorId = $disposalDetail['created_by'] !== null ? (int)$disposalDetail['created_by'] : null;
            $dispWhId  = (int)($disposalDetail['warehouse_id'] ?? 0);
            $canDecideDetail = ($disposalDetail['status'] === 'pending')
                && (canApprove('inventory.period.close', $creatorId, $userId)
                    || canApprove('asset.disposal.approve', $creatorId, $userId))
                && ($isGlobalWh || canOnWarehouse('inventory.period.close', $dispWhId, $userId));
        }
    } elseif (!$noWarehouseAccess) {
        $withinDays     = isset($_GET['within_days']) ? max(0, min(365, (int)$_GET['within_days'])) : 90;
        $disposableLots = disposableLotsForWarehouse($selectedWhId, $withinDays);
        $disposalsList  = stockDisposalList($selectedWhId ? ['warehouse_id' => $selectedWhId] : []);
        $committees     = committeeList(['status' => 'active']);
        $autoPrItems    = lowStockAutoPrCandidates($selectedWhId);
        $stockLoans     = stockLoanList($selectedWhId ? ['warehouse_id' => $selectedWhId] : []);
        if (!$isGlobalWh) {
            $disposableLots = array_values(array_filter($disposableLots, fn($l) => canOnWarehouse('inventory.material.view|inventory.material.manage', (int)($l['warehouse_id'] ?? 0), $userId)));
            $disposalsList  = array_values(array_filter($disposalsList, fn($d) => canOnWarehouse('inventory.material.view|inventory.material.manage', (int)($d['warehouse_id'] ?? 0), $userId)));
            $autoPrItems    = array_values(array_filter($autoPrItems, fn($a) => canOnWarehouse('inventory.material.view|inventory.material.manage', (int)($a['warehouse_id'] ?? 0), $userId)));
            $stockLoans     = array_values(array_filter($stockLoans, fn($s) => canOnWarehouse('inventory.material.view|inventory.material.manage', (int)($s['warehouse_id'] ?? 0), $userId)));
        }

        $matRows = $pdo->query(
            "SELECT m.id, m.code, m.name, u.name_th AS unit_name
             FROM `materials` m
             LEFT JOIN `units` u ON u.id = m.unit_id
             WHERE m.deleted_at IS NULL AND m.is_active = 1
             ORDER BY m.code ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($matRows as $mr) {
            $materialsJs[] = [
                'id'   => (int)$mr['id'],
                'code' => (string)$mr['code'],
                'name' => (string)$mr['name'],
                'unit' => (string)($mr['unit_name'] ?? 'หน่วย'),
            ];
        }

        $lotRows = $pdo->query(
            "SELECT id, warehouse_id, material_id, lot_no, expiry_date, qty_remaining, unit_cost
             FROM `material_lots`
             WHERE qty_remaining > 0 AND is_available = 1
             ORDER BY expiry_sort ASC, id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($lotRows as $lr) {
            $key = (int)$lr['warehouse_id'] . '_' . (int)$lr['material_id'];
            $availableLotsJs[$key][] = [
                'id'   => (int)$lr['id'],
                'lot'  => (string)($lr['lot_no'] ?: ('#' . (int)$lr['id'])),
                'exp'  => $lr['expiry_date'] ? thaiDate($lr['expiry_date'], false) : 'ไม่ระบุวันหมดอายุ',
                'qty'  => (float)$lr['qty_remaining'],
                'cost' => (string)$lr['unit_cost'],
            ];
        }
    }
} catch (Throwable $e) {
    error_log('pm/inventory/disposal.php (load): ' . $e->getMessage());
    $loadError = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
}

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .invd-combo-list {
        position: fixed; z-index: 9999;
        background: var(--surface); border: 1px solid var(--card-border); border-radius: var(--radius-btn);
        box-shadow: var(--shadow-hover); max-height: 18rem; overflow-y: auto;
    }
    .invd-combo-opt {
        display: flex; align-items: center; justify-content: space-between; gap: .75rem;
        padding: .55rem .85rem; cursor: pointer; font-size: .85rem; border-bottom: 1px solid var(--border);
    }
    .invd-combo-opt:last-child { border-bottom: 0; }
    .invd-combo-opt:hover, .invd-combo-opt.is-active { background: var(--sunken); }
</style>

<div class="pm-th space-y-6">
    <?php if ($viewDisposalId > 0): ?>
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
            ['label' => 'ตัดจำหน่ายวัสดุ & Auto-PR', 'href' => publicUrl('pm/inventory/disposal')],
            ['label' => $disposalDetail !== null ? $disposalDetail['doc_no'] : 'รายละเอียดใบตัดจำหน่าย'],
        ]); ?>

        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดใบตัดจำหน่ายวัสดุเสื่อมสภาพ (จว.)</h2>
                <p class="text-sm fl-t-sub mt-0.5">ตรวจสอบรายการล็อตวัสดุ คณะกรรมการหลักฐาน และอนุมัติตัดจ่ายผ่านสมุดบัญชีคลัง</p>
            </div>
            <div class="flex items-center gap-2">
                <a href="<?php echo h(publicUrl('pm/inventory/disposal')); ?>" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-arrow-left"></i> กลับรายการใบตัดจำหน่าย
                </a>
                <?php if ($disposalDetail !== null): ?>
                <button type="button" onclick="window.print()" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-print"></i> พิมพ์
                </button>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($success !== null): echo renderFlash('ok', $success); endif; ?>
        <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>

        <?php if ($forbidden): ?>
            <section class="fl-box">
                <div class="fl-empty">
                    <i class="fa-solid fa-lock"></i>
                    <b>ไม่มีสิทธิ์ดูเอกสาร</b>
                    <p>คุณไม่มีสิทธิ์เข้าถึงใบตัดจำหน่ายวัสดุของคลังวัสดุนี้</p>
                </div>
            </section>
        <?php elseif ($disposalDetail === null): ?>
            <section class="fl-box">
                <div class="fl-empty">
                    <i class="fa-solid fa-file-circle-question"></i>
                    <b>ไม่พบใบตัดจำหน่ายวัสดุตามรหัสที่ระบุ</b>
                </div>
            </section>
        <?php else:
            $stTone = $disposalDetail['status'] === 'approved' ? 'fl-tone-ok' : ($disposalDetail['status'] === 'rejected' ? 'fl-tone-bad' : 'fl-tone-info');
            $stLabel = $disposalDetail['status'] === 'approved' ? 'อนุมัติและตัดสต็อกแล้ว' : ($disposalDetail['status'] === 'rejected' ? 'ไม่อนุมัติ' : 'รออนุมัติ');
        ?>
            <section class="fl-box">
                <div class="fl-box-head">
                    <div>
                        <p class="text-xs fl-t-sub">เลขที่ใบตัดจำหน่ายวัสดุ</p>
                        <p class="text-2xl font-bold fl-t-strong pm-num"><?php echo h($disposalDetail['doc_no']); ?></p>
                    </div>
                    <span class="fl-status <?php echo h($stTone); ?>"><i class="fa-solid fa-circle-info"></i> <?php echo h($stLabel); ?></span>
                </div>
                <div class="fl-box-body space-y-4">
                    <dl class="fl-details">
                        <div>
                            <dt>คลังวัสดุ</dt>
                            <dd><span class="fl-status fl-tone-brand"><?php echo h($disposalDetail['warehouse_code'] . ' — ' . $disposalDetail['warehouse_name']); ?></span></dd>
                        </div>
                        <div>
                            <dt>วันที่ขอตัดจำหน่าย</dt>
                            <dd class="pm-num"><?php echo h(thaiDate($disposalDetail['disposal_date'], false)); ?></dd>
                        </div>
                        <div>
                            <dt>สาเหตุหลัก</dt>
                            <dd><?php echo h($reasonLabels[$disposalDetail['disposal_reason']] ?? $disposalDetail['disposal_reason']); ?></dd>
                        </div>
                        <div>
                            <dt>มูลค่ารวมที่ตัดจำหน่าย</dt>
                            <dd class="pm-num font-bold fl-t-strong"><?php echo number_format((float)$disposalDetail['total_value'], 2); ?> บาท</dd>
                        </div>
                        <div>
                            <dt>คณะกรรมการตรวจสอบ</dt>
                            <dd><?php echo h($disposalDetail['committee_name'] ?? '— ไม่ระบุ —'); ?></dd>
                        </div>
                        <div>
                            <dt>ผู้ยื่นคำขอ</dt>
                            <dd><?php echo h($disposalDetail['creator_name'] ?? '-'); ?></dd>
                        </div>
                        <div class="sm:col-span-2">
                            <dt>หมายเหตุ</dt>
                            <dd><?php echo h($disposalDetail['note'] ?? '-'); ?></dd>
                        </div>
                    </dl>

                    <?php if (!empty($disposalFiles)): ?>
                    <div class="pt-3 border-t fl-bd">
                        <p class="text-xs font-semibold fl-t-sub mb-2"><i class="fa-solid fa-paperclip"></i> ไฟล์หลักฐานแนบ</p>
                        <div class="flex flex-wrap gap-2">
                            <?php foreach ($disposalFiles as $af): ?>
                            <a href="<?php echo h(publicUrl('pm/attachment?id=' . (int)$af['id'])); ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-file-arrow-down"></i> <?php echo h($af['original_name']); ?>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if ($canDecideDetail): ?>
                    <form method="POST" action="<?php echo h(publicUrl('pm/inventory/disposal?id=' . (int)$disposalDetail['id'])); ?>" class="pt-4 border-t fl-bd space-y-3 no-print">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="decide_disposal">
                        <input type="hidden" name="disposal_id" value="<?php echo (int)$disposalDetail['id']; ?>">
                        <div class="fl-field">
                            <label class="cc-label" for="dispDecisionComment">ความเห็นผู้อนุมัติ (ตามระเบียบพัสดุฯ ข้อ 215)</label>
                            <input type="text" id="dispDecisionComment" name="comment" maxlength="500" class="cc-input" placeholder="เช่น เห็นชอบให้ตัดจำหน่ายและทำลายตามรายงานคณะกรรมการ">
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <button type="submit" name="decision" value="approve" class="cc-btn cc-btn-primary">
                                <i class="fa-solid fa-circle-check"></i> อนุมัติตัดจำหน่ายและตัดสต็อกทันที
                            </button>
                            <button type="submit" name="decision" value="reject" class="cc-btn cc-btn-danger">
                                <i class="fa-solid fa-circle-xmark"></i> ไม่อนุมัติ
                            </button>
                        </div>
                    </form>
                    <?php endif; ?>
                </div>
            </section>

            <section class="fl-box">
                <div class="fl-box-head">
                    <h3><i class="fa-solid fa-boxes-stacked fl-t-brand"></i> รายการล็อตวัสดุในใบตัดจำหน่าย (<?php echo count($disposalDetail['items']); ?>)</h3>
                </div>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[760px]">
                        <thead>
                            <tr>
                                <th>รหัสวัสดุ</th>
                                <th>ชื่อวัสดุ</th>
                                <th>เลขล็อต</th>
                                <th>วันหมดอายุ</th>
                                <th class="fl-num">จำนวนที่ตัดจำหน่าย</th>
                                <th class="fl-num">ต้นทุน/หน่วย</th>
                                <th class="fl-num">มูลค่ารวม (บาท)</th>
                                <th>หมายเหตุ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($disposalDetail['items'] as $dit): ?>
                            <tr>
                                <td class="font-semibold fl-t-strong pm-num"><?php echo h($dit['material_code']); ?></td>
                                <td><?php echo h($dit['material_name']); ?></td>
                                <td class="font-mono text-xs"><?php echo h($dit['lot_no'] ?? '-'); ?></td>
                                <td class="pm-num"><?php echo !empty($dit['expiry_date']) ? h(thaiDate($dit['expiry_date'], false)) : '-'; ?></td>
                                <td class="pm-num-r font-semibold"><?php echo number_format((float)$dit['qty'], 3) . ' ' . h($dit['unit_name'] ?? ''); ?></td>
                                <td class="pm-num-r"><?php echo number_format((float)$dit['unit_cost'], 4); ?></td>
                                <td class="pm-num-r font-bold fl-t-strong"><?php echo number_format((float)$dit['line_value'], 2); ?></td>
                                <td><?php echo h($dit['note'] ?? '-'); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

    <?php else: ?>
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
            ['label' => 'ตัดจำหน่ายวัสดุ ยืม-คืน CUP และ Auto-PR'],
        ]); ?>

        <?php if ($noWarehouseAccess): ?>
            <section class="fl-box">
                <div class="fl-empty">
                    <i class="fa-solid fa-warehouse"></i>
                    <b>ยังไม่ได้รับมอบสิทธิ์ประจำคลังวัสดุ</b>
                    <p>บัญชีของคุณยังไม่ได้รับมอบหมายให้เข้าถึงคลังวัสดุใด กรุณาติดต่อหัวหน้าพัสดุหรือผู้ดูแลระบบเพื่อกำหนดสิทธิ์ประจำคลัง</p>
                </div>
            </section>
        <?php else: ?>
        <?php if (function_exists('renderWarehouseContextBar')): ?>
            <?php echo renderWarehouseContextBar([
                'allow_all'       => $isGlobalWh,
                'selected_id'     => $selectedWhId,
                'preserve_params' => ['tab' => $activeTab],
            ]); ?>
        <?php endif; ?>

        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h2 class="text-xl font-bold fl-t-strong tracking-tight">บริหารวัสดุเสื่อมสภาพ (จว.) · ขอซื้ออัตโนมัติ (Auto-PR) · ยืม-คืนเครือข่าย CUP (ยค.)</h2>
                <p class="text-sm fl-t-sub mt-0.5">ปิดวงจรคลังวัสดุตามระเบียบกระทรวงการคลัง พ.ศ. 2560 เชื่อมตรงกับสมุดบัญชีคลังและระบบรายงานขอซื้อขอจ้าง</p>
            </div>
            <a href="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกคลังวัสดุ
            </a>
        </div>

        <?php if ($success !== null): echo renderFlash('ok', $success); endif; ?>
        <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>
        <?php if ($loadError !== null): echo renderFlash('bad', $loadError); endif; ?>

        <!-- แท็บสลับ 3 งานหลัก -->
        <div class="fl-tabs" role="tablist">
            <a href="<?php echo h(publicUrl('pm/inventory/disposal?tab=dispose' . ($selectedWhId ? '&warehouse_id=' . (int)$selectedWhId : ''))); ?>"
               class="<?php echo $activeTab === 'dispose' ? 'fl-on' : ''; ?>">
                <i class="fa-solid fa-trash-can-arrow-up"></i> ตัดจำหน่ายวัสดุเสื่อมสภาพ/หมดอายุ (จว.)
                <span class="pm-num text-xs">(<?php echo count($disposableLots); ?>)</span>
            </a>
            <a href="<?php echo h(publicUrl('pm/inventory/disposal?tab=autopr' . ($selectedWhId ? '&warehouse_id=' . (int)$selectedWhId : ''))); ?>"
               class="<?php echo $activeTab === 'autopr' ? 'fl-on' : ''; ?>">
                <i class="fa-solid fa-wand-magic-sparkles"></i> สร้างร่างใบขอซื้ออัตโนมัติ (Auto-PR จจ.)
                <span class="pm-num text-xs">(<?php echo count($autoPrItems); ?>)</span>
            </a>
            <a href="<?php echo h(publicUrl('pm/inventory/disposal?tab=loan' . ($selectedWhId ? '&warehouse_id=' . (int)$selectedWhId : ''))); ?>"
               class="<?php echo $activeTab === 'loan' ? 'fl-on' : ''; ?>">
                <i class="fa-solid fa-handshake-angle"></i> ยืม-คืนเวชภัณฑ์ระหว่าง รพ./CUP (ยค.)
                <span class="pm-num text-xs">(<?php echo count($stockLoans); ?>)</span>
            </a>
        </div>

        <?php if ($activeTab === 'dispose'): ?>
            <!-- ===================== TAB 1: ตัดจำหน่ายวัสดุ (จว.) ===================== -->
            <?php if ($canManageActiveWh): ?>
            <section class="fl-box">
                <div class="fl-box-head flex-wrap gap-2">
                    <div>
                        <h3><i class="fa-solid fa-trash-can-arrow-up fl-t-brand"></i> สร้างใบขอตัดจำหน่ายวัสดุเสื่อมสภาพ / หมดอายุ (จว.)</h3>
                        <p class="text-xs fl-t-sub mt-0.5">ระบบดึงล็อตที่หมดอายุแล้ว ใกล้หมดอายุ หรือล็อตกักกัน/ชำรุด (-QRN / -DMG / Hold / Recalled) ขึ้นมาให้เลือกตัดจำหน่าย</p>
                    </div>
                </div>
                <form method="POST" enctype="multipart/form-data" id="invDispForm" action="<?php echo h(publicUrl('pm/inventory/disposal?tab=dispose')); ?>" class="fl-box-body space-y-5">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="create_disposal">

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div class="fl-field">
                            <label class="cc-label" for="dispWhSelect">คลังที่ขอตัดจำหน่าย <span style="color:var(--danger-bg);">*</span></label>
                            <select id="dispWhSelect" name="warehouse_id" required class="cc-select"
                                    onchange="window.location.href='<?php echo h(publicUrl('pm/inventory/disposal?tab=dispose')); ?>&warehouse_id=' + this.value;">
                                <?php foreach ($warehouses as $w): ?>
                                <option value="<?php echo (int)$w['id']; ?>" <?php echo ((int)$activeFormWhId === (int)$w['id']) ? 'selected' : ''; ?>>
                                    <?php echo h($w['code'] . ' — ' . $w['name_th']); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="dispDate">วันที่ขอตัดจำหน่าย <span style="color:var(--danger-bg);">*</span></label>
                            <input type="date" id="dispDate" name="disposal_date" required value="<?php echo h(date('Y-m-d')); ?>" class="cc-input pm-num">
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="dispReason">สาเหตุการตัดจำหน่าย <span style="color:var(--danger-bg);">*</span></label>
                            <select id="dispReason" name="disposal_reason" required class="cc-select">
                                <?php foreach ($reasonLabels as $rk => $rl): ?>
                                <option value="<?php echo h($rk); ?>"><?php echo h($rl); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="dispCommittee">คณะกรรมการตรวจสอบสภาพ</label>
                            <select id="dispCommittee" name="committee_id" class="cc-select">
                                <option value="">— ไม่ระบุ / แต่งตั้งภายหลัง —</option>
                                <?php foreach ($committees as $cm): ?>
                                <option value="<?php echo (int)$cm['id']; ?>"><?php echo h($cm['doc_no'] . ' — ' . $cm['committee_type']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="fl-field sm:col-span-2">
                            <label class="cc-label" for="dispNote">บันทึกผลการตรวจสภาพ / วิธีทำลาย</label>
                            <input type="text" id="dispNote" name="note" maxlength="500" class="cc-input" placeholder="เช่น ยาหมดอายุรอส่งเผาทำลายตามมาตรฐานสิ่งแวดล้อม">
                        </div>
                        <div class="fl-field sm:col-span-2">
                            <label class="cc-label" for="dispEvidence">แนบภาพถ่าย / รายงานกรรมการ (PDF, รูปภาพ)</label>
                            <input type="file" id="dispEvidence" name="evidence_file" accept=".pdf,.jpg,.jpeg,.png,.webp" class="cc-input">
                        </div>
                    </div>

                    <?php
                    $whLotsFiltered = array_values(array_filter($disposableLots, fn($l) => (int)$l['warehouse_id'] === (int)$activeFormWhId));
                    ?>
                    <div class="fl-table-wrap rounded-xl border fl-bd">
                        <table class="fl-table min-w-[820px]">
                            <thead>
                                <tr>
                                    <th style="width:2.8rem;"><input type="checkbox" id="dispCheckAllLots" title="เลือกทั้งหมด"></th>
                                    <th>รหัส / ชื่อวัสดุ</th>
                                    <th>เลขล็อต</th>
                                    <th>วันหมดอายุ / สถานะ</th>
                                    <th class="fl-num">คงเหลือในล็อต</th>
                                    <th class="fl-num">จำนวนตัดจำหน่าย</th>
                                    <th>หมายเหตุรายล็อต</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($whLotsFiltered)): ?>
                                <tr><td colspan="7">
                                    <div class="fl-empty">
                                        <i class="fa-solid fa-shield-heart"></i>
                                        <b>ไม่พบล็อตหมดอายุ ใกล้หมดอายุ หรือล็อตกักกันในคลังที่เลือก</b>
                                        <p>เปลี่ยนตัวสลับคลังด้านบนเพื่อตรวจสอบล็อตเสื่อมสภาพของคลังอื่น</p>
                                    </div>
                                </td></tr>
                                <?php else: foreach ($whLotsFiltered as $dl):
                                    $lid = (int)$dl['id'];
                                    $dLeft = $dl['days_to_expiry'] !== null ? (int)$dl['days_to_expiry'] : null;
                                    $isExpired = ($dLeft !== null && $dLeft < 0);
                                ?>
                                <tr>
                                    <td><input type="checkbox" name="lot_ids[]" value="<?php echo $lid; ?>" class="disp-lot-cb" <?php echo $isExpired ? 'checked' : ''; ?>></td>
                                    <td>
                                        <div class="font-semibold fl-t-strong pm-num"><?php echo h($dl['material_code']); ?></div>
                                        <div class="text-xs fl-t-sub"><?php echo h($dl['material_name']); ?></div>
                                    </td>
                                    <td class="font-mono text-xs font-semibold"><?php echo h($dl['lot_no'] ?? ('#' . $lid)); ?></td>
                                    <td>
                                        <?php if (!empty($dl['expiry_date'])): ?>
                                            <span class="pm-num text-xs"><?php echo h(thaiDate($dl['expiry_date'], false)); ?></span>
                                        <?php endif; ?>
                                        <?php if ($isExpired): ?>
                                            <span class="fl-status fl-tone-bad ml-1"><i class="fa-solid fa-triangle-exclamation"></i> หมดอายุแล้ว <?php echo abs($dLeft); ?> วัน</span>
                                        <?php elseif ($dl['lot_status'] !== 'available'): ?>
                                            <span class="fl-status fl-tone-warn ml-1"><?php echo h($dl['lot_status']); ?></span>
                                        <?php elseif ($dLeft !== null): ?>
                                            <span class="fl-status fl-tone-warn ml-1">เหลือ <?php echo $dLeft; ?> วัน</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="pm-num-r font-semibold"><?php echo number_format((float)$dl['qty_remaining'], 3) . ' ' . h($dl['unit_name'] ?? ''); ?></td>
                                    <td style="width:140px;">
                                        <input type="number" step="0.001" min="0.001" max="<?php echo h((string)$dl['qty_remaining']); ?>"
                                               name="lot_qty[<?php echo $lid; ?>]" value="<?php echo h((string)$dl['qty_remaining']); ?>"
                                               class="cc-input pm-num-r">
                                    </td>
                                    <td>
                                        <input type="text" name="lot_note[<?php echo $lid; ?>]" maxlength="255" class="cc-input" placeholder="ระบุสภาพ (ถ้ามี)">
                                    </td>
                                </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if (!empty($whLotsFiltered)): ?>
                    <div class="flex items-center gap-3">
                        <button type="submit" class="cc-btn cc-btn-primary">
                            <i class="fa-solid fa-file-circle-check"></i> บันทึกใบขอตัดจำหน่ายวัสดุ (ออกเลข จว.)
                        </button>
                    </div>
                    <?php endif; ?>
                </form>
            </section>
            <?php endif; ?>

            <section class="fl-box">
                <div class="fl-box-head">
                    <h3><i class="fa-solid fa-clock-rotate-left fl-t-brand"></i> ประวัติใบตัดจำหน่ายวัสดุเสื่อมสภาพ (<?php echo count($disposalsList); ?>)</h3>
                </div>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[780px]">
                        <thead>
                            <tr>
                                <th>เลขที่เอกสาร</th>
                                <th>คลังวัสดุ</th>
                                <th>วันที่</th>
                                <th>สาเหตุ</th>
                                <th class="fl-num">รายการ</th>
                                <th class="fl-num">มูลค่า (บาท)</th>
                                <th>สถานะ</th>
                                <th class="text-right">ดู / อนุมัติ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($disposalsList)): ?>
                            <tr><td colspan="8"><div class="fl-empty"><i class="fa-solid fa-inbox"></i><b>ยังไม่มีใบตัดจำหน่ายวัสดุ</b></div></td></tr>
                            <?php else: foreach ($disposalsList as $sd):
                                $stCls = $sd['status'] === 'approved' ? 'fl-tone-ok' : ($sd['status'] === 'rejected' ? 'fl-tone-bad' : 'fl-tone-info');
                                $stTxt = $sd['status'] === 'approved' ? 'อนุมัติแล้ว' : ($sd['status'] === 'rejected' ? 'ไม่อนุมัติ' : 'รออนุมัติ');
                            ?>
                            <tr>
                                <td class="font-semibold fl-t-strong pm-num"><?php echo h($sd['doc_no']); ?></td>
                                <td><span class="fl-status fl-tone-brand"><?php echo h($sd['warehouse_name']); ?></span></td>
                                <td class="pm-num"><?php echo h(thaiDate($sd['disposal_date'], false)); ?></td>
                                <td><?php echo h($reasonLabels[$sd['disposal_reason']] ?? $sd['disposal_reason']); ?></td>
                                <td class="pm-num-r"><?php echo (int)$sd['item_count']; ?></td>
                                <td class="pm-num-r font-semibold"><?php echo number_format((float)$sd['total_value'], 2); ?></td>
                                <td><span class="fl-status <?php echo h($stCls); ?>"><?php echo h($stTxt); ?></span></td>
                                <td class="text-right">
                                    <a href="<?php echo h(publicUrl('pm/inventory/disposal?id=' . (int)$sd['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                        <i class="fa-solid fa-eye"></i> เปิดดู
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

        <?php elseif ($activeTab === 'autopr'): ?>
            <!-- ===================== TAB 2: 1-Click Auto-PR (จจ.) ===================== -->
            <section class="fl-box">
                <div class="fl-box-head flex-wrap gap-2">
                    <div>
                        <h3><i class="fa-solid fa-wand-magic-sparkles fl-t-brand"></i> สร้างรายงานขอซื้อขอจ้างอัตโนมัติจากจุดสั่งซื้อ (Auto-PR จจ.)</h3>
                        <p class="text-xs fl-t-sub mt-0.5">คำนวณปริมาณสั่งซื้อแนะนำ (Max - คงเหลือปัจจุบัน) พร้อมดึงราคาทุนต่อหน่วยจากล็อตรับเข้าล่าสุด ส่งตรงเข้าโมดูลจัดซื้อจัดจ้างในคลิกเดียว</p>
                    </div>
                </div>
                <form method="POST" id="autoPrForm" action="<?php echo h(publicUrl('pm/inventory/disposal?tab=autopr')); ?>" class="fl-box-body space-y-4">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="generate_autopr">
                    <input type="hidden" name="warehouse_id" value="<?php echo $selectedWhId ? (int)$selectedWhId : ''; ?>">

                    <div class="fl-table-wrap rounded-xl border fl-bd">
                        <table class="fl-table min-w-[820px]">
                            <thead>
                                <tr>
                                    <th style="width:2.8rem;"><input type="checkbox" id="autoPrCheckAll" checked></th>
                                    <th>คลังวัสดุ</th>
                                    <th>รหัส</th>
                                    <th>ชื่อวัสดุ</th>
                                    <th class="fl-num">คงเหลือ</th>
                                    <th class="fl-num">Min / Max</th>
                                    <th class="fl-num">จำนวนสั่งซื้อแนะนำ</th>
                                    <th class="fl-num">ราคาต่อหน่วยล่าสุด</th>
                                    <th class="fl-num">งบประมาณรวม (บาท)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($autoPrItems)): ?>
                                <tr><td colspan="9">
                                    <div class="fl-empty">
                                        <i class="fa-solid fa-circle-check"></i>
                                        <b>ไม่มีรายการวัสดุต่ำกว่าจุดสั่งซื้อในขณะนี้</b>
                                        <p>สต็อกทุกรายการอยู่ในระดับปลอดภัยสูงกว่าค่า Min ที่ตั้งไว้</p>
                                    </div>
                                </td></tr>
                                <?php else: foreach ($autoPrItems as $ap):
                                    $estLine = (float)$ap['suggested_order_qty'] * (float)$ap['estimated_unit_price'];
                                ?>
                                <tr>
                                    <td><input type="checkbox" name="material_ids[]" value="<?php echo (int)$ap['material_id']; ?>" class="autopr-cb" checked></td>
                                    <td><span class="fl-status fl-tone-brand"><?php echo h($ap['warehouse_name'] ?? 'คลังหลัก'); ?></span></td>
                                    <td class="font-semibold fl-t-strong pm-num"><?php echo h($ap['code']); ?></td>
                                    <td><?php echo h($ap['material_name']); ?></td>
                                    <td class="pm-num-r font-bold" style="color:var(--danger-soft-ink);"><?php echo number_format((float)$ap['qty_on_hand'], 3); ?></td>
                                    <td class="pm-num-r fl-t-sub"><?php echo number_format((float)$ap['effective_min_qty'], 0) . ' / ' . number_format((float)$ap['effective_max_qty'], 0); ?></td>
                                    <td class="pm-num-r font-bold fl-t-brand"><?php echo number_format((float)$ap['suggested_order_qty'], 3) . ' ' . h($ap['unit_name'] ?? ''); ?></td>
                                    <td class="pm-num-r"><?php echo number_format((float)$ap['estimated_unit_price'], 2); ?></td>
                                    <td class="pm-num-r font-semibold fl-t-strong"><?php echo number_format($estLine, 2); ?></td>
                                </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if (!empty($autoPrItems) && $canAutoPr): ?>
                    <div class="flex items-center justify-between flex-wrap gap-3">
                        <p class="text-xs fl-t-sub"><i class="fa-solid fa-circle-info"></i> ระบบจะออกรายงานขอซื้อขอจ้าง (จจ.) สถานะรอพิจารณาในระบบจัดซื้อจัดจ้างทันที</p>
                        <button type="submit" class="cc-btn cc-btn-primary">
                            <i class="fa-solid fa-wand-magic-sparkles"></i> สร้างรายงานขอซื้อขอจ้าง (จจ.) จากรายการที่เลือก
                        </button>
                    </div>
                    <?php endif; ?>
                </form>
            </section>

        <?php else: ?>
            <!-- ===================== TAB 3: ยืม-คืนเวชภัณฑ์ระหว่าง รพ. (ยค.) ===================== -->
            <?php if ($canManageActiveWh): ?>
            <section class="fl-box">
                <div class="fl-box-head">
                    <div>
                        <h3><i class="fa-solid fa-handshake-angle fl-t-brand"></i> บันทึกใบยืม-คืนยาและเวชภัณฑ์ระหว่างโรงพยาบาล / เครือข่าย CUP (ยค.)</h3>
                        <p class="text-xs fl-t-sub mt-0.5">เดินบัญชีผ่านสมุดบัญชีคลังอัตโนมัติ (ให้ยืมออก = ตัดล็อตต้นทาง · ขอยืมเข้าฉุกเฉิน = สร้างล็อตรับเข้าพร้อมจ่าย)</p>
                    </div>
                </div>
                <form method="POST" id="stockLoanForm" action="<?php echo h(publicUrl('pm/inventory/disposal?tab=loan')); ?>" class="fl-box-body space-y-4">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="create_stock_loan">

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div class="fl-field">
                            <label class="cc-label" for="slDirection">ทิศทางรายการ <span style="color:var(--danger-bg);">*</span></label>
                            <select id="slDirection" name="direction" class="cc-select">
                                <option value="lend_out">ให้ รพ.ข้างเคียงยืมออก (ตัดล็อตเรา)</option>
                                <option value="borrow_in">ขอยืมจาก รพ.ข้างเคียงเข้าคลัง (รับล็อตเข้า)</option>
                            </select>
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="slWhId">คลังวัสดุ <span style="color:var(--danger-bg);">*</span></label>
                            <select id="slWhId" name="warehouse_id" class="cc-select">
                                <?php foreach ($warehouses as $w): ?>
                                <option value="<?php echo (int)$w['id']; ?>" <?php echo ((int)$activeFormWhId === (int)$w['id']) ? 'selected' : ''; ?>>
                                    <?php echo h($w['code'] . ' — ' . $w['name_th']); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="fl-field sm:col-span-2">
                            <label class="cc-label" for="slPartner">โรงพยาบาลคู่สัญญา / หน่วยงานเครือข่าย <span style="color:var(--danger-bg);">*</span></label>
                            <input type="text" id="slPartner" name="partner_hospital" required maxlength="200" class="cc-input" placeholder="เช่น โรงพยาบาลบัวใหญ่ / โรงพยาบาลคง">
                        </div>

                        <div class="fl-field sm:col-span-2">
                            <label class="cc-label" for="slMatInput">ค้นหาวัสดุ / เวชภัณฑ์ <span style="color:var(--danger-bg);">*</span></label>
                            <div class="relative" id="slMatWrap">
                                <input type="text" id="slMatInput" autocomplete="off" class="cc-input" placeholder="พิมพ์รหัสหรือชื่อวัสดุ...">
                                <input type="hidden" id="slMatId" name="material_id" value="">
                            </div>
                        </div>
                        <div class="fl-field" id="slSourceLotBox">
                            <label class="cc-label" for="slSourceLot">ล็อตต้นทางที่ให้ยืมออก <span style="color:var(--danger-bg);">*</span></label>
                            <select id="slSourceLot" name="source_lot_id" class="cc-select">
                                <option value="">— เลือกวัสดุก่อน —</option>
                            </select>
                        </div>
                        <div class="fl-field hidden" id="slBorrowLotBox">
                            <label class="cc-label" for="slBorrowLotNo">เลขล็อตที่รับยืมเข้า</label>
                            <input type="text" id="slBorrowLotNo" name="lot_no" maxlength="60" class="cc-input font-mono" placeholder="LOT-XXXX">
                        </div>
                        <div class="fl-field hidden" id="slBorrowExpBox">
                            <label class="cc-label" for="slBorrowExp">วันหมดอายุล็อตที่รับยืม</label>
                            <input type="date" id="slBorrowExp" name="expiry_date" class="cc-input pm-num">
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="slQty">จำนวน <span style="color:var(--danger-bg);">*</span></label>
                            <input type="number" id="slQty" name="qty" step="0.001" min="0.001" required class="cc-input pm-num-r" placeholder="0">
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="slLoanDate">วันที่ทำรายการ <span style="color:var(--danger-bg);">*</span></label>
                            <input type="date" id="slLoanDate" name="loan_date" required value="<?php echo h(date('Y-m-d')); ?>" class="cc-input pm-num">
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="slDueDate">กำหนดชำระคืน</label>
                            <input type="date" id="slDueDate" name="due_date" class="cc-input pm-num">
                        </div>
                        <div class="fl-field sm:col-span-2">
                            <label class="cc-label" for="slNote">หมายเหตุ</label>
                            <input type="text" id="slNote" name="note" maxlength="500" class="cc-input" placeholder="เช่น ยืมยาฉุกเฉินนอกเวลาราชการ">
                        </div>
                    </div>

                    <div>
                        <button type="submit" class="cc-btn cc-btn-primary">
                            <i class="fa-solid fa-floppy-disk"></i> บันทึกใบยืม-คืนเวชภัณฑ์ (ออกเลข ยค.)
                        </button>
                    </div>
                </form>
            </section>
            <?php endif; ?>

            <section class="fl-box">
                <div class="fl-box-head">
                    <h3><i class="fa-solid fa-list-check fl-t-brand"></i> ทะเบียนคุมยืม-คืนเวชภัณฑ์ระหว่างโรงพยาบาล (<?php echo count($stockLoans); ?>)</h3>
                </div>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[840px]">
                        <thead>
                            <tr>
                                <th>เลขที่ (ยค.)</th>
                                <th>ทิศทาง</th>
                                <th>โรงพยาบาลคู่สัญญา</th>
                                <th>คลัง / รายการวัสดุ</th>
                                <th class="fl-num">จำนวน</th>
                                <th>วันที่ยืม / กำหนดคืน</th>
                                <th>สถานะ</th>
                                <th class="text-right">ชำระคืน</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($stockLoans)): ?>
                            <tr><td colspan="8"><div class="fl-empty"><i class="fa-solid fa-handshake-angle"></i><b>ยังไม่มีรายการยืม-คืนเวชภัณฑ์ระหว่างโรงพยาบาล</b></div></td></tr>
                            <?php else: foreach ($stockLoans as $sl):
                                $isLend = ($sl['direction'] === 'lend_out');
                            ?>
                            <tr>
                                <td class="font-semibold fl-t-strong pm-num"><?php echo h($sl['doc_no']); ?></td>
                                <td>
                                    <span class="fl-status <?php echo $isLend ? 'fl-tone-warn' : 'fl-tone-info'; ?>">
                                        <i class="fa-solid <?php echo $isLend ? 'fa-arrow-up-from-bracket' : 'fa-arrow-down-to-bracket'; ?>"></i>
                                        <?php echo $isLend ? 'ให้ยืมออก' : 'ขอยืมเข้า'; ?>
                                    </span>
                                </td>
                                <td class="font-semibold fl-t-strong"><?php echo h($sl['partner_hospital']); ?></td>
                                <td>
                                    <span class="text-xs fl-t-brand font-semibold"><?php echo h($sl['warehouse_name']); ?></span>
                                    <div class="text-sm"><?php echo h($sl['material_code'] . ' — ' . $sl['material_name']); ?></div>
                                </td>
                                <td class="pm-num-r font-semibold"><?php echo number_format((float)$sl['qty'], 3) . ' ' . h($sl['unit_name'] ?? ''); ?></td>
                                <td class="pm-num text-xs">
                                    <?php echo h(thaiDate($sl['loan_date'], false)); ?>
                                    <?php if (!empty($sl['due_date'])): ?>
                                        <div class="fl-t-sub">คืนภายใน: <?php echo h(thaiDate($sl['due_date'], false)); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($sl['status'] === 'settled'): ?>
                                        <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> คืนครบแล้ว</span>
                                    <?php else: ?>
                                        <span class="fl-status fl-tone-warn"><i class="fa-solid fa-clock"></i> ค้างคืน</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right">
                                    <?php if ($sl['status'] === 'open' && canOnWarehouse('inventory.material.manage', (int)$sl['warehouse_id'], $userId)): ?>
                                    <button type="button" class="cc-btn cc-btn-primary cc-btn-sm"
                                            onclick="openSettleModal(<?php echo (int)$sl['id']; ?>, '<?php echo h($sl['doc_no']); ?>', '<?php echo h($sl['direction']); ?>', <?php echo (int)$sl['warehouse_id']; ?>, <?php echo (int)$sl['material_id']; ?>)">
                                        <i class="fa-solid fa-rotate-left"></i> บันทึกคืนของ
                                    </button>
                                    <?php else: ?>
                                        <span class="text-xs fl-t-sub"><?php echo !empty($sl['settled_date']) ? h(thaiDate($sl['settled_date'], false)) : '-'; ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <dialog id="settleLoanModal" class="fl-modal">
                <div class="fl-modal-card pm-th">
                    <div class="fl-modal-head">
                        <h3 class="font-bold fl-t-strong"><i class="fa-solid fa-rotate-left fl-t-brand"></i> บันทึกปิดบัญชีคืนเวชภัณฑ์ (<span id="settleDocLabel" class="pm-num"></span>)</h3>
                        <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm" onclick="document.getElementById('settleLoanModal').close()"><i class="fa-solid fa-xmark"></i></button>
                    </div>
                    <form method="POST" action="<?php echo h(publicUrl('pm/inventory/disposal?tab=loan')); ?>" class="fl-modal-body space-y-4">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="settle_stock_loan">
                        <input type="hidden" name="loan_id" id="settleLoanId" value="">
                        <div class="fl-field">
                            <label class="cc-label" for="settleDate">วันที่รับคืน / ส่งคืน <span style="color:var(--danger-bg);">*</span></label>
                            <input type="date" id="settleDate" name="settled_date" required value="<?php echo h(date('Y-m-d')); ?>" class="cc-input pm-num">
                        </div>
                        <div id="settleLendFields" class="space-y-3">
                            <div class="fl-field">
                                <label class="cc-label" for="settleNewLot">เลขล็อตที่รับคืนเข้าคลัง</label>
                                <input type="text" id="settleNewLot" name="lot_no" maxlength="60" class="cc-input font-mono" placeholder="ระบุเลขล็อตใหม่ที่ รพ.คู่สัญญานำมาคืน">
                            </div>
                            <div class="fl-field">
                                <label class="cc-label" for="settleNewExp">วันหมดอายุของล็อตที่รับคืน</label>
                                <input type="date" id="settleNewExp" name="expiry_date" class="cc-input pm-num">
                            </div>
                        </div>
                        <div id="settleBorrowFields" class="fl-field hidden">
                            <label class="cc-label" for="settleReturnLot">เลือกล็อตในคลังที่จะตัดส่งคืน</label>
                            <select id="settleReturnLot" name="return_lot_id" class="cc-select"></select>
                        </div>
                        <div class="flex justify-end gap-2 pt-2">
                            <button type="button" class="cc-btn cc-btn-ghost" onclick="document.getElementById('settleLoanModal').close()">ยกเลิก</button>
                            <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-check"></i> ยืนยันปิดบัญชีคืนของ</button>
                        </div>
                    </form>
                </div>
            </dialog>
        <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>

<script>
(function () {
    var cbAllDisp = document.getElementById('dispCheckAllLots');
    if (cbAllDisp) {
        cbAllDisp.addEventListener('change', function () {
            document.querySelectorAll('.disp-lot-cb').forEach(function (cb) { cb.checked = cbAllDisp.checked; });
        });
    }
    var cbAllPr = document.getElementById('autoPrCheckAll');
    if (cbAllPr) {
        cbAllPr.addEventListener('change', function () {
            document.querySelectorAll('.autopr-cb').forEach(function (cb) { cb.checked = cbAllPr.checked; });
        });
    }

    var MATERIALS = <?php echo json_encode($materialsJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    var AVAIL_LOTS = <?php echo json_encode($availableLotsJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;

    function esc(s) { var d = document.createElement('div'); d.textContent = String(s); return d.innerHTML; }

    window.openSettleModal = function (loanId, docNo, direction, whId, matId) {
        var dlg = document.getElementById('settleLoanModal');
        if (!dlg) { return; }
        document.getElementById('settleLoanId').value = String(loanId);
        document.getElementById('settleDocLabel').textContent = docNo;
        var lendBox = document.getElementById('settleLendFields');
        var borBox = document.getElementById('settleBorrowFields');
        if (direction === 'lend_out') {
            lendBox.classList.remove('hidden');
            borBox.classList.add('hidden');
        } else {
            lendBox.classList.add('hidden');
            borBox.classList.remove('hidden');
            var sel = document.getElementById('settleReturnLot');
            var lots = AVAIL_LOTS[whId + '_' + matId] || [];
            var html = '';
            lots.forEach(function (l) {
                html += '<option value="' + l.id + '">Lot ' + esc(l.lot) + ' (คงเหลือ ' + l.qty + ', หมดอายุ ' + esc(l.exp) + ')</option>';
            });
            sel.innerHTML = html || '<option value="">ไม่พบล็อตคงเหลือในคลังนี้</option>';
        }
        dlg.showModal();
    };

    var matInput = document.getElementById('slMatInput');
    var matHidden = document.getElementById('slMatId');
    var dirSel = document.getElementById('slDirection');
    var whSel = document.getElementById('slWhId');
    var lotSel = document.getElementById('slSourceLot');

    if (!matInput || !matHidden) { return; }

    var pop = document.createElement('div');
    pop.className = 'invd-combo-list pm-th';
    pop.hidden = true;
    document.body.appendChild(pop);
    matInput._comboPop = pop;
    pop._comboInput = matInput;
    var activeSlice = [];
    var activeIdx = -1;

    function syncLoanDirUi() {
        var isLend = dirSel.value === 'lend_out';
        document.getElementById('slSourceLotBox').classList.toggle('hidden', !isLend);
        document.getElementById('slBorrowLotBox').classList.toggle('hidden', isLend);
        document.getElementById('slBorrowExpBox').classList.toggle('hidden', isLend);
    }
    if (dirSel) { dirSel.addEventListener('change', syncLoanDirUi); }

    function refreshSourceLots() {
        if (!lotSel || !whSel) { return; }
        var mid = parseInt(matHidden.value, 10) || 0;
        var wid = parseInt(whSel.value, 10) || 1;
        var lots = AVAIL_LOTS[wid + '_' + mid] || [];
        if (mid <= 0) {
            lotSel.innerHTML = '<option value="">— เลือกวัสดุก่อน —</option>';
            return;
        }
        if (lots.length === 0) {
            lotSel.innerHTML = '<option value="">ไม่มีล็อตพร้อมจ่ายในคลังนี้</option>';
            return;
        }
        var html = '';
        lots.forEach(function (l) {
            html += '<option value="' + l.id + '">Lot ' + esc(l.lot) + ' · คงเหลือ ' + l.qty + ' (' + esc(l.exp) + ')</option>';
        });
        lotSel.innerHTML = html;
    }
    if (whSel) { whSel.addEventListener('change', refreshSourceLots); }

    function positionPop() {
        if (pop.hidden) { return; }
        var rect = matInput.getBoundingClientRect();
        var vw = window.innerWidth || document.documentElement.clientWidth;
        var vh = window.innerHeight || document.documentElement.clientHeight;
        if (rect.bottom < 0 || rect.top > vh || (rect.width === 0 && rect.height === 0)) {
            pop.hidden = true;
            return;
        }
        var w = Math.min(Math.max(rect.width, 320), vw - 16);
        var left = Math.max(8, Math.min(rect.left, vw - w - 8));
        var spaceBelow = vh - rect.bottom - 12;
        var spaceAbove = rect.top - 12;
        pop.style.left = left + 'px';
        pop.style.width = w + 'px';
        if (spaceBelow < 200 && spaceAbove > spaceBelow) {
            pop.style.top = 'auto';
            pop.style.bottom = (vh - rect.top + 4) + 'px';
            pop.style.maxHeight = Math.min(280, Math.max(120, spaceAbove)) + 'px';
        } else {
            pop.style.bottom = 'auto';
            pop.style.top = (rect.bottom + 4) + 'px';
            pop.style.maxHeight = Math.min(280, Math.max(150, spaceBelow)) + 'px';
        }
    }

    function paintPop() {
        if (activeSlice.length === 0) {
            pop.innerHTML = '<div class="p-3 text-xs text-center fl-t-sub">ไม่พบวัสดุที่ค้นหา</div>';
            return;
        }
        var html = '';
        activeSlice.forEach(function (m, idx) {
            html += '<div class="invd-combo-opt' + (idx === activeIdx ? ' is-active' : '') + '" data-id="' + m.id + '">'
                  + '<div><strong class="pm-num fl-t-strong">' + esc(m.code) + '</strong> — ' + esc(m.name) + '</div>'
                  + '<span class="text-xs fl-t-sub">' + esc(m.unit) + '</span></div>';
        });
        pop.innerHTML = html;
    }

    function selectMat(m) {
        matInput.value = m.code + ' — ' + m.name;
        matHidden.value = String(m.id);
        pop.hidden = true;
        refreshSourceLots();
    }

    function openPop() {
        var q = matInput.value.trim().toLowerCase();
        activeSlice = MATERIALS.filter(function (m) {
            return q === '' || (m.code + ' ' + m.name).toLowerCase().indexOf(q) !== -1;
        }).slice(0, 50);
        activeIdx = -1;
        paintPop();
        pop.hidden = false;
        positionPop();
    }

    matInput.addEventListener('focus', openPop);
    matInput.addEventListener('input', function () {
        matHidden.value = '';
        openPop();
    });
    matInput.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (pop.hidden) { openPop(); }
            activeIdx = Math.min(activeIdx + 1, activeSlice.length - 1);
            paintPop();
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            activeIdx = Math.max(activeIdx - 1, 0);
            paintPop();
        } else if (e.key === 'Enter' && !pop.hidden && activeIdx >= 0 && activeSlice[activeIdx]) {
            e.preventDefault();
            selectMat(activeSlice[activeIdx]);
        } else if (e.key === 'Escape') {
            pop.hidden = true;
        }
    });

    pop.addEventListener('mousedown', function (e) {
        var opt = e.target.closest('.invd-combo-opt');
        if (!opt) { return; }
        e.preventDefault();
        var id = parseInt(opt.getAttribute('data-id'), 10);
        var found = MATERIALS.find(function (m) { return m.id === id; });
        if (found) { selectMat(found); }
    });

    document.addEventListener('mousedown', function (e) {
        if (pop.hidden) { return; }
        if (e.target === matInput || pop.contains(e.target)) { return; }
        pop.hidden = true;
        if (matHidden.value === '' && matInput.value.trim() !== '') { matInput.value = ''; }
    });
    document.addEventListener('focusin', function (e) {
        if (pop.hidden || e.target === matInput || pop.contains(e.target)) { return; }
        pop.hidden = true;
        if (matHidden.value === '' && matInput.value.trim() !== '') { matInput.value = ''; }
    });
    window.addEventListener('scroll', function (e) {
        if (pop.hidden || e.target === pop || pop.contains(e.target)) { return; }
        positionPop();
    }, true);
    window.addEventListener('resize', positionPop);
})();
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
