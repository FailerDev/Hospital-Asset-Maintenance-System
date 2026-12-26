<?php
// public/pm/asset/count.php — เริ่มรอบตรวจนับครุภัณฑ์ประจำปี + สแกน QR ตรวจนับไว (C02 + Wave 2 Upgrade)
//
// โครงสร้างสำคัญที่ต้องรักษาไว้เสมอ:
// 1. การตรวจนับครุภัณฑ์เป็นรายงานสถานภาพ (audit snapshot) ไม่ปรับแก้ตาราง assets โดยตรง
//    หากพบรายการย้ายที่ตั้งหลังปิดรอบ ให้ส่งต่อเข้าใบโอนย้ายครุภัณฑ์ (อค.) ที่หน้า count_view.php
// 2. โหลดข้อมูลและตั้ง http_response_code(404) ทั้งหมดก่อน include header.php เสมอ
// 3. ดัก catch (PDOException) ก่อน catch (InvalidArgumentException | RuntimeException) ทุกจุด
$pageTitle = 'ตรวจนับครุภัณฑ์ประจำปี';
require __DIR__ . '/../../../src/init.php';

requirePermission('asset.count.manage');

require_once __DIR__ . '/../../../src/modules/assets/counts.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

$foundStatusLabels = [
    'found'     => 'พบตรงตามทะเบียน',
    'moved'     => 'พบแต่ย้ายที่ตั้ง',
    'not_found' => 'ไม่พบ',
    'damaged'   => 'พบแต่ชำรุด',
];

$legacyCategoryLabels = [
    'computer'       => 'คอมพิวเตอร์และอุปกรณ์ IT',
    'medical'        => 'เครื่องมือแพทย์',
    'office'         => 'ครุภัณฑ์สำนักงาน',
    'furniture'      => 'ครุภัณฑ์งานบ้าน/เฟอร์นิเจอร์',
    'electrical'     => 'เครื่องใช้ไฟฟ้า/งานช่าง',
    'vehicle'        => 'ยานพาหนะและขนส่ง',
    'communication'  => 'สื่อสารและโสตทัศนูปกรณ์',
    'building_equip' => 'ครุภัณฑ์อาคาร/ระบบประกอบอาคาร',
    'other'          => 'ครุภัณฑ์อื่นๆ',
];

$countId = isset($_GET['count_id']) ? (int)$_GET['count_id'] : 0;

$error   = null;
$success = $_SESSION['pm_asset_count_success'] ?? null;
unset($_SESSION['pm_asset_count_success']);

