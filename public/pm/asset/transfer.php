<?php
// public/pm/asset/transfer.php — โอนย้ายครุภัณฑ์ข้ามแผนกและเปลี่ยนผู้รับผิดชอบ (ใบโอนย้ายครุภัณฑ์ อค. — Module A1)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'โอนย้ายครุภัณฑ์ข้ามแผนก (อค.)';
require __DIR__ . '/../../../src/init.php';

if (!can('asset.asset.view') && !can('asset.asset.manage') && !can('asset.disposal.approve')) {
    $_SESSION['error'] = 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้';
    header('Location: ' . homeUrl());
    exit;
}

require_once __DIR__ . '/../../../src/modules/assets/transfers.php';
require_once __DIR__ . '/../../../src/modules/assets/counts.php';
require_once __DIR__ . '/../../../src/modules/shared/doc_number.php';
require_once __DIR__ . '/../../../src/modules/shared/attachments.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId    = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$canManage = can('asset.asset.manage');
$id        = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$preselectIds = [];
if (!empty($_GET['ids'])) {
    $preselectIds = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$_GET['ids'])), fn($v) => $v > 0)));
} elseif (!empty($_GET['asset_id'])) {
    $preselectIds = [(int)$_GET['asset_id']];
}
$fromCountId = isset($_GET['from_count_id']) ? (int)$_GET['from_count_id'] : 0;

