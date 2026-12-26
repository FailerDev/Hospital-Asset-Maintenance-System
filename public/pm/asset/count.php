<?php
// public/pm/asset/count.php — เริ่มรอบตรวจนับครุภัณฑ์ประจำปี + กรอกผลนับ (C02 Task 3)
//
// ไฟล์นี้อยู่ลึกสามชั้นจาก root โปรเจกต์ (public/pm/asset/) จึงต้องนับจำนวน ../ ให้ถูก
// เมื่อ require ไฟล์ฝั่ง src/ — asset -> pm -> public -> root คือสามชั้นพอดี
// (โครงสร้างเดียวกับ public/pm/asset/depreciation.php และ public/pm/inventory/count.php)
//
// *** ข้อสำคัญที่สุดของโมดูลนี้ (ย้ำจากคอมเมนต์หัวไฟล์ src/modules/assets/counts.php): การตรวจนับ
// ครุภัณฑ์คือรายงานสถานภาพ (audit finding) ไม่ใช่การปรับยอดคงคลังแบบวัสดุ — ไม่มีการเรียก
// postLedger() หรือ UPDATE ตาราง assets ใด ๆ ที่นี่ ผลตรวจนับถูกเก็บเป็นสแนปช็อตเปรียบเทียบเท่านั้น
//
// ตรรกะทั้งหมด (สแนปช็อต expected_* แบบ transaction เดียว, all-or-nothing ตอนปิดรอบ, ห้ามแก้ไข
// หลังปิด) อยู่ใน startAssetCount()/recordAssetCountResult()/finalizeAssetCount() ที่
// src/modules/assets/counts.php — ไฟล์นี้ทำหน้าที่แสดงผลและรับ input เท่านั้น ห้ามใส่ตรรกะตรวจ
// สถานะ/ตรรกะปิดรอบซ้ำที่นี่
//
// *** สองโหมดในไฟล์เดียว — แยกด้วย $_GET['count_id'] (เหมือน count.php ของ B04) ***
//   ไม่มี count_id (หรือ <= 0): โหมดเริ่มรอบใหม่ — แสดงครุภัณฑ์ทั้งหมดให้ติ๊กเลือก
//   มี count_id: โหมดกรอกผลนับของรอบนั้นฉบับเดียว — ตารางครุภัณฑ์พร้อมช่องกรอกผลต่อแถว
//     และปุ่ม "ปิดรอบ" แยกต่างหาก (มีกล่องยืนยันก่อนเสมอ เพราะปิดแล้วแก้ไม่ได้)
//
// *** ข้อสำคัญของโครงไฟล์นี้ (บั๊กที่เกิดซ้ำมาแล้วใน B03): โหลดข้อมูลและตั้ง http_response_code()
// ทั้งหมดก่อน include header.php เท่านั้น — ถ้า include header.php ก่อนคำนวณ 404 ของโหมดที่ 2
// PHP จะส่ง HTTP 200 ออกไปให้ browser แล้วก่อนที่ http_response_code() จะถูกเรียก (เพิกเฉยการเปลี่ยน
// รหัสสถานะเงียบ ๆ หลัง body เริ่มถูกส่งออกไปแล้ว) ส่วนด้านล่าง (หลัง include header.php) มีหน้าที่
// แค่ "แสดงผล" จากตัวแปรที่คำนวณไว้แล้วเท่านั้น
$pageTitle = 'ตรวจนับครุภัณฑ์ประจำปี';
require __DIR__ . '/../../../src/init.php';

// สิทธิ์ระดับหน้า — กันซ้ำอีกชั้นนอกเหนือจาก checkPageAccess() ใน src/init.php (ซึ่งอ่านจาก
// page_permissions โดยใช้ currentPageKey() = "pm/asset/count.php" อยู่แล้ว)
requirePermission('asset.count.manage');

require_once __DIR__ . '/../../../src/modules/assets/counts.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

// ป้ายไทยของ found_status ที่ผู้ตรวจเลือกได้เอง (ไม่รวม 'pending' ซึ่งเป็นค่าเริ่มต้นเท่านั้น
// ผู้ใช้ส่งเข้ามาเองไม่ได้ — ดูคอมเมนต์ ASSET_COUNT_FOUND_STATUSES ในโมดูล)
$foundStatusLabels = [
    'found'     => 'พบตรงตามทะเบียน',
    'moved'     => 'พบแต่ย้ายที่ตั้ง',
    'not_found' => 'ไม่พบ',
    'damaged'   => 'พบแต่ชำรุด',
];

