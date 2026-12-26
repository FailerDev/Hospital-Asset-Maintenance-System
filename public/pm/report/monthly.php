<?php
// public/pm/report/monthly.php — รายงานรายเดือน (H01 Task 2, แผนสุดท้ายของเฟส 5)
$pageTitle = 'รายงานรายเดือน';
require __DIR__ . '/../../../src/init.php';

requirePermission('report.cost.view');

require_once __DIR__ . '/../../../src/modules/inventory/monthly_summary.php';
require_once __DIR__ . '/../../../src/modules/shared/fiscal_year.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * แปลง YYYY-MM เป็นชื่อเดือนและปี พ.ศ. ภาษาไทย (เช่น 2026-12 -> ธันวาคม 2569)
 */
function mrptThaiMonthLabel(string $periodYm): string
{
    if (!preg_match('/^(\d{4})-(\d{2})$/', $periodYm, $m)) {
        return $periodYm;
    }
    $months = [
        '01' => 'มกราคม',
        '02' => 'กุมภาพันธ์',
        '03' => 'มีนาคม',
        '04' => 'เมษายน',
        '05' => 'พฤษภาคม',
        '06' => 'มิถุนายน',
        '07' => 'กรกฎาคม',
        '08' => 'สิงหาคม',
        '09' => 'กันยายน',
        '10' => 'ตุลาคม',
        '11' => 'พฤศจิกายน',
        '12' => 'ธันวาคม',
    ];
    $monName = $months[$m[2]] ?? $m[2];
    $yearBe  = (int)$m[1] + 543;
    return "{$monName} {$yearBe}";
}

$periodYm = isset($_GET['period_ym']) && trim((string)$_GET['period_ym']) !== ''
    ? trim((string)$_GET['period_ym'])
    : periodYmFromDate(date('Y-m-d'));

$periodThaiLabel = mrptThaiMonthLabel($periodYm);

$error   = null;
$summary = null;
$closed  = false;

try {
    $closed  = isPeriodClosed($periodYm);
    $summary = monthlySummaryWithValue($periodYm, $closed);
} catch (PDOException $e) {
    error_log('monthly.php: ' . $e->getMessage());
    $error = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
} catch (InvalidArgumentException | RuntimeException $e) {
    $error = $e->getMessage();
} catch (Throwable $e) {
    error_log('monthly.php: ' . $e->getMessage());
    $error = 'ไม่สามารถโหลดข้อมูลได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
}

// คำนวณยอดรวมสำหรับแถว tfoot
$totals = [
    'opening_qty'    => 0.0,
    'received_qty'   => 0.0,
    'received_value' => 0.0,
    'issued_qty'     => 0.0,
    'issued_value'   => 0.0,
    'adjusted_qty'   => 0.0,
    'closing_qty'    => 0.0,
];
if ($summary !== null && !empty($summary['rows'])) {
    foreach ($summary['rows'] as $row) {
        $totals['opening_qty']    += (float)$row['opening_qty'];
        $totals['received_qty']   += (float)$row['received_qty'];
        $totals['received_value'] += (float)$row['received_value'];
        $totals['issued_qty']     += (float)$row['issued_qty'];
        $totals['issued_value']   += (float)$row['issued_value'];
        $totals['adjusted_qty']   += (float)$row['adjusted_qty'];
        $totals['closing_qty']    += (float)$row['closing_qty'];
    }
}

include __DIR__ . '/../../../src/header.php';
?>
<link rel="stylesheet" href="assets/css/print.css">

