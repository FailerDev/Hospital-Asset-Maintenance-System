<?php
// public/pm/asset/service_contract.php — ทะเบียนรับประกันครุภัณฑ์และสัญญาบำรุงรักษารายปี (Warranty & MA Guard — Module D)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'ทะเบียนรับประกันครุภัณฑ์และสัญญาบำรุงรักษารายปี (MA)';
require __DIR__ . '/../../../src/init.php';

if (!can('asset.asset.view') && !can('asset.asset.manage')) {
    $_SESSION['error'] = 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้';
    header('Location: ' . homeUrl());
    exit;
}

require_once __DIR__ . '/../../../src/modules/assets/service_contracts.php';
require_once __DIR__ . '/../../../src/modules/shared/attachments.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId    = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$canManage = can('asset.asset.manage');

$viewId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$editId = isset($_GET['edit_id']) ? (int)$_GET['edit_id'] : 0;

$coverageLabels = [
    'full_ma'         => 'MA รวมอะไหล่และค่าแรง (Full Comprehensive MA)',
    'warranty'        => 'รับประกันศูนย์หลังซื้อขาย (Warranty)',
    'preventive_only' => 'MA เฉพาะตรวจเช็คบำรุงรักษาตามรอบ (PM Only)',
    'labor_only'      => 'MA เฉพาะค่าแรงซ่อม (ไม่รวมค่าอะไหล่)',
];

