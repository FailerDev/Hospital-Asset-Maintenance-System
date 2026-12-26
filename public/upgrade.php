<?php
require_once __DIR__ . '/../src/init.php';
require_once __DIR__ . '/../src/upgrade_runner.php';

if (!isLoggedIn() || !can('system.settings.manage')) {
    $_SESSION['error'] = 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้';
    header('Location: index');
    exit;
}

$applyResults  = null;
$flashError    = null;
$flashSuccess  = null;
$counterResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $flashError = 'CSRF token ไม่ถูกต้อง กรุณาลองใหม่';
    } elseif (isset($_POST['action']) && $_POST['action'] === 'reset_repair_counter') {
        $startFrom = max(1, (int)($_POST['start_from'] ?? 1));
        try {
            $maxId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM repairs")->fetchColumn();

            if ($startFrom <= $maxId) {
                $flashError = "ไม่สามารถตั้งค่าเริ่มต้นที่ {$startFrom} ได้ — มีรายการ ID สูงสุดอยู่ที่ {$maxId} แล้ว (ต้องใส่ค่า > {$maxId})";
            } else {
                $pdo->exec("ALTER TABLE `repairs` AUTO_INCREMENT = {$startFrom}");
                if (function_exists('logAudit')) {
                    logAudit('reset_auto_increment', 'repairs', null, "รีเซ็ต AUTO_INCREMENT ของ repairs เป็น {$startFrom}");
                }
                $flashSuccess = "ตั้งค่าเลขเริ่มต้นของรายการแจ้งซ่อมเป็น <strong>{$startFrom}</strong> เรียบร้อยแล้ว — รายการใหม่จะเริ่มที่เลขนี้";
            }
        } catch (Throwable $e) {
            error_log('upgrade.php reset_repair_counter error: ' . $e->getMessage());
            $flashError = 'ไม่สามารถตั้งค่าเลขเริ่มต้นของรายการแจ้งซ่อมได้ กรุณาลองใหม่หรือตรวจสอบสิทธิ์ฐานข้อมูล';
        }
    } else {
        try {
            $applyResults = dbUpgradeApply($pdo);
        } catch (Throwable $e) {
            error_log('upgrade.php dbUpgradeApply error: ' . $e->getMessage());
            $flashError = 'เกิดข้อผิดพลาดระหว่างอัปเกรดฐานข้อมูล กรุณาตรวจสอบ error log';
        }
    }
}

$issues = dbUpgradeCheck($pdo);

// สรุปตามประเภท
$byType = ['missing_table' => [], 'missing_column' => [], 'missing_setting' => [], 'missing_seed' => []];
foreach ($issues as $issue) {
    $byType[$issue['type']][] = $issue;
}

$pageTitle = 'ตรวจสอบฐานข้อมูล (Upgrade)';
require_once __DIR__ . '/../src/header.php';
?>

