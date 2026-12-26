<?php
// public/pm/settings/health.php — หน้าสุขภาพระบบและการเติบโตของข้อมูล (A08 Task 2)
$pageTitle = 'สุขภาพระบบ';
require __DIR__ . '/../../../src/init.php';

requirePermission('system.settings.manage');

require_once __DIR__ . '/../../../src/modules/shared/metrics.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** แปลงไบต์เป็นหน่วยที่คนอ่านได้ (KB/MB/GB) */
function hzBytes(int $bytes): string
{
    if ($bytes <= 0) {
        return '0 KB';
    }
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = (int)floor(log($bytes, 1024));
    $i = max(0, min($i, count($units) - 1));
    $value = $bytes / (1024 ** $i);
    return number_format($value, $i === 0 ? 0 : 1) . ' ' . $units[$i];
}

/** ป้ายภาษาไทยสื่อความหมายของแต่ละ metric_key สำหรับการ์ดและตารางแนวโน้ม */
function hzMetricLabels(): array
{
    return [
        'rows_audit_logs'      => ['label' => 'บันทึกการใช้งานระบบ (audit_logs)',      'kind' => 'count', 'icon' => 'fa-clock-rotate-left'],
        'rows_assets'          => ['label' => 'รายการครุภัณฑ์ (assets)',               'kind' => 'count', 'icon' => 'fa-boxes-stacked'],
        'rows_repairs'         => ['label' => 'รายการแจ้งซ่อม (repairs)',              'kind' => 'count', 'icon' => 'fa-screwdriver-wrench'],
        'rows_attachments'     => ['label' => 'ไฟล์แนบในระบบ (attachments)',           'kind' => 'count', 'icon' => 'fa-paperclip'],
        'rows_approvals'       => ['label' => 'ประวัติการอนุมัติ (approvals)',         'kind' => 'count', 'icon' => 'fa-stamp'],
        'rows_users'           => ['label' => 'บัญชีผู้ใช้งาน (users)',                 'kind' => 'count', 'icon' => 'fa-users'],
        'rows_stock_ledger'    => ['label' => 'รายการบัญชีวัสดุ (stock_ledger)',       'kind' => 'count', 'icon' => 'fa-book-open'],
        'db_data_bytes'        => ['label' => 'ขนาดข้อมูลในฐานข้อมูล',                 'kind' => 'bytes', 'icon' => 'fa-database'],
        'db_index_bytes'       => ['label' => 'ขนาดดัชนี (Index) ในฐานข้อมูล',         'kind' => 'bytes', 'icon' => 'fa-magnifying-glass-chart'],
        'table_count'          => ['label' => 'จำนวนตารางฐานข้อมูลทั้งหมด',            'kind' => 'count', 'icon' => 'fa-table'],
        'repair_list_query_ms' => ['label' => 'เวลาค้นหารายการแจ้งซ่อมล่าสุด',         'kind' => 'ms',    'icon' => 'fa-gauge-high'],
    ];
}

function hzFormatValue(string $key, int $value): string
{
    $kind = hzMetricLabels()[$key]['kind'] ?? 'count';
    if ($kind === 'bytes') {
        return hzBytes($value);
    }
    if ($kind === 'ms') {
        return number_format($value) . ' มิลลิวินาที';
    }
    return number_format($value);
}

