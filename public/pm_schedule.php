<?php
// =============================================================================
// pm_schedule.php — Preventive Maintenance: รายการครุภัณฑ์การแพทย์ที่ต้อง calibrate
//
// เดิมชื่อ pm.php แต่ '/pm' ชนกับโฟลเดอร์ public/pm/ (ระบบพัสดุ) — .htaccess ตัด .php ออกจาก
// URL เสมอ (ทำให้ /pm.php กลายเป็น /pm) แล้ว Apache DirectorySlash เจอว่า /pm ตรงกับโฟลเดอร์จริง
// จึง redirect ไป /pm/ ซึ่งเสิร์ฟ pm/index.php (หน้าแรกระบบพัสดุ) แทนที่จะเสิร์ฟไฟล์นี้ ไม่มีทาง
// เข้าถึงไฟล์นี้ได้เลยทาง HTTP ตราบใดที่ยังชื่อ pm.php อยู่ (บั๊กเดิมตั้งแต่ A07 เพิ่ม public/pm/
// เข้ามา) — เปลี่ยนชื่อไฟล์แก้ตรงจุดแทนการเพิ่มข้อยกเว้นใน .htaccess เพื่อไม่ให้เกิดชนซ้ำแบบนี้อีก
// ในอนาคตถ้ามีคนสร้างโฟลเดอร์ชื่อ "pm_schedule" ขึ้นมา (ซึ่งไม่มีเหตุผลจะทำ)
// =============================================================================
$pageTitle = "PM Schedule (Calibration)";
require_once __DIR__ . '/../src/init.php';

requirePermission('repair.repair.manage');