// count_id มาได้ทั้งจาก query string (โหลดหน้าปกติ / redirect หลังเริ่มรอบสำเร็จ) และจาก
// $_POST['count_id'] (ฟอร์มกรอกผล/ปิดรอบของโหมดที่ 2 ทุกฟอร์มแนบ hidden input นี้ไว้เสมอ
// เพื่อให้รู้ว่ากำลังแก้รอบไหนหลัง redirect กลับมาหรือตอนแสดง error โดยไม่ redirect)
$countId = isset($_GET['count_id']) ? (int)$_GET['count_id'] : 0;

$error   = null;
$success = $_SESSION['pm_asset_count_success'] ?? null;
unset($_SESSION['pm_asset_count_success']);

// ---------------------------------------------------------------------------
// รับ POST ทั้งสามชนิด (เริ่มรอบใหม่ / บันทึกผลนับ / ปิดรอบ) — ก่อนโหลดรายละเอียดด้านล่าง
// เพื่อให้ redirect (PRG pattern) กันการกดส่งฟอร์มซ้ำตอนรีเฟรชหน้า — ยกเว้นกรณีบันทึกผลนับที่มี
// บางแถวล้มเหลว ซึ่งจะไม่ redirect (ดูคอมเมนต์ล่างจุดนั้น)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        // ถ้า POST มา count_id ด้วย (โหมดที่ 2) ต้องคงโหมดนั้นไว้ตอนแสดง error ไม่ใช่ตกกลับไปโหมด 1
        if ($action !== 'start') {
            $countId = (int)($_POST['count_id'] ?? 0);
        }
    } elseif ($action === 'start') {
        // =====================================================================
        // เริ่มรอบตรวจนับใหม่ — startAssetCount() สแนปช็อต location/department_id/
        // responsible_person ของแต่ละชิ้นที่เลือกไว้ แล้ว redirect มาโหมดที่ 2
        // =====================================================================
        try {
            $rawAssetIds = is_array($_POST['asset_ids'] ?? null) ? $_POST['asset_ids'] : [];
            $assetIds = array_values(array_unique(array_filter(array_map('intval', $rawAssetIds), fn($v) => $v > 0)));
            $header = [
                'count_date' => $_POST['count_date'] ?? '',
                'note'       => $_POST['note'] ?? null,
            ];
            $newCountId = startAssetCount($header, $assetIds, $userId);

            $_SESSION['pm_asset_count_success'] = 'เริ่มรอบตรวจนับครุภัณฑ์ใหม่เรียบร้อยแล้ว (' . count($assetIds) . ' รายการ)';
            header('Location: ' . publicUrl('pm/asset/count?count_id=' . $newCountId));
            exit;
        } catch (PDOException $e) {
            // ข้อกำหนดที่สำคัญที่สุด: PDOException สืบทอดจาก RuntimeException — ต้องดักก่อน
            // catch (InvalidArgumentException | RuntimeException) ด้านล่างเสมอ ไม่งั้นข้อความ
            // SQL ดิบ (ชื่อตาราง/คอลัมน์) จะหลุดไปแสดงผู้ใช้ผ่าน branch ถัดไปแทน
            error_log('count.php (start): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            // ข้อความจาก startAssetCount() เป็นภาษาไทยที่อ่านเข้าใจได้อยู่แล้ว (เช่น "รอบตรวจนับ
            // ต้องมีอย่างน้อยหนึ่งครุภัณฑ์") แสดงตรง ๆ ได้เลย ไม่มีการเขียนฐานข้อมูลใด ๆ เกิดขึ้นก่อน
            // โยน exception นี้
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('count.php (start): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'record') {
        // =====================================================================
        // บันทึกผลนับทั้งหมดพร้อมกันด้วยฟอร์มเดียว — recordAssetCountResult() ไม่ได้ออกแบบให้เป็น
        // all-or-nothing ข้ามแถว (ต่างจาก finalizeAssetCount()) เพราะยังเป็นแค่การ "แก้ไขระหว่างทาง"
        // ของรอบที่ยัง draft อยู่ แก้ซ้ำได้เรื่อย ๆ จึงเรียกทีละแถวแยกอิสระในลูปนี้ — แถวไหนสำเร็จคือ
        // สำเร็จจริง ไม่ต้องยกเลิกแถวที่สำเร็จไปแล้วถ้าแถวถัดไปล้มเหลว
        // =====================================================================
        $countId   = (int)($_POST['count_id'] ?? 0);
        $rawStatus = $_POST['found_status'] ?? [];
        $rawLoc    = $_POST['actual_location'] ?? [];
        $rawNote   = $_POST['note'] ?? [];
        $savedCount = 0;
        $rowErrors  = [];

        if (is_array($rawStatus)) {
            foreach ($rawStatus as $itemId => $statusVal) {
                $statusVal = trim((string)$statusVal);
                if ($statusVal === '') {
                    continue; // ยังไม่เลือกสถานะแถวนี้ในรอบนี้ ข้ามไป ไม่ถือเป็นข้อผิดพลาด
                }
                $loc  = isset($rawLoc[$itemId])  ? trim((string)$rawLoc[$itemId])  : '';
                $note = isset($rawNote[$itemId]) ? trim((string)$rawNote[$itemId]) : '';
                try {
                    recordAssetCountResult(
                        $countId,
                        (int)$itemId,
                        $statusVal,
                        $loc !== '' ? $loc : null,
                        $note !== '' ? $note : null
                    );
                    $savedCount++;
                } catch (PDOException $e) {
                    // ดัก PDOException ก่อนเสมอ (ดูคอมเมนต์ที่ branch 'start' ด้านบนว่าทำไมสำคัญที่สุด)
                    error_log('count.php (record item=' . $itemId . '): ' . $e->getMessage());
                    $rowErrors[] = "แถวรหัส {$itemId}: เกิดข้อผิดพลาดที่ไม่คาดคิด";
                } catch (InvalidArgumentException | RuntimeException $e) {
                    $rowErrors[] = "แถวรหัส {$itemId}: " . $e->getMessage();
                } catch (Throwable $e) {
                    error_log('count.php (record item=' . $itemId . '): ' . $e->getMessage());
                    $rowErrors[] = "แถวรหัส {$itemId}: เกิดข้อผิดพลาดที่ไม่คาดคิด";
                }
            }
        }

        if ($rowErrors) {
            // มีบางแถวล้มเหลว — ไม่ redirect (PRG จะทำให้ error message หายไปกับ query string
            // เดิม) แสดง error ทันทีในหน้านี้แทน แถวที่บันทึกสำเร็จไปแล้วยังคงอยู่จริงในฐานข้อมูล
            $error = "บันทึกผลนับสำเร็จ {$savedCount} แถว แต่มีข้อผิดพลาด " . count($rowErrors) . " แถว: "
                . implode(' / ', $rowErrors);
        } else {
            // ทุกแถวที่กรอกมาบันทึกสำเร็จหมด — PRG pattern กันการส่งฟอร์มซ้ำตอนรีเฟรชหน้า
            $_SESSION['pm_asset_count_success'] = $savedCount > 0
                ? "บันทึกผลตรวจนับเรียบร้อยแล้ว ({$savedCount} รายการ)"
                : 'ยังไม่มีรายการที่เลือกสถานะเพื่อบันทึก';
            header('Location: ' . publicUrl('pm/asset/count?count_id=' . $countId));
            exit;
        }
    } elseif ($action === 'finalize') {
        // =====================================================================
        // ปิดรอบตรวจนับ — ข้อกำหนดของบรีฟ: ต้อง requirePermission('asset.count.manage') อีกชั้น
        // ในเส้นทางประมวลผลจริง แม้ requirePermission() บนสุดของไฟล์นี้จะครอบคลุมอยู่แล้วก็ตาม
        // (การซ่อนปุ่มด้วย can() ในฝั่งแสดงผลไม่ใช่การป้องกัน — ผู้ที่รู้ URL ของฟอร์มนี้ยังยิงตรง
        // มาได้เสมอ) — ฝั่ง client มีกล่องยืนยัน confirm() ก่อนฟอร์มนี้ถูก submit อยู่แล้ว แต่การ
        // ป้องกันจริงคือฝั่งเซิร์ฟเวอร์นี้ ต่อให้ข้าม confirm() ฝั่ง client ไปได้ finalizeAssetCount()
        // เองก็ยังปฏิเสธรอบที่ไม่ใช่ draft/กรอกไม่ครบอยู่ดี
        // =====================================================================
        requirePermission('asset.count.manage');
        $countId = (int)($_POST['count_id'] ?? 0);
        try {
            $finRes = finalizeAssetCount($countId, $userId);

            // ปิดสำเร็จ — รอบนี้กลายเป็น finalized แล้ว ไม่ใช่โหมดกรอกผลอีกต่อไป ส่งไปหน้าดูผล
            $_SESSION['pm_asset_count_view_success'] = 'ปิดรอบตรวจนับเรียบร้อยแล้ว (เลขที่เอกสาร ' . $finRes['doc_no'] . ')';
            header('Location: ' . publicUrl('pm/asset/count_view?id=' . $countId));
            exit;
        } catch (PDOException $e) {
            error_log('count.php (finalize): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            // ข้อความนี้มาจาก finalizeAssetCount() ตรง ๆ (เช่น "ปิดรอบตรวจนับไม่ได้ ยังเหลือ N
            // ครุภัณฑ์ที่ยังไม่ได้กรอกผลตรวจนับ") ผู้ใช้เห็นได้อยู่แล้วว่าแถวไหนยังไม่กรอกจากตาราง
            // กรอกผลด้านล่าง (แถวที่มีป้าย "ยังไม่กรอกผล")
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('count.php (finalize): ' . $e->getMessage());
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
$count      = null;
$loadError  = null;
$assetsAll  = [];
$countList  = [];
$listError  = null;
$canManage  = can('asset.count.manage');

if ($countId <= 0) {
    // -------------------------------------------------------------------
    // โหมดที่ 1: รายการรอบตรวจนับที่มีอยู่ + เริ่มรอบใหม่ (ไม่รวมครุภัณฑ์ที่จำหน่ายแล้ว)
    // -------------------------------------------------------------------
    try {
        $countList = assetCountList();
    } catch (PDOException $e) {
        error_log('count.php (load count list): ' . $e->getMessage());
        $listError = 'ไม่สามารถโหลดรายการรอบตรวจนับที่มีอยู่ได้ในขณะนี้';
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT id, asset_code, name, location FROM `assets` WHERE status != 'จำหน่าย' AND deleted_at IS NULL ORDER BY asset_code"
        );
        $stmt->execute();
        $assetsAll = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('count.php (load assets): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดทะเบียนครุภัณฑ์ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} else {
    // -------------------------------------------------------------------
    // โหมดที่ 2: กรอกผลนับของรอบเดียว — assetCountGet() คืนทั้งหัวรอบและรายการครุภัณฑ์พร้อม
    // expected_*/found_status/actual_location ต่อแถวในคำเดียว (ไม่ query ซ้ำเพิ่มในไฟล์นี้)
    // -------------------------------------------------------------------
    try {
        $count = assetCountGet($countId);
    } catch (PDOException $e) {
        error_log('count.php (load count): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดรอบตรวจนับนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $count === null) {
        http_response_code(404);
    }
}

include __DIR__ . '/../../../src/header.php';
?>

<?php if ($countId <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: เริ่มรอบตรวจนับใหม่ — เลือกครุภัณฑ์ที่จะตรวจนับ
     ===================================================================== -->
<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ตรวจนับครุภัณฑ์ประจำปี'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ตรวจนับครุภัณฑ์ประจำปี</h2>
            <p class="text-sm fl-t-sub mt-0.5">เลือกครุภัณฑ์ที่จะตรวจนับ ระบบจะสแนปช็อตที่ตั้ง/หน่วยงาน/ผู้รับผิดชอบปัจจุบันไว้เปรียบเทียบกับผลที่ตรวจพบจริง</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
        </a>
    </div>

    <?php if ($success !== null): ?>
        <?php echo renderFlash('ok', $success); ?>
    <?php endif; ?>

    <!-- ============= รายการรอบตรวจนับที่มีอยู่แล้ว (ร่าง/ปิดรอบแล้ว) ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-clipboard-list fl-t-brand"></i> รอบตรวจนับครุภัณฑ์ทั้งหมด (<?php echo count($countList); ?>)</h3>
        </div>
        <?php if ($listError !== null): ?>
        <div class="fl-box-body">
            <?php echo renderFlash('bad', $listError); ?>
        </div>
        <?php elseif (empty($countList)): ?>
        <div class="fl-empty">
            <i class="fa-solid fa-clipboard-check"></i>
            <b>ยังไม่มีรอบตรวจนับครุภัณฑ์ในระบบ</b>
            <p>เลือกครุภัณฑ์ด้านล่างเพื่อเริ่มรอบแรก</p>
        </div>
        <?php else: ?>
        <div class="fl-table-wrap" style="max-height: 22rem; overflow-y: auto;">
            <table class="fl-table min-w-[760px]">
                <thead>
                    <tr>
                        <th>รหัส / เลขที่เอกสาร</th>
                        <th>ปีงบฯ</th>
                        <th>วันที่ตรวจนับ</th>
                        <th>ความคืบหน้า</th>
                        <th>ผู้สร้าง</th>
                        <th>สถานะ</th>
                        <th class="text-right">การจัดการ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($countList as $cl):
                        $isFinalized = ($cl['status'] === 'finalized');
                        $totalItems  = (int)$cl['item_count'];
                        $doneItems   = max(0, $totalItems - (int)$cl['pending_count']);
                    ?>
                    <tr>
                        <td class="font-semibold fl-t-strong pm-num">
                            <?php echo $isFinalized && !empty($cl['doc_no']) ? h($cl['doc_no']) : ('#' . (int)$cl['id']); ?>
                        </td>
                        <td class="pm-num">
                            <?php echo !empty($cl['year_be']) ? ('พ.ศ. ' . (int)$cl['year_be']) : '-'; ?>
                        </td>
                        <td class="pm-num"><?php echo h(thaiDate($cl['count_date'], false)); ?></td>
                        <td class="pm-num"><?php echo $doneItems; ?> / <?php echo $totalItems; ?> ชิ้น</td>
                        <td><?php echo h($cl['creator_name'] ?? '—'); ?></td>
                        <td>
                            <?php if ($isFinalized): ?>
                            <span class="fl-status fl-tone-ok"><i class="fa-solid fa-lock"></i> ปิดรอบแล้ว</span>
                            <?php else: ?>
                            <span class="fl-status fl-tone-warn"><i class="fa-solid fa-pen"></i> ร่าง</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <?php if ($isFinalized): ?>
                            <a href="<?php echo h(publicUrl('pm/asset/count_view?id=' . (int)$cl['id'])); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                                <i class="fa-solid fa-eye"></i> ดูผลตรวจนับ
                            </a>
                            <?php else: ?>
                            <a href="<?php echo h(publicUrl('pm/asset/count?count_id=' . (int)$cl['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                <i class="fa-solid fa-pen"></i> กรอกผลต่อ
                            </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <?php if ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>
    <?php elseif (empty($assetsAll)): ?>
    <div class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-inbox"></i>
            <b>ยังไม่มีครุภัณฑ์ในทะเบียนให้ตรวจนับ</b>
        </div>
    </div>
    <?php else: ?>
    <!-- ============= ฟอร์มเริ่มรอบใหม่ — เลือกครุภัณฑ์ที่จะนับ + วันที่/หมายเหตุ ============= -->
    <form method="POST" id="acntStartForm" action="<?php echo h(publicUrl('pm/asset/count')); ?>" class="space-y-5">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="start">

        <section class="fl-box">
            <div class="fl-box-head">
                <h3>
                    <i class="fa-solid fa-boxes-stacked fl-t-brand"></i>
                    ครุภัณฑ์ทั้งหมด (<?php echo count($assetsAll); ?>)
                    <span id="acntSelectedBadge" class="fl-status fl-tone-info ml-2">เลือกแล้ว 0 รายการ</span>
                </h3>
                <div class="flex flex-wrap items-center gap-3">
                    <input type="text" id="acntQuickFilter" class="cc-input" placeholder="ค้นหารหัส/ชื่อ/ที่ตั้ง (กรองในหน้านี้)" style="width:16rem;max-width:100%;">
                    <label class="text-xs fl-t-sub flex items-center gap-2 whitespace-nowrap cursor-pointer">
                        <input type="checkbox" id="acntSelectAll"> เลือกทั้งหมดที่แสดงอยู่
                    </label>
                </div>
            </div>
            <div class="fl-table-wrap" style="max-height: 32rem; overflow-y: auto;">
                <table class="fl-table min-w-[720px]">
                    <thead>
                        <tr>
                            <th style="width:3rem;">&nbsp;</th>
                            <th>เลขครุภัณฑ์</th>
                            <th>ชื่อครุภัณฑ์</th>
                            <th>ที่ตั้งตามทะเบียน</th>
                        </tr>
                    </thead>
                    <tbody id="acntAssetRows">
                        <?php foreach ($assetsAll as $a): ?>
                        <tr data-search="<?php echo h(mb_strtolower($a['asset_code'] . ' ' . $a['name'] . ' ' . ($a['location'] ?? ''))); ?>">
                            <td>
                                <input type="checkbox" class="acnt-asset-checkbox" name="asset_ids[]" value="<?php echo (int)$a['id']; ?>">
                            </td>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($a['asset_code']); ?></td>
                            <td><?php echo h($a['name']); ?></td>
                            <td><?php echo h($a['location'] ?? '-'); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="fl-box">
            <div class="fl-box-body grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="fl-field">
                    <label class="cc-label" for="acntCountDate">วันที่ตรวจนับ <span class="text-rose-500">*</span></label>
                    <input type="date" id="acntCountDate" name="count_date" class="cc-input pm-num"
                           value="<?php echo h(date('Y-m-d')); ?>" required>
                </div>
                <div class="fl-field">
                    <label class="cc-label" for="acntNote">หมายเหตุ (ถ้ามี)</label>
                    <input type="text" id="acntNote" name="note" class="cc-input" maxlength="500" placeholder="เช่น รอบตรวจนับประจำปีงบประมาณ">
                </div>
            </div>
        </section>

        <div class="flex items-center gap-3">
            <button type="submit" id="acntStartBtn" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-clipboard-check"></i>
                <span id="acntStartLabel">เริ่มรอบตรวจนับ</span>
            </button>
        </div>
    </form>
    <?php endif; ?>
</div>
<script>
function acntUpdateSelectedCount() {
    var badge = document.getElementById('acntSelectedBadge');
    if (!badge) return;
    var count = document.querySelectorAll('.acnt-asset-checkbox:checked').length;
    badge.textContent = 'เลือกแล้ว ' + count + ' รายการ';
}

var acntQuickFilter = document.getElementById('acntQuickFilter');
if (acntQuickFilter) {
    acntQuickFilter.addEventListener('input', function () {
        var q = acntQuickFilter.value.trim().toLowerCase();
        document.querySelectorAll('#acntAssetRows tr').forEach(function (row) {
            var hay = row.getAttribute('data-search') || '';
            row.style.display = (q === '' || hay.indexOf(q) !== -1) ? '' : 'none';
        });
    });
}

var acntSelectAll = document.getElementById('acntSelectAll');
if (acntSelectAll) {
    acntSelectAll.addEventListener('change', function () {
        document.querySelectorAll('#acntAssetRows tr').forEach(function (row) {
            if (row.style.display === 'none') { return; }
            var cb = row.querySelector('.acnt-asset-checkbox');
            if (cb) { cb.checked = acntSelectAll.checked; }
        });
        acntUpdateSelectedCount();
    });
}

document.querySelectorAll('.acnt-asset-checkbox').forEach(function (cb) {
    cb.addEventListener('change', acntUpdateSelectedCount);
});

var acntStartForm = document.getElementById('acntStartForm');
if (acntStartForm) {
    acntStartForm.addEventListener('submit', function (e) {
        var checked = document.querySelectorAll('.acnt-asset-checkbox:checked').length;
        if (checked === 0) {
            e.preventDefault();
            pmAlert('กรุณาเลือกอย่างน้อยหนึ่งครุภัณฑ์ก่อนเริ่มรอบตรวจนับ', 'warning', 'ยังไม่ได้เลือกครุภัณฑ์');
            return;
        }
        var btn = document.getElementById('acntStartBtn');
        var label = document.getElementById('acntStartLabel');
        btn.disabled = true;
        label.textContent = 'กำลังเริ่มรอบ...';
    });
}
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: กรอกผลนับของรอบเดียว (ข้อมูลโหลดไว้แล้วด้านบนผ่าน assetCountGet())
     ===================================================================== -->
<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ตรวจนับครุภัณฑ์ประจำปี', 'href' => publicUrl('pm/asset/count')],
        ['label' => 'รอบ #' . (int)$countId],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">กรอกผลตรวจนับครุภัณฑ์</h2>
            <p class="text-sm fl-t-sub mt-0.5">กรอกสถานภาพที่ตรวจพบจริงต่อชิ้น แก้ไขซ้ำได้ตราบใดที่ยังไม่ปิดรอบ</p>
        </div>
        <a href="<?php echo h(publicUrl('pm/asset/count')); ?>" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left"></i> กลับไปรายการรอบตรวจนับ
        </a>
    </div>

    <?php if ($loadError !== null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-circle-exclamation text-rose-500"></i>
                <p><?php echo h($loadError); ?></p>
            </div>
        </section>
    <?php elseif ($count === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบรอบตรวจนับตามรหัสที่ระบุ</b>
                <p>รอบนี้อาจถูกลบไปแล้วหรือรหัสไม่ถูกต้อง</p>
            </div>
        </section>
    <?php elseif ($count['status'] === 'finalized'): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-lock"></i>
                <b>รอบตรวจนับนี้ปิดไปแล้ว (เลขที่เอกสาร <?php echo h($count['doc_no']); ?>)</b>
                <p>ไม่สามารถแก้ไขผลนับเพิ่มเติมได้</p>
                <a href="<?php echo h(publicUrl('pm/asset/count_view?id=' . (int)$count['id'])); ?>" class="cc-btn cc-btn-primary mt-2">
                    <i class="fa-solid fa-eye"></i> ดูผลตรวจนับรอบนี้
                </a>
            </div>
        </section>
    <?php else:
        $pendingCount = 0;
        foreach ($count['items'] as $ci) {
            if ($ci['found_status'] === 'pending') { $pendingCount++; }
        }
    ?>

    <?php if ($success !== null): ?>
        <?php echo renderFlash('ok', $success); ?>
    <?php endif; ?>

    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php endif; ?>

    <!-- ============= หัวรอบ ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div>
                <p class="text-xs fl-t-sub">รอบตรวจนับรหัส</p>
                <p class="text-xl font-bold fl-t-strong pm-num">#<?php echo (int)$count['id']; ?></p>
            </div>
            <span class="fl-status fl-tone-warn">
                <i class="fa-solid fa-pen"></i> ร่าง — ยังกรอกผลอยู่
            </span>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <div>
                    <dt>วันที่ตรวจนับ</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($count['count_date'], false)); ?></dd>
                </div>
                <div>
                    <dt>หมายเหตุ</dt>
                    <dd><?php echo h($count['note'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>ความคืบหน้า</dt>
                    <dd class="pm-num"><?php echo count($count['items']) - $pendingCount; ?> / <?php echo count($count['items']); ?> ชิ้น (รอตรวจ <?php echo $pendingCount; ?>)</dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= ฟอร์มกรอกผลนับ ============= -->
    <form method="POST" id="acntSaveForm" action="<?php echo h(publicUrl('pm/asset/count')); ?>" class="space-y-5">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="record">
        <input type="hidden" name="count_id" value="<?php echo (int)$count['id']; ?>">

        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-list-check fl-t-brand"></i> รายการครุภัณฑ์ที่ต้องตรวจ (<?php echo count($count['items']); ?>)</h3>
                <div class="flex flex-wrap items-center gap-2">
                    <input type="text" id="acntRecordFilter" class="cc-input" placeholder="ค้นหารหัส/ชื่อ/ที่ตั้ง..." style="width:14rem;max-width:100%;">
                    <button type="button" id="acntMarkAllFound" class="cc-btn cc-btn-ghost cc-btn-sm" title="เลือก 'พบตรงตามทะเบียน' ให้เฉพาะแถวที่ยังไม่กรอกผล">
                        <i class="fa-solid fa-check-double"></i> ติ๊กพบทั้งหมด (ที่ยังไม่กรอก)
                    </button>
                </div>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[1000px]">
                    <thead>
                        <tr>
                            <th>เลขครุภัณฑ์</th>
                            <th>ชื่อครุภัณฑ์</th>
                            <th>ที่ตั้งตามทะเบียน</th>
                            <th>สถานะที่ตรวจพบ</th>
                            <th>ที่ตั้งจริง (ถ้าย้าย)</th>
                            <th>หมายเหตุ</th>
                            <th>สถานะปัจจุบัน</th>
                        </tr>
                    </thead>
                    <tbody id="acntRecordRows">
                        <?php foreach ($count['items'] as $item): ?>
                        <tr data-search="<?php echo h(mb_strtolower($item['asset_code'] . ' ' . $item['asset_name'] . ' ' . ($item['expected_location'] ?? ''))); ?>">
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($item['asset_code']); ?></td>
                            <td><?php echo h($item['asset_name']); ?></td>
                            <td><?php echo h($item['expected_location'] ?? '-'); ?></td>
                            <td>
                                <select class="cc-select acnt-status-select" name="found_status[<?php echo (int)$item['id']; ?>]" style="min-width:10rem;">
                                    <option value="">-- ยังไม่กรอกผล --</option>
                                    <?php foreach ($foundStatusLabels as $val => $label): ?>
                                    <option value="<?php echo h($val); ?>" <?php echo ($item['found_status'] === $val) ? 'selected' : ''; ?>>
                                        <?php echo h($label); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <input type="text" class="cc-input" style="min-width:10rem;"
                                       name="actual_location[<?php echo (int)$item['id']; ?>]"
                                       value="<?php echo h($item['actual_location'] ?? ''); ?>" maxlength="255">
                            </td>
                            <td>
                                <input type="text" class="cc-input" style="min-width:10rem;"
                                       name="note[<?php echo (int)$item['id']; ?>]"
                                       value="<?php echo h($item['note'] ?? ''); ?>" maxlength="500">
                            </td>
                            <td>
                                <?php if ($item['found_status'] === 'pending'): ?>
                                <span class="fl-status fl-tone-neutral"><i class="fa-solid fa-circle-question"></i> ยังไม่กรอกผล</span>
                                <?php elseif ($item['found_status'] === 'found'): ?>
                                <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> <?php echo h($foundStatusLabels['found']); ?></span>
                                <?php elseif ($item['found_status'] === 'moved'): ?>
                                <span class="fl-status fl-tone-warn"><i class="fa-solid fa-truck-fast"></i> <?php echo h($foundStatusLabels['moved']); ?></span>
                                <?php elseif ($item['found_status'] === 'not_found'): ?>
                                <span class="fl-status fl-tone-bad"><i class="fa-solid fa-triangle-exclamation"></i> <?php echo h($foundStatusLabels['not_found']); ?></span>
                                <?php elseif ($item['found_status'] === 'damaged'): ?>
                                <span class="fl-status fl-tone-bad"><i class="fa-solid fa-screwdriver-wrench"></i> <?php echo h($foundStatusLabels['damaged']); ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <?php echo renderFlash('info', 'บันทึกได้ทีละบางส่วนหรือทั้งหมดพร้อมกันก็ได้ เว้นช่องว่างไว้สำหรับครุภัณฑ์ที่ยังไม่ได้ตรวจ — สถานะ "ยังไม่กรอกผล" จะหายไปเมื่อกรอกและบันทึกแล้วเท่านั้น ต้องกรอกครบทุกชิ้นก่อนจึงจะปิดรอบได้'); ?>

        <div class="flex items-center gap-3">
            <button type="submit" id="acntSaveBtn" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-floppy-disk"></i>
                <span id="acntSaveLabel">บันทึกผลนับ</span>
            </button>
        </div>
    </form>

    <?php if ($canManage): ?>
    <!-- ============= ฟอร์มปิดรอบ — แยกต่างหากโดยเจตนา ต้องมีกล่องยืนยันก่อนเสมอ ============= -->
    <section class="fl-box">
        <div class="fl-box-body flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <p class="text-sm font-bold fl-t-strong">ปิดรอบตรวจนับ</p>
                <p class="text-xs fl-t-sub mt-1">
                    ปิดรอบแล้วแก้ไขผลนับเพิ่มไม่ได้อีก ระบบจะจ่ายเลขที่เอกสารตรวจนับให้ทันที (ไม่มีการปรับยอด/แก้ทะเบียนครุภัณฑ์ใด ๆ)
                </p>
            </div>
            <form method="POST" id="acntCloseForm" action="<?php echo h(publicUrl('pm/asset/count')); ?>">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="finalize">
                <input type="hidden" name="count_id" value="<?php echo (int)$count['id']; ?>">
                <button type="submit" id="acntCloseBtn" class="cc-btn cc-btn-danger"
                        <?php echo $pendingCount > 0 ? 'disabled title="ต้องกรอกและบันทึกผลให้ครบทุกชิ้นก่อนปิดรอบ (เหลือ ' . $pendingCount . ' รายการ)"' : ''; ?>>
                    <i class="fa-solid fa-lock"></i>
                    <span id="acntCloseLabel">ปิดรอบ</span>
                </button>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <?php endif; ?>
</div>
<script>
var acntRecordFilter = document.getElementById('acntRecordFilter');
if (acntRecordFilter) {
    acntRecordFilter.addEventListener('input', function () {
        var q = acntRecordFilter.value.trim().toLowerCase();
        document.querySelectorAll('#acntRecordRows tr').forEach(function (row) {
            var hay = row.getAttribute('data-search') || '';
            row.style.display = (q === '' || hay.indexOf(q) !== -1) ? '' : 'none';
        });
    });
}

var acntMarkAllFound = document.getElementById('acntMarkAllFound');
if (acntMarkAllFound) {
    acntMarkAllFound.addEventListener('click', function () {
        document.querySelectorAll('#acntRecordRows tr').forEach(function (row) {
            if (row.style.display === 'none') return;
            var sel = row.querySelector('.acnt-status-select');
            if (sel && sel.value === '') {
                sel.value = 'found';
                acntFormDirty = true;
            }
        });
    });
}

var acntFormDirty = false;
var acntSaveForm = document.getElementById('acntSaveForm');
if (acntSaveForm) {
    acntSaveForm.addEventListener('change', function () { acntFormDirty = true; });
    acntSaveForm.addEventListener('input', function () { acntFormDirty = true; });
    acntSaveForm.addEventListener('submit', function () {
        acntFormDirty = false;
        var btn = document.getElementById('acntSaveBtn');
        var label = document.getElementById('acntSaveLabel');
        btn.disabled = true;
        label.textContent = 'กำลังบันทึก...';
    });
}

var acntCloseForm = document.getElementById('acntCloseForm');
if (acntCloseForm) {
    acntCloseForm.addEventListener('submit', function (e) {
        e.preventDefault();
        if (acntFormDirty) {
            pmAlert('คุณมีผลการตรวจนับที่แก้ไขแล้วยังไม่ได้กด "บันทึกผลนับ" กรุณาบันทึกผลนับก่อนปิดรอบ', 'warning', 'ยังไม่ได้บันทึกผลนับ');
            return;
        }
        pmConfirm('ยืนยันปิดรอบตรวจนับ? ปิดแล้วแก้ไขผลนับเพิ่มไม่ได้', {
            title: 'ยืนยันปิดรอบตรวจนับ',
            confirmText: 'ปิดรอบ',
            danger: true
        }).then(function (ok) {
            if (!ok) return;
            var btn = document.getElementById('acntCloseBtn');
            var label = document.getElementById('acntCloseLabel');
            btn.disabled = true;
            label.textContent = 'กำลังปิดรอบ...';
            acntCloseForm.submit();
        });
    });
}
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