$error   = null;
$success = $_SESSION['pm_asset_trn_ok'] ?? null;
unset($_SESSION['pm_asset_trn_ok']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        http_response_code(400);
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if ($action === 'decide') {
            $id = (int)($_POST['transfer_id'] ?? 0);
        }
    } else {
        try {
            if ($action === 'create') {
                requirePermission('asset.asset.manage');
                $rawIds   = is_array($_POST['asset_ids'] ?? null) ? $_POST['asset_ids'] : [];
                $assetIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), fn($v) => $v > 0)));
                $rawNotes = is_array($_POST['item_notes'] ?? null) ? $_POST['item_notes'] : [];

                $newId = createAssetTransfer([
                    'transfer_date'         => $_POST['transfer_date'] ?? date('Y-m-d'),
                    'to_department_id'      => (int)($_POST['to_department_id'] ?? 0),
                    'to_location'           => $_POST['to_location'] ?? null,
                    'to_custodian_user_id'  => !empty($_POST['to_custodian_user_id']) ? (int)$_POST['to_custodian_user_id'] : null,
                    'to_responsible_person' => $_POST['to_responsible_person'] ?? '',
                    'source_count_id'       => !empty($_POST['source_count_id']) ? (int)$_POST['source_count_id'] : null,
                    'reason'                => $_POST['reason'] ?? '',
                    'item_notes'            => $rawNotes,
                ], $assetIds, $userId);

                if (!empty($_FILES['attachment']['name']) && (int)($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    attachFile('asset_transfer', $newId, $_FILES['attachment'], $userId);
                }

                $_SESSION['pm_asset_trn_ok'] = 'สร้างใบขอโอนย้ายครุภัณฑ์ (อค.) เรียบร้อยแล้ว รอผู้มีสิทธิ์อนุมัติรับมอบ';
                header('Location: ' . publicUrl('pm/asset/transfer?id=' . $newId));
                exit;
            } elseif ($action === 'decide') {
                requirePermission('asset.disposal.approve');
                $id       = (int)($_POST['transfer_id'] ?? 0);
                $decision = (string)($_POST['decision'] ?? '');
                $comment  = trim((string)($_POST['comment'] ?? ''));

                decideAssetTransfer($id, $decision, $comment !== '' ? $comment : null, $userId);
                $_SESSION['pm_asset_trn_ok'] = ($decision === 'approve')
                    ? 'อนุมัติใบโอนย้ายครุภัณฑ์เรียบร้อยแล้ว — อัปเดตแผนก ที่ตั้ง และผู้รับผิดชอบในทะเบียนครุภัณฑ์อัตโนมัติ'
                    : 'บันทึกผลการไม่อนุมัติใบโอนย้ายครุภัณฑ์เรียบร้อยแล้ว';
                header('Location: ' . publicUrl('pm/asset/transfer?id=' . $id));
                exit;
            } else {
                http_response_code(400);
                $error = 'คำสั่งไม่ถูกต้อง';
            }
        } catch (PDOException $e) {
            error_log('pm/asset/transfer.php (' . $action . '): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            http_response_code(400);
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('pm/asset/transfer.php (' . $action . '): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
}

$transfer     = null;
$transferAtts = [];
$canDecide    = false;
$transferList = [];
$departments  = getActiveDepartments();
$activeUsers  = [];
$assetsJs     = [];
$prefilledRows = [];
$countBanner  = null;
$docPreview   = null;
$loadError    = null;

$fltStatus = trim((string)($_GET['status'] ?? ''));
$fltDept   = isset($_GET['dept']) ? (int)$_GET['dept'] : 0;

try {
    if ($id > 0) {
        $transfer = assetTransferGet($id);
        if ($transfer === null) {
            http_response_code(404);
        } else {
            $transferAtts = listAttachments('asset_transfer', $id);
            $creatorId    = $transfer['created_by'] !== null ? (int)$transfer['created_by'] : null;
            $canDecide    = ($transfer['status'] === 'pending')
                && can('asset.disposal.approve', $userId)
                && canApprove('asset.disposal.approve', $creatorId, $userId);
        }
    } else {
        $docPreview   = peekDocNo('atr');
        $transferList = assetTransferList(array_filter([
            'status'        => $fltStatus !== '' ? $fltStatus : null,
            'department_id' => $fltDept > 0 ? $fltDept : null,
        ]));

        $activeUsers = $pdo->query(
            "SELECT id, fullname, department_id FROM `users` WHERE status = 'active' ORDER BY fullname ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $assetRows = $pdo->query(
            "SELECT a.id, a.asset_code, a.name, a.serial_number, a.location, a.responsible_person,
                    a.status, a.loan_status, d.name AS department_name
             FROM `assets` a
             LEFT JOIN `departments` d ON d.id = a.department_id
             WHERE a.deleted_at IS NULL AND a.status != 'จำหน่าย'
             ORDER BY a.asset_code ASC, a.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $assetMap = [];
        foreach ($assetRows as $ar) {
            $aid = (int)$ar['id'];
            $item = [
                'id'   => $aid,
                'code' => (string)($ar['asset_code'] ?: ('#' . $aid)),
                'name' => (string)$ar['name'],
                'sn'   => (string)($ar['serial_number'] ?? ''),
                'dept' => (string)($ar['department_name'] ?? 'ยังไม่ระบุแผนก'),
                'loc'  => (string)($ar['location'] ?? '-'),
                'resp' => (string)($ar['responsible_person'] ?? '-'),
                'loan' => (string)($ar['loan_status'] ?? 'none'),
            ];
            $assetsJs[] = $item;
            $assetMap[$aid] = $item;
        }

        if ($fromCountId > 0) {
            $cnt = assetCountGet($fromCountId);
            if ($cnt !== null) {
                $countBanner = $cnt;
                $movedVars   = assetCountMovedVarianceItems($fromCountId);
                foreach ($movedVars as $mv) {
                    if ($mv['found_status'] !== 'moved') {
                        continue;
                    }
                    $aid = (int)$mv['asset_id'];
                    if (isset($assetMap[$aid])) {
                        $row = $assetMap[$aid];
                        $row['note'] = !empty($mv['actual_location']) ? ('ตรวจนับพบที่: ' . $mv['actual_location']) : (string)($mv['note'] ?? '');
                        $prefilledRows[] = $row;
                    }
                }
            }
        } elseif (!empty($preselectIds)) {
            foreach ($preselectIds as $pid) {
                if (isset($assetMap[$pid])) {
                    $row = $assetMap[$pid];
                    $row['note'] = '';
                    $prefilledRows[] = $row;
                }
            }
        }
    }
} catch (Throwable $e) {
    error_log('pm/asset/transfer.php (load): ' . $e->getMessage());
    $loadError = 'ไม่สามารถโหลดข้อมูลใบโอนย้ายครุภัณฑ์ได้ในขณะนี้';
}

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .atr-combo-pop {
        position: fixed; z-index: 9999;
        background: var(--surface); border: 1px solid var(--card-border); border-radius: var(--radius-btn);
        box-shadow: var(--shadow-hover); max-height: 18rem; overflow-y: auto;
    }
    .atr-combo-opt {
        display: flex; align-items: center; justify-content: space-between; gap: .75rem;
        padding: .55rem .85rem; cursor: pointer; font-size: .85rem; border-bottom: 1px solid var(--border);
    }
    .atr-combo-opt:last-child { border-bottom: 0; }
    .atr-combo-opt:hover, .atr-combo-opt.is-active { background: var(--sunken); }
</style>

<div class="pm-th space-y-6">
    <?php if ($id > 0): ?>
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'ครุภัณฑ์', 'href' => publicUrl('asset_list')],
            ['label' => 'โอนย้ายครุภัณฑ์ (อค.)', 'href' => publicUrl('pm/asset/transfer')],
            ['label' => $transfer !== null ? $transfer['doc_no'] : 'รายละเอียดใบโอนย้าย'],
        ]); ?>

        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 no-print">
            <div>
                <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดใบโอนย้ายครุภัณฑ์ (อค.)</h2>
                <p class="text-sm fl-t-sub mt-0.5">หลักฐานสายการครอบครองครุภัณฑ์ (Chain of Custody) ตามระเบียบกระทรวงการคลัง พ.ศ. 2560</p>
            </div>
            <div class="flex items-center gap-2">
                <a href="<?php echo h(publicUrl('pm/asset/transfer')); ?>" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-arrow-left"></i> กลับรายการโอนย้าย
                </a>
                <?php if ($transfer !== null): ?>
                <button type="button" onclick="window.print()" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-print"></i> พิมพ์ใบโอนย้าย
                </button>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($success !== null): echo renderFlash('ok', $success); endif; ?>
        <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>

        <?php if ($transfer === null): ?>
            <section class="fl-box">
                <div class="fl-empty">
                    <i class="fa-solid fa-file-circle-question"></i>
                    <b>ไม่พบใบโอนย้ายครุภัณฑ์ตามรหัสที่ระบุ</b>
                </div>
            </section>
        <?php else:
            $stTone  = $transfer['status'] === 'approved' ? 'fl-tone-ok' : ($transfer['status'] === 'rejected' ? 'fl-tone-bad' : 'fl-tone-info');
            $stLabel = $transfer['status'] === 'approved' ? 'อนุมัติรับโอนแล้ว' : ($transfer['status'] === 'rejected' ? 'ไม่อนุมัติ' : 'รอพิจารณาอนุมัติ');
        ?>
            <section class="fl-box">
                <div class="fl-box-head">
                    <div>
                        <p class="text-xs fl-t-sub">เลขที่ใบโอนย้ายครุภัณฑ์</p>
                        <p class="text-2xl font-bold fl-t-strong pm-num"><?php echo h($transfer['doc_no']); ?></p>
                    </div>
                    <span class="fl-status <?php echo h($stTone); ?>"><i class="fa-solid fa-people-carry-box"></i> <?php echo h($stLabel); ?></span>
                </div>
                <div class="fl-box-body space-y-4">
                    <div class="grid grid-cols-1 md:grid-cols-11 gap-3 items-center p-4 rounded-xl border fl-bd fl-bg-sunken">
                        <div class="md:col-span-5">
                            <div class="text-xs fl-t-sub">หน่วยงานต้นทาง (เดิม)</div>
                            <div class="font-bold fl-t-strong"><?php echo h($transfer['from_department_name'] ?? 'หลายแผนก / ยังไม่ระบุ'); ?></div>
                        </div>
                        <div class="md:col-span-1 text-center">
                            <i class="fa-solid fa-arrow-right-long fl-t-brand text-lg"></i>
                        </div>
                        <div class="md:col-span-5">
                            <div class="text-xs fl-t-sub">หน่วยงานปลายทาง (ผู้รับมอบใหม่)</div>
                            <div class="font-bold fl-t-strong"><?php echo h($transfer['to_department_name'] ?? '-'); ?></div>
                            <div class="text-xs fl-t-sub mt-0.5">
                                ผู้รับผิดชอบใหม่: <strong class="fl-t"><?php echo h($transfer['to_responsible_person']); ?></strong>
                                <?php if (!empty($transfer['to_location'])): ?> · ที่ตั้งใหม่: <?php echo h($transfer['to_location']); ?><?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <dl class="fl-details">
                        <div>
                            <dt>วันที่โอนย้าย</dt>
                            <dd class="pm-num"><?php echo h(thaiDate($transfer['transfer_date'], false)); ?></dd>
                        </div>
                        <div>
                            <dt>ผู้สร้างใบโอนย้าย</dt>
                            <dd><?php echo h($transfer['creator_name'] ?? '-'); ?></dd>
                        </div>
                        <?php if (!empty($transfer['decider_name'])): ?>
                        <div>
                            <dt>ผู้อนุมัติ</dt>
                            <dd><?php echo h($transfer['decider_name']); ?> (<?php echo h(thaiDate($transfer['decided_at'], true)); ?>)</dd>
                        </div>
                        <?php endif; ?>
                        <div class="sm:col-span-2">
                            <dt>เหตุผลการโอนย้าย</dt>
                            <dd><?php echo h($transfer['reason']); ?></dd>
                        </div>
                    </dl>

                    <?php if (!empty($transferAtts)): ?>
                    <div class="pt-3 border-t fl-bd">
                        <p class="text-xs font-semibold fl-t-sub mb-2"><i class="fa-solid fa-paperclip"></i> เอกสารแนบ</p>
                        <div class="flex flex-wrap gap-2">
                            <?php foreach ($transferAtts as $att): ?>
                            <a href="<?php echo h(publicUrl('pm/attachment?id=' . (int)$att['id'])); ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-file-arrow-down"></i> <?php echo h($att['original_name']); ?>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if ($canDecide): ?>
                    <form method="POST" action="<?php echo h(publicUrl('pm/asset/transfer?id=' . (int)$transfer['id'])); ?>" class="pt-4 border-t fl-bd space-y-3 no-print">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="decide">
                        <input type="hidden" name="transfer_id" value="<?php echo (int)$transfer['id']; ?>">
                        <div class="fl-field">
                            <label class="cc-label" for="atrComment">ความเห็นประกอบการอนุมัติ</label>
                            <input type="text" id="atrComment" name="comment" maxlength="500" class="cc-input" placeholder="ระบุความเห็น (ถ้ามี)">
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <button type="submit" name="decision" value="approve" class="cc-btn cc-btn-primary">
                                <i class="fa-solid fa-circle-check"></i> อนุมัติโอนย้ายและอัปเดตทะเบียนทันที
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
                    <h3><i class="fa-solid fa-boxes-stacked fl-t-brand"></i> รายการครุภัณฑ์ที่โอนย้าย (<?php echo count($transfer['items']); ?>)</h3>
                </div>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[760px]">
                        <thead>
                            <tr>
                                <th>เลขครุภัณฑ์</th>
                                <th>ชื่อครุภัณฑ์ / S/N</th>
                                <th>แผนกเดิม</th>
                                <th>ที่ตั้งเดิม / ผู้ดูแลเดิม</th>
                                <th>หมายเหตุ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($transfer['items'] as $it): ?>
                            <tr>
                                <td class="font-semibold pm-num">
                                    <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . (int)$it['asset_id'])); ?>" class="fl-t-brand hover:underline">
                                        <?php echo h($it['asset_code'] ?? ('#' . (int)$it['asset_id'])); ?>
                                    </a>
                                </td>
                                <td>
                                    <div class="font-semibold fl-t-strong"><?php echo h($it['asset_name']); ?></div>
                                    <?php if (!empty($it['serial_number'])): ?>
                                    <div class="text-xs fl-t-sub font-mono">S/N: <?php echo h($it['serial_number']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo h($it['from_department_name'] ?? '-'); ?></td>
                                <td class="text-xs">
                                    <div><?php echo h($it['from_location'] ?? '-'); ?></div>
                                    <div class="fl-t-sub"><?php echo h($it['from_responsible_person'] ?? '-'); ?></div>
                                </td>
                                <td><?php echo h($it['note'] ?? '-'); ?></td>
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
            ['label' => 'โอนย้ายครุภัณฑ์ข้ามแผนก (อค.)'],
        ]); ?>

        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h2 class="text-xl font-bold fl-t-strong tracking-tight">โอนย้ายครุภัณฑ์ข้ามแผนกและเปลี่ยนผู้รับผิดชอบ (ใบโอนย้าย อค.)</h2>
                <p class="text-sm fl-t-sub mt-0.5">ควบคุมสายการรับผิดชอบครุภัณฑ์อย่างเป็นทางการ — ทะเบียนจะเปลี่ยนแผนก/ที่ตั้งเมื่อผู้มีอำนาจอนุมัติใบโอนย้ายแล้วเท่านั้น</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <?php if ($docPreview !== null): ?>
                <span class="fl-status fl-tone-brand"><i class="fa-solid fa-hashtag"></i> เลขที่ตัวอย่าง: <span class="pm-num"><?php echo h($docPreview); ?></span></span>
                <?php endif; ?>
                <a href="<?php echo h(publicUrl('asset_list')); ?>" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-arrow-left"></i> ทะเบียนครุภัณฑ์
                </a>
            </div>
        </div>

        <?php if ($success !== null): echo renderFlash('ok', $success); endif; ?>
        <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>
        <?php if ($loadError !== null): echo renderFlash('bad', $loadError); endif; ?>

        <?php if ($countBanner !== null): ?>
            <?php echo renderFlash('info', 'ดึงรายการครุภัณฑ์ที่ตรวจนับพบว่า "ย้ายที่ตั้ง" จากรอบตรวจนับ ' . ($countBanner['doc_no'] ?: ('#' . (int)$countBanner['id'])) . ' มาเตรียมสร้างใบโอนย้ายให้แล้ว กรุณาเลือกแผนกและผู้รับผิดชอบปลายทาง'); ?>
        <?php endif; ?>

        <?php if ($canManage): ?>
        <section class="fl-box">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-people-carry-box fl-t-brand"></i> สร้างใบขอโอนย้ายครุภัณฑ์ใหม่</h3>
                    <p class="text-xs fl-t-sub mt-0.5">ค้นหาและเพิ่มครุภัณฑ์ที่ต้องการโอนย้ายได้หลายรายการในใบเดียวกัน</p>
                </div>
            </div>
            <form method="POST" enctype="multipart/form-data" id="atrCreateForm" action="<?php echo h(publicUrl('pm/asset/transfer')); ?>" class="fl-box-body space-y-5">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="create">
                <?php if ($fromCountId > 0): ?>
                <input type="hidden" name="source_count_id" value="<?php echo (int)$fromCountId; ?>">
                <?php endif; ?>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div class="fl-field">
                        <label class="cc-label" for="atrDate">วันที่โอนย้าย <span style="color:var(--danger-bg);">*</span></label>
                        <input type="date" id="atrDate" name="transfer_date" required value="<?php echo h(date('Y-m-d')); ?>" class="cc-input pm-num">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="atrToDept">หน่วยงานปลายทาง (ผู้รับโอน) <span style="color:var(--danger-bg);">*</span></label>
                        <select id="atrToDept" name="to_department_id" required class="cc-select">
                            <option value="">— เลือกแผนกปลายทาง —</option>
                            <?php foreach ($departments as $d): ?>
                            <option value="<?php echo (int)$d['id']; ?>"><?php echo h($d['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="atrCustodian">ผู้ดูแลครุภัณฑ์ในระบบ (ถ้ามี)</label>
                        <select id="atrCustodian" name="to_custodian_user_id" class="cc-select">
                            <option value="">— เลือกบุคลากรเพื่อเติมชื่ออัตโนมัติ —</option>
                            <?php foreach ($activeUsers as $au): ?>
                            <option value="<?php echo (int)$au['id']; ?>" data-name="<?php echo h($au['fullname']); ?>" data-dept="<?php echo (int)($au['department_id'] ?? 0); ?>">
                                <?php echo h($au['fullname']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="atrResp">ชื่อผู้รับผิดชอบปลายทาง <span style="color:var(--danger-bg);">*</span></label>
                        <input type="text" id="atrResp" name="to_responsible_person" required maxlength="255" class="cc-input" placeholder="ชื่อ-นามสกุล ผู้รับมอบ">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="atrLoc">สถานที่ติดตั้งใหม่</label>
                        <input type="text" id="atrLoc" name="to_location" maxlength="255" class="cc-input" placeholder="เช่น อาคารผู้ป่วยใน ชั้น 2 ห้องพยาบาล">
                    </div>
                    <div class="fl-field sm:col-span-2">
                        <label class="cc-label" for="atrReason">เหตุผลการโอนย้าย <span style="color:var(--danger-bg);">*</span></label>
                        <input type="text" id="atrReason" name="reason" required maxlength="500"
                               value="<?php echo $countBanner !== null ? h('ปรับปรุงหน่วยงานและที่ตั้งตามผลตรวจนับครุภัณฑ์ประจำปี ' . ($countBanner['doc_no'] ?: ('#' . (int)$countBanner['id']))) : ''; ?>"
                               placeholder="เช่น ปรับเกลี่ยเครื่องมือแพทย์ตามภาระงานหอผู้ป่วย" class="cc-input">
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="atrFile">แนบเอกสารรับมอบ (PDF/รูปภาพ)</label>
                        <input type="file" id="atrFile" name="attachment" accept=".pdf,.jpg,.jpeg,.png,.webp" class="cc-input">
                    </div>
                </div>

                <!-- ค้นหาและเพิ่มครุภัณฑ์แบบ Body-Portaled Combobox -->
                <div class="p-4 rounded-xl border fl-bd fl-bg-sunken space-y-3">
                    <div class="fl-field">
                        <label class="cc-label" for="atrSearchInput"><i class="fa-solid fa-magnifying-glass fl-t-brand"></i> ค้นหาครุภัณฑ์เพื่อเพิ่มเข้าใบโอนย้าย</label>
                        <input type="text" id="atrSearchInput" autocomplete="off" class="cc-input"
                               placeholder="พิมพ์เลขครุภัณฑ์ ชื่อเครื่อง S/N หรือแผนกปัจจุบัน แล้วคลิกเลือก...">
                    </div>

                    <div class="fl-table-wrap rounded-xl border fl-bd" style="background: var(--surface);">
                        <table class="fl-table min-w-[740px]">
                            <thead>
                                <tr>
                                    <th>เลขครุภัณฑ์</th>
                                    <th>ชื่อครุภัณฑ์</th>
                                    <th>แผนก / ที่ตั้งปัจจุบัน</th>
                                    <th>หมายเหตุรายชิ้น</th>
                                    <th class="text-right" style="width:4rem;">ลบ</th>
                                </tr>
                            </thead>
                            <tbody id="atrSelectedBody"></tbody>
                        </table>
                    </div>
                </div>

                <div>
                    <button type="submit" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk"></i> บันทึกใบขอโอนย้ายครุภัณฑ์ (ออกเลข อค.)
                    </button>
                </div>
            </form>
        </section>
        <?php endif; ?>

        <!-- ตารางประวัติใบโอนย้าย -->
        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <h3><i class="fa-solid fa-clock-rotate-left fl-t-brand"></i> รายการใบโอนย้ายครุภัณฑ์ทั้งหมด (<?php echo count($transferList); ?>)</h3>
                <form method="GET" action="<?php echo h(publicUrl('pm/asset/transfer')); ?>" class="flex flex-wrap items-center gap-2">
                    <select name="dept" class="cc-select" style="width:auto;">
                        <option value="0">ทุกแผนก</option>
                        <?php foreach ($departments as $d): ?>
                        <option value="<?php echo (int)$d['id']; ?>" <?php echo $fltDept === (int)$d['id'] ? 'selected' : ''; ?>><?php echo h($d['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="status" class="cc-select" style="width:auto;">
                        <option value="" <?php echo $fltStatus === '' ? 'selected' : ''; ?>>ทุกสถานะ</option>
                        <option value="pending" <?php echo $fltStatus === 'pending' ? 'selected' : ''; ?>>รออนุมัติ</option>
                        <option value="approved" <?php echo $fltStatus === 'approved' ? 'selected' : ''; ?>>อนุมัติแล้ว</option>
                        <option value="rejected" <?php echo $fltStatus === 'rejected' ? 'selected' : ''; ?>>ไม่อนุมัติ</option>
                    </select>
                    <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm"><i class="fa-solid fa-filter"></i> กรอง</button>
                </form>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[820px]">
                    <thead>
                        <tr>
                            <th>เลขที่ (อค.)</th>
                            <th>วันที่</th>
                            <th>แผนกต้นทาง <i class="fa-solid fa-arrow-right text-[10px]"></i> แผนกปลายทาง</th>
                            <th>ผู้รับผิดชอบใหม่</th>
                            <th class="fl-num">จำนวน</th>
                            <th>สถานะ</th>
                            <th class="text-right">จัดการ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($transferList)): ?>
                        <tr><td colspan="7"><div class="fl-empty"><i class="fa-solid fa-people-carry-box"></i><b>ยังไม่มีใบโอนย้ายครุภัณฑ์</b></div></td></tr>
                        <?php else: foreach ($transferList as $tr):
                            $stCls = $tr['status'] === 'approved' ? 'fl-tone-ok' : ($tr['status'] === 'rejected' ? 'fl-tone-bad' : 'fl-tone-info');
                            $stTxt = $tr['status'] === 'approved' ? 'อนุมัติแล้ว' : ($tr['status'] === 'rejected' ? 'ไม่อนุมัติ' : 'รออนุมัติ');
                        ?>
                        <tr>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($tr['doc_no']); ?></td>
                            <td class="pm-num"><?php echo h(thaiDate($tr['transfer_date'], false)); ?></td>
                            <td>
                                <span class="fl-t-sub"><?php echo h($tr['from_department_name'] ?? '-'); ?></span>
                                <i class="fa-solid fa-arrow-right-long fl-t-brand mx-1.5 text-xs"></i>
                                <strong class="fl-t-strong"><?php echo h($tr['to_department_name'] ?? '-'); ?></strong>
                            </td>
                            <td><?php echo h($tr['to_responsible_person']); ?></td>
                            <td class="pm-num-r font-semibold"><?php echo (int)$tr['item_count']; ?> ชิ้น</td>
                            <td><span class="fl-status <?php echo h($stCls); ?>"><?php echo h($stTxt); ?></span></td>
                            <td class="text-right">
                                <a href="<?php echo h(publicUrl('pm/asset/transfer?id=' . (int)$tr['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                    <i class="fa-solid fa-eye"></i> เปิดดู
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
            var ASSETS = <?php echo json_encode($assetsJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
            var PREFILLED = <?php echo json_encode($prefilledRows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;

            var searchInp = document.getElementById('atrSearchInput');
            var tbody = document.getElementById('atrSelectedBody');
            var custSel = document.getElementById('atrCustodian');
            var respInp = document.getElementById('atrResp');
            var toDeptSel = document.getElementById('atrToDept');

            if (custSel && respInp) {
                custSel.addEventListener('change', function () {
                    var opt = custSel.options[custSel.selectedIndex];
                    var nm = opt ? opt.getAttribute('data-name') : '';
                    var dp = opt ? parseInt(opt.getAttribute('data-dept') || '0', 10) : 0;
                    if (nm) { respInp.value = nm; }
                    if (dp > 0 && toDeptSel && !toDeptSel.value) { toDeptSel.value = String(dp); }
                });
            }

            if (!searchInp || !tbody) { return; }

            var selectedMap = {};

            function esc(s) { var d = document.createElement('div'); d.textContent = String(s); return d.innerHTML; }

            function renderTable() {
                var keys = Object.keys(selectedMap);
                if (keys.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="5" class="text-center py-6 text-xs fl-t-sub">ยังไม่ได้เลือกครุภัณฑ์ — พิมพ์ค้นหาจากช่องด้านบนเพื่อเพิ่มรายการ</td></tr>';
                    return;
                }
                var html = '';
                keys.forEach(function (k) {
                    var a = selectedMap[k];
                    html += '<tr>'
                        + '<td class="font-semibold fl-t-strong pm-num">' + esc(a.code) + '<input type="hidden" name="asset_ids[]" value="' + a.id + '"></td>'
                        + '<td><div class="font-semibold">' + esc(a.name) + '</div>' + (a.sn ? '<div class="text-xs fl-t-sub font-mono">S/N: ' + esc(a.sn) + '</div>' : '') + '</td>'
                        + '<td class="text-xs"><div class="font-semibold fl-t-brand">' + esc(a.dept) + '</div><div class="fl-t-sub">' + esc(a.loc) + ' (' + esc(a.resp) + ')</div></td>'
                        + '<td><input type="text" name="item_notes[' + a.id + ']" value="' + esc(a.note || '') + '" maxlength="255" class="cc-input" style="height:32px;font-size:12px;" placeholder="หมายเหตุ (ถ้ามี)"></td>'
                        + '<td class="text-right"><button type="button" class="cc-btn cc-btn-danger cc-btn-sm atr-del-btn" data-id="' + a.id + '"><i class="fa-solid fa-trash"></i></button></td>'
                        + '</tr>';
                });
                tbody.innerHTML = html;
            }

            tbody.addEventListener('click', function (e) {
                var btn = e.target.closest('.atr-del-btn');
                if (!btn) { return; }
                delete selectedMap[btn.getAttribute('data-id')];
                renderTable();
            });

            PREFILLED.forEach(function (p) { selectedMap[p.id] = p; });
            renderTable();

            // Body-portaled fixed combobox
            var pop = document.createElement('div');
            pop.className = 'atr-combo-pop pm-th';
            pop.hidden = true;
            document.body.appendChild(pop);
            var slice = [];
            var activeIdx = -1;

            function posPop() {
                if (pop.hidden) { return; }
                var rect = searchInp.getBoundingClientRect();
                var vw = window.innerWidth || document.documentElement.clientWidth;
                var vh = window.innerHeight || document.documentElement.clientHeight;
                if (rect.bottom < 0 || rect.top > vh || (rect.width === 0 && rect.height === 0)) {
                    pop.hidden = true;
                    return;
                }
                var w = Math.min(Math.max(rect.width, 340), vw - 16);
                var left = Math.max(8, Math.min(rect.left, vw - w - 8));
                var sb = vh - rect.bottom - 12;
                var sa = rect.top - 12;
                pop.style.left = left + 'px';
                pop.style.width = w + 'px';
                if (sb < 200 && sa > sb) {
                    pop.style.top = 'auto';
                    pop.style.bottom = (vh - rect.top + 4) + 'px';
                    pop.style.maxHeight = Math.min(288, Math.max(120, sa)) + 'px';
                } else {
                    pop.style.bottom = 'auto';
                    pop.style.top = (rect.bottom + 4) + 'px';
                    pop.style.maxHeight = Math.min(288, Math.max(150, sb)) + 'px';
                }
            }

            function paintPop() {
                if (slice.length === 0) {
                    pop.innerHTML = '<div class="p-3 text-center text-xs fl-t-sub">ไม่พบครุภัณฑ์ที่พร้อมโอนย้าย</div>';
                    return;
                }
                var html = '';
                slice.forEach(function (a, i) {
                    var loanWarn = a.loan !== 'none' ? ' <span class="fl-status fl-tone-warn text-[10px]">ถูกยืมอยู่</span>' : '';
                    html += '<div class="atr-combo-opt' + (i === activeIdx ? ' is-active' : '') + '" data-id="' + a.id + '">'
                        + '<div class="min-w-0"><div class="font-semibold fl-t-strong pm-num">' + esc(a.code) + loanWarn + ' — <span class="font-normal pm-th">' + esc(a.name) + '</span></div>'
                        + '<div class="text-xs fl-t-sub">' + esc(a.dept) + ' · ' + esc(a.loc) + (a.sn ? ' · S/N ' + esc(a.sn) : '') + '</div></div>'
                        + '<span class="text-xs fl-t-brand font-semibold shrink-0">+ เพิ่ม</span></div>';
                });
                pop.innerHTML = html;
            }

            function pickAsset(a) {
                if (a.loan !== 'none') {
                    window.pmAlert('ครุภัณฑ์ชิ้นนี้อยู่ระหว่างถูกยืมใช้งาน กรุณารับคืนในเมนูยืม-คืนก่อนโอนย้ายถาวร', 'warning');
                    return;
                }
                selectedMap[a.id] = Object.assign({}, a, { note: '' });
                searchInp.value = '';
                pop.hidden = true;
                renderTable();
            }

            function openPop() {
                var q = searchInp.value.trim().toLowerCase();
                slice = ASSETS.filter(function (a) {
                    if (selectedMap[a.id]) { return false; }
                    if (q === '') { return true; }
                    return (a.code + ' ' + a.name + ' ' + a.sn + ' ' + a.dept + ' ' + a.loc).toLowerCase().indexOf(q) !== -1;
                }).slice(0, 50);
                activeIdx = -1;
                paintPop();
                pop.hidden = false;
                posPop();
            }

            searchInp.addEventListener('focus', openPop);
            searchInp.addEventListener('input', openPop);
            searchInp.addEventListener('keydown', function (e) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    if (pop.hidden) { openPop(); }
                    activeIdx = Math.min(activeIdx + 1, slice.length - 1);
                    paintPop();
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    activeIdx = Math.max(activeIdx - 1, 0);
                    paintPop();
                } else if (e.key === 'Enter' && !pop.hidden && activeIdx >= 0 && slice[activeIdx]) {
                    e.preventDefault();
                    pickAsset(slice[activeIdx]);
                } else if (e.key === 'Escape') {
                    pop.hidden = true;
                }
            });

            pop.addEventListener('mousedown', function (e) {
                var opt = e.target.closest('.atr-combo-opt');
                if (!opt) { return; }
                e.preventDefault();
                var id = parseInt(opt.getAttribute('data-id'), 10);
                var found = ASSETS.find(function (a) { return a.id === id; });
                if (found) { pickAsset(found); }
            });

            document.addEventListener('mousedown', function (e) {
                if (!pop.hidden && e.target !== searchInp && !pop.contains(e.target)) { pop.hidden = true; }
            });
            document.addEventListener('focusin', function (e) {
                if (!pop.hidden && e.target !== searchInp && !pop.contains(e.target)) { pop.hidden = true; }
            });
            window.addEventListener('scroll', function (e) {
                if (!pop.hidden && e.target !== pop && !pop.contains(e.target)) { posPop(); }
            }, true);
            window.addEventListener('resize', posPop);

            document.getElementById('atrCreateForm').addEventListener('submit', function (e) {
                if (Object.keys(selectedMap).length === 0) {
                    e.preventDefault();
                    window.pmAlert('กรุณาเลือกครุภัณฑ์ที่ต้องการโอนย้ายอย่างน้อย 1 รายการ', 'warning');
                }
            });
        })();
        </script>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