// ---- ดึงข้อมูล medical assets (ไม่รวมที่จำหน่ายแล้ว) + LEFT JOIN medical_specs ----
$stmt = $pdo->query("
    SELECT a.id, a.asset_code, a.name, a.location, a.responsible_person, a.status,
           ms.brand, ms.model_number, ms.manufacturer,
           ms.calibration_date, ms.next_calibration,
           d.name AS dept_name,
           DATEDIFF(ms.next_calibration, CURDATE()) AS days_until
    FROM assets a
    LEFT JOIN medical_specs ms ON ms.asset_id = a.id
    LEFT JOIN departments d ON d.id = a.department_id
    WHERE a.deleted_at IS NULL AND a.category = 'medical' AND a.status != 'จำหน่าย'
    ORDER BY ms.next_calibration IS NULL, ms.next_calibration
");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ---- จัดกลุ่มตามสถานะ ----
$groups = ['overdue' => [], 'urgent' => [], 'soon' => [], 'ok' => [], 'missing' => []];
foreach ($rows as $r) {
    if ($r['next_calibration'] === null) {
        $groups['missing'][] = $r;
    } elseif ($r['days_until'] < 0) {
        $groups['overdue'][] = $r;
    } elseif ($r['days_until'] <= 30) {
        $groups['urgent'][] = $r;
    } elseif ($r['days_until'] <= 90) {
        $groups['soon'][] = $r;
    } else {
        $groups['ok'][] = $r;
    }
}

$totalMedical = count($rows);
// Compliance = เครื่องมือแพทย์ที่ยังไม่เกินกำหนดสอบเทียบ (days_until >= 0 รวม ok + soon + urgent)
$compliance = $totalMedical > 0
    ? round(((count($groups['ok']) + count($groups['soon']) + count($groups['urgent'])) / $totalMedical) * 100, 1)
    : 0;

include __DIR__ . '/../src/header.php';
?>

<style>
.pm-sched-row { transition: background-color 0.15s ease; }
.pm-sched-row:hover { background-color: color-mix(in srgb, var(--from) 6%, transparent); }
.pm-overdue-date { color: var(--danger-soft-ink); }
</style>

<div class="space-y-5 max-w-7xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม', 'href' => 'repair_list'],
        ['label' => 'ตารางบำรุงรักษา (PM Schedule)'],
    ]); ?>

    <div>
        <h2 class="text-xl font-bold fl-t-strong tracking-tight">ตารางบำรุงรักษาและสอบเทียบ (PM Schedule)</h2>
        <p class="text-sm fl-t-sub mt-0.5">รายการเครื่องมือแพทย์ที่ต้องสอบเทียบ (Calibration) — เรียงตามวันครบกำหนดใกล้สุด</p>
    </div>

    <!-- Stats -->
    <div class="fl-kpis">
        <a href="#sec-overdue" class="fl-kpi">
            <div class="fl-tile fl-tone-bad"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i></div>
            <div class="fl-kpi-body">
                <small>เกินกำหนด</small>
                <b><?php echo number_format(count($groups['overdue'])); ?></b>
                <em>ต้องดำเนินการด่วน</em>
            </div>
        </a>
        <a href="#sec-urgent" class="fl-kpi">
            <div class="fl-tile fl-tone-warn"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></div>
            <div class="fl-kpi-body">
                <small>ใกล้ครบกำหนด (≤ 30 วัน)</small>
                <b><?php echo number_format(count($groups['urgent'])); ?></b>
                <em>เตรียมนัดหมาย</em>
            </div>
        </a>
        <a href="#sec-soon" class="fl-kpi">
            <div class="fl-tile fl-tone-info"><i class="fa-solid fa-clock" aria-hidden="true"></i></div>
            <div class="fl-kpi-body">
                <small>31–90 วัน</small>
                <b><?php echo number_format(count($groups['soon'])); ?></b>
                <em>กำหนดถัดไป</em>
            </div>
        </a>
        <a href="#sec-ok" class="fl-kpi">
            <div class="fl-tile fl-tone-ok"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></div>
            <div class="fl-kpi-body">
                <small>ปกติ (&gt; 90 วัน)</small>
                <b><?php echo number_format(count($groups['ok'])); ?></b>
                <em>ยังไม่ครบกำหนด</em>
            </div>
        </a>
        <div class="fl-kpi">
            <div class="fl-tile fl-tone-brand"><i class="fa-solid fa-percent" aria-hidden="true"></i></div>
            <div class="fl-kpi-body">
                <small>Compliance</small>
                <b><?php echo $compliance; ?>%</b>
                <em>จากทั้งหมด <?php echo number_format($totalMedical); ?> รายการ</em>
            </div>
        </div>
    </div>

    <?php
    $sectionMeta = [
        'overdue' => ['fl-tone-bad',     'fa-circle-exclamation',    'เกินกำหนด — ต้องดำเนินการด่วน'],
        'urgent'  => ['fl-tone-warn',    'fa-triangle-exclamation',  'ใกล้ครบกำหนด (≤ 30 วัน)'],
        'soon'    => ['fl-tone-info',    'fa-clock',                 'กำหนดถัดไป (31–90 วัน)'],
        'ok'      => ['fl-tone-ok',      'fa-circle-check',          'ปกติ (> 90 วัน)'],
        'missing' => ['fl-tone-neutral', 'fa-circle-question',       'ไม่ระบุวันสอบเทียบ'],
    ];

    foreach ($sectionMeta as $key => $meta):
        $list = $groups[$key];
        if (empty($list)) continue;
        [$toneCls, $icon, $label] = $meta;
    ?>
    <section id="sec-<?php echo $key; ?>" class="fl-box">
        <div class="fl-box-head">
            <div class="flex items-center gap-3">
                <div class="w-8 h-8 rounded-lg flex items-center justify-center fl-toned <?php echo $toneCls; ?>">
                    <i class="fa-solid <?php echo $icon; ?> text-sm" aria-hidden="true"></i>
                </div>
                <h3><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></h3>
            </div>
            <span class="fl-status <?php echo $toneCls; ?> pm-num">
                <?php echo number_format(count($list)); ?> รายการ
            </span>
        </div>
        <div class="divide-y fl-bd">
            <?php foreach ($list as $r):
                $isOverdue = $r['days_until'] !== null && $r['days_until'] < 0;
            ?>
            <div class="px-5 py-3.5 flex flex-wrap items-center gap-4 pm-sched-row">
                <div class="w-10 h-10 rounded-lg flex items-center justify-center flex-shrink-0 fl-toned <?php echo $toneCls; ?>">
                    <i class="fa-solid fa-stethoscope text-sm" aria-hidden="true"></i>
                </div>
                <div class="flex-1 min-w-0">
                    <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <p class="text-xs fl-t-sub mt-0.5 truncate">
                        <span class="font-mono"><?php echo htmlspecialchars($r['asset_code'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php if (!empty($r['brand'])): ?><span class="mx-1">·</span><?php echo htmlspecialchars($r['brand'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?>
                        <?php if (!empty($r['dept_name'])): ?><span class="mx-1">·</span><?php echo htmlspecialchars($r['dept_name'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?>
                    </p>
                </div>
                <div class="text-right">
                    <?php if ($r['next_calibration']): ?>
                        <p class="text-sm font-semibold <?php echo $isOverdue ? 'pm-overdue-date' : 'fl-t-strong'; ?>">
                            <?php echo htmlspecialchars(thaiDate($r['next_calibration'], false), ENT_QUOTES, 'UTF-8'); ?>
                        </p>
                        <p class="text-xs mt-0.5">
                            <?php
                            $d = (int)$r['days_until'];
                            if ($d < 0)       echo '<span class="fl-status fl-tone-bad pm-num">เกินมา ' . abs($d) . ' วัน</span>';
                            elseif ($d === 0) echo '<span class="fl-status fl-tone-warn">ครบวันนี้</span>';
                            else              echo '<span class="fl-t-sub pm-num">อีก ' . $d . ' วัน</span>';
                            ?>
                        </p>
                    <?php else: ?>
                        <p class="text-xs fl-t-sub italic">ไม่ระบุ</p>
                    <?php endif; ?>
                </div>
                <div class="flex gap-1.5">
                    <a href="<?php echo htmlspecialchars(publicUrl('pm/asset/detail?asset_id=' . (int)$r['id']), ENT_QUOTES, 'UTF-8'); ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="รายละเอียดครุภัณฑ์" aria-label="รายละเอียด <?php echo htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-circle-info text-xs" aria-hidden="true"></i>
                    </a>
                    <a href="asset_form?action=edit&id=<?php echo (int)$r['id']; ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="อัปเดตวันสอบเทียบ / แก้ไข" aria-label="แก้ไข <?php echo htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-pen text-xs" aria-hidden="true"></i>
                    </a>
                    <a href="repair?asset_id=<?php echo (int)$r['id']; ?>" class="cc-btn cc-btn-ghost cc-btn-sm" title="แจ้งซ่อม / PM" aria-label="แจ้งซ่อม <?php echo htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-screwdriver-wrench text-xs" aria-hidden="true"></i>
                    </a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endforeach; ?>

    <?php if ($totalMedical === 0): ?>
    <div class="fl-box">
        <div class="fl-empty">
            <i class="fa-solid fa-stethoscope" aria-hidden="true"></i>
            <b>ยังไม่มีครุภัณฑ์การแพทย์ในระบบ</b>
            <p>เพิ่มครุภัณฑ์ประเภทการแพทย์พร้อมระบุวันสอบเทียบถัดไปเพื่อติดตามตาราง PM</p>
            <a href="asset_form" class="cc-btn cc-btn-primary cc-btn-sm mt-2">
                <i class="fa-solid fa-plus text-xs" aria-hidden="true"></i>เพิ่มครุภัณฑ์
            </a>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../src/footer.php'; ?>