// ---------------------------------------------------------------------------
// POST: เก็บตัววัดเดี๋ยวนี้
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'capture_now') {
    if (!verifyCsrfToken()) {
        $_SESSION['hz_error'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    } else {
        try {
            $saved = captureMetrics();
            logAudit('metrics_capture', 'system_metrics', null, 'เก็บตัววัดสุขภาพระบบด้วยตนเอง (' . count($saved) . ' รายการ)');
            $_SESSION['hz_success'] = 'เก็บตัววัดของวันนี้เรียบร้อยแล้ว (' . count($saved) . ' รายการ)';
        } catch (Throwable $e) {
            error_log('health.php (capture_now): ' . $e->getMessage());
            $_SESSION['hz_error'] = 'เก็บตัววัดไม่สำเร็จ กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        }
    }
    header('Location: ' . publicUrl('pm/settings/health'));
    exit;
}

$successMsg = $_SESSION['hz_success'] ?? null;
$errorMsg   = $_SESSION['hz_error'] ?? null;
unset($_SESSION['hz_success'], $_SESSION['hz_error']);

// ---------------------------------------------------------------------------
// เตรียมข้อมูลแสดงผล
// ---------------------------------------------------------------------------
$warnings   = [];
$latest     = [];
$thresholds = metricThresholds();
$loadError  = null;
try {
    $warnings = metricWarnings();
    $latest   = metricLatest();
} catch (Throwable $e) {
    error_log('health.php (load): ' . $e->getMessage());
    $loadError = 'ไม่สามารถโหลดข้อมูลตัววัดได้ในขณะนี้';
}

// ตัววัดหลักที่แสดงในตารางแนวโน้ม 30 วันล่าสุด
$trendKeys    = ['rows_repairs', 'rows_assets', 'rows_audit_logs', 'db_data_bytes', 'repair_list_query_ms'];
$trendHistory = [];
$trendDates   = [];
if ($loadError === null) {
    foreach ($trendKeys as $key) {
        $rows = metricHistory($key, 30);
        $trendHistory[$key] = [];
        foreach ($rows as $row) {
            $trendHistory[$key][$row['captured_on']] = (int)$row['metric_value'];
            $trendDates[$row['captured_on']] = true;
        }
    }
    krsort($trendDates);
    $trendDates = array_keys($trendDates);
}

$metricLabels = hzMetricLabels();

include __DIR__ . '/../../../src/header.php';
?>
<style>
    .hz-details-summary { cursor: pointer; list-style: none; }
    .hz-details-summary::-webkit-details-marker { display: none; }
    .hz-details-summary::marker { content: ""; }
    .hz-details-chevron { color: var(--ink-subtle); transition: transform .18s ease; margin-left: auto; }
    details[open] > .hz-details-summary .hz-details-chevron { transform: rotate(180deg); }
</style>

<div class="pm-th space-y-6">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'จัดการข้อมูลหลัก', 'href' => publicUrl('pm/settings/master')],
        ['label' => 'สุขภาพระบบ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-semibold fl-t-strong tracking-tight">สุขภาพระบบ</h2>
            <p class="text-sm fl-t-sub mt-0.5">ติดตามการเติบโตของข้อมูลและประสิทธิภาพฐานข้อมูลเทียบกับเกณฑ์เฝ้าระวังของระบบ</p>
            <p class="text-xs fl-t-sub mt-1">
                <i class="fa-solid fa-code-branch" aria-hidden="true"></i>
                เวอร์ชันระบบ (Application Version): <strong class="pm-num">v<?php echo htmlspecialchars(appVersion(), ENT_QUOTES, 'UTF-8'); ?></strong>
                &middot; PHP <?php echo htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8'); ?>
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <form method="POST" id="hzCaptureForm">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="capture_now">
                <button type="submit" id="hzCaptureBtn" class="cc-btn cc-btn-primary">
                    <i class="fa-solid fa-arrows-rotate"></i>
                    เก็บตัววัดเดี๋ยวนี้
                </button>
            </form>
            <a href="<?php echo h(publicUrl('pm/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกพัสดุ
            </a>
        </div>
    </div>

    <?php if ($successMsg !== null): echo renderFlash('ok', $successMsg); endif; ?>
    <?php if ($errorMsg !== null): echo renderFlash('bad', $errorMsg); endif; ?>

    <?php if ($loadError !== null): ?>
        <?php echo renderFlash('warn', $loadError); ?>
    <?php else: ?>

    <!-- ============= แถบสถานะบนสุด ============= -->
    <?php if (!empty($warnings)): ?>
    <div class="fl-flash fl-flash-bad" role="alert">
        <i class="fa-solid fa-triangle-exclamation mt-0.5"></i>
        <div>
            <p class="font-semibold">พบตัววัด <?php echo count($warnings); ?> รายการที่เกินเกณฑ์เฝ้าระวังแล้ว</p>
            <ul class="list-disc pl-4 mt-1 space-y-1 text-sm">
                <?php foreach ($warnings as $w): ?>
                <li><?php echo h($w['message']); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
    <?php else: ?>
        <?php echo renderFlash('ok', 'ทุกตัววัดอยู่ในเกณฑ์ปกติ ไม่มีรายการที่ต้องดำเนินการเพิ่มเติม'); ?>
    <?php endif; ?>

    <!-- ============= การ์ดตัววัดล่าสุด ============= -->
    <section class="space-y-3">
        <h3 class="text-base font-semibold fl-t-strong">ตัววัดล่าสุด</h3>
        <?php if (empty($latest)): ?>
        <div class="fl-box">
            <div class="fl-box-body">
                <div class="fl-empty">
                    <i class="fa-solid fa-circle-info text-2xl mb-2 fl-t-sub"></i>
                    <p class="fl-t-sub">ยังไม่เคยเก็บตัววัดเลยสักครั้ง — กดปุ่ม "เก็บตัววัดเดี๋ยวนี้" ด้านบนเพื่อเริ่มบันทึกข้อมูล</p>
                </div>
            </div>
        </div>
        <?php else: ?>
        <div class="fl-kpis">
            <?php foreach ($latest as $key => $info):
                $thresholdRule = $thresholds[$key] ?? null;
                $isOver = $thresholdRule !== null && $info['value'] > $thresholdRule['limit'];
                $meta   = $metricLabels[$key] ?? ['label' => $key, 'icon' => 'fa-chart-simple'];
            ?>
            <div class="fl-kpi <?php echo $isOver ? 'fl-toned fl-tone-bad' : ''; ?>">
                <div class="fl-tile fl-toned <?php echo $isOver ? 'fl-tone-bad' : 'fl-tone-brand'; ?>">
                    <i class="fa-solid <?php echo h($meta['icon']); ?>"></i>
                </div>
                <div class="fl-kpi-body">
                    <small><?php echo h($meta['label']); ?></small>
                    <b class="pm-num"><?php echo h(hzFormatValue($key, $info['value'])); ?></b>
                    <em>ข้อมูล ณ วันที่ <?php echo h(thaiDate($info['captured_on'], false)); ?></em>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>

    <!-- ============= ตารางแนวโน้ม 30 วันล่าสุด ============= -->
    <section class="fl-box overflow-hidden">
        <div class="fl-box-head">
            <h3 class="text-base font-semibold fl-t-strong">แนวโน้ม 30 วันล่าสุด</h3>
            <p class="text-xs fl-t-sub mt-0.5">เปรียบเทียบค่าตัววัดหลักของระบบพัสดุย้อนหลัง</p>
        </div>
        <?php if (empty($trendDates)): ?>
        <div class="fl-box-body">
            <div class="fl-empty">
                <i class="fa-solid fa-chart-line text-2xl mb-2 fl-t-sub"></i>
                <p class="fl-t-sub">ยังไม่มีข้อมูลย้อนหลัง — เมื่อมีการเก็บตัววัดต่อเนื่องในวันถัดไป แนวโน้มจะแสดงในตารางนี้</p>
            </div>
        </div>
        <?php else: ?>
        <div class="fl-table-wrap">
            <table class="fl-table" style="min-width: 780px;">
                <thead>
                    <tr>
                        <th class="pm-label">วันที่</th>
                        <?php foreach ($trendKeys as $key): ?>
                        <th class="pm-label text-right"><?php echo h($metricLabels[$key]['label'] ?? $key); ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($trendDates as $date): ?>
                    <tr>
                        <td class="whitespace-nowrap pm-num"><?php echo h(thaiDate($date, false)); ?></td>
                        <?php foreach ($trendKeys as $key):
                            $val = $trendHistory[$key][$date] ?? null;
                        ?>
                        <td class="pm-num-r">
                            <?php echo $val === null ? '<span class="fl-t-sub">-</span>' : h(hzFormatValue($key, $val)); ?>
                        </td>
                        <?php endforeach; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- ============= เกณฑ์ที่ระบบเฝ้าอยู่ (metricThresholds) ============= -->
    <section class="fl-box overflow-hidden">
        <div class="fl-box-head">
            <h3 class="text-base font-semibold fl-t-strong">เกณฑ์เฝ้าระวังของระบบ</h3>
            <p class="text-xs fl-t-sub mt-0.5">เกณฑ์มาตรฐานสำหรับแจ้งเตือนเมื่อปริมาณข้อมูลหรือเวลาค้นหาเข้าใกล้ขีดจำกัด (ตั้งค่าโดยผู้พัฒนาระบบ)</p>
        </div>
        <div class="fl-table-wrap">
            <table class="fl-table min-w-[600px]">
                <thead>
                    <tr>
                        <th class="pm-label">ตัววัด</th>
                        <th class="pm-label text-right">เกณฑ์เฝ้าระวัง</th>
                        <th class="pm-label text-right">ค่าล่าสุด</th>
                        <th class="pm-label text-center">สถานะ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($thresholds as $key => $rule):
                        $currentValue = $latest[$key]['value'] ?? null;
                        $isOver = $currentValue !== null && $currentValue > $rule['limit'];
                    ?>
                    <tr>
                        <td class="whitespace-nowrap"><?php echo h($rule['label']); ?></td>
                        <td class="pm-num-r whitespace-nowrap"><?php echo number_format($rule['limit']); ?> <?php echo h($rule['unit']); ?></td>
                        <td class="pm-num-r whitespace-nowrap"><?php echo $currentValue === null ? '-' : number_format($currentValue) . ' ' . h($rule['unit']); ?></td>
                        <td class="text-center whitespace-nowrap">
                            <?php if ($currentValue === null): ?>
                                <span class="fl-status fl-tone-neutral">ยังไม่มีข้อมูล</span>
                            <?php elseif ($isOver): ?>
                                <span class="fl-status fl-tone-bad">
                                    <i class="fa-solid fa-triangle-exclamation"></i> เกินเกณฑ์
                                </span>
                            <?php else: ?>
                                <span class="fl-status fl-tone-ok">
                                    <i class="fa-solid fa-circle-check"></i> ปกติ
                                </span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ============= ข้อมูลเทคนิคสำหรับผู้ดูแลระบบ (ซ่อนใน <details>) ============= -->
    <details class="fl-box overflow-hidden">
        <summary class="hz-details-summary fl-box-head flex items-center gap-3">
            <i class="fa-solid fa-terminal fl-t-brand"></i>
            <div>
                <h3 class="text-sm font-semibold fl-t-strong">สำหรับผู้ดูแลระบบ: การตั้งค่าเก็บตัววัดอัตโนมัติ (CLI / Cron)</h3>
                <p class="text-xs fl-t-sub">ดูคำสั่งสำหรับตั้ง Task Scheduler หรือ crontab เพื่อให้ระบบเก็บตัววัดทุกวันโดยอัตโนมัติ</p>
            </div>
            <i class="fa-solid fa-chevron-down hz-details-chevron" aria-hidden="true"></i>
        </summary>
        <div class="fl-box-body space-y-2 text-sm fl-t">
            <p>สามารถตั้งเวลาให้เซิร์ฟเวอร์รันคำสั่งด้านล่างวันละ 1 ครั้ง (ดูตัวอย่างการตั้งค่าเพิ่มเติมในคอมเมนต์หัวไฟล์ของสคริปต์):</p>
            <pre class="p-3 rounded-lg border fl-bd font-mono text-xs overflow-x-auto" style="background: var(--sunken);">php tools/cron_metrics.php</pre>
        </div>
    </details>

    <?php endif; ?>
</div>

<script>
(function () {
    var form = document.getElementById('hzCaptureForm');
    var btn = document.getElementById('hzCaptureBtn');
    if (form && btn) {
        form.addEventListener('submit', function () {
            if (typeof setLoading === 'function') {
                setLoading(btn, true);
            } else {
                btn.disabled = true;
            }
        });
    }
})();
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