<div class="space-y-6 max-w-5xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'ตั้งค่าระบบ', 'href' => 'settings'],
        ['label' => 'ตรวจสอบและอัปเกรดฐานข้อมูล'],
    ]); ?>

    <!-- Page header -->
    <div class="flex items-start justify-between gap-4 flex-wrap">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ตรวจสอบและอัปเกรดฐานข้อมูล</h2>
            <p class="mt-0.5 text-sm fl-t-sub">ตรวจหาตาราง, คอลัมน์ และ settings ที่ขาดหายไป แล้วติดตั้งให้อัตโนมัติ</p>
        </div>
        <a href="settings" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left text-xs"></i>
            กลับหน้าตั้งค่า
        </a>
    </div>

    <?php if ($flashError): ?>
        <?php echo renderFlash('bad', $flashError); ?>
    <?php endif; ?>

    <?php if ($flashSuccess): ?>
    <div class="fl-flash fl-flash-ok" role="status">
        <i class="fa-solid fa-circle-check"></i>
        <span><?php echo $flashSuccess; ?></span>
    </div>
    <?php endif; ?>

    <!-- Apply results -->
    <?php if ($applyResults !== null): ?>
    <div class="fl-box">
        <div class="fl-box-head">
            <?php if (empty($applyResults['errors'])): ?>
                <div class="flex items-center gap-3">
                    <div class="fl-tile fl-tone-ok" style="width:36px;height:36px;font-size:14px;"><i class="fa-solid fa-check"></i></div>
                    <div>
                        <h3>อัปเกรดสำเร็จ</h3>
                        <p class="text-xs fl-t-sub">ดำเนินการ <?php echo count($applyResults['applied']); ?> รายการ</p>
                    </div>
                </div>
            <?php else: ?>
                <div class="flex items-center gap-3">
                    <div class="fl-tile fl-tone-warn" style="width:36px;height:36px;font-size:14px;"><i class="fa-solid fa-triangle-exclamation"></i></div>
                    <div>
                        <h3>อัปเกรดเสร็จสิ้น (มีบางรายการล้มเหลว)</h3>
                        <p class="text-xs fl-t-sub">สำเร็จ <?php echo count($applyResults['applied']); ?> · ล้มเหลว <?php echo count($applyResults['errors']); ?> รายการ</p>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($applyResults['applied'])): ?>
        <div class="px-5 py-3 divide-y fl-bd">
            <?php foreach ($applyResults['applied'] as $r): ?>
            <div class="py-2 flex items-center gap-3 text-sm">
                <i class="fa-solid fa-circle-check text-xs flex-shrink-0" style="color: var(--ok-soft-ink);"></i>
                <span class="fl-t font-mono text-xs"><?php echo htmlspecialchars($r['msg'], ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($applyResults['errors'])): ?>
        <div class="px-5 py-3 fl-toned fl-tone-bad divide-y fl-bd">
            <?php foreach ($applyResults['errors'] as $err): ?>
            <div class="py-2 flex items-start gap-3 text-sm">
                <i class="fa-solid fa-circle-xmark text-xs flex-shrink-0 mt-0.5"></i>
                <span class="font-mono text-xs"><?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Status summary bar -->
    <div class="fl-kpis" style="margin-bottom:0;">
        <?php
        $summaryItems = [
            ['label' => 'ตาราง',     'key' => 'missing_table',   'icon' => 'fa-table',    'tone' => 'fl-tone-info'],
            ['label' => 'คอลัมน์',   'key' => 'missing_column',  'icon' => 'fa-columns',  'tone' => 'fl-tone-brand'],
            ['label' => 'Settings',  'key' => 'missing_setting', 'icon' => 'fa-sliders',  'tone' => 'fl-tone-warn'],
            ['label' => 'Seed Data', 'key' => 'missing_seed',    'icon' => 'fa-database', 'tone' => 'fl-tone-bad'],
        ];
        foreach ($summaryItems as $item):
            $count = count($byType[$item['key']]);
            $ok    = $count === 0;
            $tone  = $ok ? 'fl-tone-ok' : $item['tone'];
        ?>
        <div class="fl-kpi <?php echo $tone; ?>">
            <div class="fl-tile"><i class="fa-solid <?php echo $item['icon']; ?>"></i></div>
            <div class="fl-kpi-body">
                <small><?php echo htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'); ?></small>
                <b class="pm-num"><?php echo $ok ? 'ปกติ' : 'ขาด ' . $count; ?></b>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

        <!-- Issues list -->
        <div class="lg:col-span-2 space-y-4">

            <?php if (empty($issues)): ?>
            <div class="fl-box fl-empty p-8 text-center">
                <div class="fl-tile fl-tone-ok mx-auto mb-3" style="width:56px;height:56px;font-size:24px;">
                    <i class="fa-solid fa-check-double" style="font-size:24px;"></i>
                </div>
                <h3 class="text-base font-bold fl-t-strong mb-1">ฐานข้อมูลสมบูรณ์</h3>
                <p class="text-sm fl-t-sub">ตาราง, คอลัมน์ และ settings ครบถ้วนทั้งหมด ไม่มีสิ่งใดขาดหายไป</p>
            </div>

            <?php else: ?>

            <?php if (!empty($byType['missing_table'])): ?>
            <div class="fl-box">
                <div class="fl-box-head">
                    <div class="flex items-center gap-3">
                        <div class="fl-tile fl-tone-bad" style="width:32px;height:32px;font-size:12px;"><i class="fa-solid fa-table"></i></div>
                        <div>
                            <h3>ตารางที่ขาดหายไป</h3>
                            <p class="text-xs fl-t-sub"><?php echo count($byType['missing_table']); ?> ตาราง</p>
                        </div>
                    </div>
                </div>
                <div class="divide-y fl-bd">
                    <?php foreach ($byType['missing_table'] as $issue): ?>
                    <div class="px-5 py-3 flex items-center gap-3">
                        <i class="fa-solid fa-circle-xmark text-xs" style="color: var(--danger-soft-ink);"></i>
                        <code class="fl-status fl-tone-bad font-mono"><?php echo htmlspecialchars($issue['table'], ENT_QUOTES, 'UTF-8'); ?></code>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($byType['missing_column'])): ?>
            <?php
            $colsByTable = [];
            foreach ($byType['missing_column'] as $issue) {
                $colsByTable[$issue['table']][] = $issue['column'];
            }
            ?>
            <div class="fl-box">
                <div class="fl-box-head">
                    <div class="flex items-center gap-3">
                        <div class="fl-tile fl-tone-brand" style="width:32px;height:32px;font-size:12px;"><i class="fa-solid fa-columns"></i></div>
                        <div>
                            <h3>คอลัมน์ที่ขาดหายไป</h3>
                            <p class="text-xs fl-t-sub"><?php echo count($byType['missing_column']); ?> คอลัมน์ ใน <?php echo count($colsByTable); ?> ตาราง</p>
                        </div>
                    </div>
                </div>
                <div class="divide-y fl-bd">
                    <?php foreach ($colsByTable as $tbl => $cols): ?>
                    <div class="px-5 py-3">
                        <p class="text-xs font-semibold fl-t-sub mb-2">
                            <code class="fl-bg-sunken px-1.5 py-0.5 rounded font-mono fl-t-strong"><?php echo htmlspecialchars($tbl, ENT_QUOTES, 'UTF-8'); ?></code>
                        </p>
                        <div class="flex flex-wrap gap-1.5">
                            <?php foreach ($cols as $col): ?>
                            <span class="fl-status fl-tone-brand font-mono">
                                <i class="fa-solid fa-exclamation text-[10px]"></i>
                                <?php echo htmlspecialchars($col, ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($byType['missing_setting'])): ?>
            <div class="fl-box">
                <div class="fl-box-head">
                    <div class="flex items-center gap-3">
                        <div class="fl-tile fl-tone-warn" style="width:32px;height:32px;font-size:12px;"><i class="fa-solid fa-sliders"></i></div>
                        <div>
                            <h3>Settings keys ที่ขาดหายไป</h3>
                            <p class="text-xs fl-t-sub"><?php echo count($byType['missing_setting']); ?> รายการ</p>
                        </div>
                    </div>
                </div>
                <div class="fl-box-body flex flex-wrap gap-1.5">
                    <?php foreach ($byType['missing_setting'] as $issue): ?>
                    <code class="fl-status fl-tone-warn font-mono"><?php echo htmlspecialchars($issue['key'], ENT_QUOTES, 'UTF-8'); ?></code>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($byType['missing_seed'])): ?>
            <div class="fl-box">
                <div class="fl-box-head">
                    <div class="flex items-center gap-3">
                        <div class="fl-tile fl-tone-bad" style="width:32px;height:32px;font-size:12px;"><i class="fa-solid fa-database"></i></div>
                        <h3>ข้อมูลเริ่มต้น (Seed) ที่ขาดหายไป</h3>
                    </div>
                </div>
                <div class="divide-y fl-bd">
                    <?php foreach ($byType['missing_seed'] as $issue): ?>
                    <div class="px-5 py-3 flex items-center gap-3 text-sm fl-t">
                        <i class="fa-solid fa-triangle-exclamation text-xs" style="color: var(--warn-soft-ink);"></i>
                        <?php echo htmlspecialchars($issue['label'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php endif; ?>
        </div>

        <!-- Action panel -->
        <div class="space-y-4">

            <!-- Apply card -->
            <div class="fl-box">
                <div class="fl-box-head">
                    <div>
                        <h3>ดำเนินการแก้ไข</h3>
                        <p class="text-xs fl-t-sub mt-0.5">ติดตั้งสิ่งที่ขาดหายไปทั้งหมดโดยอัตโนมัติ</p>
                    </div>
                </div>
                <div class="fl-box-body">
                    <?php if (empty($issues)): ?>
                    <div class="text-center py-2">
                        <i class="fa-solid fa-circle-check text-3xl mb-2" style="color: var(--ok-soft-ink);"></i>
                        <p class="text-sm fl-t-sub">ฐานข้อมูลสมบูรณ์แล้ว ไม่มีอะไรต้องแก้ไข</p>
                    </div>
                    <?php else: ?>
                    <p class="text-sm fl-t mb-4">
                        พบปัญหา <strong class="fl-t-strong pm-num"><?php echo count($issues); ?></strong> รายการ
                        กดปุ่มด้านล่างเพื่อแก้ไขทั้งหมดในครั้งเดียว
                    </p>
                    <form method="POST" id="applyUpgradeForm">
                        <?php echo csrfField(); ?>
                        <button type="button" id="applyUpgradeBtn" class="cc-btn cc-btn-primary w-full">
                            <i class="fa-solid fa-wand-magic-sparkles text-xs"></i>
                            ติดตั้ง / แก้ไขทั้งหมด
                        </button>
                    </form>
                    <?php endif; ?>

                    <form method="GET" class="mt-3">
                        <button type="submit" class="cc-btn cc-btn-ghost w-full">
                            <i class="fa-solid fa-rotate text-xs"></i>
                            ตรวจสอบใหม่
                        </button>
                    </form>
                </div>
            </div>

            <!-- Info card -->
            <div class="fl-box fl-bg-sunken">
                <div class="fl-box-body">
                    <p class="text-xs font-bold fl-t-strong mb-2 flex items-center gap-1.5">
                        <i class="fa-solid fa-circle-info fl-t-brand"></i>
                        เกี่ยวกับ Upgrade Runner
                    </p>
                    <ul class="text-xs fl-t-sub space-y-1.5 leading-relaxed">
                        <li>• ตรวจสอบ <strong class="fl-t-strong pm-num"><?php echo count(_upgradeExpectedTables()); ?></strong> ตาราง</li>
                        <li>• ตรวจสอบ <strong class="fl-t-strong pm-num"><?php echo count(_upgradeRequiredSettings()); ?></strong> settings keys</li>
                        <li>• รันซ้ำได้ปลอดภัย — เพิ่มเฉพาะสิ่งที่ขาด</li>
                        <li>• ไม่แก้ไขหรือลบข้อมูลเดิม</li>
                        <li>• ใช้ <code class="font-mono">CREATE TABLE IF NOT EXISTS</code> และ <code class="font-mono">INSERT IGNORE</code></li>
                    </ul>
                </div>
            </div>

            <!-- DB info -->
            <div class="fl-box">
                <div class="fl-box-body">
                    <p class="text-xs font-bold fl-t-strong mb-2 flex items-center gap-1.5">
                        <i class="fa-solid fa-database fl-t-brand"></i>
                        ข้อมูลฐานข้อมูล
                    </p>
                    <?php
                    try {
                        $dbVersion = $pdo->query("SELECT VERSION()")->fetchColumn();
                        $dbName    = $pdo->query("SELECT DATABASE()")->fetchColumn();
                        $tableCount = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchColumn();
                    } catch (PDOException $e) {
                        $dbVersion = '—'; $dbName = '—'; $tableCount = '—';
                    }
                    ?>
                    <dl class="text-xs fl-t-sub space-y-1.5">
                        <div class="flex justify-between gap-2">
                            <dt>ฐานข้อมูล</dt>
                            <dd class="font-mono fl-t-strong"><?php echo htmlspecialchars((string)$dbName, ENT_QUOTES, 'UTF-8'); ?></dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt>เวอร์ชัน</dt>
                            <dd class="font-mono fl-t-strong"><?php echo htmlspecialchars((string)$dbVersion, ENT_QUOTES, 'UTF-8'); ?></dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt>ตารางทั้งหมด</dt>
                            <dd class="font-mono fl-t-strong pm-num"><?php echo htmlspecialchars((string)$tableCount, ENT_QUOTES, 'UTF-8'); ?> ตาราง</dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt>ตรวจสอบเมื่อ</dt>
                            <dd class="font-mono fl-t-strong pm-num"><?php echo date('H:i:s'); ?></dd>
                        </div>
                    </dl>
                </div>
            </div>

        </div>
    </div>

    <!-- ===== Sequence / Auto-increment tools ===== -->
    <?php
    try {
        $repairCount   = (int)$pdo->query("SELECT COUNT(*) FROM repairs")->fetchColumn();
        $repairMaxId   = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM repairs")->fetchColumn();
        $repairAutoInc = (int)$pdo->query(
            "SELECT AUTO_INCREMENT FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'repairs'"
        )->fetchColumn();
        $counterOk = true;
    } catch (PDOException $e) {
        $counterOk = false;
        $repairCount = $repairMaxId = $repairAutoInc = 0;
    }
    ?>
    <?php if ($counterOk): ?>
    <section class="space-y-3">
        <h3 class="text-base font-bold fl-t-strong flex items-center gap-2">
            <i class="fa-solid fa-arrow-up-1-9 fl-t-brand text-sm"></i>
            เครื่องมือจัดการลำดับหมายเลข
        </h3>

        <div class="fl-box">
            <div class="fl-box-head">
                <div class="flex items-center gap-3">
                    <div class="fl-tile fl-tone-warn" style="width:36px;height:36px;font-size:14px;"><i class="fa-solid fa-hashtag"></i></div>
                    <div>
                        <h3>รีเซ็ตเลขรายการแจ้งซ่อม</h3>
                        <p class="text-xs fl-t-sub">ตั้งค่า AUTO_INCREMENT ของตาราง repairs</p>
                    </div>
                </div>
                <div class="flex items-center gap-3 text-xs fl-t-sub flex-wrap">
                    <span><strong class="fl-t-strong pm-num"><?php echo number_format($repairCount); ?></strong> รายการ</span>
                    <span>ID สูงสุด <code class="fl-status fl-tone-neutral font-mono"><?php echo $repairMaxId ?: '—'; ?></code></span>
                    <span>เลขถัดไป <code class="fl-status fl-tone-brand font-mono"><?php echo $repairAutoInc; ?></code></span>
                </div>
            </div>

            <div class="fl-box-body">
                <?php if ($repairCount > 0): ?>
                <div class="fl-toned fl-tone-warn rounded-xl p-4 mb-4 text-xs flex items-start gap-2.5">
                    <i class="fa-solid fa-triangle-exclamation mt-0.5 flex-shrink-0"></i>
                    <div>
                        <p class="font-semibold">มีรายการแจ้งซ่อมอยู่ <?php echo number_format($repairCount); ?> รายการ (ID สูงสุด = <?php echo $repairMaxId; ?>)</p>
                        <p class="mt-0.5">สามารถตั้งค่าเริ่มต้นได้เฉพาะค่าที่ <strong>มากกว่า <?php echo $repairMaxId; ?></strong> เท่านั้น หากต้องการเริ่มจาก 1 ให้ลบข้อมูลทดสอบออกก่อน</p>
                    </div>
                </div>
                <?php else: ?>
                <div class="fl-toned fl-tone-ok rounded-xl p-4 mb-4 text-xs flex items-center gap-2.5">
                    <i class="fa-solid fa-circle-check flex-shrink-0"></i>
                    <span>ตารางว่างเปล่า — สามารถเริ่มนับใหม่จากเลขใดก็ได้</span>
                </div>
                <?php endif; ?>

                <form method="POST" id="resetCounterForm" class="flex items-end gap-3 flex-wrap">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="reset_repair_counter">

                    <div class="fl-field flex-1" style="min-width:160px;">
                        <label for="start_from" class="cc-label">เริ่มนับจากเลข</label>
                        <input type="number" id="start_from" name="start_from"
                               value="<?php echo (int)($repairMaxId + 1); ?>" min="<?php echo (int)($repairMaxId + 1); ?>"
                               class="cc-input font-mono pm-num">
                    </div>

                    <button type="button" id="resetCounterBtn" class="cc-btn cc-btn-primary whitespace-nowrap">
                        <i class="fa-solid fa-rotate-left text-xs"></i>
                        ตั้งค่าเลขเริ่มต้น
                    </button>
                </form>
            </div>
        </div>
    </section>
    <?php endif; ?>

</div>

<script>
document.getElementById('applyUpgradeBtn')?.addEventListener('click', async function() {
    const ok = await pmConfirm('การดำเนินการนี้ปลอดภัย — จะเพิ่มเฉพาะสิ่งที่ขาด ไม่ลบหรือแก้ไขข้อมูลเดิม', {
        title: 'ยืนยันการติดตั้ง schema ที่ขาดหายไป?',
        confirmText: 'ติดตั้ง / แก้ไข'
    });
    if (ok) document.getElementById('applyUpgradeForm')?.submit();
});

document.getElementById('resetCounterBtn')?.addEventListener('click', async function() {
    const form = document.getElementById('resetCounterForm');
    if (!form) return;
    const start = parseInt(form.start_from.value, 10) || 1;
    const ok = await pmConfirm('รายการแจ้งซ่อมใหม่ถัดไปจะได้รับเลข ' + start + ' (ถ้าไม่มีรายการที่ ID มากกว่านั้นอยู่แล้ว)', {
        title: 'ยืนยันตั้งค่าเลขเริ่มต้นเป็น ' + start + '?',
        confirmText: 'ยืนยัน'
    });
    if (ok) form.submit();
});
</script>

<?php require_once __DIR__ . '/../src/footer.php'; ?>
