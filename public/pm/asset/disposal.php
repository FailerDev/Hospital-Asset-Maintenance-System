<?php
// public/pm/asset/disposal.php — ยื่นขอจำหน่ายพัสดุ + ดู/อนุมัติคำขอ (C03 Task 3)
//
// ไฟล์นี้อยู่ลึกสามชั้นจาก root โปรเจกต์ (public/pm/asset/) จึงต้องนับจำนวน ../ ให้ถูก
// เมื่อ require ไฟล์ฝั่ง src/ — asset -> pm -> public -> root คือสามชั้นพอดี
// (โครงสร้างเดียวกับ public/pm/asset/count.php ของ C02)
//
// *** ข้อสำคัญที่สุดของโมดูลนี้ (ย้ำจากคอมเมนต์หัวไฟล์ src/modules/assets/disposals.php): นี่คือ
// จุดเดียวในเฟส 2 ที่ตั้งใจแก้ assets.status จริง (เป็น 'จำหน่าย') — เกิดขึ้นเฉพาะตอน
// decideAssetDisposal() ตัดสินใจ 'approve' เท่านั้น ไฟล์นี้ไม่มีการ UPDATE ตาราง assets เองที่ใดเลย
//
// ตรรกะทั้งหมด (ตรวจ input, จ่ายเลขที่เอกสารตอนยื่นขอ, บันทึกการตัดสินใจ, ปรับสถานะครุภัณฑ์)
// อยู่ใน createAssetDisposal()/decideAssetDisposal()/assetDisposalGet() ที่
// src/modules/assets/disposals.php (ทดสอบแยกต่างหากไปแล้วใน C03 Task 2) — ไฟล์นี้ทำหน้าที่
// แสดงผลและรับ input เท่านั้น
//
// *** สองโหมดในไฟล์เดียว — แยกด้วย $_GET['id'] (เหมือน count.php ของ C02) ***
//   ไม่มี id (หรือ <= 0): โหมดยื่นขอใหม่ — แสดงครุภัณฑ์ทั้งหมด (ยกเว้นที่จำหน่ายไปแล้ว) ให้ติ๊กเลือก
//   มี id: โหมดดูรายละเอียด + อนุมัติ — แสดงหัวคำขอ/รายการครุภัณฑ์/ประวัติอนุมัติ และฟอร์มตัดสินใจ
//     ถ้ายัง pending และผู้ใช้ปัจจุบันมีสิทธิ์ตัดสินใจ (canApprove())
//
// *** สิทธิ์สองระดับที่ต่างกันโดยเจตนา (ดูบริบทแผน C03) ***
//   - requirePermission('asset.asset.manage') บนสุดของไฟล์: ด่านเข้าหน้า (ทั้งสร้างคำขอและดู)
//   - requirePermission('asset.disposal.approve') ก่อนเรียก decideAssetDisposal() เท่านั้น:
//     ด่านป้องกันจริงของปุ่มอนุมัติ/ไม่อนุมัติ — การซ่อนฟอร์มด้วย canApprove() ในฝั่งแสดงผล
//     ไม่ใช่การป้องกัน ผู้ที่รู้ URL ของฟอร์มนี้ยังยิงตรงมาได้เสมอ
//
// *** ข้อสำคัญของโครงไฟล์นี้ (บั๊กที่เกิดซ้ำมาแล้วใน B03): โหลดข้อมูลและตั้ง http_response_code()
// ทั้งหมดก่อน include header.php เท่านั้น — ถ้า include header.php ก่อนคำนวณ 404 ของโหมดที่ 2
// PHP จะส่ง HTTP 200 ออกไปให้ browser แล้วก่อนที่ http_response_code() จะถูกเรียก ส่วนด้านล่าง
// (หลัง include header.php) มีหน้าที่แค่ "แสดงผล" จากตัวแปรที่คำนวณไว้แล้วเท่านั้น
$pageTitle = 'จำหน่ายพัสดุ';
require __DIR__ . '/../../../src/init.php';