$error   = null;
$success = $_SESSION['pm_sc_ok'] ?? null;
unset($_SESSION['pm_sc_ok']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        http_response_code(400);
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } elseif ($action === 'save_sc') {
        requirePermission('asset.asset.manage');
        $postId = !empty($_POST['sc_id']) ? (int)$_POST['sc_id'] : null;
        $editId = (int)($postId ?? 0);

        try {
            $rawIds   = is_array($_POST['asset_ids'] ?? null) ? $_POST['asset_ids'] : [];
            $assetIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), fn($v) => $v > 0)));

            $savedId = saveServiceContract([
                'contract_code'      => $_POST['contract_code'] ?? '',
                'title'              => $_POST['title'] ?? '',
                'coverage_type'      => $_POST['coverage_type'] ?? 'full_ma',
                'contract_id'        => !empty($_POST['contract_id']) ? (int)$_POST['contract_id'] : null,
                'vendor_id'          => !empty($_POST['vendor_id']) ? (int)$_POST['vendor_id'] : null,
                'vendor_name'        => $_POST['vendor_name'] ?? null,
                'vendor_phone'       => $_POST['vendor_phone'] ?? null,
                'start_date'         => $_POST['start_date'] ?? '',
                'end_date'           => $_POST['end_date'] ?? '',
                'contract_amount'    => $_POST['contract_amount'] ?? '0',
                'pm_visits_per_year' => (int)($_POST['pm_visits_per_year'] ?? 2),
                'response_sla_hours' => (int)($_POST['response_sla_hours'] ?? 24),
                'status'             => $_POST['status'] ?? 'active',
                'note'               => $_POST['note'] ?? null,
            ], $assetIds, $userId, $postId);

            if (!empty($_FILES['contract_pdf']['name']) && (int)($_FILES['contract_pdf']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                attachFile('service_contract', $savedId, $_FILES['contract_pdf'], $userId);
            }

            $_SESSION['pm_sc_ok'] = 'บันทึกข้อมูลสัญญาบำรุงรักษาและผูกครุภัณฑ์คุ้มครอง Cost Guard เรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/asset/service_contract?id=' . $savedId));
            exit;
        } catch (PDOException $e) {
            error_log('service_contract.php (save): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            http_response_code(400);
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('service_contract.php (save): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
}

$detailSc      = null;
$detailAtts    = [];
$editSc        = null;
$scList        = [];
$expiringData  = ['expiring_warranties' => [], 'expiring_ma_contracts' => []];
$vendorsJs     = [];
$assetsJs      = [];
$prefilledAssets = [];
$procContracts = [];
$loadError     = null;

$fltStatus = trim((string)($_GET['status'] ?? ''));
$fltSearch = trim((string)($_GET['q'] ?? ''));

try {
    if ($viewId > 0) {
        $detailSc = serviceContractGet($viewId);
        if ($detailSc === null) {
            http_response_code(404);
        } else {
            $detailAtts = listAttachments('service_contract', $viewId);
        }
    } else {
        if ($editId > 0) {
            $editSc = serviceContractGet($editId);
        }
        $expiringData = expiringWarrantyAndMaList(60);
        $scList       = serviceContractList(array_filter([
            'status' => $fltStatus !== '' ? $fltStatus : null,
            'search' => $fltSearch !== '' ? $fltSearch : null,
        ]));

        $vRows = $pdo->query("SELECT id, vendor_code, name, phone FROM `vendors` WHERE deleted_at IS NULL AND is_active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($vRows as $vr) {
            $vendorsJs[] = [
                'id'    => (int)$vr['id'],
                'code'  => (string)$vr['vendor_code'],
                'name'  => (string)$vr['name'],
                'phone' => (string)($vr['phone'] ?? ''),
            ];
        }

        $procContracts = $pdo->query("SELECT id, doc_no, title FROM `contracts` ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);

        $aRows = $pdo->query(
            "SELECT a.id, a.asset_code, a.name, a.serial_number, d.name AS department_name
             FROM `assets` a
             LEFT JOIN `departments` d ON d.id = a.department_id
             WHERE a.deleted_at IS NULL AND a.status != 'จำหน่าย'
             ORDER BY a.asset_code ASC, a.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
        $aMap = [];
        foreach ($aRows as $ar) {
            $aid = (int)$ar['id'];
            $it = [
                'id'   => $aid,
                'code' => (string)($ar['asset_code'] ?: ('#' . $aid)),
                'name' => (string)$ar['name'],
                'sn'   => (string)($ar['serial_number'] ?? ''),
                'dept' => (string)($ar['department_name'] ?? '-'),
            ];
            $assetsJs[] = $it;
            $aMap[$aid] = $it;
        }

        if ($editSc !== null && !empty($editSc['items'])) {
            foreach ($editSc['items'] as $eit) {
                $aid = (int)$eit['asset_id'];
                if (isset($aMap[$aid])) {
                    $prefilledAssets[] = $aMap[$aid];
                }
            }
        } elseif (!empty($_GET['asset_id']) && isset($aMap[(int)$_GET['asset_id']])) {
            $prefilledAssets[] = $aMap[(int)$_GET['asset_id']];
        }
    }
} catch (Throwable $e) {
    error_log('service_contract.php (load): ' . $e->getMessage());
    $loadError = 'ไม่สามารถโหลดข้อมูลสัญญาบำรุงรักษาได้ในขณะนี้';
}

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .sc-combo-pop {
        position: fixed; z-index: 9999;
        background: var(--surface); border: 1px solid var(--card-border); border-radius: var(--radius-btn);
        box-shadow: var(--shadow-hover); max-height: 18rem; overflow-y: auto;
    }
    .sc-combo-opt {
        display: flex; align-items: center; justify-content: space-between; gap: .75rem;
        padding: .55rem .85rem; cursor: pointer; font-size: .85rem; border-bottom: 1px solid var(--border);
    }
    .sc-combo-opt:last-child { border-bottom: 0; }
    .sc-combo-opt:hover, .sc-combo-opt.is-active { background: var(--sunken); }
</style>

<div class="pm-th space-y-6">
    <?php if ($viewId > 0): ?>
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'ครุภัณฑ์', 'href' => publicUrl('asset_list')],
            ['label' => 'ประกันและสัญญา MA', 'href' => publicUrl('pm/asset/service_contract')],
            ['label' => $detailSc !== null ? $detailSc['contract_code'] : 'รายละเอียดสัญญา MA'],
        ]); ?>

        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดสัญญาบำรุงรักษา (MA / Warranty)</h2>
                <p class="text-sm fl-t-sub mt-0.5">ครุภัณฑ์ที่ผูกอยู่ในสัญญานี้จะได้รับการแจ้งเตือนป้องกันการเบิกจ่ายค่าซ่อมซ้ำซ้อนอัตโนมัติในระบบแจ้งซ่อม</p>
            </div>
            <div class="flex items-center gap-2">
                <?php if ($detailSc !== null && $canManage): ?>
                <a href="<?php echo h(publicUrl('pm/asset/service_contract?edit_id=' . (int)$detailSc['id'])); ?>" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-pen"></i> แก้ไขสัญญา
                </a>
                <?php endif; ?>
                <a href="<?php echo h(publicUrl('pm/asset/service_contract')); ?>" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-arrow-left"></i> กลับรายการสัญญา MA
                </a>
            </div>
        </div>

        <?php if ($success !== null): echo renderFlash('ok', $success); endif; ?>

        <?php if ($detailSc === null): ?>
            <section class="fl-box"><div class="fl-empty"><i class="fa-solid fa-shield-halved"></i><b>ไม่พบข้อมูลสัญญาบำรุงรักษา</b></div></section>
        <?php else:
            $stTone = $detailSc['status'] === 'active' ? 'fl-tone-ok' : 'fl-tone-neutral';
        ?>
            <section class="fl-box">
                <div class="fl-box-head">
                    <div>
                        <p class="text-xs fl-t-sub">รหัสสัญญา MA</p>
                        <p class="text-2xl font-bold fl-t-strong pm-num"><?php echo h($detailSc['contract_code']); ?> — <span class="pm-th text-lg"><?php echo h($detailSc['title']); ?></span></p>
                    </div>
                    <span class="fl-status <?php echo h($stTone); ?>"><i class="fa-solid fa-shield-halved"></i> <?php echo h($detailSc['status']); ?></span>
                </div>
                <div class="fl-box-body space-y-4">
                    <dl class="fl-details">
                        <div>
                            <dt>ประเภทความคุ้มครอง</dt>
                            <dd><?php echo h($coverageLabels[$detailSc['coverage_type']] ?? $detailSc['coverage_type']); ?></dd>
                        </div>
                        <div>
                            <dt>บริษัทคู่สัญญา / เบอร์ติดต่อเคลม</dt>
                            <dd>
                                <strong><?php echo h($detailSc['effective_vendor_name'] ?? '-'); ?></strong>
                                <?php if (!empty($detailSc['effective_vendor_phone'])): ?>
                                    <span class="pm-num fl-t-brand ml-1">(โทร <?php echo h($detailSc['effective_vendor_phone']); ?>)</span>
                                <?php endif; ?>
                            </dd>
                        </div>
                        <div>
                            <dt>ระยะเวลาคุ้มครอง</dt>
                            <dd class="pm-num"><?php echo h(thaiDate($detailSc['start_date'], false)) . ' ถึง ' . h(thaiDate($detailSc['end_date'], false)); ?></dd>
                        </div>
                        <div>
                            <dt>มูลค่าสัญญา</dt>
                            <dd class="pm-num font-semibold"><?php echo number_format((float)$detailSc['contract_amount'], 2); ?> บาท</dd>
                        </div>
                        <div>
                            <dt>ความถี่เข้าทำ PM / SLA เข้าหน้างาน</dt>
                            <dd class="pm-num"><?php echo (int)$detailSc['pm_visits_per_year']; ?> ครั้ง/ปี · SLA <?php echo (int)$detailSc['response_sla_hours']; ?> ชม.</dd>
                        </div>
                        <div>
                            <dt>หมายเหตุ</dt>
                            <dd><?php echo h($detailSc['note'] ?? '-'); ?></dd>
                        </div>
                    </dl>

                    <?php if (!empty($detailAtts)): ?>
                    <div class="pt-3 border-t fl-bd">
                        <p class="text-xs font-semibold fl-t-sub mb-2"><i class="fa-solid fa-paperclip"></i> ไฟล์สัญญาแนบ</p>
                        <div class="flex flex-wrap gap-2">
                            <?php foreach ($detailAtts as $att): ?>
                            <a href="<?php echo h(publicUrl('pm/attachment?id=' . (int)$att['id'])); ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-file-pdf"></i> <?php echo h($att['original_name']); ?>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </section>

            <section class="fl-box">
                <div class="fl-box-head">
                    <h3><i class="fa-solid fa-boxes-stacked fl-t-brand"></i> ครุภัณฑ์ภายใต้ความคุ้มครอง (<?php echo count($detailSc['items']); ?> ชิ้น)</h3>
                </div>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[740px]">
                        <thead>
                            <tr>
                                <th>เลขครุภัณฑ์</th>
                                <th>ชื่อครุภัณฑ์ / S/N</th>
                                <th>แผนก / ที่ตั้ง</th>
                                <th>สถานะปัจจุบัน</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($detailSc['items'] as $it): ?>
                            <tr>
                                <td class="font-semibold pm-num">
                                    <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . (int)$it['asset_id'])); ?>" class="fl-t-brand hover:underline">
                                        <?php echo h($it['asset_code'] ?? ('#' . (int)$it['asset_id'])); ?>
                                    </a>
                                </td>
                                <td>
                                    <div class="font-semibold fl-t-strong"><?php echo h($it['asset_name']); ?></div>
                                    <?php if (!empty($it['serial_number'])): ?><div class="text-xs fl-t-sub font-mono">S/N: <?php echo h($it['serial_number']); ?></div><?php endif; ?>
                                </td>
                                <td class="text-xs"><?php echo h(($it['department_name'] ?? '-') . ' · ' . ($it['location'] ?? '-')); ?></td>
                                <td><span class="fl-status fl-tone-info"><?php echo h($it['asset_status']); ?></span></td>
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
            ['label' => 'ครุภัณฑ์', 'href' => publicUrl('asset_list')],
            ['label' => 'ทะเบียนรับประกันและสัญญาบำรุงรักษารายปี (MA)'],
        ]); ?>

        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h2 class="text-xl font-bold fl-t-strong tracking-tight">ทะเบียนรับประกันครุภัณฑ์ & สัญญาบำรุงรักษารายปี (Warranty & MA Cost-Guard)</h2>
                <p class="text-sm fl-t-sub mt-0.5">ป้องกันการจ่ายงบซ่อมซ้ำซ้อนบนเครื่องที่ยังอยู่ในประกัน และแจ้งเตือนตรวจเช็คครุภัณฑ์ล่วงหน้า 60 วันก่อนหมดประกันตามเกณฑ์ สตง.</p>
            </div>
            <a href="<?php echo h(publicUrl('asset_list')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> ทะเบียนครุภัณฑ์
            </a>
        </div>

        <?php if ($success !== null): echo renderFlash('ok', $success); endif; ?>
        <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>
        <?php if ($loadError !== null): echo renderFlash('bad', $loadError); endif; ?>

        <!-- แจ้งเตือนใกล้หมดประกันใน 60 วัน -->
        <?php if (!empty($expiringData['expiring_warranties']) || !empty($expiringData['expiring_ma_contracts'])): ?>
        <section class="fl-box" style="border-left: 4px solid var(--status-warn);">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-bell" style="color:var(--warn-soft-ink);"></i> แจ้งเตือนครุภัณฑ์และสัญญา MA ใกล้หมดอายุภายใน 60 วัน (ควรนัดช่างตรวจความสมบูรณ์ก่อนคืนหลักประกัน)</h3>
            </div>
            <div class="fl-box-body grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div>
                    <h4 class="text-xs font-bold fl-t-sub mb-2">ครุภัณฑ์ใกล้หมดประกันซื้อขาย (<?php echo count($expiringData['expiring_warranties']); ?> รายการ)</h4>
                    <?php if (empty($expiringData['expiring_warranties'])): ?>
                        <p class="text-xs fl-t-sub">ไม่มีครุภัณฑ์ใกล้หมดประกันใน 60 วันนี้</p>
                    <?php else: ?>
                        <div class="space-y-1.5 max-h-48 overflow-y-auto">
                            <?php foreach ($expiringData['expiring_warranties'] as $ew): ?>
                            <div class="flex items-center justify-between gap-2 p-2 rounded-lg border fl-bd text-xs">
                                <div class="min-w-0">
                                    <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . (int)$ew['id'])); ?>" class="font-semibold fl-t-brand hover:underline pm-num"><?php echo h($ew['asset_code'] ?? ('#' . (int)$ew['id'])); ?></a>
                                    <span class="fl-t-strong ml-1"><?php echo h($ew['name']); ?></span>
                                </div>
                                <span class="fl-status fl-tone-warn pm-num shrink-0">เหลือ <?php echo (int)$ew['days_remaining']; ?> วัน</span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div>
                    <h4 class="text-xs font-bold fl-t-sub mb-2">สัญญา MA ใกล้สิ้นสุดสัญญา (<?php echo count($expiringData['expiring_ma_contracts']); ?> สัญญา)</h4>
                    <?php if (empty($expiringData['expiring_ma_contracts'])): ?>
                        <p class="text-xs fl-t-sub">ไม่มีสัญญา MA ใกล้สิ้นสุดใน 60 วันนี้</p>
                    <?php else: ?>
                        <div class="space-y-1.5 max-h-48 overflow-y-auto">
                            <?php foreach ($expiringData['expiring_ma_contracts'] as $em): ?>
                            <div class="flex items-center justify-between gap-2 p-2 rounded-lg border fl-bd text-xs">
                                <div class="min-w-0">
                                    <a href="<?php echo h(publicUrl('pm/asset/service_contract?id=' . (int)$em['id'])); ?>" class="font-semibold fl-t-brand hover:underline pm-num"><?php echo h($em['contract_code']); ?></a>
                                    <span class="fl-t-strong ml-1"><?php echo h($em['title']); ?></span>
                                </div>
                                <span class="fl-status fl-tone-warn pm-num shrink-0">เหลือ <?php echo (int)$em['days_remaining']; ?> วัน</span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($canManage): ?>
        <details class="fl-box" <?php echo ($editSc !== null || $error !== null || !empty($_GET['asset_id']) || empty($scList)) ? 'open' : ''; ?>>
            <summary class="fl-box-head cursor-pointer" style="list-style:none;">
                <h3 class="font-bold fl-t-strong">
                    <i class="fa-solid <?php echo $editSc !== null ? 'fa-pen' : 'fa-plus'; ?> fl-t-brand"></i>
                    <?php echo $editSc !== null ? ('แก้ไขสัญญา MA: ' . h($editSc['contract_code'])) : 'ลงทะเบียนสัญญาบำรุงรักษา (MA) ฉบับใหม่'; ?>
                </h3>
                <span class="text-xs fl-t-sub">คลิกเพื่อพับ/กางฟอร์ม</span>
            </summary>
            <form method="POST" enctype="multipart/form-data" id="scForm" action="<?php echo h(publicUrl('pm/asset/service_contract')); ?>" class="fl-box-body space-y-5">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="save_sc">
                <?php if ($editSc !== null): ?>
                <input type="hidden" name="sc_id" value="<?php echo (int)$editSc['id']; ?>">
                <?php endif; ?>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div class="fl-field">
                        <label class="cc-label" for="scCode">รหัสสัญญา MA <span style="color:var(--danger-bg);">*</span></label>
                        <input type="text" id="scCode" name="contract_code" required maxlength="40"
                               value="<?php echo h($editSc['contract_code'] ?? ('MA-' . ((int)date('Y') + 543) . '-01')); ?>" class="cc-input font-mono">
                    </div>
                    <div class="fl-field sm:col-span-2">
                        <label class="cc-label" for="scTitle">ชื่อสัญญาบำรุงรักษา <span style="color:var(--danger-bg);">*</span></label>
                        <input type="text" id="scTitle" name="title" required maxlength="255"
                               value="<?php echo h($editSc['title'] ?? ''); ?>" placeholder="เช่น สัญญาเหมาดูแลรักษาเครื่องตรวจวิเคราะห์โลหิตอัตโนมัติ ห้อง LAB" class="cc-input">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="scCovType">ขอบเขตความคุ้มครอง <span style="color:var(--danger-bg);">*</span></label>
                        <select id="scCovType" name="coverage_type" class="cc-select">
                            <?php foreach ($coverageLabels as $ck => $cl): ?>
                            <option value="<?php echo h($ck); ?>" <?php echo (($editSc['coverage_type'] ?? 'full_ma') === $ck) ? 'selected' : ''; ?>><?php echo h($cl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="fl-field sm:col-span-2">
                        <label class="cc-label" for="scVendorInput">ค้นหาบริษัทคู่สัญญา (จากทะเบียนผู้ขาย หรือพิมพ์ชื่อเอง)</label>
                        <input type="text" id="scVendorInput" name="vendor_name" autocomplete="off"
                               value="<?php echo h($editSc['effective_vendor_name'] ?? ''); ?>" placeholder="พิมพ์ชื่อบริษัทคู่สัญญา..." class="cc-input">
                        <input type="hidden" id="scVendorId" name="vendor_id" value="<?php echo h((string)($editSc['vendor_id'] ?? '')); ?>">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="scVendorPhone">เบอร์โทรสายด่วนแจ้งซ่อมผู้ขาย</label>
                        <input type="text" id="scVendorPhone" name="vendor_phone" maxlength="50"
                               value="<?php echo h($editSc['effective_vendor_phone'] ?? ''); ?>" placeholder="02-XXX-XXXX" class="cc-input pm-num">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="scProcCont">เชื่อมสัญญาจัดซื้อจัดจ้างหลัก (ถ้ามี)</label>
                        <select id="scProcCont" name="contract_id" class="cc-select">
                            <option value="">— ไม่ผูกสัญญาหลัก —</option>
                            <?php foreach ($procContracts as $pc): ?>
                            <option value="<?php echo (int)$pc['id']; ?>" <?php echo ((int)($editSc['contract_id'] ?? 0) === (int)$pc['id']) ? 'selected' : ''; ?>>
                                <?php echo h($pc['doc_no'] . ' — ' . mb_strimwidth($pc['title'], 0, 42, '...')); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="fl-field">
                        <label class="cc-label" for="scStart">วันเริ่มสัญญา <span style="color:var(--danger-bg);">*</span></label>
                        <input type="date" id="scStart" name="start_date" required value="<?php echo h($editSc['start_date'] ?? date('Y-m-d')); ?>" class="cc-input pm-num">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="scEnd">วันสิ้นสุดสัญญา <span style="color:var(--danger-bg);">*</span></label>
                        <input type="date" id="scEnd" name="end_date" required value="<?php echo h($editSc['end_date'] ?? date('Y-m-d', strtotime('+1 year'))); ?>" class="cc-input pm-num">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="scAmount">มูลค่าสัญญา (บาท)</label>
                        <input type="number" id="scAmount" name="contract_amount" step="0.01" min="0" value="<?php echo h((string)($editSc['contract_amount'] ?? '0.00')); ?>" class="cc-input pm-num-r">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="scPmVisits">รอบเข้าทำ PM (ครั้ง/ปี) · SLA (ชม.)</label>
                        <div class="grid grid-cols-2 gap-2">
                            <input type="number" id="scPmVisits" name="pm_visits_per_year" min="0" max="52" value="<?php echo (int)($editSc['pm_visits_per_year'] ?? 2); ?>" class="cc-input pm-num-r" title="รอบ PM ต่อปี">
                            <input type="number" name="response_sla_hours" min="1" max="720" value="<?php echo (int)($editSc['response_sla_hours'] ?? 24); ?>" class="cc-input pm-num-r" title="SLA ชั่วโมงตอบสนอง">
                        </div>
                    </div>

                    <div class="fl-field">
                        <label class="cc-label" for="scStatus">สถานะสัญญา</label>
                        <select id="scStatus" name="status" class="cc-select">
                            <option value="active" <?php echo (($editSc['status'] ?? 'active') === 'active') ? 'selected' : ''; ?>>ใช้งานอยู่ (Active)</option>
                            <option value="expired" <?php echo (($editSc['status'] ?? '') === 'expired') ? 'selected' : ''; ?>>สิ้นสุดสัญญาแล้ว</option>
                            <option value="cancelled" <?php echo (($editSc['status'] ?? '') === 'cancelled') ? 'selected' : ''; ?>>ยกเลิก</option>
                        </select>
                    </div>
                    <div class="fl-field sm:col-span-2">
                        <label class="cc-label" for="scNote">เงื่อนไขเพิ่มเติม</label>
                        <input type="text" id="scNote" name="note" maxlength="500" value="<?php echo h($editSc['note'] ?? ''); ?>" placeholder="เช่น รวมอะไหล่สิ้นเปลืองทุกชิ้นยกเว้นแบตเตอรี่" class="cc-input">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="scPdf">แนบไฟล์สัญญา MA (PDF)</label>
                        <input type="file" id="scPdf" name="contract_pdf" accept=".pdf,.jpg,.jpeg,.png" class="cc-input">
                    </div>
                </div>

                <!-- เลือกครุภัณฑ์ภายใต้สัญญา -->
                <div class="p-4 rounded-xl border fl-bd fl-bg-sunken space-y-3">
                    <div class="fl-field">
                        <label class="cc-label" for="scAssetSearch"><i class="fa-solid fa-magnifying-glass fl-t-brand"></i> ค้นหาครุภัณฑ์เพื่อผูกเข้าสัญญา MA นี้ <span style="color:var(--danger-bg);">*</span></label>
                        <input type="text" id="scAssetSearch" autocomplete="off" class="cc-input" placeholder="พิมพ์เลขครุภัณฑ์ ชื่อเครื่อง หรือ S/N แล้วคลิกเลือก...">
                    </div>
                    <div class="fl-table-wrap rounded-xl border fl-bd" style="background: var(--surface);">
                        <table class="fl-table min-w-[680px]">
                            <thead>
                                <tr>
                                    <th>เลขครุภัณฑ์</th>
                                    <th>ชื่อครุภัณฑ์ / S/N</th>
                                    <th>แผนก</th>
                                    <th class="text-right" style="width:4rem;">ลบ</th>
                                </tr>
                            </thead>
                            <tbody id="scSelectedAssets"></tbody>
                        </table>
                    </div>
                </div>

                <div class="flex items-center gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk"></i> บันทึกสัญญาบำรุงรักษา
                    </button>
                    <?php if ($editSc !== null): ?>
                    <a href="<?php echo h(publicUrl('pm/asset/service_contract')); ?>" class="cc-btn cc-btn-ghost">ยกเลิกการแก้ไข</a>
                    <?php endif; ?>
                </div>
            </form>
        </details>
        <?php endif; ?>

        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <h3><i class="fa-solid fa-shield-halved fl-t-brand"></i> ทะเบียนสัญญาบำรุงรักษาทั้งหมด (<?php echo count($scList); ?>)</h3>
                <form method="GET" action="<?php echo h(publicUrl('pm/asset/service_contract')); ?>" class="flex items-center gap-2">
                    <input type="search" name="q" value="<?php echo h($fltSearch); ?>" placeholder="ค้นหารหัส / ชื่อสัญญา / บริษัท..." class="cc-input" style="width:220px;">
                    <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm"><i class="fa-solid fa-magnifying-glass"></i></button>
                </form>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[840px]">
                    <thead>
                        <tr>
                            <th>รหัสสัญญา</th>
                            <th>ชื่อสัญญา / ประเภทความคุ้มครอง</th>
                            <th>บริษัทคู่สัญญา</th>
                            <th>วันสิ้นสุดสัญญา</th>
                            <th class="fl-num">ครุภัณฑ์</th>
                            <th class="fl-num">มูลค่า (บาท)</th>
                            <th class="text-right">จัดการ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($scList)): ?>
                        <tr><td colspan="7"><div class="fl-empty"><i class="fa-solid fa-shield-halved"></i><b>ยังไม่มีทะเบียนสัญญาบำรุงรักษารายปี (MA)</b></div></td></tr>
                        <?php else: foreach ($scList as $sc):
                            $dRem = (int)$sc['days_remaining'];
                            $remTone = ($sc['status'] !== 'active' || $dRem < 0) ? 'fl-tone-bad' : ($dRem <= 60 ? 'fl-tone-warn' : 'fl-tone-ok');
                        ?>
                        <tr>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($sc['contract_code']); ?></td>
                            <td>
                                <div class="font-semibold fl-t-strong"><?php echo h($sc['title']); ?></div>
                                <div class="text-xs fl-t-sub"><?php echo h($coverageLabels[$sc['coverage_type']] ?? $sc['coverage_type']); ?></div>
                            </td>
                            <td class="text-xs">
                                <div class="font-semibold"><?php echo h($sc['effective_vendor_name'] ?? '-'); ?></div>
                                <?php if (!empty($sc['effective_vendor_phone'])): ?><div class="fl-t-sub pm-num"><?php echo h($sc['effective_vendor_phone']); ?></div><?php endif; ?>
                            </td>
                            <td class="pm-num text-xs">
                                <div><?php echo h(thaiDate($sc['end_date'], false)); ?></div>
                                <span class="fl-status <?php echo h($remTone); ?>"><?php echo $dRem >= 0 ? ('เหลือ ' . $dRem . ' วัน') : 'หมดอายุแล้ว'; ?></span>
                            </td>
                            <td class="pm-num-r font-semibold"><?php echo (int)$sc['asset_count']; ?> ชิ้น</td>
                            <td class="pm-num-r"><?php echo number_format((float)$sc['contract_amount'], 2); ?></td>
                            <td class="text-right whitespace-nowrap">
                                <a href="<?php echo h(publicUrl('pm/asset/service_contract?id=' . (int)$sc['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                    <i class="fa-solid fa-eye"></i> ดู
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <script>
        (function () {
            var VENDORS = <?php echo json_encode($vendorsJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
            var ASSETS  = <?php echo json_encode($assetsJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
            var PREFILL = <?php echo json_encode($prefilledAssets, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;

            function esc(s) { var d = document.createElement('div'); d.textContent = String(s); return d.innerHTML; }

            function bindBodyPortal(inputEl, getItemsFn, renderItemFn, onSelectFn) {
                if (!inputEl) { return; }
                var pop = document.createElement('div');
                pop.className = 'sc-combo-pop pm-th';
                pop.hidden = true;
                document.body.appendChild(pop);
                var slice = [];
                var activeIdx = -1;

                function pos() {
                    if (pop.hidden) { return; }
                    var r = inputEl.getBoundingClientRect();
                    var vw = window.innerWidth || document.documentElement.clientWidth;
                    var vh = window.innerHeight || document.documentElement.clientHeight;
                    if (r.bottom < 0 || r.top > vh || (r.width === 0 && r.height === 0)) { pop.hidden = true; return; }
                    var w = Math.min(Math.max(r.width, 320), vw - 16);
                    var left = Math.max(8, Math.min(r.left, vw - w - 8));
                    var sb = vh - r.bottom - 12;
                    var sa = r.top - 12;
                    pop.style.left = left + 'px';
                    pop.style.width = w + 'px';
                    if (sb < 200 && sa > sb) {
                        pop.style.top = 'auto';
                        pop.style.bottom = (vh - r.top + 4) + 'px';
                        pop.style.maxHeight = Math.min(280, Math.max(120, sa)) + 'px';
                    } else {
                        pop.style.bottom = 'auto';
                        pop.style.top = (r.bottom + 4) + 'px';
                        pop.style.maxHeight = Math.min(280, Math.max(150, sb)) + 'px';
                    }
                }

                function paint() {
                    if (slice.length === 0) {
                        pop.innerHTML = '<div class="p-3 text-center text-xs fl-t-sub">ไม่พบรายการที่ค้นหา</div>';
                        return;
                    }
                    pop.innerHTML = slice.map(function (it, idx) {
                        return '<div class="sc-combo-opt' + (idx === activeIdx ? ' is-active' : '') + '" data-idx="' + idx + '">' + renderItemFn(it) + '</div>';
                    }).join('');
                }

                function open() {
                    slice = getItemsFn(inputEl.value.trim().toLowerCase()).slice(0, 50);
                    activeIdx = -1;
                    paint();
                    pop.hidden = false;
                    pos();
                }

                inputEl.addEventListener('focus', open);
                inputEl.addEventListener('input', open);
                inputEl.addEventListener('keydown', function (e) {
                    if (e.key === 'ArrowDown') { e.preventDefault(); if (pop.hidden) { open(); } activeIdx = Math.min(activeIdx + 1, slice.length - 1); paint(); }
                    else if (e.key === 'ArrowUp') { e.preventDefault(); activeIdx = Math.max(activeIdx - 1, 0); paint(); }
                    else if (e.key === 'Enter' && !pop.hidden && activeIdx >= 0 && slice[activeIdx]) { e.preventDefault(); onSelectFn(slice[activeIdx]); pop.hidden = true; }
                    else if (e.key === 'Escape') { pop.hidden = true; }
                });
                pop.addEventListener('mousedown', function (e) {
                    var opt = e.target.closest('.sc-combo-opt');
                    if (!opt) { return; }
                    e.preventDefault();
                    var it = slice[parseInt(opt.getAttribute('data-idx'), 10)];
                    if (it) { onSelectFn(it); pop.hidden = true; }
                });
                document.addEventListener('mousedown', function (e) { if (!pop.hidden && e.target !== inputEl && !pop.contains(e.target)) { pop.hidden = true; } });
                document.addEventListener('focusin', function (e) { if (!pop.hidden && e.target !== inputEl && !pop.contains(e.target)) { pop.hidden = true; } });
                window.addEventListener('scroll', function (e) { if (!pop.hidden && e.target !== pop && !pop.contains(e.target)) { pos(); } }, true);
                window.addEventListener('resize', pos);
            }

            var vInp = document.getElementById('scVendorInput');
            var vHid = document.getElementById('scVendorId');
            var vPh  = document.getElementById('scVendorPhone');
            if (vInp) {
                vInp.addEventListener('input', function () { if (vHid) { vHid.value = ''; } });
                bindBodyPortal(
                    vInp,
                    function (q) { return VENDORS.filter(function (v) { return q === '' || (v.code + ' ' + v.name).toLowerCase().indexOf(q) !== -1; }); },
                    function (v) { return '<div><strong>' + esc(v.name) + '</strong> <span class="text-xs fl-t-sub pm-num">(' + esc(v.code) + ')</span></div><span class="text-xs fl-t-sub pm-num">' + esc(v.phone) + '</span>'; },
                    function (v) { vInp.value = v.name; if (vHid) { vHid.value = String(v.id); } if (vPh && v.phone && !vPh.value) { vPh.value = v.phone; } }
                );
            }

            var tbody = document.getElementById('scSelectedAssets');
            var aSearch = document.getElementById('scAssetSearch');
            var selMap = {};
            PREFILL.forEach(function (a) { selMap[a.id] = a; });

            function renderAssets() {
                if (!tbody) { return; }
                var keys = Object.keys(selMap);
                if (keys.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="4" class="text-center py-5 text-xs fl-t-sub">ยังไม่ได้เลือกครุภัณฑ์ภายใต้สัญญา — ค้นหาจากช่องด้านบน</td></tr>';
                    return;
                }
                tbody.innerHTML = keys.map(function (k) {
                    var a = selMap[k];
                    return '<tr>'
                        + '<td class="font-semibold pm-num fl-t-strong">' + esc(a.code) + '<input type="hidden" name="asset_ids[]" value="' + a.id + '"></td>'
                        + '<td>' + esc(a.name) + (a.sn ? ' <span class="text-xs fl-t-sub font-mono">(S/N ' + esc(a.sn) + ')</span>' : '') + '</td>'
                        + '<td class="text-xs">' + esc(a.dept) + '</td>'
                        + '<td class="text-right"><button type="button" class="cc-btn cc-btn-danger cc-btn-sm sc-del-asset" data-id="' + a.id + '"><i class="fa-solid fa-trash"></i></button></td>'
                        + '</tr>';
                }).join('');
            }
            if (tbody) {
                tbody.addEventListener('click', function (e) {
                    var btn = e.target.closest('.sc-del-asset');
                    if (!btn) { return; }
                    delete selMap[btn.getAttribute('data-id')];
                    renderAssets();
                });
                renderAssets();
            }

            bindBodyPortal(
                aSearch,
                function (q) {
                    return ASSETS.filter(function (a) {
                        return !selMap[a.id] && (q === '' || (a.code + ' ' + a.name + ' ' + a.sn + ' ' + a.dept).toLowerCase().indexOf(q) !== -1);
                    });
                },
                function (a) { return '<div><strong class="pm-num">' + esc(a.code) + '</strong> — ' + esc(a.name) + '</div><span class="text-xs fl-t-sub">' + esc(a.dept) + '</span>'; },
                function (a) { selMap[a.id] = a; aSearch.value = ''; renderAssets(); }
            );

            var scForm = document.getElementById('scForm');
            if (scForm) {
                scForm.addEventListener('submit', function (e) {
                    if (Object.keys(selMap).length === 0) {
                        e.preventDefault();
                        window.pmAlert('กรุณาผูกครุภัณฑ์เข้าสัญญาบำรุงรักษาอย่างน้อย 1 รายการ', 'warning');
                    }
                });
            }
        })();
        </script>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
