<?php
// public/pm/asset/depreciation.php — ประมวลผลค่าเสื่อมราคาครุภัณฑ์ประจำปีงบประมาณทั้งโรงพยาบาล (Batch Run + รายงาน สตง. CSV + สมุดรายชิ้น)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'ค่าเสื่อมราคาครุภัณฑ์';
require __DIR__ . '/../../../src/init.php';

requirePermission('asset.asset.view');

require_once __DIR__ . '/../../../src/modules/assets/depreciation.php';
require_once __DIR__ . '/../../../src/modules/shared/fiscal_year.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$canRun  = can('asset.depreciation.run');
$userId  = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$error   = null;
$success = $_SESSION['pm_asset_dep_success'] ?? null;
unset($_SESSION['pm_asset_dep_success']);

$assetId   = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : 0;
$activeTab = (string)($_GET['tab'] ?? ($assetId > 0 ? 'single' : 'batch'));
if (!in_array($activeTab, ['batch', 'single'], true)) {
    $activeTab = 'batch';
}

$selectedFyId  = isset($_GET['fy_id']) ? (int)$_GET['fy_id'] : viewingFiscalYearId();
$selectedCatId = isset($_GET['category_id']) ? (int)$_GET['category_id'] : 0;
$selectedDept  = isset($_GET['dept_id']) ? (int)$_GET['dept_id'] : 0;
$exportCsv     = isset($_GET['export']) && $_GET['export'] === 'csv';

// ---------------------------------------------------------------------------
// ประมวลผล POST (Batch Run ทั้งปีงบประมาณ หรือ คำนวณรายชิ้น) ก่อน include header.php
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        http_response_code(400);
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง';
    } else {
        requirePermission('asset.depreciation.run');
        $action = (string)($_POST['action'] ?? 'single_run');

        try {
            if ($action === 'batch_run') {
                $activeTab = 'batch';
                $postFyId  = (int)($_POST['fiscal_year_id'] ?? $selectedFyId);
                $batchRes  = calculateFiscalYearDepreciationBatch($postFyId, $userId, [
                    'auto_catchup_prior_years' => true,
                    'auto_create_missing_fy'   => true,
                ]);

                $msg = "ประมวลผลค่าเสื่อมราคาประจำปีงบ พ.ศ. {$batchRes['year_be']} เรียบร้อยแล้ว: คำนวณใหม่ {$batchRes['calculated_count']} รายการ"
                     . ($batchRes['catchup_prior_posted'] > 0 ? " (เก็บตกปีงบก่อนหน้า {$batchRes['catchup_prior_posted']} งวด)" : '')
                     . " · คำนวณไว้แล้ว {$batchRes['already_done_count']} รายการ"
                     . " · ยอดค่าเสื่อมที่บันทึกใหม่รวม " . number_format((float)$batchRes['total_depreciation'], 2) . ' บาท';
                if ($batchRes['skipped_count'] > 0) {
                    $msg .= " (ข้าม {$batchRes['skipped_count']} รายการที่ข้อมูลวันที่รับเข้าไม่สมบูรณ์)";
                }
                $_SESSION['pm_asset_dep_success'] = $msg;
                header('Location: ' . publicUrl('pm/asset/depreciation?tab=batch&fy_id=' . $postFyId));
                exit;
            } else {
                $activeTab   = 'single';
                $postAssetId = (int)($_POST['asset_id'] ?? 0);
                $postFyId    = (int)($_POST['fiscal_year_id'] ?? 0);
                $assetId     = $postAssetId;

                $depRes = calculateAssetDepreciation($postAssetId, $postFyId, $userId);
                $_SESSION['pm_asset_dep_success'] = 'คำนวณค่าเสื่อมราคารายชิ้นเรียบร้อยแล้ว (ค่าเสื่อมปีนี้ '
                    . number_format((float)$depRes['depreciation_amount'], 2) . ' บาท · มูลค่าคงเหลือ '
                    . number_format((float)$depRes['closing_book_value'], 2) . ' บาท)';
                header('Location: ' . publicUrl('pm/asset/depreciation?tab=single&asset_id=' . $postAssetId));
                exit;
            }
        } catch (PDOException $e) {
            error_log('depreciation.php: ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            http_response_code(400);
            $error = $e->getMessage();
        }
    }
}

