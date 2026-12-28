<?php
// public/pm/asset/disposal.php — ยื่นขอจำหน่ายครุภัณฑ์ + วิเคราะห์ BER/TCO + แนบหลักฐานคณะกรรมการ (C03 + Wave 2 Upgrade)
//
// โครงสร้างสำคัญที่ต้องรักษาไว้เสมอ:
// 1. จุดเดียวที่ปรับสถานะครุภัณฑ์เป็น 'จำหน่าย' คือ decideAssetDisposal(..., 'approve', ...) ในโมดูลเท่านั้น
// 2. โหลดข้อมูลและตั้ง http_response_code(404) ทั้งหมดก่อน include header.php เสมอ
// 3. ดัก catch (PDOException) ก่อน catch (InvalidArgumentException | RuntimeException) ทุกจุด
// 4. ผู้สร้างคำขอห้ามอนุมัติคำขอของตนเอง (ตรวจผ่าน canApprove() ใน decideAssetDisposal())
$pageTitle = 'จำหน่ายครุภัณฑ์';
require __DIR__ . '/../../../src/init.php';

if (!can('asset.asset.manage') && !can('asset.disposal.approve') && !can('asset.asset.view')) {
    $_SESSION['error'] = 'คุณไม่มีสิทธิ์ดำเนินการนี้';
    header('Location: ' . homeUrl());
    exit;
}

$canCreate = can('asset.asset.manage');

require_once __DIR__ . '/../../../src/modules/assets/disposals.php';
require_once __DIR__ . '/../../../src/modules/shared/doc_number.php';
require_once __DIR__ . '/../../../src/modules/shared/attachments.php';
require_once __DIR__ . '/../../../src/modules/procurement/committees.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$disposalTypeLabels = [
    'sale'     => 'ขายทอดตลาด',
    'donation' => 'โอน / บริจาคเพื่อสาธารณประโยชน์',
    'exchange' => 'แลกเปลี่ยน',
    'destroy'  => 'ทำลาย / แปรสภาพ (ระเบียบพัสดุ ข้อ 215)',
    'transfer' => 'โอนให้หน่วยงานของรัฐอื่น',
];

function dispStatusMeta(string $status): array
{
    static $map = [
        'pending'  => ['label' => 'รอพิจารณาอนุมัติ', 'class' => 'fl-tone-info', 'icon' => 'fa-hourglass-half'],
        'approved' => ['label' => 'อนุมัติจำหน่ายแล้ว', 'class' => 'fl-tone-ok',   'icon' => 'fa-circle-check'],
        'rejected' => ['label' => 'ไม่อนุมัติ',       'class' => 'fl-tone-bad',  'icon' => 'fa-circle-xmark'],
    ];
    return $map[$status] ?? ['label' => $status, 'class' => 'fl-tone-info', 'icon' => 'fa-circle-question'];
}

$userId      = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id          = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$preselectId = isset($_GET['preselect']) ? (int)$_GET['preselect'] : 0;
$filterMode  = isset($_GET['filter']) ? trim((string)$_GET['filter']) : '';

$error   = null;
$success = $_SESSION['pm_asset_disposal_success'] ?? null;
unset($_SESSION['pm_asset_disposal_success']);