// สิทธิ์ระดับหน้า — เปิดให้ทั้งผู้ยื่นขอ (asset.asset.manage), ผู้อนุมัติ (asset.disposal.approve),
// และผู้ดูทะเบียน (asset.asset.view) เข้าหน้าได้ แล้วแยกด่านป้องกัน action จริงในแต่ละ POST handler
if (!can('asset.asset.manage') && !can('asset.disposal.approve') && !can('asset.asset.view')) {
    $_SESSION['error'] = 'คุณไม่มีสิทธิ์ดำเนินการนี้';
    header('Location: ' . homeUrl());
    exit;
}

$canCreate = can('asset.asset.manage');

require_once __DIR__ . '/../../../src/modules/assets/disposals.php';
require_once __DIR__ . '/../../../src/modules/shared/doc_number.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// ป้ายไทยของประเภทการจำหน่าย — ตรงกับ ASSET_DISPOSAL_TYPES ในโมดูลทุกประการ
$disposalTypeLabels = [
    'sale'     => 'ขายทอดตลาด',
    'donation' => 'บริจาค',
    'exchange' => 'แลกเปลี่ยน',
    'destroy'  => 'ทำลาย',
    'transfer' => 'โอน',
];

/**
 * meta ของสถานะใบจำหน่ายหนึ่งสถานะ (สี/ข้อความ/ไอคอน) — ทิศทางสีเดียวกับ reqStatusMeta() ของ
 * requisition.php (B03): pending=info, approved=ok, rejected=danger (ไม่มี 'issued' เพราะ
 * asset_disposals.status มีแค่ pending/approved/rejected)
 */
function dispStatusMeta(string $status): array
{
    static $map = [
        'pending'  => ['label' => 'รอพิจารณา',  'class' => 'fl-tone-info', 'icon' => 'fa-hourglass-half'],
        'approved' => ['label' => 'อนุมัติแล้ว', 'class' => 'fl-tone-ok',   'icon' => 'fa-circle-check'],
        'rejected' => ['label' => 'ไม่อนุมัติ',  'class' => 'fl-tone-bad',  'icon' => 'fa-circle-xmark'],
    ];
    return $map[$status] ?? ['label' => $status, 'class' => 'fl-tone-info', 'icon' => 'fa-circle-question'];
}

$userId     = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id         = isset($_GET['id']) ? (int)$_GET['id'] : 0;
// ติ๊กครุภัณฑ์ให้ล่วงหน้าในโหมดยื่นขอใหม่ — มาจากปุ่ม "จำหน่าย" ในฟอร์มครุภัณฑ์เดิม (asset_form.php)
// ที่ไม่ยอมบันทึกสถานะ 'จำหน่าย' ตรง ๆ แล้ว พาผู้ใช้มายื่นขอที่นี่แทน (แค่ pre-check ให้สะดวก
// ไม่ได้ข้ามการตรวจสอบใด ๆ ใน createAssetDisposal() — ผู้ใช้ยังต้องกรอกเหตุผล/ประเภท/วันที่เอง)
$preselectId = isset($_GET['preselect']) ? (int)$_GET['preselect'] : 0;

$error   = null;
$success = $_SESSION['pm_asset_disposal_success'] ?? null;
unset($_SESSION['pm_asset_disposal_success']);