// ---------------------------------------------------------------------------
// โหลดข้อมูลแสดงผล + ส่งออก CSV (ถ้าขอ) ก่อน include header.php เสมอ
// ---------------------------------------------------------------------------
$loadError     = null;
$fiscalYears   = [];
$fyYearBeMap   = [];
$categories    = [];
$departments   = getActiveDepartments();
$batchSummary  = [
    'item_count'         => 0,
    'total_cost'         => '0.00',
    'total_opening'      => '0.00',
    'total_depreciation' => '0.00',
    'total_closing'      => '0.00',
    'by_category'        => [],
    'items'              => [],
];
$capitalEligibleCnt = 0;
$lowValueControlledCnt = 0;
$missingDatePriceCnt = 0;
$assetsJs      = [];
$asset         = null;
$history       = [];
$bookValue     = null;

try {
    $fiscalYears = listFiscalYears();
    $fyYearBeMap = array_column($fiscalYears, 'year_be', 'id');
    if ($selectedFyId <= 0 && !empty($fiscalYears)) {
        $selectedFyId = (int)$fiscalYears[0]['id'];
    }
    $categories = masterList('asset_categories', true);

    $batchSummary = fiscalYearDepreciationSummary($selectedFyId, array_filter([
        'category_id'   => $selectedCatId > 0 ? $selectedCatId : null,
        'department_id' => $selectedDept > 0 ? $selectedDept : null,
    ]));

    if ($exportCsv) {
        $fyBeLabel = $fyYearBeMap[$selectedFyId] ?? $selectedFyId;
        $safe = fn($v): string => function_exists('csvSafeCell') ? csvSafeCell($v) : (string)$v;

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="asset_depreciation_fy' . (int)$fyBeLabel . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map($safe, ["ทะเบียนคุมค่าเสื่อมราคาครุภัณฑ์ประจำปีงบประมาณ พ.ศ. {$fyBeLabel} — โรงพยาบาลแก่งสนามนาง"]));
        fputcsv($out, []);
        fputcsv($out, ['เลขครุภัณฑ์', 'ชื่อครุภัณฑ์', 'หมวดครุภัณฑ์', 'แผนก', 'วันที่รับเข้า', 'อายุใช้งาน(ปี)', 'ราคาทุน', 'มูลค่าซาก', 'มูลค่าต้นปี', 'ค่าเสื่อมปีนี้', 'มูลค่าสุทธิปลายปี']);
        foreach ($batchSummary['items'] as $it) {
            fputcsv($out, array_map($safe, [
                $it['asset_code'] ?? ('#' . (int)$it['asset_id']),
                $it['asset_name'],
                $it['category_name'] ?? '-',
                $it['department_name'] ?? '-',
                $it['received_date'] ?? '-',
                (int)$it['life_years'],
                number_format((float)$it['price'], 2, '.', ''),
                number_format((float)$it['salvage_value'], 2, '.', ''),
                number_format((float)$it['opening_book_value'], 2, '.', ''),
                number_format((float)$it['depreciation_amount'], 2, '.', ''),
                number_format((float)$it['closing_book_value'], 2, '.', ''),
            ]));
        }
        fputcsv($out, array_map($safe, [
            'รวมทั้งหมด',
            $batchSummary['item_count'] . ' รายการ',
            '', '', '', '',
            number_format((float)$batchSummary['total_cost'], 2, '.', ''),
            '',
            number_format((float)$batchSummary['total_opening'], 2, '.', ''),
            number_format((float)$batchSummary['total_depreciation'], 2, '.', ''),
            number_format((float)$batchSummary['total_closing'], 2, '.', ''),
        ]));
        fclose($out);
        exit;
    }

    $countsRow = $pdo->query(
        "SELECT
            SUM(CASE WHEN status != 'จำหน่าย' AND life_years > 0 AND price > 0 AND received_date IS NOT NULL THEN 1 ELSE 0 END) AS eligible_cnt,
            SUM(CASE WHEN asset_class = 'low_value' THEN 1 ELSE 0 END) AS low_val_cnt,
            SUM(CASE WHEN status != 'จำหน่าย' AND life_years > 0 AND (price IS NULL OR price <= 0 OR received_date IS NULL) THEN 1 ELSE 0 END) AS missing_cnt
         FROM `assets` WHERE deleted_at IS NULL"
    )->fetch(PDO::FETCH_ASSOC);
    $capitalEligibleCnt    = (int)($countsRow['eligible_cnt'] ?? 0);
    $lowValueControlledCnt = (int)($countsRow['low_val_cnt'] ?? 0);
    $missingDatePriceCnt   = (int)($countsRow['missing_cnt'] ?? 0);

    $optRows = $pdo->query(
        "SELECT a.id, a.asset_code, a.name, a.life_years, a.price, d.name AS dept_name
         FROM `assets` a
         LEFT JOIN `departments` d ON d.id = a.department_id
         WHERE a.life_years > 0 AND a.deleted_at IS NULL
         ORDER BY a.asset_code ASC, a.id DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($optRows as $or) {
        $assetsJs[] = [
            'id'   => (int)$or['id'],
            'code' => (string)($or['asset_code'] ?: ('#' . (int)$or['id'])),
            'name' => (string)$or['name'],
            'dept' => (string)($or['dept_name'] ?? '-'),
            'life' => (int)$or['life_years'],
        ];
    }

    if ($assetId > 0) {
        $assetStmt = $pdo->prepare(
            "SELECT id, asset_code, name, price, life_years, salvage_value, received_date, status, asset_class
             FROM `assets` WHERE id = ? AND deleted_at IS NULL"
        );
        $assetStmt->execute([$assetId]);
        $asset = $assetStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($asset !== null) {
            $history   = assetDepreciationHistory($assetId);
            $bookValue = assetBookValue($assetId);
        } else {
            http_response_code(404);
        }
    }
} catch (PDOException $e) {
    error_log('depreciation.php (load): ' . $e->getMessage());
    http_response_code(500);
    $loadError = 'ไม่สามารถโหลดข้อมูลค่าเสื่อมราคาได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
}

$calculatedFyIds = [];
foreach ($history as $hRow) {
    $calculatedFyIds[(int)$hRow['fiscal_year_id']] = true;
}
$selectedFyBe = $fyYearBeMap[$selectedFyId] ?? ((int)date('Y') + 543);

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .dep-combo-pop {
        position: fixed; z-index: 9999;
        background: var(--surface); border: 1px solid var(--card-border); border-radius: var(--radius-btn);
        box-shadow: var(--shadow-hover); max-height: 18rem; overflow-y: auto;
    }
    .dep-combo-opt {
        display: flex; align-items: center; justify-content: space-between; gap: .75rem;
        padding: .55rem .85rem; cursor: pointer; font-size: .85rem; border-bottom: 1px solid var(--border);
    }
    .dep-combo-opt:last-child { border-bottom: 0; }
    .dep-combo-opt:hover, .dep-combo-opt.is-active { background: var(--sunken); }
</style>

<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ครุภัณฑ์', 'href' => publicUrl('asset_list')],
        ['label' => 'ค่าเสื่อมราคาครุภัณฑ์'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ค่าเสื่อมราคาครุภัณฑ์ประจำปีงบประมาณ (เกณฑ์กรมบัญชีกลาง)</h2>
            <p class="text-sm fl-t-sub mt-0.5">ประมวลผลค่าเสื่อมราคาแบบเส้นตรงทั้งโรงพยาบาลในคลิกเดียว คงมูลค่าซากทางบัญชี 1.00 บาท และส่งออกรายงานตรวจ สตง.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="<?php echo h(publicUrl('pm/asset/depreciation?' . http_build_query(['fy_id' => $selectedFyId, 'category_id' => $selectedCatId, 'dept_id' => $selectedDept, 'export' => 'csv']))); ?>"
               class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-file-csv"></i> ส่งออก CSV รายงาน สตง.
            </a>
            <a href="<?php echo h(publicUrl('asset_list')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> ทะเบียนครุภัณฑ์
            </a>
        </div>
    </div>

    <?php if ($success !== null): echo renderFlash('ok', $success); endif; ?>
    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>

    <?php if ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>
    <?php else: ?>

    <div class="fl-tabs" role="tablist">
        <a href="<?php echo h(publicUrl('pm/asset/depreciation?tab=batch&fy_id=' . $selectedFyId)); ?>"
           class="<?php echo $activeTab === 'batch' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-layer-group"></i> 1. ประมวลผลประจำปีงบประมาณทั้งโรงพยาบาล (Batch Run)
        </a>
        <a href="<?php echo h(publicUrl('pm/asset/depreciation?tab=single' . ($assetId > 0 ? '&asset_id=' . $assetId : ''))); ?>"
           class="<?php echo $activeTab === 'single' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-book"></i> 2. สมุดค่าเสื่อมราคารายชิ้น
        </a>
    </div>

    <?php if ($activeTab === 'batch'): ?>
        <!-- ==================== TAB 1: BATCH RUN & CGD REPORT ==================== -->
        <div class="fl-kpis">
            <div class="fl-kpi fl-tone-brand">
                <div class="fl-tile"><i class="fa-solid fa-boxes-stacked"></i></div>
                <div class="fl-kpi-body">
                    <small>ครุภัณฑ์ทุนพร้อมคิดค่าเสื่อม</small>
                    <b class="pm-num"><?php echo number_format($capitalEligibleCnt); ?></b>
                    <em>ต่ำกว่าเกณฑ์คุมทะเบียน <?php echo number_format($lowValueControlledCnt); ?> ชิ้น</em>
                </div>
            </div>
            <div class="fl-kpi fl-tone-ok">
                <div class="fl-tile"><i class="fa-solid fa-circle-check"></i></div>
                <div class="fl-kpi-body">
                    <small>คำนวณแล้วในปีงบ พ.ศ. <?php echo (int)$selectedFyBe; ?></small>
                    <b class="pm-num"><?php echo number_format((int)$batchSummary['item_count']); ?></b>
                    <em><?php echo $missingDatePriceCnt > 0 ? ("รอเติมราคา/วันรับ {$missingDatePriceCnt} ชิ้น") : 'ข้อมูลสมบูรณ์'; ?></em>
                </div>
            </div>
            <div class="fl-kpi fl-tone-warn">
                <div class="fl-tile"><i class="fa-solid fa-chart-line"></i></div>
                <div class="fl-kpi-body">
                    <small>ค่าเสื่อมราคาปีงบ พ.ศ. <?php echo (int)$selectedFyBe; ?></small>
                    <b class="pm-num"><?php echo number_format((float)$batchSummary['total_depreciation'], 2); ?></b>
                    <em>บาท</em>
                </div>
            </div>
            <div class="fl-kpi fl-tone-info">
                <div class="fl-tile"><i class="fa-solid fa-building-columns"></i></div>
                <div class="fl-kpi-body">
                    <small>มูลค่าทางบัญชีสุทธิปลายปี</small>
                    <b class="pm-num"><?php echo number_format((float)$batchSummary['total_closing'], 2); ?></b>
                    <em>จากราคาทุน <?php echo number_format((float)$batchSummary['total_cost'], 2); ?> บ.</em>
                </div>
            </div>
        </div>

        <!-- แถบเลือกปีงบประมาณ + ปุ่ม Batch Run 1 คลิก -->
        <section class="fl-box">
            <div class="fl-box-body flex flex-col lg:flex-row lg:items-end lg:justify-between gap-4">
                <form method="GET" action="<?php echo h(publicUrl('pm/asset/depreciation')); ?>" class="grid grid-cols-1 sm:grid-cols-4 gap-3 flex-1">
                    <input type="hidden" name="tab" value="batch">
                    <div class="fl-field">
                        <label class="cc-label" for="bFySel">ปีงบประมาณ</label>
                        <select id="bFySel" name="fy_id" class="cc-select">
                            <?php foreach ($fiscalYears as $fy): ?>
                            <option value="<?php echo (int)$fy['id']; ?>" <?php echo ($selectedFyId === (int)$fy['id']) ? 'selected' : ''; ?>>
                                พ.ศ. <?php echo (int)$fy['year_be']; ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="bCatSel">หมวดครุภัณฑ์</label>
                        <select id="bCatSel" name="category_id" class="cc-select">
                            <option value="0">ทุกหมวดครุภัณฑ์</option>
                            <?php foreach ($categories as $c): ?>
                            <option value="<?php echo (int)$c['id']; ?>" <?php echo ($selectedCatId === (int)$c['id']) ? 'selected' : ''; ?>><?php echo h($c['name_th']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fl-field">
                        <label class="cc-label" for="bDeptSel">แผนก</label>
                        <select id="bDeptSel" name="dept_id" class="cc-select">
                            <option value="0">ทุกแผนก</option>
                            <?php foreach ($departments as $d): ?>
                            <option value="<?php echo (int)$d['id']; ?>" <?php echo ($selectedDept === (int)$d['id']) ? 'selected' : ''; ?>><?php echo h($d['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="flex items-end">
                        <button type="submit" class="cc-btn cc-btn-ghost w-full"><i class="fa-solid fa-filter"></i> แสดงรายงาน</button>
                    </div>
                </form>

                <?php if ($canRun): ?>
                <form method="POST" id="depBatchForm" action="<?php echo h(publicUrl('pm/asset/depreciation?tab=batch&fy_id=' . $selectedFyId)); ?>" class="shrink-0">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="batch_run">
                    <input type="hidden" name="fiscal_year_id" value="<?php echo (int)$selectedFyId; ?>">
                    <button type="submit" id="depBatchBtn" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-calculator"></i>
                        <span id="depBatchLabel">คำนวณและบันทึกค่าเสื่อมทั้งปีงบ พ.ศ. <?php echo (int)$selectedFyBe; ?></span>
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </section>

        <!-- ตารางสรุปแยกตามหมวดครุภัณฑ์ -->
        <?php if (!empty($batchSummary['by_category'])): ?>
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-layer-group fl-t-brand"></i> สรุปค่าเสื่อมราคาประจำปีงบ พ.ศ. <?php echo (int)$selectedFyBe; ?> แยกตามหมวดครุภัณฑ์</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[700px]">
                    <thead>
                        <tr>
                            <th>หมวดครุภัณฑ์</th>
                            <th class="fl-num">จำนวนรายการ</th>
                            <th class="fl-num">ราคาทุนรวม (บาท)</th>
                            <th class="fl-num">ค่าเสื่อมราคาปีนี้ (บาท)</th>
                            <th class="fl-num">มูลค่าสุทธิปลายปี (บาท)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($batchSummary['by_category'] as $bc): ?>
                        <tr>
                            <td class="font-semibold fl-t-strong"><?php echo h($bc['category_name']); ?></td>
                            <td class="pm-num-r"><?php echo number_format((int)$bc['item_count']); ?></td>
                            <td class="pm-num-r"><?php echo number_format((float)$bc['cost_total'], 2); ?></td>
                            <td class="pm-num-r font-semibold"><?php echo number_format((float)$bc['depreciation_amount'], 2); ?></td>
                            <td class="pm-num-r font-bold fl-t-brand"><?php echo number_format((float)$bc['closing_book_value'], 2); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <!-- ตารางรายละเอียดรายชิ้นในปีงบที่เลือก -->
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-table-list fl-t-brand"></i> บัญชีค่าเสื่อมราคารายชิ้น ประจำปีงบ พ.ศ. <?php echo (int)$selectedFyBe; ?> (<?php echo number_format((int)$batchSummary['item_count']); ?> รายการ)</h3>
            </div>
            <div class="fl-table-wrap" style="max-height: 32rem; overflow-y: auto;">
                <table class="fl-table min-w-[900px]">
                    <thead>
                        <tr>
                            <th>เลขครุภัณฑ์</th>
                            <th>ชื่อครุภัณฑ์ / หมวด</th>
                            <th>แผนก</th>
                            <th class="fl-num">ราคาทุน</th>
                            <th class="fl-num">มูลค่าต้นปี</th>
                            <th class="fl-num">ค่าเสื่อมปีนี้</th>
                            <th class="fl-num">มูลค่าปลายปี</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($batchSummary['items'])): ?>
                        <tr><td colspan="7">
                            <div class="fl-empty">
                                <i class="fa-solid fa-calculator"></i>
                                <b>ยังไม่มีรายการที่ประมวลผลค่าเสื่อมในปีงบ พ.ศ. <?php echo (int)$selectedFyBe; ?></b>
                                <p>กดปุ่ม "คำนวณและบันทึกค่าเสื่อมทั้งปีงบ" ด้านบนเพื่อประมวลผลครุภัณฑ์ทั้งโรงพยาบาลพร้อมกัน</p>
                            </div>
                        </td></tr>
                        <?php else: foreach ($batchSummary['items'] as $it): ?>
                        <tr>
                            <td class="font-semibold pm-num">
                                <a href="<?php echo h(publicUrl('pm/asset/depreciation?tab=single&asset_id=' . (int)$it['asset_id'])); ?>" class="fl-t-brand hover:underline">
                                    <?php echo h($it['asset_code'] ?? ('#' . (int)$it['asset_id'])); ?>
                                </a>
                            </td>
                            <td>
                                <div class="font-semibold fl-t-strong"><?php echo h($it['asset_name']); ?></div>
                                <div class="text-xs fl-t-sub"><?php echo h($it['category_name'] ?? '-'); ?> · อายุ <?php echo (int)$it['life_years']; ?> ปี</div>
                            </td>
                            <td class="text-xs"><?php echo h($it['department_name'] ?? '-'); ?></td>
                            <td class="pm-num-r"><?php echo number_format((float)$it['price'], 2); ?></td>
                            <td class="pm-num-r"><?php echo number_format((float)$it['opening_book_value'], 2); ?></td>
                            <td class="pm-num-r font-semibold"><?php echo number_format((float)$it['depreciation_amount'], 2); ?></td>
                            <td class="pm-num-r font-bold fl-t-brand"><?php echo number_format((float)$it['closing_book_value'], 2); ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

    <?php else: ?>
        <!-- ==================== TAB 2: SINGLE ASSET SCHEDULE (BODY-PORTALED COMBOBOX) ==================== -->
        <section class="fl-box">
            <div class="fl-box-body">
                <form method="GET" id="depSinglePickForm" action="<?php echo h(publicUrl('pm/asset/depreciation')); ?>" class="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end">
                    <input type="hidden" name="tab" value="single">
                    <input type="hidden" name="asset_id" id="depComboAssetId" value="<?php echo $assetId > 0 ? $assetId : ''; ?>">
                    <div class="sm:col-span-10 fl-field">
                        <label class="cc-label" for="depComboInput">ค้นหาครุภัณฑ์เพื่อเปิดสมุดค่าเสื่อมราคารายชิ้น (เฉพาะครุภัณฑ์ทุนที่ตั้งอายุใช้งาน &gt; 0 ปี)</label>
                        <input type="text" id="depComboInput" autocomplete="off"
                               value="<?php echo $asset !== null ? h(($asset['asset_code'] ? $asset['asset_code'] . ' — ' : '') . $asset['name']) : ''; ?>"
                               placeholder="พิมพ์เลขครุภัณฑ์ ชื่อเครื่อง หรือแผนก..." class="cc-input">
                    </div>
                    <div class="sm:col-span-2">
                        <button type="submit" class="cc-btn cc-btn-primary w-full"><i class="fa-solid fa-magnifying-glass"></i> เปิดสมุด</button>
                    </div>
                </form>
            </div>
        </section>

        <?php if ($assetId > 0 && $asset === null): ?>
            <?php echo renderFlash('warn', 'ไม่พบครุภัณฑ์ชิ้นนี้ หรือถูกลบไปแล้ว'); ?>
        <?php elseif ($asset !== null): ?>
            <section class="fl-box">
                <div class="fl-box-head flex-wrap gap-2">
                    <div>
                        <h3><i class="fa-solid fa-box fl-t-brand"></i> <?php echo h(($asset['asset_code'] ? $asset['asset_code'] . ' — ' : '') . $asset['name']); ?></h3>
                        <p class="text-xs fl-t-sub mt-0.5">
                            <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . (int)$asset['id'])); ?>" class="fl-t-brand hover:underline">เปิดสมุดพก 360 องศา</a>
                        </p>
                    </div>
                    <div class="text-left sm:text-right">
                        <div class="text-xs fl-t-sub">มูลค่าตามบัญชีปัจจุบัน (Book Value)</div>
                        <div class="text-xl font-bold fl-t-brand pm-num"><?php echo number_format((float)$bookValue, 2); ?> บาท</div>
                    </div>
                </div>
                <div class="fl-box-body">
                    <dl class="fl-details">
                        <div><dt>ราคาทุน</dt><dd class="pm-num"><?php echo number_format((float)$asset['price'], 2); ?> บาท</dd></div>
                        <div><dt>อายุใช้งาน</dt><dd class="pm-num"><?php echo (int)$asset['life_years']; ?> ปี</dd></div>
                        <div><dt>มูลค่าซากคงเหลือ</dt><dd class="pm-num"><?php echo number_format((float)$asset['salvage_value'], 2); ?> บาท</dd></div>
                        <div><dt>วันที่รับเข้า</dt><dd class="pm-num"><?php echo !empty($asset['received_date']) ? h(thaiDate($asset['received_date'], false)) : '-'; ?></dd></div>
                    </dl>
                </div>
            </section>

            <?php if ($asset['status'] !== 'จำหน่าย' && $canRun && (int)$asset['life_years'] > 0): ?>
            <section class="fl-box">
                <div class="fl-box-head"><h3><i class="fa-solid fa-calculator fl-t-brand"></i> คำนวณค่าเสื่อมราคารายปีงบประมาณ</h3></div>
                <div class="fl-box-body">
                    <form method="POST" action="<?php echo h(publicUrl('pm/asset/depreciation?tab=single&asset_id=' . $assetId)); ?>" class="flex flex-col sm:flex-row sm:items-end gap-4">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="single_run">
                        <input type="hidden" name="asset_id" value="<?php echo (int)$assetId; ?>">
                        <div class="flex-1 sm:max-w-xs fl-field">
                            <label class="cc-label" for="depFyId">เลือกปีงบประมาณถัดไป</label>
                            <select id="depFyId" name="fiscal_year_id" required class="cc-select">
                                <option value="">— เลือกปีงบ —</option>
                                <?php foreach ($fiscalYears as $fy):
                                    $fyIdInt = (int)$fy['id'];
                                    $done    = isset($calculatedFyIds[$fyIdInt]);
                                ?>
                                <option value="<?php echo $fyIdInt; ?>" <?php echo $done ? 'disabled' : ''; ?>>
                                    พ.ศ. <?php echo (int)$fy['year_be']; ?><?php echo $done ? ' (คำนวณแล้ว)' : ''; ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-calculator"></i> คำนวณและบันทึก</button>
                    </form>
                </div>
            </section>
            <?php endif; ?>

            <section class="fl-box">
                <div class="fl-box-head"><h3><i class="fa-solid fa-clock-rotate-left fl-t-brand"></i> ตารางประวัติค่าเสื่อมราคา (<?php echo count($history); ?> ปีงบ)</h3></div>
                <div class="fl-table-wrap">
                    <table class="fl-table min-w-[720px]">
                        <thead>
                            <tr>
                                <th>ปีงบประมาณ</th>
                                <th class="fl-num">มูลค่าต้นปี</th>
                                <th class="fl-num">ค่าเสื่อมปีนี้</th>
                                <th class="fl-num">มูลค่าสุทธิปลายปี</th>
                                <th>คำนวณเมื่อ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($history)): ?>
                            <tr><td colspan="5" class="text-center py-8 fl-t-sub">ยังไม่เคยคำนวณค่าเสื่อมราคาของครุภัณฑ์ชิ้นนี้</td></tr>
                            <?php else: foreach ($history as $row): ?>
                            <tr>
                                <td class="font-semibold fl-t-strong pm-num">พ.ศ. <?php echo (int)($fyYearBeMap[(int)$row['fiscal_year_id']] ?? $row['year_be']); ?></td>
                                <td class="pm-num-r"><?php echo number_format((float)$row['opening_book_value'], 2); ?></td>
                                <td class="pm-num-r"><?php echo number_format((float)$row['depreciation_amount'], 2); ?></td>
                                <td class="pm-num-r font-bold fl-t-brand"><?php echo number_format((float)$row['closing_book_value'], 2); ?></td>
                                <td class="pm-num fl-t-sub"><?php echo h(thaiDate($row['calculated_at'], true)); ?></td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
</div>

<script>
(function () {
    var batchForm = document.getElementById('depBatchForm');
    if (batchForm) {
        batchForm.addEventListener('submit', function (e) {
            if (batchForm.dataset.confirmed === '1') { return; }
            e.preventDefault();
            window.pmConfirm('ยืนยันประมวลผลและบันทึกค่าเสื่อมราคาครุภัณฑ์ที่มีสิทธิ์ทั้งหมดประจำปีงบประมาณนี้?', {
                title: 'ยืนยันประมวลผลค่าเสื่อมทั้งโรงพยาบาล',
                confirmText: 'คำนวณและบันทึกทั้งงวด'
            }).then(function (ok) {
                if (!ok) { return; }
                batchForm.dataset.confirmed = '1';
                var btn = document.getElementById('depBatchBtn');
                var lbl = document.getElementById('depBatchLabel');
                if (btn) { btn.disabled = true; }
                if (lbl) { lbl.textContent = 'กำลังประมวลผล...'; }
                batchForm.submit();
            });
        });
    }

    var ASSETS = <?php echo json_encode($assetsJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    var inp = document.getElementById('depComboInput');
    var hid = document.getElementById('depComboAssetId');
    var form = document.getElementById('depSinglePickForm');
    if (!inp || !hid) { return; }

    function esc(s) { var d = document.createElement('div'); d.textContent = String(s); return d.innerHTML; }

    var pop = document.createElement('div');
    pop.className = 'dep-combo-pop pm-th';
    pop.hidden = true;
    document.body.appendChild(pop);
    var slice = [];
    var activeIdx = -1;

    function posPop() {
        if (pop.hidden) { return; }
        var r = inp.getBoundingClientRect();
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

    function paintPop() {
        if (slice.length === 0) {
            pop.innerHTML = '<div class="p-3 text-center text-xs fl-t-sub">ไม่พบครุภัณฑ์ที่ค้นหา</div>';
            return;
        }
        pop.innerHTML = slice.map(function (a, i) {
            return '<div class="dep-combo-opt' + (i === activeIdx ? ' is-active' : '') + '" data-id="' + a.id + '">'
                + '<div><strong class="pm-num fl-t-strong">' + esc(a.code) + '</strong> — ' + esc(a.name) + '</div>'
                + '<span class="text-xs fl-t-sub">' + esc(a.dept) + ' · ' + a.life + ' ปี</span></div>';
        }).join('');
    }

    function pick(a) {
        inp.value = a.code + ' — ' + a.name;
        hid.value = String(a.id);
        pop.hidden = true;
        if (form) { form.submit(); }
    }

    function openPop() {
        var q = inp.value.trim().toLowerCase();
        slice = ASSETS.filter(function (a) {
            return q === '' || (a.code + ' ' + a.name + ' ' + a.dept).toLowerCase().indexOf(q) !== -1;
        }).slice(0, 50);
        activeIdx = -1;
        paintPop();
        pop.hidden = false;
        posPop();
    }

    inp.addEventListener('focus', openPop);
    inp.addEventListener('input', function () { hid.value = ''; openPop(); });
    inp.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); if (pop.hidden) { openPop(); } activeIdx = Math.min(activeIdx + 1, slice.length - 1); paintPop(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); activeIdx = Math.max(activeIdx - 1, 0); paintPop(); }
        else if (e.key === 'Enter' && !pop.hidden && activeIdx >= 0 && slice[activeIdx]) { e.preventDefault(); pick(slice[activeIdx]); }
        else if (e.key === 'Escape') { pop.hidden = true; }
    });
    pop.addEventListener('mousedown', function (e) {
        var opt = e.target.closest('.dep-combo-opt');
        if (!opt) { return; }
        e.preventDefault();
        var id = parseInt(opt.getAttribute('data-id'), 10);
        var found = ASSETS.find(function (a) { return a.id === id; });
        if (found) { pick(found); }
    });
    document.addEventListener('mousedown', function (e) { if (!pop.hidden && e.target !== inp && !pop.contains(e.target)) { pop.hidden = true; } });
    document.addEventListener('focusin', function (e) { if (!pop.hidden && e.target !== inp && !pop.contains(e.target)) { pop.hidden = true; } });
    window.addEventListener('scroll', function (e) { if (!pop.hidden && e.target !== pop && !pop.contains(e.target)) { posPop(); } }, true);
    window.addEventListener('resize', posPop);
})();
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