// ---------------------------------------------------------------------------
// ประมวลผล POST (ยื่นคำขอใหม่พร้อมแนบไฟล์ / แนบหลักฐานเพิ่ม / ตัดสินใจอนุมัติ)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if ($action === 'decide' || $action === 'upload_evidence') {
            $id = (int)($_POST['id'] ?? 0);
        }
    } elseif ($action === 'create') {
        requirePermission('asset.asset.manage');
        try {
            $rawAssetIds = is_array($_POST['asset_ids'] ?? null) ? $_POST['asset_ids'] : [];
            $assetIds = array_values(array_unique(array_filter(array_map('intval', $rawAssetIds), fn($v) => $v > 0)));

            $reasonRaw = trim((string)($_POST['reason'] ?? ''));
            $committeeId = isset($_POST['committee_id']) ? (int)$_POST['committee_id'] : 0;
            if ($committeeId > 0 && $reasonRaw !== '') {
                $commRow = committeeGet($committeeId);
                if ($commRow !== null) {
                    $prefix = '[อ้างอิงคำสั่งคณะกรรมการ ' . $commRow['doc_no'] . '] ';
                    if (mb_strpos($reasonRaw, $commRow['doc_no']) === false) {
                        $reasonRaw = mb_substr($prefix . $reasonRaw, 0, 500);
                    }
                }
            }

            $header = [
                'disposal_date' => $_POST['disposal_date'] ?? '',
                'disposal_type' => $_POST['disposal_type'] ?? '',
                'reason'        => $reasonRaw,
            ];

            $hasUpload = isset($_FILES['disposal_file'])
                && is_array($_FILES['disposal_file'])
                && (int)($_FILES['disposal_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

            $pdo->beginTransaction();
            try {
                $newId = createAssetDisposal($header, $assetIds, $userId);
                if ($hasUpload) {
                    attachFile('asset_disposal', $newId, $_FILES['disposal_file'], $userId);
                }
                $pdo->commit();
            } catch (Throwable $txErr) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $txErr;
            }

            $_SESSION['pm_asset_disposal_success'] = 'บันทึกคำขอจำหน่ายครุภัณฑ์เรียบร้อยแล้ว (รออนุมัติ)';
            header('Location: ' . publicUrl('pm/asset/disposal?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            error_log('disposal.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('disposal.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'upload_evidence') {
        $id = (int)($_POST['id'] ?? 0);
        requirePermission('asset.asset.manage');
        try {
            $curr = assetDisposalGet($id);
            if ($curr === null) {
                throw new InvalidArgumentException('ไม่พบใบคำขอจำหน่ายที่ระบุ');
            }
            if ($curr['status'] !== 'pending') {
                throw new RuntimeException('แนบหลักฐานเพิ่มเติมได้เฉพาะคำขอที่ยังรอพิจารณาเท่านั้น');
            }
            if (!isset($_FILES['evidence_file']) || (int)($_FILES['evidence_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new InvalidArgumentException('กรุณาเลือกไฟล์หลักฐานที่ต้องการแนบ');
            }
            attachFile('asset_disposal', $id, $_FILES['evidence_file'], $userId);
            $_SESSION['pm_asset_disposal_success'] = 'แนบไฟล์หลักฐานประกอบคำขอจำหน่ายเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/asset/disposal?id=' . $id));
            exit;
        } catch (PDOException $e) {
            error_log('disposal.php (upload_evidence): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('disposal.php (upload_evidence): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'decide') {
        $id = (int)($_POST['id'] ?? 0);
        requirePermission('asset.disposal.approve');

        $decision   = (string)($_POST['decision'] ?? '');
        $commentRaw = trim((string)($_POST['comment'] ?? ''));
        $comment    = ($commentRaw !== '') ? $commentRaw : null;

        try {
            decideAssetDisposal($id, $decision, $comment, $userId);

            $_SESSION['pm_asset_disposal_success'] = ($decision === 'approve')
                ? 'อนุมัติคำขอจำหน่ายครุภัณฑ์เรียบร้อยแล้ว — ปรับสถานะครุภัณฑ์ทุกชิ้นในคำขอเป็น "จำหน่าย" แล้ว'
                : 'บันทึกผลการไม่อนุมัติคำขอจำหน่ายครุภัณฑ์เรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/asset/disposal?id=' . $id));
            exit;
        } catch (PDOException $e) {
            error_log('disposal.php (decide): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('disposal.php (decide): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } else {
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

// =============================================================================
// โหลดข้อมูล + ตั้ง http_response_code() ก่อน include header.php เสมอ
// =============================================================================
$disposal         = null;
$loadError        = null;
$assetsAll        = [];
$lemonMap         = [];
$committees       = [];
$disposalList     = [];
$listLoadError    = null;
$creatorName      = null;
$canDecide        = false;
$attachments      = [];
$itemAssetMetaMap = [];

if ($id <= 0) {
    try {
        $disposalList = assetDisposalList();
    } catch (PDOException $e) {
        error_log('disposal.php (load list): ' . $e->getMessage());
        $listLoadError = 'ไม่สามารถโหลดรายการคำขอจำหน่ายพัสดุได้ในขณะนี้';
    }
}

if ($id <= 0 && $canCreate) {
    $showAll = $preselectId <= 0 || isset($_GET['all']);

    try {
        $committees = committeeList(['status' => 'active']);
    } catch (PDOException $e) {
        error_log('disposal.php (load committees): ' . $e->getMessage());
    }

    try {
        foreach (lemonAssetCandidates(50.0, 5) as $lr) {
            $lemonMap[(int)$lr['id']] = $lr;
        }
    } catch (Throwable $e) {
        error_log('disposal.php (lemonAssetCandidates): ' . $e->getMessage());
    }

    try {
        // โหลดครุภัณฑ์พร้อมราคาทุน มูลค่าตามบัญชีล่าสุด อายุใช้งาน และต้นทุนซ่อมสะสมใน query เดียว (Zero N+1)
        $baseSql = "
            SELECT a.id, a.asset_code, a.name, a.status, a.location, a.price,
                   a.received_date, a.life_years, a.salvage_value, a.serial_number,
                   d.name AS department_name,
                   ac.name_th AS category_name,
                   COALESCE(
                       (SELECT ad.closing_book_value
                        FROM `asset_depreciation` ad
                        WHERE ad.asset_id = a.id
                        ORDER BY ad.fiscal_year_id DESC
                        LIMIT 1),
                       a.price,
                       0.00
                   ) AS current_book_value,
                   COALESCE(rep.repair_count, 0) AS repair_count,
                   COALESCE(rep.unrepairable_count, 0) AS unrepairable_count,
                   COALESCE(rep.ext_cost, 0.00) + COALESCE(wp.parts_cost, 0.00) AS true_tco_cost
            FROM `assets` a
            LEFT JOIN `departments` d ON d.id = a.department_id
            LEFT JOIN `asset_categories` ac ON ac.id = a.category_id
            LEFT JOIN (
                SELECT r.asset_id,
                       COUNT(*) AS repair_count,
                       SUM(CASE WHEN r.status = 'ซ่อมไม่ได้' THEN 1 ELSE 0 END) AS unrepairable_count,
                       SUM(
                           CASE
                               WHEN (COALESCE(r.external_labor_cost, 0) + COALESCE(r.external_parts_cost, 0)) > 0
                                   THEN (COALESCE(r.external_labor_cost, 0) + COALESCE(r.external_parts_cost, 0))
                               WHEN r.status = 'ซ่อมเสร็จ'
                                   THEN COALESCE(r.estimated_cost, 0)
                               ELSE 0
                           END
                       ) AS ext_cost
                FROM `repairs` r
                WHERE r.asset_id IS NOT NULL AND r.status != 'ยกเลิก'
                GROUP BY r.asset_id
            ) rep ON rep.asset_id = a.id
            LEFT JOIN (
                SELECT r2.asset_id,
                       SUM((rqi.qty - COALESCE(ret.returned_qty, 0)) * rqi.unit_cost) AS parts_cost
                FROM `repairs` r2
                INNER JOIN `requisitions` req ON req.repair_id = r2.id
                INNER JOIN `requisition_items` reqi ON reqi.requisition_id = req.id
                INNER JOIN `requisition_issues` rqi ON rqi.requisition_item_id = reqi.id
                LEFT JOIN (
                    SELECT requisition_issue_id, SUM(qty) AS returned_qty
                    FROM `stock_return_items`
                    GROUP BY requisition_issue_id
                ) ret ON ret.requisition_issue_id = rqi.id
                WHERE r2.asset_id IS NOT NULL AND r2.status != 'ยกเลิก'
                GROUP BY r2.asset_id
            ) wp ON wp.asset_id = a.id
            WHERE a.status NOT IN ('จำหน่าย', 'ส่งซ่อม')
              AND a.deleted_at IS NULL
        ";

        if ($showAll) {
            $stmt = $pdo->prepare($baseSql . " ORDER BY (a.status = 'ชำรุด') DESC, true_tco_cost DESC, a.asset_code ASC");
            $stmt->execute();
        } else {
            $stmt = $pdo->prepare($baseSql . " AND a.id = ? ORDER BY a.asset_code ASC");
            $stmt->execute([$preselectId]);
        }
        $assetsAll = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('disposal.php (load assets): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดทะเบียนครุภัณฑ์ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} elseif ($id <= 0) {
    $showAll = true;
} else {
    try {
        $disposal = assetDisposalGet($id);
    } catch (PDOException $e) {
        error_log('disposal.php (load disposal): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดใบจำหน่ายพัสดุนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $disposal === null) {
        http_response_code(404);
    }

    if ($disposal !== null) {
        if ($disposal['created_by'] !== null) {
            $creatorStmt = $pdo->prepare("SELECT fullname FROM `users` WHERE id = ?");
            $creatorStmt->execute([(int)$disposal['created_by']]);
            $creatorName = $creatorStmt->fetchColumn() ?: null;
        }
        $canDecide = ($disposal['status'] === 'pending')
            && canApprove('asset.disposal.approve', $disposal['created_by'], $userId);

        try {
            $attachments = listAttachments('asset_disposal', $id);
        } catch (Throwable $e) {
            error_log('disposal.php (listAttachments): ' . $e->getMessage());
        }

        // โหลดราคาทุน / วันรับเข้า / S/N / สถานะ ของรายการในใบจำหน่ายแบบ batch query เดียว
        $itemAssetIds = array_values(array_unique(array_filter(array_map(fn($it) => (int)($it['asset_id'] ?? 0), $disposal['items']))));
        if ($itemAssetIds) {
            try {
                $in = implode(',', array_fill(0, count($itemAssetIds), '?'));
                $mStmt = $pdo->prepare(
                    "SELECT a.id, a.price, a.received_date, a.life_years, a.serial_number, a.status, d.name AS department_name
                     FROM `assets` a
                     LEFT JOIN `departments` d ON d.id = a.department_id
                     WHERE a.id IN ({$in})"
                );
                $mStmt->execute($itemAssetIds);
                foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                    $itemAssetMetaMap[(int)$mr['id']] = $mr;
                }
            } catch (PDOException $e) {
                error_log('disposal.php (load item asset meta): ' . $e->getMessage());
            }
        }
    }
}

$docNoPreview = null;
if ($id <= 0) {
    try {
        $docNoPreview = peekDocNo('disp');
    } catch (Throwable $e) {
        error_log('disposal.php (peekDocNo): ' . $e->getMessage());
    }
}

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .disp-form-summary { cursor: pointer; list-style: none; }
    .disp-form-summary::-webkit-details-marker { display: none; }
    .disp-form-summary::marker { content: ""; }
    .disp-form-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .disp-form-summary .disp-form-chevron { transform: rotate(180deg); }
    .disp-filter-pill {
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
        padding: 0.34rem 0.78rem;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 600;
        border: 1px solid var(--line, #e2e8f0);
        background: var(--surface, #fff);
        color: var(--ink-muted, #475569);
        cursor: pointer;
        transition: all .15s ease;
    }
    .disp-filter-pill.is-active {
        background: var(--brand-soft, #f0fdfa);
        border-color: var(--brand, #0d9488);
        color: var(--brand-ink, #0f766e);
    }
</style>

<?php if ($id <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: รายการคำขอจำหน่าย + ตารางวิเคราะห์ความคุ้มค่าซ่อม (BER/TCO) & ยื่นขอจำหน่ายใหม่
     ===================================================================== -->
<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ทะเบียนครุภัณฑ์', 'href' => publicUrl('asset_list')],
        ['label' => 'จำหน่ายครุภัณฑ์'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight"><?php echo $canCreate ? 'จำหน่ายครุภัณฑ์ & วิเคราะห์ความคุ้มค่าซ่อม (BER)' : 'คำขอจำหน่ายครุภัณฑ์'; ?></h2>
            <p class="text-sm fl-t-sub mt-0.5">
                <?php echo $canCreate
                    ? 'ตรวจสอบมูลค่าทางบัญชี อายุใช้งาน และค่าซ่อมสะสมจริง (BER >= 50%) พร้อมอ้างอิงคำสั่งคณะกรรมการและแนบภาพถ่ายหลักฐานตามระเบียบพัสดุ ข้อ 215'
                    : 'รายการคำขอจำหน่ายครุภัณฑ์สำหรับตรวจสอบหลักฐานและพิจารณาอนุมัติ'; ?>
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($canCreate && $docNoPreview !== null): ?>
            <span class="fl-status fl-tone-info">
                <i class="fa-solid fa-hashtag"></i>
                เลขที่ตัวอย่าง: <strong class="pm-num"><?php echo h($docNoPreview); ?></strong>
            </span>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('asset_list')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> ทะเบียนครุภัณฑ์
            </a>
        </div>
    </div>

    <?php if ($success !== null): ?>
        <?php echo renderFlash('ok', $success); ?>
    <?php endif; ?>

    <!-- ============= กล่องคำขอจำหน่ายพัสดุที่ยื่นไว้แล้ว ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-file-lines fl-t-brand"></i> คำขอจำหน่ายครุภัณฑ์ที่ยื่นไว้แล้ว (<?php echo count($disposalList); ?>)</h3>
            <?php if (!empty($disposalList)): ?>
            <input type="text" id="dispListFilter" class="cc-input" placeholder="ค้นหาเลขที่เอกสาร/เหตุผล/ผู้ยื่น..." style="width:16rem;max-width:100%;">
            <?php endif; ?>
        </div>
        <?php if ($listLoadError !== null): ?>
        <div class="fl-box-body">
            <?php echo renderFlash('bad', $listLoadError); ?>
        </div>
        <?php elseif (empty($disposalList)): ?>
        <div class="fl-empty">
            <i class="fa-solid fa-inbox"></i>
            <b>ยังไม่มีคำขอจำหน่ายครุภัณฑ์ในระบบ</b>
        </div>
        <?php else: ?>
        <div class="fl-table-wrap" style="max-height: 22rem; overflow-y: auto;">
            <table class="fl-table min-w-[780px]">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร</th>
                        <th>วันที่จำหน่าย</th>
                        <th>วิธีจำหน่าย</th>
                        <th class="fl-num">จำนวนชิ้น</th>
                        <th>เหตุผล / อ้างอิงคณะกรรมการ</th>
                        <th>ผู้ยื่น</th>
                        <th>สถานะ</th>
                        <th class="text-right">การจัดการ</th>
                    </tr>
                </thead>
                <tbody id="dispListRows">
                    <?php foreach ($disposalList as $d):
                        $dsm = dispStatusMeta($d['status']);
                    ?>
                    <tr data-search="<?php echo h(mb_strtolower($d['doc_no'] . ' ' . $d['reason'] . ' ' . ($d['creator_name'] ?? ''))); ?>">
                        <td class="font-semibold fl-t-strong pm-num"><?php echo h($d['doc_no']); ?></td>
                        <td class="pm-num"><?php echo h(thaiDate($d['disposal_date'], false)); ?></td>
                        <td><?php echo h($disposalTypeLabels[$d['disposal_type']] ?? $d['disposal_type']); ?></td>
                        <td class="pm-num-r"><?php echo (int)$d['item_count']; ?></td>
                        <td class="max-w-xs truncate" title="<?php echo h($d['reason']); ?>"><?php echo h($d['reason']); ?></td>
                        <td><?php echo h($d['creator_name'] ?? '-'); ?></td>
                        <td><span class="fl-status <?php echo $dsm['class']; ?>"><i class="fa-solid <?php echo $dsm['icon']; ?>"></i> <?php echo h($dsm['label']); ?></span></td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo h(publicUrl('pm/asset/disposal?id=' . (int)$d['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-eye"></i> ดูรายละเอียด
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($canCreate): ?>
    <?php if ($preselectId > 0 && !$showAll): ?>
    <div class="fl-flash fl-flash-warn flex-col sm:flex-row sm:items-center justify-between">
        <span class="flex items-start gap-2">
            <i class="fa-solid fa-check-double mt-0.5"></i>
            แสดงเฉพาะครุภัณฑ์ที่ส่งต่อมาเพื่อขอจำหน่าย — ติ๊กเลือกไว้ให้แล้ว ตรวจสอบมูลค่าทางบัญชี กรอกเหตุผลและแนบหลักฐานเพื่อยื่นขออนุมัติ
        </span>
        <a href="<?php echo h(publicUrl('pm/asset/disposal?preselect=' . $preselectId . '&all=1')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm whitespace-nowrap">
            <i class="fa-solid fa-list"></i> เพิ่มครุภัณฑ์อื่นในคำขอเดียวกัน
        </a>
    </div>
    <?php elseif ($preselectId > 0 && $showAll): ?>
        <?php echo renderFlash('warn', 'ติ๊กครุภัณฑ์ที่เลือกมาก่อนหน้าไว้ให้แล้ว — สามารถเลือกครุภัณฑ์อื่นเพิ่มในคำขอเดียวกันได้'); ?>
    <?php endif; ?>

    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <?php if ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>
    <?php elseif (empty($assetsAll)): ?>
    <div class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-inbox"></i>
            <b>ไม่มีครุภัณฑ์ที่ยื่นขอจำหน่ายได้ในขณะนี้</b>
        </div>
    </div>
    <?php else:
        $nowTs = time();
        $enrichedAssets = [];
        $cntRecommended = 0;
        $cntDamaged = 0;
        $cntBerHigh = 0;
        $cntEndLife = 0;

        foreach ($assetsAll as $a) {
            $aid = (int)$a['id'];
            $price = (float)($a['price'] ?? 0);
            $bookVal = (float)($a['current_book_value'] ?? $price);
            $tcoCost = (float)($a['true_tco_cost'] ?? 0);
            $repCnt = (int)($a['repair_count'] ?? 0);
            $unrepCnt = (int)($a['unrepairable_count'] ?? 0);
            $berPct = ($price > 0) ? round(($tcoCost / $price) * 100, 1) : 0.0;

            $ageYears = null;
            if (!empty($a['received_date']) && strtotime($a['received_date']) !== false) {
                $ageYears = round(max(0, ($nowTs - strtotime($a['received_date'])) / (365.25 * 86400)), 1);
            }
            $lifeYears = (int)($a['life_years'] ?? 0);

            $isDamaged = ($a['status'] === 'ชำรุด' || $unrepCnt > 0);
            $isBerHigh = ($berPct >= 50.0 || isset($lemonMap[$aid]));
            $isEndLife = ($lifeYears > 0 && $ageYears !== null && $ageYears >= $lifeYears);
            $isRecommended = ($isDamaged || $isBerHigh || $isEndLife);

            $reasons = [];
            if ($a['status'] === 'ชำรุด') {
                $reasons[] = 'สถานะชำรุด';
            }
            if ($unrepCnt > 0) {
                $reasons[] = 'ช่างประเมินซ่อมไม่ได้';
            }
            if ($berPct >= 50.0) {
                $reasons[] = 'BER ' . number_format($berPct, 1) . '%';
            } elseif (isset($lemonMap[$aid])) {
                $reasons[] = 'ซ่อมซ้ำ ' . $repCnt . ' ครั้ง';
            }
            if ($isEndLife) {
                $reasons[] = 'ครบอายุ ' . $lifeYears . ' ปี';
            }

            if ($isRecommended) $cntRecommended++;
            if ($isDamaged) $cntDamaged++;
            if ($isBerHigh) $cntBerHigh++;
            if ($isEndLife) $cntEndLife++;

            $a['_price'] = $price;
            $a['_book_val'] = $bookVal;
            $a['_tco_cost'] = $tcoCost;
            $a['_ber_pct'] = $berPct;
            $a['_rep_cnt'] = $repCnt;
            $a['_age_years'] = $ageYears;
            $a['_life_years'] = $lifeYears;
            $a['_is_rec'] = $isRecommended;
            $a['_is_damaged'] = $isDamaged;
            $a['_is_ber'] = $isBerHigh;
            $a['_is_eol'] = $isEndLife;
            $a['_reasons'] = $reasons;
            $enrichedAssets[] = $a;
        }

        $postDate      = ($error !== null && $_SERVER['REQUEST_METHOD'] === 'POST') ? (string)($_POST['disposal_date'] ?? date('Y-m-d')) : date('Y-m-d');
        $postType      = ($error !== null && $_SERVER['REQUEST_METHOD'] === 'POST') ? (string)($_POST['disposal_type'] ?? '') : '';
        $postReason    = ($error !== null && $_SERVER['REQUEST_METHOD'] === 'POST') ? (string)($_POST['reason'] ?? '') : '';
        $postCommId    = ($error !== null && $_SERVER['REQUEST_METHOD'] === 'POST') ? (int)($_POST['committee_id'] ?? 0) : 0;
        $postIds       = ($error !== null && $_SERVER['REQUEST_METHOD'] === 'POST' && is_array($_POST['asset_ids'] ?? null))
            ? array_map('intval', $_POST['asset_ids'])
            : [];
        $openCreateForm = ($error !== null || $preselectId > 0 || $filterMode !== '' || $cntRecommended > 0);
    ?>
    <details id="dispCreateDetails" class="fl-box" <?php echo $openCreateForm ? 'open' : ''; ?>>
        <summary class="disp-form-summary fl-box-head">
            <h3>
                <i class="fa-solid fa-plus fl-t-brand"></i>
                ยื่นคำขอจำหน่ายครุภัณฑ์ใหม่
                <?php if ($cntRecommended > 0): ?>
                <span class="fl-status fl-tone-warn ml-2">
                    <i class="fa-solid fa-lightbulb"></i> แนะนำพิจารณาจำหน่าย <?php echo $cntRecommended; ?> รายการ
                </span>
                <?php endif; ?>
            </h3>
            <i class="fa-solid fa-chevron-down disp-form-chevron" aria-hidden="true"></i>
        </summary>

        <form method="POST" id="dispCreateForm" enctype="multipart/form-data" action="<?php echo h(publicUrl('pm/asset/disposal')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">

            <div class="fl-box">
                <div class="fl-box-head flex-wrap gap-3">
                    <h3>
                        ครุภัณฑ์ที่ยื่นขอจำหน่ายได้ (<?php echo count($enrichedAssets); ?>)
                        <span id="dispSelectedBadge" class="fl-status fl-tone-info ml-2">เลือกแล้ว 0 ชิ้น | มูลค่าบัญชีรวม 0.00 บ.</span>
                    </h3>
                    <div class="flex flex-wrap items-center gap-3">
                        <input type="text" id="dispQuickFilter" class="cc-input" placeholder="ค้นหารหัส/ชื่อ/แผนก/ที่ตั้ง..." style="width:15rem;max-width:100%;">
                        <label class="text-xs fl-t-sub flex items-center gap-1.5 whitespace-nowrap cursor-pointer">
                            <input type="checkbox" id="dispSelectAll"> เลือกทั้งหมดที่แสดงอยู่
                        </label>
                    </div>
                </div>

                <!-- ตัวกรองอัจฉริยะ 1 คลิก: แนะนำขอจำหน่าย (ชำรุด / อายุครบ / BER >= 50%) -->
                <div class="px-4 py-2.5 border-b border-slate-200/80 flex flex-wrap items-center gap-2 bg-slate-50/60">
                    <button type="button" class="disp-filter-pill <?php echo $filterMode === '' ? 'is-active' : ''; ?>" data-disp-filter="all">
                        <i class="fa-solid fa-layer-group"></i> ทั้งหมด (<span class="pm-num"><?php echo count($enrichedAssets); ?></span>)
                    </button>
                    <button type="button" class="disp-filter-pill <?php echo $filterMode === 'recommended' ? 'is-active' : ''; ?>" data-disp-filter="rec">
                        <i class="fa-solid fa-wand-magic-sparkles text-amber-600"></i>
                        แนะนำขอจำหน่าย: ชำรุด / อายุครบ / BER &gt;= 50% (<span class="pm-num"><?php echo $cntRecommended; ?></span>)
                    </button>
                    <button type="button" class="disp-filter-pill <?php echo $filterMode === 'damaged' ? 'is-active' : ''; ?>" data-disp-filter="damaged">
                        <i class="fa-solid fa-screwdriver-wrench text-rose-600"></i> ชำรุด / ซ่อมไม่ได้ (<span class="pm-num"><?php echo $cntDamaged; ?></span>)
                    </button>
                    <button type="button" class="disp-filter-pill <?php echo $filterMode === 'ber' ? 'is-active' : ''; ?>" data-disp-filter="ber">
                        <i class="fa-solid fa-chart-line text-rose-600"></i> ค่าซ่อมสะสม BER &gt;= 50% (<span class="pm-num"><?php echo $cntBerHigh; ?></span>)
                    </button>
                    <button type="button" class="disp-filter-pill <?php echo $filterMode === 'eol' ? 'is-active' : ''; ?>" data-disp-filter="eol">
                        <i class="fa-solid fa-hourglass-end text-slate-600"></i> ครบอายุการใช้งาน (<span class="pm-num"><?php echo $cntEndLife; ?></span>)
                    </button>
                </div>

                <div class="fl-table-wrap" style="max-height: 30rem; overflow-y: auto;">
                    <table class="fl-table min-w-[1020px]">
                        <thead>
                            <tr>
                                <th style="width:2.8rem;">&nbsp;</th>
                                <th>เลขครุภัณฑ์ / ชื่อ</th>
                                <th>แผนก / ที่ตั้ง</th>
                                <th class="fl-num">ราคาทุน (บ.)</th>
                                <th class="fl-num">มูลค่าทางบัญชี (บ.)</th>
                                <th class="fl-num">อายุใช้งาน</th>
                                <th class="fl-num">ซ่อมสะสม / BER</th>
                                <th>สถานะ &amp; ข้อสังเกต</th>
                            </tr>
                        </thead>
                        <tbody id="dispAssetRows">
                            <?php foreach ($enrichedAssets as $a):
                                $aid = (int)$a['id'];
                                $isChecked = ($aid === $preselectId) || in_array($aid, $postIds, true);
                                $deptLoc = trim(($a['department_name'] ?? '') . (!empty($a['location']) ? (' / ' . $a['location']) : ''), ' /');
                                $searchHay = mb_strtolower(
                                    $a['asset_code'] . ' ' . $a['name'] . ' ' .
                                    ($a['serial_number'] ?? '') . ' ' . $deptLoc . ' ' .
                                    implode(' ', $a['_reasons'])
                                );
                            ?>
                            <tr data-search="<?php echo h($searchHay); ?>"
                                data-book-value="<?php echo h(number_format($a['_book_val'], 2, '.', '')); ?>"
                                data-rec="<?php echo $a['_is_rec'] ? '1' : '0'; ?>"
                                data-damaged="<?php echo $a['_is_damaged'] ? '1' : '0'; ?>"
                                data-ber="<?php echo $a['_is_ber'] ? '1' : '0'; ?>"
                                data-eol="<?php echo $a['_is_eol'] ? '1' : '0'; ?>">
                                <td>
                                    <input type="checkbox" class="disp-asset-checkbox" name="asset_ids[]" value="<?php echo $aid; ?>" <?php echo $isChecked ? 'checked' : ''; ?>>
                                </td>
                                <td>
                                    <div class="font-semibold fl-t-strong pm-num"><?php echo h($a['asset_code']); ?></div>
                                    <div class="text-sm"><?php echo h($a['name']); ?></div>
                                </td>
                                <td class="text-xs fl-t-sub"><?php echo h($deptLoc !== '' ? $deptLoc : '-'); ?></td>
                                <td class="pm-num-r"><?php echo number_format($a['_price'], 2); ?></td>
                                <td class="pm-num-r font-semibold fl-t-strong"><?php echo number_format($a['_book_val'], 2); ?></td>
                                <td class="pm-num-r text-xs">
                                    <?php if ($a['_age_years'] !== null): ?>
                                        <?php echo number_format($a['_age_years'], 1); ?> ปี
                                        <?php if ($a['_life_years'] > 0): ?>
                                        <span class="fl-t-sub">/ <?php echo (int)$a['_life_years']; ?> ปี</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="fl-t-sub">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="pm-num-r text-xs">
                                    <?php if ($a['_rep_cnt'] > 0 || $a['_tco_cost'] > 0): ?>
                                        <div><?php echo (int)$a['_rep_cnt']; ?> ครั้ง (<?php echo number_format($a['_tco_cost'], 0); ?> บ.)</div>
                                        <?php if ($a['_price'] > 0): ?>
                                        <span class="fl-status <?php echo $a['_ber_pct'] >= 50.0 ? 'fl-tone-bad' : 'fl-tone-neutral'; ?> mt-0.5">
                                            BER <?php echo number_format($a['_ber_pct'], 1); ?>%
                                        </span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="fl-t-sub">0 ครั้ง</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="flex flex-wrap gap-1">
                                        <span class="fl-status <?php echo $a['status'] === 'ชำรุด' ? 'fl-tone-bad' : 'fl-tone-ok'; ?>">
                                            <?php echo h($a['status']); ?>
                                        </span>
                                        <?php foreach ($a['_reasons'] as $rsn): ?>
                                        <span class="fl-status fl-tone-warn"><?php echo h($rsn); ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="fl-field">
                    <label class="cc-label" for="f_disposal_date">วันที่ขอจำหน่าย <span class="text-rose-500">*</span></label>
                    <input type="date" id="f_disposal_date" name="disposal_date" required
                           value="<?php echo h($postDate); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label class="cc-label" for="f_disposal_type">วิธีจำหน่ายตามระเบียบพัสดุ ข้อ 215 <span class="text-rose-500">*</span></label>
                    <select id="f_disposal_type" name="disposal_type" required class="cc-select">
                        <option value="">-- เลือกวิธีจำหน่าย --</option>
                        <?php foreach ($disposalTypeLabels as $val => $label): ?>
                        <option value="<?php echo h($val); ?>" <?php echo $postType === $val ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="fl-field">
                    <label class="cc-label" for="f_committee_id">คำสั่งคณะกรรมการสอบหาข้อเท็จจริง / จำหน่ายพัสดุ (ถ้ามี)</label>
                    <select id="f_committee_id" name="committee_id" class="cc-select">
                        <option value="0">-- ไม่อ้างอิง หรือระบุเองในเหตุผล --</option>
                        <?php foreach ($committees as $cm): ?>
                        <option value="<?php echo (int)$cm['id']; ?>" <?php echo $postCommId === (int)$cm['id'] ? 'selected' : ''; ?>>
                            <?php echo h($cm['doc_no'] . ' — ' . $cm['committee_type'] . ' (' . mb_substr((string)$cm['purpose'], 0, 55) . ')'); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="fl-field">
                    <label class="cc-label" for="f_disposal_file">แนบภาพถ่ายสภาพชำรุด / ใบประเมินช่าง / รายงานคณะกรรมการ (PDF, JPG, PNG &lt;= 10 MB)</label>
                    <input type="file" id="f_disposal_file" name="disposal_file" accept=".pdf,.jpg,.jpeg,.png,.webp" class="cc-input">
                </div>

                <div class="fl-field sm:col-span-2">
                    <label class="cc-label" for="f_reason">เหตุผลและความจำเป็นในการขอจำหน่าย <span class="text-rose-500">*</span></label>
                    <textarea id="f_reason" name="reason" rows="3" maxlength="500" required
                              placeholder="เช่น ชำรุดเสื่อมสภาพจากการใช้งานเกินอายุเกณฑ์ ค่าซ่อมสะสมเกิน 50% ของราคาทุน ไม่คุ้มค่าซ่อมบำรุง" class="cc-textarea"><?php echo h($postReason); ?></textarea>
                </div>
            </div>

            <div class="flex items-center gap-3">
                <button type="submit" id="dispSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i>
                    <span id="dispSubmitLabel">บันทึกคำขอจำหน่าย</span>
                </button>
                <a href="<?php echo h(publicUrl('asset_list')); ?>" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-xmark"></i> ยกเลิก
                </a>
            </div>
        </form>
    </details>
    <?php endif; ?>
    <?php endif; // $canCreate ?>
</div>
<script>
(function () {
    var dispListFilter = document.getElementById('dispListFilter');
    if (dispListFilter) {
        dispListFilter.addEventListener('input', function () {
            var q = dispListFilter.value.trim().toLowerCase();
            document.querySelectorAll('#dispListRows tr').forEach(function (row) {
                var hay = row.getAttribute('data-search') || '';
                row.style.display = (q === '' || hay.indexOf(q) !== -1) ? '' : 'none';
            });
        });
    }

    var assetRows = Array.prototype.slice.call(document.querySelectorAll('#dispAssetRows tr'));
    if (!assetRows.length) return;

    var quickFilter = document.getElementById('dispQuickFilter');
    var selectAll = document.getElementById('dispSelectAll');
    var selectedBadge = document.getElementById('dispSelectedBadge');
    var activeFilter = 'all';

    var activePillInit = document.querySelector('.disp-filter-pill.is-active');
    if (activePillInit) {
        activeFilter = activePillInit.getAttribute('data-disp-filter') || 'all';
    }

    function formatMoney(n) {
        return n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function updateSelectedSummary() {
        if (!selectedBadge) return;
        var count = 0;
        var sumBv = 0;
        assetRows.forEach(function (row) {
            var cb = row.querySelector('.disp-asset-checkbox');
            if (cb && cb.checked) {
                count++;
                sumBv += parseFloat(row.getAttribute('data-book-value') || '0') || 0;
            }
        });
        selectedBadge.textContent = 'เลือกแล้ว ' + count + ' ชิ้น | มูลค่าบัญชีรวม ' + formatMoney(sumBv) + ' บ.';
    }

    function applyCandidateFilters() {
        var q = quickFilter ? quickFilter.value.trim().toLowerCase() : '';
        var visible = 0;
        var allVisibleChecked = true;

        assetRows.forEach(function (row) {
            var hay = row.getAttribute('data-search') || '';
            var matchQ = (q === '' || hay.indexOf(q) !== -1);
            var matchType = true;
            if (activeFilter === 'rec') matchType = (row.getAttribute('data-rec') === '1');
            else if (activeFilter === 'damaged') matchType = (row.getAttribute('data-damaged') === '1');
            else if (activeFilter === 'ber') matchType = (row.getAttribute('data-ber') === '1');
            else if (activeFilter === 'eol') matchType = (row.getAttribute('data-eol') === '1');

            var show = matchQ && matchType;
            row.style.display = show ? '' : 'none';
            if (show) {
                visible++;
                var cb = row.querySelector('.disp-asset-checkbox');
                if (cb && !cb.checked) allVisibleChecked = false;
            }
        });

        if (selectAll) {
            selectAll.checked = (visible > 0 && allVisibleChecked);
        }
    }

    document.querySelectorAll('.disp-filter-pill').forEach(function (pill) {
        pill.addEventListener('click', function () {
            document.querySelectorAll('.disp-filter-pill').forEach(function (p) { p.classList.remove('is-active'); });
            pill.classList.add('is-active');
            activeFilter = pill.getAttribute('data-disp-filter') || 'all';
            applyCandidateFilters();
        });
    });

    if (quickFilter) {
        quickFilter.addEventListener('input', applyCandidateFilters);
    }

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            assetRows.forEach(function (row) {
                if (row.style.display === 'none') return;
                var cb = row.querySelector('.disp-asset-checkbox');
                if (cb) cb.checked = selectAll.checked;
            });
            updateSelectedSummary();
        });
    }

    document.querySelectorAll('.disp-asset-checkbox').forEach(function (cb) {
        cb.addEventListener('change', function () {
            updateSelectedSummary();
            applyCandidateFilters();
        });
    });

    var createForm = document.getElementById('dispCreateForm');
    if (createForm) {
        createForm.addEventListener('submit', function (e) {
            var checked = document.querySelectorAll('.disp-asset-checkbox:checked').length;
            if (checked === 0) {
                e.preventDefault();
                pmAlert('กรุณาเลือกอย่างน้อยหนึ่งครุภัณฑ์ก่อนยื่นขอจำหน่าย', 'warning', 'ยังไม่ได้เลือกครุภัณฑ์');
                return;
            }
            var btn = document.getElementById('dispSubmitBtn');
            var label = document.getElementById('dispSubmitLabel');
            if (btn) btn.disabled = true;
            if (label) label.textContent = 'กำลังบันทึก...';
        });
    }

    applyCandidateFilters();
    updateSelectedSummary();
})();
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: ดูรายละเอียด + หลักฐานแนบ + อนุมัติใบจำหน่ายครุภัณฑ์
     ===================================================================== -->
<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'จำหน่ายครุภัณฑ์', 'href' => publicUrl('pm/asset/disposal')],
        ['label' => $disposal !== null ? $disposal['doc_no'] : 'รายละเอียดคำขอ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดใบขอจำหน่ายครุภัณฑ์</h2>
            <p class="text-sm fl-t-sub mt-0.5">ตรวจสอบมูลค่าตามบัญชี หลักฐานประกอบคณะกรรมการ และประวัติการพิจารณาอนุมัติ</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($disposal !== null): ?>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-print"></i> พิมพ์ใบขอจำหน่าย
            </button>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/asset/disposal')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับไปรายการคำขอจำหน่าย
            </a>
        </div>
    </div>

    <?php if ($success !== null): ?>
        <?php echo renderFlash('ok', $success); ?>
    <?php endif; ?>

    <?php if ($loadError !== null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-circle-exclamation text-rose-500"></i>
                <p><?php echo h($loadError); ?></p>
            </div>
        </section>
    <?php elseif ($disposal === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบใบจำหน่ายครุภัณฑ์ตามรหัสที่ระบุ</b>
                <p>เอกสารนี้อาจถูกลบไปแล้วหรือรหัสไม่ถูกต้อง</p>
            </div>
        </section>
    <?php else:
        $meta = dispStatusMeta($disposal['status']);
        $totalCostSum = 0.0;
        $totalBookSum = 0.0;
        foreach ($disposal['items'] as $it) {
            $aid = (int)($it['asset_id'] ?? 0);
            $totalCostSum += (float)($itemAssetMetaMap[$aid]['price'] ?? 0);
            $totalBookSum += (float)($it['book_value_at_disposal'] ?? 0);
        }
    ?>

    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <!-- ============= หัวคำขอ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <p class="text-xs fl-t-sub">ใบจำหน่ายครุภัณฑ์เลขที่</p>
                <p class="text-lg font-bold fl-t-strong pm-num"><?php echo h($disposal['doc_no']); ?></p>
            </div>
            <span class="fl-status <?php echo h($meta['class']); ?>">
                <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
            </span>
        </div>
        <div class="fl-box-body space-y-4">
            <dl class="fl-details">
                <div>
                    <dt>วันที่ขอจำหน่าย</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($disposal['disposal_date'], false)); ?></dd>
                </div>
                <div>
                    <dt>วิธีจำหน่าย</dt>
                    <dd><?php echo h($disposalTypeLabels[$disposal['disposal_type']] ?? $disposal['disposal_type']); ?></dd>
                </div>
                <div>
                    <dt>ผู้ยื่นคำขอ</dt>
                    <dd><?php echo h($creatorName ?? 'ผู้ใช้ถูกลบแล้ว'); ?></dd>
                </div>
                <div>
                    <dt>จำนวนรวม / มูลค่าตามบัญชีรวม</dt>
                    <dd class="pm-num font-semibold fl-t-strong"><?php echo count($disposal['items']); ?> ชิ้น (<?php echo number_format($totalBookSum, 2); ?> บ.)</dd>
                </div>
                <div class="sm:col-span-2 lg:col-span-4">
                    <dt>เหตุผลและอ้างอิงคณะกรรมการ</dt>
                    <dd><?php echo h($disposal['reason']); ?></dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= รายการครุภัณฑ์ที่ขอจำหน่าย ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-boxes-stacked fl-t-brand"></i> รายการครุภัณฑ์ในคำขอ (<?php echo count($disposal['items']); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[780px]">
                <thead>
                    <tr>
                        <th>เลขครุภัณฑ์</th>
                        <th>ชื่อครุภัณฑ์ / S/N</th>
                        <th>หน่วยงาน</th>
                        <th>วันที่รับเข้า</th>
                        <th class="fl-num">ราคาทุน (บ.)</th>
                        <th class="fl-num">มูลค่าตามบัญชี ณ วันขอจำหน่าย (บ.)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($disposal['items'] as $it):
                        $aid = (int)($it['asset_id'] ?? 0);
                        $am = $itemAssetMetaMap[$aid] ?? [];
                    ?>
                    <tr>
                        <td class="font-semibold pm-num">
                            <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $aid)); ?>" class="fl-t-brand hover:underline">
                                <?php echo h($it['asset_code']); ?>
                            </a>
                        </td>
                        <td>
                            <div><?php echo h($it['asset_name']); ?></div>
                            <?php if (!empty($am['serial_number'])): ?>
                            <div class="text-xs fl-t-sub pm-num">S/N: <?php echo h($am['serial_number']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-xs fl-t-sub"><?php echo h($am['department_name'] ?? '-'); ?></td>
                        <td class="pm-num text-xs"><?php echo !empty($am['received_date']) ? h(thaiDate($am['received_date'], false)) : '-'; ?></td>
                        <td class="pm-num-r"><?php echo isset($am['price']) ? number_format((float)$am['price'], 2) : '-'; ?></td>
                        <td class="pm-num-r font-semibold fl-t-strong"><?php echo number_format((float)$it['book_value_at_disposal'], 2); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="font-bold bg-slate-50/80">
                        <td colspan="4" class="text-right">รวมทั้งสิ้น</td>
                        <td class="pm-num-r"><?php echo number_format($totalCostSum, 2); ?></td>
                        <td class="pm-num-r fl-t-strong"><?php echo number_format($totalBookSum, 2); ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>

    <!-- ============= ไฟล์หลักฐานประกอบการขอจำหน่าย ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-paperclip fl-t-brand"></i> ไฟล์หลักฐานประกอบ (<?php echo count($attachments); ?>)</h3>
        </div>
        <div class="fl-box-body space-y-4">
            <?php if (empty($attachments)): ?>
            <p class="text-sm fl-t-sub">ยังไม่มีไฟล์ภาพถ่ายสภาพชำรุดหรือเอกสารรายงานคณะกรรมการแนบในคำขอนี้</p>
            <?php else: ?>
            <ul class="divide-y divide-slate-200/80 border border-slate-200/80 rounded-lg">
                <?php foreach ($attachments as $att): ?>
                <li class="px-3.5 py-2.5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 text-sm">
                    <div class="flex items-center gap-2">
                        <i class="fa-solid fa-file-lines fl-t-brand"></i>
                        <span class="font-medium fl-t-strong"><?php echo h($att['original_name']); ?></span>
                        <span class="text-xs fl-t-sub pm-num">(<?php echo number_format(((int)$att['size_bytes']) / 1024, 1); ?> KB)</span>
                    </div>
                    <a href="<?php echo h(publicUrl('pm/attachment?id=' . (int)$att['id'])); ?>" target="_blank" rel="noopener" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-download"></i> เปิดดู / ดาวน์โหลด
                    </a>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>

            <?php if ($disposal['status'] === 'pending' && $canCreate): ?>
            <form method="POST" enctype="multipart/form-data" action="<?php echo h(publicUrl('pm/asset/disposal?id=' . (int)$disposal['id'])); ?>" class="flex flex-col sm:flex-row sm:items-end gap-3 pt-2 border-t border-slate-200/70">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="upload_evidence">
                <input type="hidden" name="id" value="<?php echo (int)$disposal['id']; ?>">
                <div class="fl-field flex-1">
                    <label class="cc-label" for="f_evidence_file">แนบหลักฐานเพิ่มเติม (PDF, JPG, PNG, WEBP ไม่เกิน 10 MB)</label>
                    <input type="file" id="f_evidence_file" name="evidence_file" accept=".pdf,.jpg,.jpeg,.png,.webp" required class="cc-input">
                </div>
                <button type="submit" class="cc-btn cc-btn-ghost whitespace-nowrap">
                    <i class="fa-solid fa-upload"></i> อัปโหลดหลักฐาน
                </button>
            </form>
            <?php endif; ?>
        </div>
    </section>

    <!-- ============= ประวัติการพิจารณา ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-clock-rotate-left fl-t-brand"></i> ประวัติการพิจารณา</h3>
        </div>
        <?php if (empty($disposal['approvals'])): ?>
        <div class="fl-box-body text-sm fl-t-sub">ยังไม่มีการพิจารณาคำขอนี้</div>
        <?php else: ?>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[560px]">
                <thead>
                    <tr>
                        <th>วันที่ตัดสินใจ</th>
                        <th>ผู้พิจารณา</th>
                        <th>ผลการพิจารณา</th>
                        <th>ความเห็น</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($disposal['approvals'] as $ap): ?>
                    <tr>
                        <td class="pm-num"><?php echo h(thaiDate($ap['decided_at'], true)); ?></td>
                        <td><?php echo h($ap['approver_name']); ?></td>
                        <td>
                            <?php if ($ap['decision'] === 'approve'): ?>
                            <span class="fl-status fl-tone-ok"><i class="fa-solid fa-check"></i> อนุมัติ</span>
                            <?php else: ?>
                            <span class="fl-status fl-tone-bad"><i class="fa-solid fa-xmark"></i> ไม่อนุมัติ</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo h($ap['comment'] ?? '-'); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- ============= ฟอร์มตัดสินใจ ============= -->
    <?php if ($canDecide): ?>
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-gavel fl-t-brand"></i> พิจารณาคำขอจำหน่ายนี้</h3>
        </div>
        <form method="POST" id="dispDecideForm" action="<?php echo h(publicUrl('pm/asset/disposal')); ?>" class="fl-box-body space-y-4">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="decide">
            <input type="hidden" name="id" value="<?php echo (int)$disposal['id']; ?>">
            <input type="hidden" name="decision" id="dispDecisionVal" value="">
            <div class="fl-field">
                <label class="cc-label" for="f_comment">ความเห็นประกอบการพิจารณา (ไม่บังคับ — สูงสุด 500 ตัวอักษร แนะนำให้กรอกกรณีไม่อนุมัติ)</label>
                <textarea id="f_comment" name="comment" rows="2" maxlength="500"
                          placeholder="เช่น อนุมัติให้จำหน่ายตามมติคณะกรรมการ หรือระบุเหตุผลที่ไม่อนุมัติ" class="cc-textarea"></textarea>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" data-decision="approve" id="dispApproveBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-check"></i> อนุมัติจำหน่าย
                </button>
                <button type="submit" data-decision="reject" id="dispRejectBtn" class="cc-btn cc-btn-danger">
                    <i class="fa-solid fa-xmark"></i> ไม่อนุมัติ
                </button>
            </div>
        </form>
        <script>
        (function () {
            var form = document.getElementById('dispDecideForm');
            var hiddenDec = document.getElementById('dispDecisionVal');
            var btnApprove = document.getElementById('dispApproveBtn');
            var btnReject = document.getElementById('dispRejectBtn');
            if (!form || !hiddenDec) return;
            var clickedDecision = '';
            [btnApprove, btnReject].forEach(function (btn) {
                if (!btn) return;
                btn.addEventListener('click', function () {
                    clickedDecision = btn.getAttribute('data-decision') || '';
                });
            });
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var dec = clickedDecision || (e.submitter && e.submitter.getAttribute('data-decision')) || '';
                if (dec !== 'approve' && dec !== 'reject') {
                    return;
                }
                var isApprove = dec === 'approve';
                var msg = isApprove
                    ? 'ยืนยันอนุมัติคำขอจำหน่ายครุภัณฑ์นี้? สถานะครุภัณฑ์ทุกชิ้นในคำขอจะเปลี่ยนเป็น "จำหน่าย" ทันที ย้อนกลับไม่ได้'
                    : 'ยืนยันไม่อนุมัติคำขอจำหน่ายครุภัณฑ์นี้?';
                pmConfirm(msg, {
                    title: isApprove ? 'ยืนยันอนุมัติจำหน่ายครุภัณฑ์' : 'ยืนยันไม่อนุมัติคำขอ',
                    confirmText: isApprove ? 'อนุมัติ' : 'ไม่อนุมัติ',
                    danger: !isApprove
                }).then(function (ok) {
                    if (!ok) return;
                    hiddenDec.value = dec;
                    if (btnApprove) btnApprove.disabled = true;
                    if (btnReject) btnReject.disabled = true;
                    form.submit();
                });
            });
        })();
        </script>
    </section>
    <?php elseif ($disposal['status'] === 'pending'): ?>
        <?php echo renderFlash('info', 'คำขอนี้ยังรอพิจารณาอยู่ — คุณอาจไม่มีสิทธิ์อนุมัติการจำหน่ายพัสดุ หรือเป็นผู้ยื่นคำขอฉบับนี้เอง (ห้ามอนุมัติหรือไม่อนุมัติคำขอที่ตนเองยื่น)'); ?>
    <?php endif; ?>

    <?php endif; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