// ---------------------------------------------------------------------------
// รับ POST ทั้งสองชนิด (ยื่นขอใหม่ / ตัดสินใจอนุมัติ) — ก่อนโหลดรายละเอียดด้านล่าง เพื่อให้
// redirect (PRG pattern) กันการกดส่งฟอร์มซ้ำตอนรีเฟรชหน้า (รูปแบบเดียวกับ action switch ของ
// count.php ของ C02)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        // ถ้า POST มา id ด้วย (โหมดตัดสินใจ) ต้องคงโหมดนั้นไว้ตอนแสดง error ไม่ใช่ตกกลับไปโหมด 1
        if ($action === 'decide') {
            $id = (int)($_POST['id'] ?? 0);
        }
    } elseif ($action === 'create') {
        // =====================================================================
        // ยื่นขอจำหน่ายใหม่ — ป้องกันสิทธิ์ด้วย requirePermission('asset.asset.manage') โดยตรง
        // =====================================================================
        requirePermission('asset.asset.manage');
        try {
            $rawAssetIds = is_array($_POST['asset_ids'] ?? null) ? $_POST['asset_ids'] : [];
            $assetIds = array_values(array_unique(array_filter(array_map('intval', $rawAssetIds), fn($v) => $v > 0)));
            $header = [
                'disposal_date' => $_POST['disposal_date'] ?? '',
                'disposal_type' => $_POST['disposal_type'] ?? '',
                'reason'        => $_POST['reason'] ?? '',
            ];
            $newId = createAssetDisposal($header, $assetIds, $userId);

            $_SESSION['pm_asset_disposal_success'] = 'บันทึกคำขอจำหน่ายพัสดุเรียบร้อยแล้ว (รออนุมัติ)';
            header('Location: ' . publicUrl('pm/asset/disposal?id=' . $newId));
            exit;
        } catch (PDOException $e) {
            // ข้อกำหนดที่สำคัญที่สุด: PDOException สืบทอดจาก RuntimeException — ต้องดักก่อน
            // catch (InvalidArgumentException | RuntimeException) ด้านล่างเสมอ ไม่งั้นข้อความ
            // SQL ดิบ (ชื่อตาราง/คอลัมน์) จะหลุดไปแสดงผู้ใช้ผ่าน branch ถัดไปแทน
            error_log('disposal.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            // ข้อความจาก createAssetDisposal() เป็นภาษาไทยที่อ่านเข้าใจได้อยู่แล้ว แสดงตรง ๆ
            // ได้เลย — ไม่มีการเขียนฐานข้อมูลใด ๆ เกิดขึ้นก่อนโยน exception นี้
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('disposal.php (create): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'decide') {
        // =====================================================================
        // ตัดสินใจอนุมัติ/ไม่อนุมัติ — ด่านป้องกันจริงของปุ่มนี้อยู่ที่ requirePermission() บรรทัด
        // ถัดไป (การซ่อนฟอร์มด้วย canApprove() ในฝั่งแสดงผลด้านล่างไม่ใช่การป้องกัน) และการห้าม
        // อนุมัติเอกสารที่ตนเองสร้างถูกตรวจอยู่แล้วภายใน decideAssetDisposal() ผ่าน canApprove()
        // เพียงจุดเดียว — ไฟล์นี้ไม่เขียนเงื่อนไข "created_by === userId" ซ้ำเป็นครั้งที่สองที่ใดเลย
        // =====================================================================
        $id = (int)($_POST['id'] ?? 0);
        requirePermission('asset.disposal.approve');

        $decision   = (string)($_POST['decision'] ?? '');
        $commentRaw = trim((string)($_POST['comment'] ?? ''));
        $comment    = ($commentRaw !== '') ? $commentRaw : null;

        try {
            decideAssetDisposal($id, $decision, $comment, $userId);

            // สำเร็จแล้ว redirect ผ่าน publicUrl() เสมอ ไม่ใช้ path สัมพัทธ์ (PRG pattern กัน
            // การส่งฟอร์มซ้ำ) — กลับมาที่โหมดดูรายละเอียดฉบับเดิมเพื่อแสดงผลลัพธ์ล่าสุด
            $_SESSION['pm_asset_disposal_success'] = ($decision === 'approve')
                ? 'อนุมัติคำขอจำหน่ายพัสดุเรียบร้อยแล้ว — ปรับสถานะครุภัณฑ์เป็น "จำหน่าย" แล้ว'
                : 'บันทึกผลการไม่อนุมัติคำขอจำหน่ายพัสดุเรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/asset/disposal?id=' . $id));
            exit;
        } catch (PDOException $e) {
            error_log('disposal.php (decide): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            // ข้อความจาก decideAssetDisposal() เป็นภาษาไทยที่อ่านเข้าใจได้อยู่แล้ว (รวมถึงข้อความ
            // "ห้ามอนุมัติเอกสารของตนเอง" กรณีมีคนพยายามยิง POST ตรงข้ามฟอร์มที่หน้านี้ซ่อนไว้ให้)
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
// โหลดข้อมูล + ตั้ง http_response_code() ทั้งหมดที่นี่ — ก่อน include header.php เสมอ
// (ดูคอมเมนต์หัวไฟล์ว่าทำไมลำดับนี้สำคัญที่สุด)
// =============================================================================
$disposal      = null;
$loadError     = null;
$assetsAll     = [];
$disposalList  = [];
$listLoadError = null;
$creatorName   = null;
$canDecide     = false;

if ($id <= 0) {
    // รายการใบจำหน่ายพัสดุที่ยื่นไว้แล้วทั้งหมด — แสดงเป็น "กล่องคำขอ" เหนือฟอร์มยื่นใหม่ด้านล่าง
    // ผู้ยื่นใช้ดูว่าใบของตัวเองค้างอยู่ที่ใคร ผู้อนุมัติใช้หาใบที่ยัง pending เพื่อกดเข้าไปตัดสินใจ
    // (ก่อนหน้านี้หน้านี้ไม่มีทางกลับมาดูใบที่ยื่นไปแล้วเลยนอกจากจำ URL ?id= เอง)
    try {
        $disposalList = assetDisposalList();
    } catch (PDOException $e) {
        error_log('disposal.php (load list): ' . $e->getMessage());
        $listLoadError = 'ไม่สามารถโหลดรายการคำขอจำหน่ายพัสดุได้ในขณะนี้';
    }
}

if ($id <= 0 && $canCreate) {
    // -------------------------------------------------------------------
    // โหมดที่ 1: ยื่นขอใหม่ — แสดงเฉพาะครุภัณฑ์ที่ยังไม่ถูกลบ ไม่ถูกจำหน่าย และไม่อยู่ระหว่างส่งซ่อม
    // -------------------------------------------------------------------
    $showAll = $preselectId <= 0 || isset($_GET['all']);
    try {
        if ($showAll) {
            $stmt = $pdo->prepare(
                "SELECT id, asset_code, name, status, location FROM `assets`
                 WHERE status NOT IN ('จำหน่าย', 'ส่งซ่อม') AND deleted_at IS NULL ORDER BY asset_code"
            );
            $stmt->execute();
        } else {
            $stmt = $pdo->prepare(
                "SELECT id, asset_code, name, status, location FROM `assets`
                 WHERE id = ? AND status NOT IN ('จำหน่าย', 'ส่งซ่อม') AND deleted_at IS NULL ORDER BY asset_code"
            );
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
    // -------------------------------------------------------------------
    // โหมดที่ 2: ดูรายละเอียด + อนุมัติ — assetDisposalGet() คืนทั้งหัวคำขอ รายการครุภัณฑ์พร้อม
    // book_value_at_disposal และประวัติการอนุมัติในคำเดียว (ไม่ query ซ้ำเพิ่มในไฟล์นี้ ยกเว้น
    // ชื่อผู้สร้างคำขอซึ่งเป็นแค่การแสดงผลล้วน ๆ ไม่ใช่ตรรกะทางธุรกิจ — รูปแบบเดียวกับที่
    // requisition_approve.php เรียก getDepartmentNameById() ตรง ๆ ในไฟล์หน้าเว็บ)
    // -------------------------------------------------------------------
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
        // เห็นหน้ารายละเอียดได้ (ผ่านสิทธิ์ asset.asset.manage ด้านบนแล้ว) ไม่ได้แปลว่ากดปุ่มได้ —
        // ต้องเป็น pending และผ่าน canApprove() อีกชั้นหนึ่งเสมอ (ด่านป้องกันจริงคือ
        // requirePermission('asset.disposal.approve') ตอนประมวลผล POST ด้านบน)
        $canDecide = ($disposal['status'] === 'pending')
            && canApprove('asset.disposal.approve', $disposal['created_by'], $userId);
    }
}

// เลขที่เอกสารตัวอย่าง (โหมดที่ 1 เท่านั้น) — ใช้ peekDocNo() (ไม่กินเลขจริง) เพื่อแสดงให้ผู้ใช้เห็น
// ล่วงหน้าเท่านั้น เลขจริงจะออกตอนกดบันทึกสำเร็จเท่านั้น (รูปแบบเดียวกับ requisition.php ของ B03)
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
</style>

<?php if ($id <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: รายการคำขอจำหน่าย + ฟอร์มยื่นขอจำหน่ายพัสดุใหม่
     ===================================================================== -->
<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'จำหน่ายพัสดุ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight"><?php echo $canCreate ? 'ยื่นขอจำหน่ายพัสดุ' : 'คำขอจำหน่ายพัสดุ'; ?></h2>
            <p class="text-sm fl-t-sub mt-0.5">
                <?php echo $canCreate
                    ? 'เลือกครุภัณฑ์ที่จะขอจำหน่าย ระบุประเภทและเหตุผล — ครุภัณฑ์จะยังไม่ถูกจำหน่ายจริงจนกว่าผู้มีสิทธิ์จะอนุมัติคำขอนี้'
                    : 'รายการคำขอจำหน่ายพัสดุสำหรับตรวจสอบและพิจารณาอนุมัติ'; ?>
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($canCreate && $docNoPreview !== null): ?>
            <span class="fl-status fl-tone-info">
                <i class="fa-solid fa-hashtag"></i>
                เลขที่ตัวอย่าง: <strong class="pm-num"><?php echo h($docNoPreview); ?></strong>
            </span>
            <?php endif; ?>
            <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
            </a>
        </div>
    </div>

    <?php if ($success !== null): ?>
        <?php echo renderFlash('ok', $success); ?>
    <?php endif; ?>

    <!-- ============= กล่องคำขอจำหน่ายพัสดุที่ยื่นไว้แล้ว ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-file-lines fl-t-brand"></i> คำขอจำหน่ายพัสดุที่ยื่นไว้แล้ว (<?php echo count($disposalList); ?>)</h3>
            <?php if (!empty($disposalList)): ?>
            <input type="text" id="dispListFilter" class="cc-input" placeholder="ค้นหาเลขที่เอกสาร/เหตุผล..." style="width:16rem;max-width:100%;">
            <?php endif; ?>
        </div>
        <?php if ($listLoadError !== null): ?>
        <div class="fl-box-body">
            <?php echo renderFlash('bad', $listLoadError); ?>
        </div>
        <?php elseif (empty($disposalList)): ?>
        <div class="fl-empty">
            <i class="fa-solid fa-inbox"></i>
            <b>ยังไม่มีคำขอจำหน่ายพัสดุในระบบ</b>
        </div>
        <?php else: ?>
        <div class="fl-table-wrap" style="max-height: 24rem; overflow-y: auto;">
            <table class="fl-table min-w-[720px]">
                <thead>
                    <tr>
                        <th>เลขที่เอกสาร</th>
                        <th>วันที่จำหน่าย</th>
                        <th>ประเภท</th>
                        <th class="fl-num">จำนวนชิ้น</th>
                        <th>ผู้ยื่น</th>
                        <th>สถานะ</th>
                        <th class="text-right">การกระทำ</th>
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
                        <td><?php echo h($d['creator_name'] ?? '—'); ?></td>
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
            แสดงเฉพาะครุภัณฑ์ที่มาจากหน้าแก้ไขครุภัณฑ์ — ติ๊กไว้ให้แล้ว กรอกประเภท/เหตุผล/วันที่ แล้วบันทึกเพื่อยื่นขอ
        </span>
        <a href="<?php echo h(publicUrl('pm/asset/disposal?preselect=' . $preselectId . '&all=1')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm whitespace-nowrap">
            <i class="fa-solid fa-list"></i> เพิ่มครุภัณฑ์อื่นในคำขอเดียวกัน
        </a>
    </div>
    <?php elseif ($preselectId > 0 && $showAll): ?>
        <?php echo renderFlash('warn', 'ติ๊กครุภัณฑ์ที่มาจากหน้าแก้ไขครุภัณฑ์ไว้ให้แล้ว — เลือกเพิ่มได้ตามต้องการ'); ?>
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
        $postDate   = ($error !== null && $_SERVER['REQUEST_METHOD'] === 'POST') ? (string)($_POST['disposal_date'] ?? date('Y-m-d')) : date('Y-m-d');
        $postType   = ($error !== null && $_SERVER['REQUEST_METHOD'] === 'POST') ? (string)($_POST['disposal_type'] ?? '') : '';
        $postReason = ($error !== null && $_SERVER['REQUEST_METHOD'] === 'POST') ? (string)($_POST['reason'] ?? '') : '';
        $postIds    = ($error !== null && $_SERVER['REQUEST_METHOD'] === 'POST' && is_array($_POST['asset_ids'] ?? null))
            ? array_map('intval', $_POST['asset_ids'])
            : [];
        $openCreateForm = ($error !== null || $preselectId > 0);
    ?>
    <details id="dispCreateDetails" class="fl-box" <?php echo $openCreateForm ? 'open' : ''; ?>>
        <summary class="disp-form-summary fl-box-head">
            <h3><i class="fa-solid fa-plus fl-t-brand"></i> ยื่นคำขอจำหน่ายพัสดุใหม่</h3>
            <i class="fa-solid fa-chevron-down disp-form-chevron" aria-hidden="true"></i>
        </summary>
        <form method="POST" id="dispCreateForm" action="<?php echo h(publicUrl('pm/asset/disposal')); ?>" class="fl-box-body space-y-5">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="create">

            <?php echo renderFlash('info', 'เลขที่เอกสารตัวอย่างด้านบนใช้แสดงล่วงหน้าเท่านั้น ระบบจะออกเลขจริงตอนกดบันทึกสำเร็จ และส่งคำขอไปยังผู้มีสิทธิ์อนุมัติต่อไป'); ?>

            <div class="fl-box">
                <div class="fl-box-head">
                    <h3>ครุภัณฑ์ที่ยื่นขอจำหน่ายได้ (<?php echo count($assetsAll); ?>)</h3>
                    <div class="flex flex-wrap items-center gap-3">
                        <input type="text" id="dispQuickFilter" class="cc-input" placeholder="ค้นหารหัส/ชื่อ/ที่ตั้ง..." style="width:15rem;max-width:100%;">
                        <label class="text-xs fl-t-sub flex items-center gap-2 whitespace-nowrap cursor-pointer">
                            <input type="checkbox" id="dispSelectAll"> เลือกทั้งหมดที่แสดงอยู่
                        </label>
                    </div>
                </div>
                <div class="fl-table-wrap" style="max-height: 28rem; overflow-y: auto;">
                    <table class="fl-table min-w-[720px]">
                        <thead>
                            <tr>
                                <th style="width:3rem;">&nbsp;</th>
                                <th>เลขครุภัณฑ์</th>
                                <th>ชื่อครุภัณฑ์</th>
                                <th>สถานะปัจจุบัน</th>
                                <th>ที่ตั้ง</th>
                            </tr>
                        </thead>
                        <tbody id="dispAssetRows">
                            <?php foreach ($assetsAll as $a):
                                $isChecked = ((int)$a['id'] === $preselectId) || in_array((int)$a['id'], $postIds, true);
                            ?>
                            <tr data-search="<?php echo h(mb_strtolower($a['asset_code'] . ' ' . $a['name'] . ' ' . ($a['location'] ?? ''))); ?>">
                                <td>
                                    <input type="checkbox" class="disp-asset-checkbox" name="asset_ids[]" value="<?php echo (int)$a['id']; ?>" <?php echo $isChecked ? 'checked' : ''; ?>>
                                </td>
                                <td class="font-semibold fl-t-strong pm-num"><?php echo h($a['asset_code']); ?></td>
                                <td><?php echo h($a['name']); ?></td>
                                <td><?php echo h($a['status']); ?></td>
                                <td><?php echo h($a['location'] ?? '-'); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="fl-field">
                    <label class="cc-label" for="f_disposal_date">วันที่จำหน่าย <span class="text-rose-500">*</span></label>
                    <input type="date" id="f_disposal_date" name="disposal_date" required
                           value="<?php echo h($postDate); ?>" class="cc-input pm-num">
                </div>
                <div class="fl-field">
                    <label class="cc-label" for="f_disposal_type">ประเภทการจำหน่าย <span class="text-rose-500">*</span></label>
                    <select id="f_disposal_type" name="disposal_type" required class="cc-select">
                        <option value="">— เลือกประเภท —</option>
                        <?php foreach ($disposalTypeLabels as $val => $label): ?>
                        <option value="<?php echo h($val); ?>" <?php echo $postType === $val ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field sm:col-span-2">
                    <label class="cc-label" for="f_reason">เหตุผลการจำหน่าย <span class="text-rose-500">*</span></label>
                    <textarea id="f_reason" name="reason" rows="3" maxlength="500" required
                              placeholder="เช่น ชำรุดเกินกว่าจะซ่อมได้คุ้มค่า" class="cc-textarea"><?php echo h($postReason); ?></textarea>
                </div>
            </div>

            <div class="flex items-center gap-3">
                <button type="submit" id="dispSubmitBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i>
                    <span id="dispSubmitLabel">บันทึกคำขอจำหน่าย</span>
                </button>
                <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost">
                    <i class="fa-solid fa-xmark"></i> ยกเลิก
                </a>
            </div>
        </form>
    </details>
    <?php endif; ?>
    <?php endif; // $canCreate ?>
</div>
<script>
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

var dispQuickFilter = document.getElementById('dispQuickFilter');
if (dispQuickFilter) {
    dispQuickFilter.addEventListener('input', function () {
        var q = dispQuickFilter.value.trim().toLowerCase();
        document.querySelectorAll('#dispAssetRows tr').forEach(function (row) {
            var hay = row.getAttribute('data-search') || '';
            row.style.display = (q === '' || hay.indexOf(q) !== -1) ? '' : 'none';
        });
    });
}

var dispSelectAll = document.getElementById('dispSelectAll');
if (dispSelectAll) {
    dispSelectAll.addEventListener('change', function () {
        document.querySelectorAll('#dispAssetRows tr').forEach(function (row) {
            if (row.style.display === 'none') { return; }
            var cb = row.querySelector('.disp-asset-checkbox');
            if (cb) { cb.checked = dispSelectAll.checked; }
        });
    });
}

var dispCreateForm = document.getElementById('dispCreateForm');
if (dispCreateForm) {
    dispCreateForm.addEventListener('submit', function (e) {
        var checked = document.querySelectorAll('.disp-asset-checkbox:checked').length;
        if (checked === 0) {
            e.preventDefault();
            pmAlert('กรุณาเลือกอย่างน้อยหนึ่งครุภัณฑ์ก่อนยื่นขอจำหน่าย', 'warning', 'ยังไม่ได้เลือกครุภัณฑ์');
            return;
        }
        var btn = document.getElementById('dispSubmitBtn');
        var label = document.getElementById('dispSubmitLabel');
        btn.disabled = true;
        label.textContent = 'กำลังบันทึก...';
    });
}
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: ดูรายละเอียด + อนุมัติ (ข้อมูลโหลดไว้แล้วด้านบนผ่าน assetDisposalGet())
     ===================================================================== -->
<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'จำหน่ายพัสดุ', 'href' => publicUrl('pm/asset/disposal')],
        ['label' => $disposal !== null ? $disposal['doc_no'] : 'รายละเอียดคำขอ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายละเอียดใบจำหน่ายพัสดุ</h2>
            <p class="text-sm fl-t-sub mt-0.5">ดูรายการครุภัณฑ์ที่ขอจำหน่ายและประวัติการพิจารณา</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/asset/disposal')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับไปรายการคำขอจำหน่าย
        </a>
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
                <b>ไม่พบใบจำหน่ายพัสดุตามรหัสที่ระบุ</b>
                <p>เอกสารนี้อาจถูกลบไปแล้วหรือรหัสไม่ถูกต้อง</p>
            </div>
        </section>
    <?php else:
        $meta = dispStatusMeta($disposal['status']);
    ?>

    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <!-- ============= หัวคำขอ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <p class="text-xs fl-t-sub">ใบจำหน่ายพัสดุเลขที่</p>
                <p class="text-lg font-bold fl-t-strong pm-num"><?php echo h($disposal['doc_no']); ?></p>
            </div>
            <span class="fl-status <?php echo h($meta['class']); ?>">
                <i class="fa-solid <?php echo h($meta['icon']); ?>"></i> <?php echo h($meta['label']); ?>
            </span>
        </div>
        <div class="fl-box-body space-y-4">
            <dl class="fl-details">
                <div>
                    <dt>วันที่จำหน่าย</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($disposal['disposal_date'], false)); ?></dd>
                </div>
                <div>
                    <dt>ประเภทการจำหน่าย</dt>
                    <dd><?php echo h($disposalTypeLabels[$disposal['disposal_type']] ?? $disposal['disposal_type']); ?></dd>
                </div>
                <div>
                    <dt>ผู้ยื่นคำขอ</dt>
                    <dd><?php echo h($creatorName ?? 'ผู้ใช้ถูกลบแล้ว'); ?></dd>
                </div>
                <div>
                    <dt>จำนวนครุภัณฑ์</dt>
                    <dd class="pm-num"><?php echo count($disposal['items']); ?> ชิ้น</dd>
                </div>
                <div class="sm:col-span-2 lg:col-span-4">
                    <dt>เหตุผลการจำหน่าย</dt>
                    <dd><?php echo h($disposal['reason']); ?></dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= รายการครุภัณฑ์ที่ขอจำหน่าย ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-boxes-stacked fl-t-brand"></i> รายการครุภัณฑ์ (<?php echo count($disposal['items']); ?>)</h3>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[640px]">
                <thead>
                    <tr>
                        <th>เลขครุภัณฑ์</th>
                        <th>ชื่อครุภัณฑ์</th>
                        <th class="fl-num">มูลค่าตามบัญชี ณ วันขอจำหน่าย</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($disposal['items'] as $it): ?>
                    <tr>
                        <td class="font-semibold pm-num">
                            <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . (int)$it['asset_id'])); ?>" class="fl-t-brand hover:underline">
                                <?php echo h($it['asset_code']); ?>
                            </a>
                        </td>
                        <td><?php echo h($it['asset_name']); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$it['book_value_at_disposal'], 2); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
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
                          placeholder="เช่น เหตุผลที่ไม่อนุมัติ หรือหมายเหตุเพิ่มเติม" class="cc-textarea"></textarea>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" data-decision="approve" id="dispApproveBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-check"></i> อนุมัติ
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
                    ? 'ยืนยันอนุมัติคำขอจำหน่ายพัสดุนี้? สถานะครุภัณฑ์ทุกชิ้นในคำขอจะเปลี่ยนเป็น "จำหน่าย" ทันที ย้อนกลับไม่ได้'
                    : 'ยืนยันไม่อนุมัติคำขอจำหน่ายพัสดุนี้?';
                pmConfirm(msg, {
                    title: isApprove ? 'ยืนยันอนุมัติจำหน่ายพัสดุ' : 'ยืนยันไม่อนุมัติคำขอ',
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