// ---------------------------------------------------------------------------
// ประมวลผล POST ทั้งสามชนิด (เริ่มรอบใหม่ / บันทึกผลนับ / ปิดรอบ)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        if ($action !== 'start') {
            $countId = (int)($_POST['count_id'] ?? 0);
        }
    } elseif ($action === 'start') {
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
            error_log('count.php (start): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('count.php (start): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    } elseif ($action === 'record') {
        $countId    = (int)($_POST['count_id'] ?? 0);
        $rawStatus  = $_POST['found_status'] ?? [];
        $rawLoc     = $_POST['actual_location'] ?? [];
        $rawNote    = $_POST['note'] ?? [];
        $savedCount = 0;
        $rowErrors  = [];

        if (is_array($rawStatus)) {
            foreach ($rawStatus as $itemId => $statusVal) {
                $statusVal = trim((string)$statusVal);
                if ($statusVal === '') {
                    continue;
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
            $error = "บันทึกผลนับสำเร็จ {$savedCount} แถว แต่มีข้อผิดพลาด " . count($rowErrors) . " แถว: "
                . implode(' / ', $rowErrors);
        } else {
            $_SESSION['pm_asset_count_success'] = $savedCount > 0
                ? "บันทึกผลตรวจนับเรียบร้อยแล้ว ({$savedCount} รายการ)"
                : 'ยังไม่มีรายการที่เลือกสถานะเพื่อบันทึก';
            header('Location: ' . publicUrl('pm/asset/count?count_id=' . $countId));
            exit;
        }
    } elseif ($action === 'finalize') {
        requirePermission('asset.count.manage');
        $countId = (int)($_POST['count_id'] ?? 0);
        try {
            $finRes = finalizeAssetCount($countId, $userId);

            $_SESSION['pm_asset_count_view_success'] = 'ปิดรอบตรวจนับเรียบร้อยแล้ว (เลขที่เอกสาร ' . $finRes['doc_no'] . ')';
            header('Location: ' . publicUrl('pm/asset/count_view?id=' . $countId));
            exit;
        } catch (PDOException $e) {
            error_log('count.php (finalize): ' . $e->getMessage());
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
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
// โหลดข้อมูล + ตั้ง http_response_code() ก่อน include header.php เสมอ
// =============================================================================
$count           = null;
$loadError       = null;
$assetsAll       = [];
$departments     = [];
$assetCategories = [];
$countList       = [];
$listError       = null;
$itemMetaByAsset = [];
$canManage       = can('asset.count.manage');

if ($countId <= 0) {
    try {
        $countList = assetCountList();
    } catch (PDOException $e) {
        error_log('count.php (load count list): ' . $e->getMessage());
        $listError = 'ไม่สามารถโหลดรายการรอบตรวจนับที่มีอยู่ได้ในขณะนี้';
    }

    try {
        $departments = $pdo->query("SELECT id, name FROM `departments` ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('count.php (load departments): ' . $e->getMessage());
    }

    try {
        $assetCategories = $pdo->query(
            "SELECT id, code, name_th FROM `asset_categories` WHERE is_active = 1 ORDER BY sort_order, id"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('count.php (load categories): ' . $e->getMessage());
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT a.id, a.asset_code, a.name, a.location, a.category, a.category_id,
                    a.department_id, a.serial_number, a.status,
                    d.name AS department_name, ac.name_th AS category_name
             FROM `assets` a
             LEFT JOIN `departments` d ON d.id = a.department_id
             LEFT JOIN `asset_categories` ac ON ac.id = a.category_id
             WHERE a.status != 'จำหน่าย' AND a.deleted_at IS NULL
             ORDER BY a.asset_code"
        );
        $stmt->execute();
        $assetsAll = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('count.php (load assets): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดทะเบียนครุภัณฑ์ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }
} else {
    try {
        $count = assetCountGet($countId);
    } catch (PDOException $e) {
        error_log('count.php (load count): ' . $e->getMessage());
        $loadError = 'ไม่สามารถโหลดรอบตรวจนับนี้ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
    }

    if ($loadError === null && $count === null) {
        http_response_code(404);
    }

    // โหลด serial_number และชื่อหน่วยงานตามทะเบียนแบบ batch query เดียว (Zero N+1) เพื่อรองรับสแกน QR / S/N
    if ($count !== null && !empty($count['items'])) {
        $aIds = array_values(array_unique(array_filter(array_map(fn($r) => (int)($r['asset_id'] ?? 0), $count['items']))));
        if ($aIds) {
            try {
                $in = implode(',', array_fill(0, count($aIds), '?'));
                $metaStmt = $pdo->prepare(
                    "SELECT a.id, a.serial_number, d.name AS department_name
                     FROM `assets` a
                     LEFT JOIN `departments` d ON d.id = a.department_id
                     WHERE a.id IN ({$in})"
                );
                $metaStmt->execute($aIds);
                foreach ($metaStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                    $itemMetaByAsset[(int)$mr['id']] = $mr;
                }
            } catch (PDOException $e) {
                error_log('count.php (load item meta): ' . $e->getMessage());
            }
        }
    }
}

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .acnt-scan-bar {
        position: sticky;
        top: 0.5rem;
        z-index: 30;
        border: 1.5px solid var(--brand-line, #99f6e4);
        box-shadow: 0 8px 24px -12px rgba(15, 23, 42, 0.18);
    }
    .acnt-row-flash {
        animation: acntHighlightPulse 2.2s ease-out;
    }
    @keyframes acntHighlightPulse {
        0%   { background-color: rgba(13, 148, 136, 0.24); }
        100% { background-color: transparent; }
    }
    .acnt-filter-pill {
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
        padding: 0.32rem 0.72rem;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 600;
        border: 1px solid var(--line, #e2e8f0);
        background: var(--surface, #fff);
        color: var(--ink-muted, #475569);
        cursor: pointer;
        transition: all .15s ease;
    }
    .acnt-filter-pill.is-active {
        background: var(--brand-soft, #f0fdfa);
        border-color: var(--brand, #0d9488);
        color: var(--brand-ink, #0f766e);
    }
</style>

<?php if ($countId <= 0): ?>
<!-- =====================================================================
     โหมดที่ 1: เริ่มรอบตรวจนับใหม่ — Scope Presets (ทั้ง รพ. / ตามแผนก / ตามหมวด)
     ===================================================================== -->
<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ทะเบียนครุภัณฑ์', 'href' => publicUrl('asset_list')],
        ['label' => 'ตรวจนับครุภัณฑ์ประจำปี'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ตรวจนับครุภัณฑ์ประจำปี (สตง. / ระเบียบพัสดุ ข้อ 206)</h2>
            <p class="text-sm fl-t-sub mt-0.5">เลือกขอบเขตทั้งโรงพยาบาล ตามแผนก หรือตามหมวดครุภัณฑ์ ระบบจะสแนปช็อตที่ตั้งและผู้รับผิดชอบไว้เปรียบเทียบกับผลเดินตรวจจริง</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="<?php echo h(publicUrl('pm/asset/transfer')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-right-left"></i> ใบโอนย้ายครุภัณฑ์ (อค.)
            </a>
            <a href="<?php echo h(publicUrl('asset_list')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> ทะเบียนครุภัณฑ์
            </a>
        </div>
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
            <p>เลือกขอบเขตครุภัณฑ์ด้านล่างเพื่อเริ่มรอบตรวจนับ</p>
        </div>
        <?php else: ?>
        <div class="fl-table-wrap" style="max-height: 22rem; overflow-y: auto;">
            <table class="fl-table min-w-[780px]">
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
                        <td><?php echo h($cl['creator_name'] ?? '-'); ?></td>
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
                                <i class="fa-solid fa-eye"></i> ดูผลตรวจนับ / โอนย้าย
                            </a>
                            <?php else: ?>
                            <a href="<?php echo h(publicUrl('pm/asset/count?count_id=' . (int)$cl['id'])); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                                <i class="fa-solid fa-qrcode"></i> สแกน / กรอกผลต่อ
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
    <!-- ============= ฟอร์มเริ่มรอบใหม่ — Scope Presets + ตารางเลือกครุภัณฑ์ ============= -->
    <form method="POST" id="acntStartForm" action="<?php echo h(publicUrl('pm/asset/count')); ?>" class="space-y-5">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="start">

        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-3">
                <h3>
                    <i class="fa-solid fa-layer-group fl-t-brand"></i>
                    กำหนดขอบเขตรอบตรวจนับ (ทั้งหมด <?php echo count($assetsAll); ?> ชิ้น)
                    <span id="acntSelectedBadge" class="fl-status fl-tone-info ml-2">เลือกแล้ว 0 รายการ</span>
                </h3>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" id="acntPresetAllBtn" class="cc-btn cc-btn-primary cc-btn-sm">
                        <i class="fa-solid fa-hospital"></i> เลือกทั้งโรงพยาบาล (<?php echo count($assetsAll); ?>)
                    </button>
                    <button type="button" id="acntClearSelectionBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-eraser"></i> ล้างที่เลือกทั้งหมด
                    </button>
                </div>
            </div>

            <!-- แถบ Scope Presets: แผนก / หมวดครุภัณฑ์ / ค้นหาด่วน -->
            <div class="fl-box-body border-b border-slate-200/80 grid grid-cols-1 md:grid-cols-3 gap-3 bg-slate-50/60">
                <div class="fl-field">
                    <label class="cc-label" for="acntScopeDept"><i class="fa-solid fa-building-user fl-t-sub"></i> ขอบเขตตามแผนก / หน่วยงาน</label>
                    <div class="flex items-center gap-2">
                        <select id="acntScopeDept" class="cc-select flex-1">
                            <option value="">-- ทุกแผนก --</option>
                            <option value="__none__">ยังไม่ระบุแผนก</option>
                            <?php foreach ($departments as $dept): ?>
                            <option value="<?php echo (int)$dept['id']; ?>"><?php echo h($dept['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="button" id="acntCheckDeptBtn" class="cc-btn cc-btn-ghost cc-btn-sm whitespace-nowrap" title="ติ๊กเลือกครุภัณฑ์เฉพาะแผนกที่เลือก">
                            <i class="fa-solid fa-square-check"></i> เลือกแผนกนี้
                        </button>
                    </div>
                </div>

                <div class="fl-field">
                    <label class="cc-label" for="acntScopeCat"><i class="fa-solid fa-tags fl-t-sub"></i> ขอบเขตตามหมวดครุภัณฑ์</label>
                    <div class="flex items-center gap-2">
                        <select id="acntScopeCat" class="cc-select flex-1">
                            <option value="">-- ทุกหมวดครุภัณฑ์ --</option>
                            <?php if (!empty($assetCategories)): ?>
                                <?php foreach ($assetCategories as $cat): ?>
                                <option value="cid:<?php echo (int)$cat['id']; ?>"><?php echo h($cat['name_th']); ?></option>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <?php foreach ($legacyCategoryLabels as $lKey => $lLabel): ?>
                                <option value="leg:<?php echo h($lKey); ?>"><?php echo h($lLabel); ?></option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                        <button type="button" id="acntCheckCatBtn" class="cc-btn cc-btn-ghost cc-btn-sm whitespace-nowrap" title="ติ๊กเลือกครุภัณฑ์เฉพาะหมวดที่เลือก">
                            <i class="fa-solid fa-square-check"></i> เลือกหมวดนี้
                        </button>
                    </div>
                </div>

                <div class="fl-field">
                    <label class="cc-label" for="acntQuickFilter"><i class="fa-solid fa-magnifying-glass fl-t-sub"></i> ค้นหารหัส / ชื่อ / S/N / ที่ตั้ง</label>
                    <div class="flex items-center gap-3">
                        <input type="text" id="acntQuickFilter" class="cc-input flex-1" placeholder="พิมพ์ค้นหาในตาราง...">
                        <label class="text-xs fl-t-sub flex items-center gap-1.5 whitespace-nowrap cursor-pointer">
                            <input type="checkbox" id="acntSelectAll"> เลือกที่แสดง (<span id="acntVisibleCount" class="pm-num"><?php echo count($assetsAll); ?></span>)
                        </label>
                    </div>
                </div>
            </div>

            <div class="fl-table-wrap" style="max-height: 30rem; overflow-y: auto;">
                <table class="fl-table min-w-[820px]">
                    <thead>
                        <tr>
                            <th style="width:3rem;">&nbsp;</th>
                            <th>เลขครุภัณฑ์</th>
                            <th>ชื่อครุภัณฑ์</th>
                            <th>หมวดครุภัณฑ์</th>
                            <th>แผนก / ที่ตั้งตามทะเบียน</th>
                        </tr>
                    </thead>
                    <tbody id="acntAssetRows">
                        <?php foreach ($assetsAll as $a):
                            $deptVal = !empty($a['department_id']) ? (string)(int)$a['department_id'] : '__none__';
                            $catIdVal = !empty($a['category_id']) ? (string)(int)$a['category_id'] : '';
                            $catLegVal = (string)($a['category'] ?? '');
                            $catDisplay = $a['category_name'] ?? ($legacyCategoryLabels[$catLegVal] ?? ($catLegVal !== '' ? $catLegVal : '-'));
                            $deptLocDisplay = trim(($a['department_name'] ?? '') . (!empty($a['location']) ? (' / ' . $a['location']) : ''), ' /');
                            $searchHay = mb_strtolower(
                                $a['asset_code'] . ' ' . $a['name'] . ' ' .
                                ($a['serial_number'] ?? '') . ' ' .
                                ($a['department_name'] ?? '') . ' ' .
                                ($a['location'] ?? '') . ' ' . $catDisplay
                            );
                        ?>
                        <tr data-dept="<?php echo h($deptVal); ?>"
                            data-cat-id="<?php echo h($catIdVal); ?>"
                            data-cat-leg="<?php echo h($catLegVal); ?>"
                            data-search="<?php echo h($searchHay); ?>">
                            <td>
                                <input type="checkbox" class="acnt-asset-checkbox" name="asset_ids[]" value="<?php echo (int)$a['id']; ?>">
                            </td>
                            <td class="font-semibold fl-t-strong pm-num">
                                <?php echo h($a['asset_code']); ?>
                                <?php if (!empty($a['serial_number'])): ?>
                                <div class="text-xs fl-t-sub font-normal">S/N: <?php echo h($a['serial_number']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?php echo h($a['name']); ?></td>
                            <td class="text-xs fl-t-sub"><?php echo h($catDisplay); ?></td>
                            <td><?php echo h($deptLocDisplay !== '' ? $deptLocDisplay : '-'); ?></td>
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
                    <label class="cc-label" for="acntNote">ชื่อรอบ / หมายเหตุขอบเขตการตรวจนับ</label>
                    <input type="text" id="acntNote" name="note" class="cc-input" maxlength="500"
                           placeholder="เช่น ตรวจนับครุภัณฑ์ประจำปีงบประมาณ พ.ศ. 2569 (ทั้งโรงพยาบาล หรือ เฉพาะห้องฉุกเฉิน)">
                </div>
            </div>
        </section>

        <div class="flex items-center gap-3">
            <button type="submit" id="acntStartBtn" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-clipboard-check"></i>
                <span id="acntStartLabel">เริ่มรอบตรวจนับครุภัณฑ์</span>
            </button>
        </div>
    </form>
    <?php endif; ?>
</div>
<script>
(function () {
    var rows = Array.prototype.slice.call(document.querySelectorAll('#acntAssetRows tr'));
    var quickInput = document.getElementById('acntQuickFilter');
    var deptSelect = document.getElementById('acntScopeDept');
    var catSelect = document.getElementById('acntScopeCat');
    var selectAllCb = document.getElementById('acntSelectAll');
    var visibleCountEl = document.getElementById('acntVisibleCount');
    var noteInput = document.getElementById('acntNote');

    function updateSelectedBadge() {
        var badge = document.getElementById('acntSelectedBadge');
        if (!badge) return;
        var count = document.querySelectorAll('.acnt-asset-checkbox:checked').length;
        badge.textContent = 'เลือกแล้ว ' + count + ' รายการ';
    }

    function applyRowFilters() {
        var q = quickInput ? quickInput.value.trim().toLowerCase() : '';
        var dept = deptSelect ? deptSelect.value : '';
        var cat = catSelect ? catSelect.value : '';
        var visible = 0;
        var allVisibleChecked = true;

        rows.forEach(function (row) {
            var matchQ = (q === '' || (row.getAttribute('data-search') || '').indexOf(q) !== -1);
            var matchDept = (dept === '' || row.getAttribute('data-dept') === dept);
            var matchCat = true;
            if (cat.indexOf('cid:') === 0) {
                matchCat = (row.getAttribute('data-cat-id') === cat.slice(4));
            } else if (cat.indexOf('leg:') === 0) {
                matchCat = (row.getAttribute('data-cat-leg') === cat.slice(4));
            }

            var show = matchQ && matchDept && matchCat;
            row.style.display = show ? '' : 'none';
            if (show) {
                visible++;
                var cb = row.querySelector('.acnt-asset-checkbox');
                if (cb && !cb.checked) {
                    allVisibleChecked = false;
                }
            }
        });

        if (visibleCountEl) visibleCountEl.textContent = String(visible);
        if (selectAllCb) selectAllCb.checked = (visible > 0 && allVisibleChecked);
    }

    if (quickInput) quickInput.addEventListener('input', applyRowFilters);
    if (deptSelect) deptSelect.addEventListener('change', applyRowFilters);
    if (catSelect) catSelect.addEventListener('change', applyRowFilters);

    if (selectAllCb) {
        selectAllCb.addEventListener('change', function () {
            rows.forEach(function (row) {
                if (row.style.display === 'none') return;
                var cb = row.querySelector('.acnt-asset-checkbox');
                if (cb) cb.checked = selectAllCb.checked;
            });
            updateSelectedBadge();
        });
    }

    var presetAllBtn = document.getElementById('acntPresetAllBtn');
    if (presetAllBtn) {
        presetAllBtn.addEventListener('click', function () {
            if (deptSelect) deptSelect.value = '';
            if (catSelect) catSelect.value = '';
            if (quickInput) quickInput.value = '';
            rows.forEach(function (row) {
                row.style.display = '';
                var cb = row.querySelector('.acnt-asset-checkbox');
                if (cb) cb.checked = true;
            });
            if (noteInput && noteInput.value.trim() === '') {
                noteInput.value = 'ตรวจนับครุภัณฑ์ประจำปี (ทั้งโรงพยาบาล)';
            }
            applyRowFilters();
            updateSelectedBadge();
        });
    }

    var clearBtn = document.getElementById('acntClearSelectionBtn');
    if (clearBtn) {
        clearBtn.addEventListener('click', function () {
            rows.forEach(function (row) {
                var cb = row.querySelector('.acnt-asset-checkbox');
                if (cb) cb.checked = false;
            });
            applyRowFilters();
            updateSelectedBadge();
        });
    }

    var checkDeptBtn = document.getElementById('acntCheckDeptBtn');
    if (checkDeptBtn && deptSelect) {
        checkDeptBtn.addEventListener('click', function () {
            if (deptSelect.value === '') {
                pmAlert('กรุณาเลือกแผนกจากรายการก่อนกด "เลือกแผนกนี้"', 'info', 'เลือกขอบเขตแผนก');
                return;
            }
            applyRowFilters();
            rows.forEach(function (row) {
                var cb = row.querySelector('.acnt-asset-checkbox');
                if (!cb) return;
                if (row.style.display !== 'none') {
                    cb.checked = true;
                }
            });
            if (noteInput && noteInput.value.trim() === '') {
                var optText = deptSelect.options[deptSelect.selectedIndex].text;
                noteInput.value = 'ตรวจนับครุภัณฑ์ตามหน่วยงาน: ' + optText;
            }
            applyRowFilters();
            updateSelectedBadge();
        });
    }

    var checkCatBtn = document.getElementById('acntCheckCatBtn');
    if (checkCatBtn && catSelect) {
        checkCatBtn.addEventListener('click', function () {
            if (catSelect.value === '') {
                pmAlert('กรุณาเลือกหมวดครุภัณฑ์จากรายการก่อนกด "เลือกหมวดนี้"', 'info', 'เลือกขอบเขตหมวด');
                return;
            }
            applyRowFilters();
            rows.forEach(function (row) {
                var cb = row.querySelector('.acnt-asset-checkbox');
                if (!cb) return;
                if (row.style.display !== 'none') {
                    cb.checked = true;
                }
            });
            if (noteInput && noteInput.value.trim() === '') {
                var optText = catSelect.options[catSelect.selectedIndex].text;
                noteInput.value = 'ตรวจนับครุภัณฑ์เฉพาะหมวด: ' + optText;
            }
            applyRowFilters();
            updateSelectedBadge();
        });
    }

    document.querySelectorAll('.acnt-asset-checkbox').forEach(function (cb) {
        cb.addEventListener('change', function () {
            updateSelectedBadge();
            applyRowFilters();
        });
    });

    var startForm = document.getElementById('acntStartForm');
    if (startForm) {
        startForm.addEventListener('submit', function (e) {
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
})();
</script>

<?php else: ?>
<!-- =====================================================================
     โหมดที่ 2: สแกน QR / USB Barcode ตรวจนับไว + กรอกผลนับของรอบเดียว
     ===================================================================== -->
<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ตรวจนับครุภัณฑ์ประจำปี', 'href' => publicUrl('pm/asset/count')],
        ['label' => 'รอบ #' . (int)$countId],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">สแกนและบันทึกผลตรวจนับครุภัณฑ์ (รอบ #<?php echo (int)$countId; ?>)</h2>
            <p class="text-sm fl-t-sub mt-0.5">สแกนสติกเกอร์ QR ด้วยกล้องมือถือหรือเครื่องอ่านบาร์โค้ด USB เพื่อตัดตรวจรายการแบบต่อเนื่อง แล้วกดบันทึกผลนับ</p>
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
                <p>ไม่สามารถแก้ไขผลนับเพิ่มเติมได้ สามารถเปิดดูรายงานสรุปและสร้างใบโอนย้ายครุภัณฑ์ที่พบย้ายที่ตั้งได้จากหน้าดูผล</p>
                <a href="<?php echo h(publicUrl('pm/asset/count_view?id=' . (int)$count['id'])); ?>" class="cc-btn cc-btn-primary mt-2">
                    <i class="fa-solid fa-eye"></i> ดูผลตรวจนับรอบนี้
                </a>
            </div>
        </section>
    <?php else:
        $totalCountItems = count($count['items']);
        $pendingCount = 0;
        foreach ($count['items'] as $ci) {
            if ($ci['found_status'] === 'pending') {
                $pendingCount++;
            }
        }
        $recordedCount = $totalCountItems - $pendingCount;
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
            <div class="flex flex-wrap items-center gap-2">
                <span id="acntLiveProgressBadge" class="fl-status fl-tone-info pm-num">
                    <i class="fa-solid fa-chart-pie"></i>
                    กรอกแล้ว <?php echo $recordedCount; ?> / <?php echo $totalCountItems; ?> ชิ้น
                </span>
                <span class="fl-status fl-tone-warn">
                    <i class="fa-solid fa-pen"></i> ร่าง — ยังกรอกผลอยู่
                </span>
            </div>
        </div>
        <div class="fl-box-body">
            <dl class="fl-details">
                <div>
                    <dt>วันที่ตรวจนับ</dt>
                    <dd class="pm-num"><?php echo h(thaiDate($count['count_date'], false)); ?></dd>
                </div>
                <div>
                    <dt>หมายเหตุ / ขอบเขต</dt>
                    <dd><?php echo h($count['note'] ?? '-'); ?></dd>
                </div>
                <div>
                    <dt>ความคืบหน้าในฐานข้อมูล</dt>
                    <dd class="pm-num"><?php echo $recordedCount; ?> / <?php echo $totalCountItems; ?> ชิ้น (รอตรวจ <?php echo $pendingCount; ?>)</dd>
                </div>
            </dl>
        </div>
    </section>

    <!-- ============= แถบสแกน QR / USB Fast-Count Bar (Sticky) ============= -->
    <section class="fl-box acnt-scan-bar">
        <div class="fl-box-body space-y-3">
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-3 items-end">
                <div class="lg:col-span-5 fl-field">
                    <label class="cc-label" for="acntQrScanInput">
                        <i class="fa-solid fa-qrcode fl-t-brand"></i> สแกน QR / ยิงบาร์โค้ด USB / พิมพ์เลขครุภัณฑ์หรือ S/N
                    </label>
                    <div class="flex items-center gap-2">
                        <input type="text" id="acntQrScanInput" class="cc-input pm-num flex-1"
                               autocomplete="off"
                               placeholder="สแกนสติกเกอร์ QR หรือพิมพ์รหัสครุภัณฑ์ / S/N แล้วกด Enter...">
                        <button type="button" id="acntQrMatchBtn" class="cc-btn cc-btn-primary whitespace-nowrap">
                            <i class="fa-solid fa-bolt"></i> ตัดตรวจ
                        </button>
                    </div>
                </div>

                <div class="lg:col-span-3 fl-field">
                    <label class="cc-label" for="acntScanDefaultStatus">สถานะเมื่อสแกนพบ</label>
                    <select id="acntScanDefaultStatus" class="cc-select">
                        <option value="found">พบตรงตามทะเบียน</option>
                        <option value="moved">พบแต่ย้ายที่ตั้ง</option>
                        <option value="damaged">พบแต่ชำรุด</option>
                    </select>
                </div>

                <div class="lg:col-span-2 fl-field">
                    <label class="cc-label" for="acntWalkLocation">จุดที่กำลังเดินตรวจ (ถ้าย้าย)</label>
                    <input type="text" id="acntWalkLocation" class="cc-input" maxlength="255"
                           placeholder="เช่น ห้อง ER ชั้น 1">
                </div>

                <div class="lg:col-span-2 flex items-center gap-2">
                    <button type="button" id="acntOpenCameraBtn" class="cc-btn cc-btn-ghost w-full justify-center">
                        <i class="fa-solid fa-camera"></i> เปิดกล้องสแกน QR
                    </button>
                </div>
            </div>

            <!-- แถบแจ้งผลสแกนล่าสุด + ปุ่มสลับสถานะด่วนของชิ้นที่เพิ่งสแกน -->
            <div id="acntScanFeedback" class="hidden rounded-lg border border-teal-200 bg-teal-50/70 px-3.5 py-2.5 text-sm">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                    <div id="acntScanFeedbackText" class="fl-t-strong"></div>
                    <div id="acntScanQuickActions" class="flex flex-wrap items-center gap-1.5">
                        <button type="button" data-set-status="found" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-circle-check text-emerald-600"></i> พบตามทะเบียน
                        </button>
                        <button type="button" data-set-status="moved" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-truck-fast text-amber-600"></i> ย้ายที่ตั้ง
                        </button>
                        <button type="button" data-set-status="damaged" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-screwdriver-wrench text-rose-600"></i> พบแต่ชำรุด
                        </button>
                        <button type="button" id="acntJumpRowBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-arrow-down-short-wide"></i> เลื่อนดูแถว
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ============= ฟอร์มกรอกผลนับ ============= -->
    <form method="POST" id="acntSaveForm" action="<?php echo h(publicUrl('pm/asset/count')); ?>" class="space-y-5">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="record">
        <input type="hidden" name="count_id" value="<?php echo (int)$count['id']; ?>">

        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-3">
                <h3><i class="fa-solid fa-list-check fl-t-brand"></i> รายการครุภัณฑ์ในรอบตรวจนับ (<?php echo $totalCountItems; ?>)</h3>
                <div class="flex flex-wrap items-center gap-2">
                    <input type="text" id="acntRecordFilter" class="cc-input" placeholder="ค้นหารหัส/ชื่อ/S/N/ที่ตั้ง..." style="width:15rem;max-width:100%;">
                    <button type="button" id="acntMarkAllFound" class="cc-btn cc-btn-ghost cc-btn-sm" title="เลือก 'พบตรงตามทะเบียน' ให้เฉพาะแถวที่แสดงอยู่และยังไม่กรอกผล">
                        <i class="fa-solid fa-check-double"></i> ติ๊กพบทั้งหมด (เฉพาะที่ยังไม่กรอก)
                    </button>
                    <button type="submit" class="cc-btn cc-btn-primary cc-btn-sm">
                        <i class="fa-solid fa-floppy-disk"></i> บันทึกผลนับ
                    </button>
                </div>
            </div>

            <!-- ตัวกรองสถานะด่วน -->
            <div class="px-4 py-2.5 border-b border-slate-200/80 flex flex-wrap items-center gap-2 bg-slate-50/50">
                <button type="button" class="acnt-filter-pill is-active" data-status-filter="all">
                    <i class="fa-solid fa-layer-group"></i> ทั้งหมด (<span id="acntCntAll" class="pm-num"><?php echo $totalCountItems; ?></span>)
                </button>
                <button type="button" class="acnt-filter-pill" data-status-filter="pending">
                    <i class="fa-solid fa-hourglass-half"></i> ยังไม่กรอกผล (<span id="acntCntPending" class="pm-num"><?php echo $pendingCount; ?></span>)
                </button>
                <button type="button" class="acnt-filter-pill" data-status-filter="found">
                    <i class="fa-solid fa-circle-check"></i> พบตรงตามทะเบียน (<span id="acntCntFound" class="pm-num">0</span>)
                </button>
                <button type="button" class="acnt-filter-pill" data-status-filter="moved">
                    <i class="fa-solid fa-truck-fast"></i> ย้ายที่ตั้ง (<span id="acntCntMoved" class="pm-num">0</span>)
                </button>
                <button type="button" class="acnt-filter-pill" data-status-filter="anomaly">
                    <i class="fa-solid fa-triangle-exclamation"></i> ไม่พบ / ชำรุด (<span id="acntCntAnomaly" class="pm-num">0</span>)
                </button>
            </div>

            <div class="fl-table-wrap">
                <table class="fl-table min-w-[1040px]">
                    <thead>
                        <tr>
                            <th>เลขครุภัณฑ์</th>
                            <th>ชื่อครุภัณฑ์</th>
                            <th>ที่ตั้งตามทะเบียน</th>
                            <th>สถานะที่ตรวจพบ</th>
                            <th>ที่ตั้งจริง (ถ้าย้าย)</th>
                            <th>หมายเหตุ</th>
                            <th>สถานะที่บันทึกแล้ว</th>
                        </tr>
                    </thead>
                    <tbody id="acntRecordRows">
                        <?php foreach ($count['items'] as $item):
                            $aid = (int)($item['asset_id'] ?? 0);
                            $metaRow = $itemMetaByAsset[$aid] ?? [];
                            $sn = trim((string)($metaRow['serial_number'] ?? ''));
                            $deptName = trim((string)($metaRow['department_name'] ?? ''));
                            $expLocDisplay = trim($deptName . (!empty($item['expected_location']) ? (' / ' . $item['expected_location']) : ''), ' /');
                            $searchStr = mb_strtolower(
                                $item['asset_code'] . ' ' . $item['asset_name'] . ' ' .
                                $sn . ' ' . $deptName . ' ' . ($item['expected_location'] ?? '')
                            );
                        ?>
                        <tr id="acntRowItem<?php echo (int)$item['id']; ?>"
                            data-item-id="<?php echo (int)$item['id']; ?>"
                            data-asset-id="<?php echo $aid; ?>"
                            data-asset-code="<?php echo h(mb_strtolower(trim((string)$item['asset_code']))); ?>"
                            data-asset-code-raw="<?php echo h($item['asset_code']); ?>"
                            data-asset-name="<?php echo h($item['asset_name']); ?>"
                            data-expected-loc="<?php echo h($expLocDisplay !== '' ? $expLocDisplay : '-'); ?>"
                            data-serial="<?php echo h(mb_strtolower($sn)); ?>"
                            data-search="<?php echo h($searchStr); ?>">
                            <td class="font-semibold fl-t-strong pm-num">
                                <?php echo h($item['asset_code']); ?>
                                <?php if ($sn !== ''): ?>
                                <div class="text-xs fl-t-sub font-normal">S/N: <?php echo h($sn); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?php echo h($item['asset_name']); ?></td>
                            <td><?php echo h($expLocDisplay !== '' ? $expLocDisplay : '-'); ?></td>
                            <td>
                                <select class="cc-select acnt-status-select" name="found_status[<?php echo (int)$item['id']; ?>]" style="min-width:10.5rem;">
                                    <option value="">-- ยังไม่กรอกผล --</option>
                                    <?php foreach ($foundStatusLabels as $val => $label): ?>
                                    <option value="<?php echo h($val); ?>" <?php echo ($item['found_status'] === $val) ? 'selected' : ''; ?>>
                                        <?php echo h($label); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <input type="text" class="cc-input acnt-loc-input" style="min-width:10rem;"
                                       name="actual_location[<?php echo (int)$item['id']; ?>]"
                                       placeholder="ระบุจุดที่พบจริง..."
                                       value="<?php echo h($item['actual_location'] ?? ''); ?>" maxlength="255">
                            </td>
                            <td>
                                <input type="text" class="cc-input acnt-note-input" style="min-width:10rem;"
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

        <?php echo renderFlash('info', 'สแกน QR หรือแก้ไขผลได้ต่อเนื่อง กด "บันทึกผลนับ" เป็นระยะเพื่อบันทึกลงฐานข้อมูล — ต้องกรอกและบันทึกครบทุกชิ้นก่อนจึงจะกดปิดรอบได้'); ?>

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
                <p class="text-sm font-bold fl-t-strong">ปิดรอบตรวจนับประจำปี</p>
                <p class="text-xs fl-t-sub mt-1">
                    ปิดรอบแล้วแก้ไขผลนับเพิ่มไม่ได้อีก ระบบจะออกเลขที่เอกสารตรวจนับ (ตน.) และเปิดปุ่มส่งต่อรายการที่ย้ายที่ตั้งเข้าใบโอนย้ายครุภัณฑ์ (อค.) ที่หน้าดูผล
                </p>
            </div>
            <form method="POST" id="acntCloseForm" action="<?php echo h(publicUrl('pm/asset/count')); ?>">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="finalize">
                <input type="hidden" name="count_id" value="<?php echo (int)$count['id']; ?>">
                <button type="submit" id="acntCloseBtn" class="cc-btn cc-btn-danger"
                        <?php echo $pendingCount > 0 ? 'disabled title="ต้องกรอกและบันทึกผลให้ครบทุกชิ้นก่อนปิดรอบ (เหลือ ' . $pendingCount . ' รายการ)"' : ''; ?>>
                    <i class="fa-solid fa-lock"></i>
                    <span id="acntCloseLabel">ปิดรอบตรวจนับ</span>
                </button>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <!-- ============= กล้องสแกน QR Modal (html5-qrcode) ============= -->
    <dialog id="acntQrModal" class="fl-modal">
        <div class="fl-modal-card pm-th" style="max-width: 28rem;">
            <div class="fl-modal-head">
                <h3 class="font-bold fl-t-strong"><i class="fa-solid fa-camera fl-t-brand"></i> สแกนสติกเกอร์ QR ครุภัณฑ์</h3>
                <button type="button" id="acntCloseCameraBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            <div class="fl-modal-body space-y-3">
                <div id="acntQrReaderBox" class="rounded-lg overflow-hidden bg-slate-900 min-h-[240px]"></div>
                <p id="acntCameraHint" class="text-xs fl-t-sub text-center">
                    ส่องกล้องไปที่สติกเกอร์ QR ของครุภัณฑ์ ระบบจะตัดตรวจต่อเนื่องอัตโนมัติโดยไม่ต้องปิดกล้อง
                </p>
            </div>
        </div>
    </dialog>

    <?php endif; ?>
</div>
<script src="<?php echo h(publicUrl('assets/js/html5-qrcode.min.js')); ?>"></script>
<script>
(function () {
    var recordRows = Array.prototype.slice.call(document.querySelectorAll('#acntRecordRows tr'));
    if (!recordRows.length) return;

    var acntFormDirty = false;
    var activeStatusFilter = 'all';
    var lastMatchedRow = null;

    var byAssetId = {};
    var byAssetCode = {};
    var bySerial = {};

    recordRows.forEach(function (row) {
        var aid = row.getAttribute('data-asset-id');
        var code = row.getAttribute('data-asset-code');
        var sn = row.getAttribute('data-serial');
        if (aid && aid !== '0') byAssetId[aid] = row;
        if (code) byAssetCode[code] = row;
        if (sn) bySerial[sn] = row;
    });

    function updateLiveCounts() {
        var total = recordRows.length;
        var pending = 0, found = 0, moved = 0, anomaly = 0;
        recordRows.forEach(function (row) {
            var sel = row.querySelector('.acnt-status-select');
            var val = sel ? sel.value : '';
            if (val === '') pending++;
            else if (val === 'found') found++;
            else if (val === 'moved') moved++;
            else if (val === 'not_found' || val === 'damaged') anomaly++;
        });
        var done = total - pending;
        var badge = document.getElementById('acntLiveProgressBadge');
        if (badge) {
            badge.innerHTML = '<i class="fa-solid fa-chart-pie"></i> กรอกแล้ว ' + done + ' / ' + total + ' ชิ้น' + (acntFormDirty ? ' (ยังไม่บันทึก)' : '');
        }
        var elAll = document.getElementById('acntCntAll');
        var elPen = document.getElementById('acntCntPending');
        var elFnd = document.getElementById('acntCntFound');
        var elMov = document.getElementById('acntCntMoved');
        var elAno = document.getElementById('acntCntAnomaly');
        if (elAll) elAll.textContent = String(total);
        if (elPen) elPen.textContent = String(pending);
        if (elFnd) elFnd.textContent = String(found);
        if (elMov) elMov.textContent = String(moved);
        if (elAno) elAno.textContent = String(anomaly);
    }

    function applyRecordFilter() {
        var filterEl = document.getElementById('acntRecordFilter');
        var q = filterEl ? filterEl.value.trim().toLowerCase() : '';
        recordRows.forEach(function (row) {
            var hay = row.getAttribute('data-search') || '';
            var matchQ = (q === '' || hay.indexOf(q) !== -1);
            var sel = row.querySelector('.acnt-status-select');
            var val = sel ? sel.value : '';
            var matchSt = true;
            if (activeStatusFilter === 'pending') matchSt = (val === '');
            else if (activeStatusFilter === 'found') matchSt = (val === 'found');
            else if (activeStatusFilter === 'moved') matchSt = (val === 'moved');
            else if (activeStatusFilter === 'anomaly') matchSt = (val === 'not_found' || val === 'damaged');
            row.style.display = (matchQ && matchSt) ? '' : 'none';
        });
    }

    document.querySelectorAll('.acnt-filter-pill').forEach(function (pill) {
        pill.addEventListener('click', function () {
            document.querySelectorAll('.acnt-filter-pill').forEach(function (p) { p.classList.remove('is-active'); });
            pill.classList.add('is-active');
            activeStatusFilter = pill.getAttribute('data-status-filter') || 'all';
            applyRecordFilter();
        });
    });

    var recordFilter = document.getElementById('acntRecordFilter');
    if (recordFilter) {
        recordFilter.addEventListener('input', applyRecordFilter);
    }

    // แยกค่าจากข้อความที่สแกนได้ (รองรับ URL ?asset_id=123, ?id=123, เลขครุภัณฑ์ตรง, S/N ตรง)
    function resolveScannedRow(rawText) {
        var clean = (rawText || '').trim();
        if (!clean) return null;

        var mAssetId = clean.match(/[?&](?:asset_id|id)=(\d+)(?:&|#|$)/i);
        if (mAssetId && byAssetId[mAssetId[1]]) {
            return byAssetId[mAssetId[1]];
        }

        var mCodeParam = clean.match(/[?&](?:code|asset_code)=([^&#]+)/i);
        if (mCodeParam) {
            try {
                var dec = decodeURIComponent(mCodeParam[1]).trim().toLowerCase();
                if (byAssetCode[dec]) return byAssetCode[dec];
            } catch (e) {}
        }

        var lower = clean.toLowerCase();
        if (byAssetCode[lower]) return byAssetCode[lower];
        if (bySerial[lower]) return bySerial[lower];
        if (/^\d+$/.test(lower) && byAssetId[lower]) return byAssetId[lower];

        return null;
    }

    var feedbackBox = document.getElementById('acntScanFeedback');
    var feedbackText = document.getElementById('acntScanFeedbackText');
    var quickActions = document.getElementById('acntScanQuickActions');

    function showScanFeedback(tone, htmlMsg, hasActions) {
        if (!feedbackBox || !feedbackText) return;
        feedbackBox.classList.remove('hidden', 'border-teal-200', 'bg-teal-50/70', 'border-rose-200', 'bg-rose-50/80');
        if (tone === 'bad') {
            feedbackBox.classList.add('border-rose-200', 'bg-rose-50/80');
        } else {
            feedbackBox.classList.add('border-teal-200', 'bg-teal-50/70');
        }
        feedbackText.innerHTML = htmlMsg;
        if (quickActions) {
            quickActions.style.display = hasActions ? 'flex' : 'none';
        }
    }

    function applyScanToRow(row, chosenStatus) {
        lastMatchedRow = row;
        var sel = row.querySelector('.acnt-status-select');
        var locInput = row.querySelector('.acnt-loc-input');
        var walkLoc = document.getElementById('acntWalkLocation');
        if (sel) {
            sel.value = chosenStatus;
            acntFormDirty = true;
        }
        if (chosenStatus === 'moved' && locInput && walkLoc && walkLoc.value.trim() !== '' && locInput.value.trim() === '') {
            locInput.value = walkLoc.value.trim();
        }
        updateLiveCounts();

        if (row.style.display === 'none') {
            row.style.display = '';
        }
        row.classList.remove('acnt-row-flash');
        void row.offsetWidth;
        row.classList.add('acnt-row-flash');

        var codeRaw = row.getAttribute('data-asset-code-raw') || '';
        var nameRaw = row.getAttribute('data-asset-name') || '';
        var expLoc = row.getAttribute('data-expected-loc') || '-';
        var statusLabelMap = {
            'found': 'พบตรงตามทะเบียน',
            'moved': 'พบแต่ย้ายที่ตั้ง',
            'damaged': 'พบแต่ชำรุด',
            'not_found': 'ไม่พบ'
        };
        var stText = statusLabelMap[chosenStatus] || chosenStatus;

        var safeDiv = document.createElement('div');
        safeDiv.textContent = codeRaw + ' — ' + nameRaw + ' (ทะเบียน: ' + expLoc + ') -> ตั้งค่าเป็น "' + stText + '" แล้ว';
        showScanFeedback('ok', '<i class="fa-solid fa-circle-check text-teal-600 mr-1.5"></i>' + safeDiv.innerHTML, true);
    }

    function handleScanValue(rawVal) {
        var row = resolveScannedRow(rawVal);
        if (!row) {
            var errDiv = document.createElement('div');
            errDiv.textContent = 'ไม่พบครุภัณฑ์ "' + rawVal + '" ในรอบตรวจนับนี้ (อาจไม่ได้อยู่ในขอบเขตที่เลือกไว้)';
            showScanFeedback('bad', '<i class="fa-solid fa-triangle-exclamation text-rose-600 mr-1.5"></i>' + errDiv.innerHTML, false);
            return false;
        }
        var defSel = document.getElementById('acntScanDefaultStatus');
        var chosenStatus = defSel ? defSel.value : 'found';
        applyScanToRow(row, chosenStatus);
        return true;
    }

    var qrInput = document.getElementById('acntQrScanInput');
    var qrBtn = document.getElementById('acntQrMatchBtn');
    if (qrInput) {
        qrInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                var v = qrInput.value.trim();
                if (!v) return;
                handleScanValue(v);
                qrInput.select();
            }
        });
    }
    if (qrBtn && qrInput) {
        qrBtn.addEventListener('click', function () {
            var v = qrInput.value.trim();
            if (!v) {
                qrInput.focus();
                return;
            }
            handleScanValue(v);
            qrInput.select();
        });
    }

    document.querySelectorAll('#acntScanQuickActions [data-set-status]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!lastMatchedRow) return;
            var st = btn.getAttribute('data-set-status');
            applyScanToRow(lastMatchedRow, st);
            if (st === 'moved') {
                var locInput = lastMatchedRow.querySelector('.acnt-loc-input');
                if (locInput) {
                    lastMatchedRow.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    locInput.focus();
                }
            }
        });
    });

    var jumpBtn = document.getElementById('acntJumpRowBtn');
    if (jumpBtn) {
        jumpBtn.addEventListener('click', function () {
            if (!lastMatchedRow) return;
            lastMatchedRow.style.display = '';
            lastMatchedRow.scrollIntoView({ behavior: 'smooth', block: 'center' });
            lastMatchedRow.classList.remove('acnt-row-flash');
            void lastMatchedRow.offsetWidth;
            lastMatchedRow.classList.add('acnt-row-flash');
        });
    }

    // กล้องสแกน QR (html5-qrcode)
    var qrModal = document.getElementById('acntQrModal');
    var openCamBtn = document.getElementById('acntOpenCameraBtn');
    var closeCamBtn = document.getElementById('acntCloseCameraBtn');
    var camHint = document.getElementById('acntCameraHint');
    var html5QrInstance = null;
    var lastScanText = '';
    var lastScanTs = 0;

    function stopCameraScanner() {
        if (html5QrInstance) {
            var inst = html5QrInstance;
            html5QrInstance = null;
            inst.stop().then(function () { inst.clear(); }).catch(function () {});
        }
    }

    if (openCamBtn && qrModal) {
        openCamBtn.addEventListener('click', function () {
            if (typeof Html5Qrcode === 'undefined') {
                pmAlert('ไม่พบไลบรารีสแกนกล้องในเบราว์เซอร์นี้ กรุณาใช้ช่องสแกน USB หรือพิมพ์เลขครุภัณฑ์แทน', 'warning', 'เปิดกล้องไม่ได้');
                return;
            }
            qrModal.showModal();
            html5QrInstance = new Html5Qrcode('acntQrReaderBox');
            html5QrInstance.start(
                { facingMode: 'environment' },
                { fps: 10, qrbox: { width: 230, height: 230 } },
                function (decodedText) {
                    var now = Date.now();
                    if (decodedText === lastScanText && (now - lastScanTs) < 2200) {
                        return;
                    }
                    lastScanText = decodedText;
                    lastScanTs = now;
                    var ok = handleScanValue(decodedText);
                    if (camHint) {
                        camHint.textContent = ok
                            ? ('สแกนสำเร็จ: ' + (lastMatchedRow ? lastMatchedRow.getAttribute('data-asset-code-raw') : decodedText) + ' — ส่องชิ้นถัดไปต่อได้ทันที')
                            : ('ไม่พบรหัสในรอบนี้: ' + decodedText);
                    }
                },
                function () {}
            ).catch(function () {
                if (camHint) {
                    camHint.textContent = 'ไม่สามารถเข้าถึงกล้องได้ (ต้องเปิดผ่าน HTTPS หรือ localhost และอนุญาตสิทธิ์กล้อง)';
                }
            });
        });
    }

    if (closeCamBtn && qrModal) {
        closeCamBtn.addEventListener('click', function () {
            stopCameraScanner();
            qrModal.close();
        });
    }
    if (qrModal) {
        qrModal.addEventListener('close', stopCameraScanner);
    }

    var markAllBtn = document.getElementById('acntMarkAllFound');
    if (markAllBtn) {
        markAllBtn.addEventListener('click', function () {
            recordRows.forEach(function (row) {
                if (row.style.display === 'none') return;
                var sel = row.querySelector('.acnt-status-select');
                if (sel && sel.value === '') {
                    sel.value = 'found';
                    acntFormDirty = true;
                }
            });
            updateLiveCounts();
            applyRecordFilter();
        });
    }

    var saveForm = document.getElementById('acntSaveForm');
    if (saveForm) {
        saveForm.addEventListener('change', function () {
            acntFormDirty = true;
            updateLiveCounts();
        });
        saveForm.addEventListener('input', function () {
            acntFormDirty = true;
        });
        saveForm.addEventListener('submit', function () {
            acntFormDirty = false;
            var btn = document.getElementById('acntSaveBtn');
            var label = document.getElementById('acntSaveLabel');
            if (btn) btn.disabled = true;
            if (label) label.textContent = 'กำลังบันทึก...';
        });
    }

    var closeForm = document.getElementById('acntCloseForm');
    if (closeForm) {
        closeForm.addEventListener('submit', function (e) {
            e.preventDefault();
            if (acntFormDirty) {
                pmAlert('คุณมีผลการตรวจนับที่สแกนหรือแก้ไขแล้วยังไม่ได้กด "บันทึกผลนับ" กรุณาบันทึกผลนับลงฐานข้อมูลก่อนปิดรอบ', 'warning', 'ยังไม่ได้บันทึกผลนับ');
                return;
            }
            pmConfirm('ยืนยันปิดรอบตรวจนับประจำปี? ปิดแล้วแก้ไขผลนับเพิ่มไม่ได้ ระบบจะออกเลขที่เอกสารตรวจนับ (ตน.) ทันที', {
                title: 'ยืนยันปิดรอบตรวจนับ',
                confirmText: 'ปิดรอบ',
                danger: true
            }).then(function (ok) {
                if (!ok) return;
                var btn = document.getElementById('acntCloseBtn');
                var label = document.getElementById('acntCloseLabel');
                if (btn) btn.disabled = true;
                if (label) label.textContent = 'กำลังปิดรอบ...';
                closeForm.submit();
            });
        });
    }

    updateLiveCounts();
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
