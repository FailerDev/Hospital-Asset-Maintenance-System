<?php
$pageTitle = "พิมพ์รายงาน";
require_once __DIR__ . '/../src/init.php';

requirePermission('report.dashboard.view');

include __DIR__ . '/../src/header.php';

$category_filter = $_GET['category'] ?? 'all';
$validCategories = array_keys(assetCategories());

if (in_array($category_filter, $validCategories, true)) {
    $stmt = $pdo->prepare("SELECT * FROM assets WHERE deleted_at IS NULL AND category = ? ORDER BY category, id ASC");
    $stmt->execute([$category_filter]);
} else {
    $category_filter = 'all';
    $stmt = $pdo->query("SELECT * FROM assets WHERE deleted_at IS NULL ORDER BY category, id ASC");
}
$assets = $stmt->fetchAll(PDO::FETCH_ASSOC);
$total = count($assets);
$assetToneMap = [
    'ใช้งานได้' => 'fl-tone-ok',
    'ส่งซ่อม'   => 'fl-tone-warn',
    'ชำรุด'    => 'fl-tone-bad',
    'จำหน่าย'  => 'fl-tone-neutral',
];
$printCssVer = file_exists(__DIR__ . '/assets/css/print.css') ? filemtime(__DIR__ . '/assets/css/print.css') : '1';
?>
<link rel="stylesheet" href="assets/css/print.css?v=<?php echo $printCssVer; ?>">
<style>
.print-show { display: none; }
@media print {
    @page { size: A4 landscape; margin: 12mm; }
    .print-show { display: block !important; }
    .print-card { border: 0 !important; box-shadow: none !important; border-radius: 0 !important; background: #fff !important; }
    .print-card table { font-size: 11px; color: #000 !important; }
    .print-card thead th { background: #f1f5f9 !important; color: #0f172a !important; border-bottom: 1px solid #94a3b8 !important; }
    .print-card tbody td { color: #0f172a !important; border-color: #cbd5e1 !important; background: #fff !important; }
    .print-card tr { break-inside: avoid; page-break-inside: avoid; }
    .badge-print { border: 1px solid #94a3b8 !important; color: #0f172a !important; background: #fff !important; }
    th.col-resp, td.col-resp { display: table-cell !important; }
    .mobile-sub { display: none !important; }
}
</style>

<div class="max-w-7xl mx-auto space-y-5">
    <div class="no-print">
        <?php echo renderBreadcrumb([
            ['label' => 'หน้าแรก', 'href' => 'index'],
            ['label' => 'ครุภัณฑ์', 'href' => 'asset_list'],
            ['label' => 'พิมพ์รายงานครุภัณฑ์'],
        ]); ?>
    </div>

    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 no-print">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">รายงานครุภัณฑ์</h2>
            <p class="text-sm fl-t-sub mt-0.5">รายการครุภัณฑ์ทั้งหมดในระบบ จำนวน <span class="pm-num font-semibold fl-t-strong"><?php echo number_format($total); ?></span> รายการ</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <form method="GET" class="inline-flex items-center gap-2">
                <label for="print_category" class="sr-only">เลือกประเภทครุภัณฑ์</label>
                <select name="category" id="print_category" onchange="this.form.submit()" class="cc-select w-auto">
                    <option value="all" <?php echo $category_filter === 'all' ? 'selected' : ''; ?>>ทุกประเภท</option>
                    <?php foreach (assetCategories() as $catKey => $catLabel): ?>
                    <option value="<?php echo htmlspecialchars($catKey, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $category_filter === $catKey ? 'selected' : ''; ?>><?php echo htmlspecialchars($catLabel, ENT_QUOTES, 'UTF-8'); ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <a href="asset_list" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left text-xs" aria-hidden="true"></i>กลับ
            </a>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-print text-xs" aria-hidden="true"></i>พิมพ์รายงาน
            </button>
        </div>
    </div>

    <div class="print-show" style="margin-bottom: 12px;">
        <div style="display:flex; justify-content:space-between; align-items:flex-end; border-bottom: 2px solid #0f172a; padding-bottom: 8px;">
            <div>
                <div style="font-size: 16px; font-weight: 700; color:#0f172a;"><?php echo htmlspecialchars($hospitalName ?? 'โรงพยาบาล', ENT_QUOTES, 'UTF-8'); ?></div>
                <div style="font-size: 12px; color:#475569;"><?php echo htmlspecialchars($departmentName ?? 'กลุ่มงานสุขภาพดิจิทัล', ENT_QUOTES, 'UTF-8'); ?></div>
                <div style="font-size: 14px; font-weight: 600; margin-top: 4px; color:#0f172a;">รายงานครุภัณฑ์
                    <?php if ($category_filter !== 'all') echo ' — ' . htmlspecialchars(assetCategories()[$category_filter] ?? '', ENT_QUOTES, 'UTF-8'); ?>
                </div>
            </div>
            <div style="font-size: 11px; color:#475569; text-align:right;">
                <div>จำนวน <?php echo number_format($total); ?> รายการ</div>
                <div>พิมพ์เมื่อ <?php echo htmlspecialchars(thaiDate(date('Y-m-d H:i:s'), true), ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
        </div>
    </div>

    <div class="fl-box print-card">
        <div class="fl-table-wrap">
            <table class="fl-table">
                <thead>
                    <tr>
                        <th class="col-resp hidden md:table-cell">#</th>
                        <th>ชื่อ/รุ่น</th>
                        <th class="col-resp hidden lg:table-cell">ประเภท</th>
                        <th class="col-resp hidden md:table-cell">สถานที่</th>
                        <th class="col-resp hidden sm:table-cell">ผู้รับผิดชอบ</th>
                        <th class="col-resp hidden sm:table-cell">เลขครุภัณฑ์</th>
                        <th>สถานะ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($assets)): ?>
                        <tr>
                            <td colspan="7">
                                <div class="fl-empty">
                                    <i class="fa-regular fa-folder-open" aria-hidden="true"></i>
                                    <b>ยังไม่มีข้อมูลครุภัณฑ์ในระบบ</b>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php $i = 1; foreach ($assets as $a):
                            $sm = assetStatusMeta($a['status']);
                            $cm = assetCategoryMeta($a['category']);
                            $stTone = $assetToneMap[$a['status']] ?? 'fl-tone-neutral';
                        ?>
                            <tr>
                                <td class="col-resp hidden md:table-cell fl-t-sub pm-num"><?php echo $i; ?></td>
                                <td>
                                    <div class="font-semibold fl-t-strong"><?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="mobile-sub sm:hidden text-xs fl-t-sub mt-0.5 font-mono"><?php echo htmlspecialchars($a['asset_code'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="mobile-sub sm:hidden text-xs fl-t-sub mt-0.5"><i class="fa-solid fa-location-dot text-[10px] mr-1" aria-hidden="true"></i><?php echo htmlspecialchars($a['location'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></div>
                                </td>
                                <td class="col-resp hidden lg:table-cell fl-t"><?php echo htmlspecialchars($cm['label'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="col-resp hidden md:table-cell fl-t"><?php echo htmlspecialchars($a['location'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="col-resp hidden sm:table-cell fl-t"><?php echo htmlspecialchars((string)($a['responsible_person'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="col-resp hidden sm:table-cell fl-t font-mono"><?php echo htmlspecialchars($a['asset_code'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="whitespace-nowrap">
                                    <span class="fl-status <?php echo $stTone; ?> badge-print">
                                        <i class="fa-solid <?php echo $sm['icon']; ?> text-[10px]" aria-hidden="true"></i>
                                        <?php echo htmlspecialchars($sm['label'], ENT_QUOTES, 'UTF-8'); ?>
                                    </span>
                                </td>
                            </tr>
                            <?php $i++; ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../src/footer.php'; ?>