<div class="space-y-6">
    <div class="no-print">
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'รายงานรายเดือน'],
        ]); ?>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
            <h2 class="text-xl font-semibold fl-t-strong tracking-tight">รายงานรายเดือน</h2>
            <p class="text-sm fl-t-sub mt-0.5 pm-th">สรุปความเคลื่อนไหวบัญชีวัสดุรายเดือน (จำนวนและมูลค่า) — งวดเดือน <?php echo h($periodThaiLabel); ?></p>
        </div>
        <div class="flex flex-wrap items-center gap-2 no-print">
            <form method="GET" action="<?php echo h(publicUrl('pm/report/monthly')); ?>" class="flex items-center gap-2">
                <label for="periodYmInput" class="sr-only">เลือกงวดเดือน</label>
                <input id="periodYmInput" type="month" name="period_ym" value="<?php echo h($periodYm); ?>"
                       class="cc-input" onchange="this.form.submit()">
                <button type="submit" class="cc-btn cc-btn-ghost cc-btn-sm">
                    แสดง
                </button>
            </form>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-primary cc-btn-sm">
                <i class="fa-solid fa-print"></i> พิมพ์
            </button>
            <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
            </a>
        </div>
    </div>

    <?php if ($error !== null): ?>
        <?php echo renderFlash('bad', $error); ?>
    <?php else: ?>

    <div class="flex flex-wrap items-center gap-3">
        <?php if ($closed): ?>
        <span class="fl-status fl-tone-ok"><i class="fa-solid fa-lock"></i> ปิดงวดแล้ว</span>
        <?php else: ?>
        <span class="fl-status fl-tone-warn"><i class="fa-solid fa-bolt"></i> ยอดสด — ยังไม่ปิดงวด</span>
        <a href="<?php echo h(publicUrl('pm/inventory/ledger')); ?>" class="cc-btn cc-btn-ghost cc-btn-sm no-print">
            <i class="fa-solid fa-book-open"></i> ไปหน้าบัญชีวัสดุเพื่อปิดงวด
        </a>
        <?php endif; ?>
    </div>

    <div class="fl-kpis" style="grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));">
        <div class="fl-kpi">
            <div class="fl-tile fl-toned fl-tone-ok">
                <i class="fa-solid fa-arrow-down"></i>
            </div>
            <div class="fl-kpi-body">
                <small>มูลค่ารับเข้ารวม</small>
                <b class="pm-num"><?php echo number_format((float)$summary['total_received_value'], 2); ?> บาท</b>
                <em>งวดเดือน <?php echo h($periodThaiLabel); ?></em>
            </div>
        </div>
        <div class="fl-kpi">
            <div class="fl-tile fl-toned fl-tone-info">
                <i class="fa-solid fa-arrow-up"></i>
            </div>
            <div class="fl-kpi-body">
                <small>มูลค่าเบิกจ่ายรวม</small>
                <b class="pm-num"><?php echo number_format((float)$summary['total_issued_value'], 2); ?> บาท</b>
                <em>งวดเดือน <?php echo h($periodThaiLabel); ?></em>
            </div>
        </div>
    </div>

    <section class="fl-box overflow-hidden">
        <div class="fl-box-head flex items-center justify-between gap-2">
            <h3 class="text-base font-semibold fl-t-strong pm-th">รายละเอียดความเคลื่อนไหววัสดุ — <?php echo h($periodThaiLabel); ?></h3>
            <span class="text-xs fl-t-sub pm-num"><?php echo count($summary['rows'] ?? []); ?> รายการ</span>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table" style="min-width: 920px;">
                <thead>
                    <tr>
                        <th class="pm-label">รหัส</th>
                        <th class="pm-label">ชื่อวัสดุ</th>
                        <th class="pm-label text-right">ยกมา</th>
                        <th class="pm-label text-right">รับเข้า (จำนวน)</th>
                        <th class="pm-label text-right">รับเข้า (มูลค่า)</th>
                        <th class="pm-label text-right">เบิกจ่าย (จำนวน)</th>
                        <th class="pm-label text-right">เบิกจ่าย (มูลค่า)</th>
                        <th class="pm-label text-right">ปรับปรุง</th>
                        <th class="pm-label text-right">คงเหลือ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($summary['rows'])): ?>
                    <tr><td colspan="9" class="text-center py-10 fl-t-sub pm-th">ไม่มีความเคลื่อนไหวในงวดนี้</td></tr>
                    <?php else: foreach ($summary['rows'] as $row): ?>
                    <tr>
                        <td class="font-mono text-xs pm-num"><?php echo h((string)$row['material_code']); ?></td>
                        <td class="pm-th"><?php echo h((string)$row['material_name']); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($row['opening_qty'])); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($row['received_qty'])); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['received_value'], 2); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($row['issued_qty'])); ?></td>
                        <td class="pm-num-r"><?php echo number_format((float)$row['issued_value'], 2); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($row['adjusted_qty'])); ?></td>
                        <td class="pm-num-r font-semibold fl-t-strong"><?php echo h(formatQty($row['closing_qty'])); ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
                <?php if (!empty($summary['rows'])): ?>
                <tfoot>
                    <tr class="font-semibold fl-t-strong" style="background: var(--sunken); border-top: 2px solid var(--border);">
                        <td colspan="2" class="pm-th">รวมทั้งหมด (<?php echo count($summary['rows']); ?> รายการ)</td>
                        <td class="pm-num-r"><?php echo h(formatQty($totals['opening_qty'])); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($totals['received_qty'])); ?></td>
                        <td class="pm-num-r"><?php echo number_format($totals['received_value'], 2); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($totals['issued_qty'])); ?></td>
                        <td class="pm-num-r"><?php echo number_format($totals['issued_value'], 2); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($totals['adjusted_qty'])); ?></td>
                        <td class="pm-num-r"><?php echo h(formatQty($totals['closing_qty'])); ?></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </section>

    <?php endif; ?>
</div>
<?php include __DIR__ . '/../../../src/footer.php'; ?>
