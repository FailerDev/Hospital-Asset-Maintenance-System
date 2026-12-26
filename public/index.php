<?php
$pageTitle = "หน้าหลัก";
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/init.php';
require_once __DIR__ . '/../src/modules/shared/dashboard_widgets.php';

$userId = $_SESSION['user_id'] ?? null;
$dashboardPending = dashboardPendingWidgets($userId);
$dashboardKpis    = dashboardModuleKpis($userId);
if (canManage()) {
    // "ครุภัณฑ์ทั้งหมด" ซ้ำกับการ์ดสถิติของ Admin View ด้านล่างอยู่แล้ว (ดู $stats ในบล็อก
    // canManage()) กรองออกเฉพาะตรงนี้เท่านั้น ไม่ใช่ตัดออกจากโมดูล — ผู้ใช้ที่มี asset.asset.view
    // แต่ไม่ใช่ canManage() ไม่มีการ์ดสถิติสำรอง ต้องยังเห็นตัวเลขนี้ในส่วน "ภาพรวมระบบพัสดุ" เหมือนเดิม
    $dashboardKpis = array_values(array_filter($dashboardKpis, fn($t) => $t['label'] !== 'ครุภัณฑ์ทั้งหมด'));
}

require_once __DIR__ . '/../src/modules/shared/nav.php';

/** วน navTree() แบบ recursive เก็บเฉพาะโหนดที่เป็นลิงก์จริง (มี url) — เหมือนกับ pmFlattenLinks() ใน pm/index.php */
function homeFlattenPmLinks(array $nodes): array
{
    $out = [];
    foreach ($nodes as $node) {
        if ($node['url'] !== null) {
            $href = preg_replace('/\.php$/', '', $node['url']);
            $out[] = ['label' => $node['label_th'], 'icon' => $node['icon'], 'href' => publicUrl($href)];
        }
        if (!empty($node['children'])) {
            $out = array_merge($out, homeFlattenPmLinks($node['children']));
        }
    }
    return $out;
}

// ลิงก์ระบบแจ้งซ่อม — กรองด้วย can() แยกรายสิทธิ์ให้ตรงกับ page_permissions เสมอ
$canRepMgrHome = (function_exists('canManageRepairs') && canManageRepairs()) || can('repair.repair.manage');
$homeRepairLinks = [];
if ($canRepMgrHome) {
    $homeRepairLinks[] = ['label' => 'รายการส่งซ่อม',        'icon' => 'fa-solid fa-clipboard-list',        'href' => 'repair_list'];
}
if (can('repair.repair.create')) {
    $homeRepairLinks[] = ['label' => 'แจ้งซ่อม',              'icon' => 'fa-solid fa-screwdriver-wrench',    'href' => 'repair'];
}
if (can('repair.repair.view_own') || can('repair.repair.create')) {
    $homeRepairLinks[] = ['label' => 'รายการแจ้งซ่อมของฉัน',  'icon' => 'fa-solid fa-list-check',            'href' => 'my_repairs'];
}
if ($canRepMgrHome) {
    $homeRepairLinks[] = ['label' => 'PM และสอบเทียบ HA',     'icon' => 'fa-solid fa-stethoscope',           'href' => 'pm_schedule'];
    $homeRepairLinks[] = ['label' => 'จุดติดตั้งและอาคาร QR', 'icon' => 'fa-solid fa-building-circle-check', 'href' => 'repair_locations'];
}
if (can('report.cost.view')) {
    $homeRepairLinks[] = ['label' => 'รายงานค่าใช้จ่าย (TCO)', 'icon' => 'fa-solid fa-coins',                 'href' => 'repair_cost_report'];
}

$homeQuickLinks = array_merge($homeRepairLinks, homeFlattenPmLinks(navTree($userId)));

$canViewAdminStats = canManage();
$canViewUsers      = can('system.user.manage');
$canViewSettings   = can('system.settings.manage');
$canRepairManage   = can('repair.repair.manage');
$canAssetView      = can('asset.asset.view');

if ($canViewAdminStats):
    $total_assets    = $canAssetView ? $pdo->query("SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL")->fetchColumn() : 0;
    $total_repairs   = $canRepairManage ? $pdo->query("SELECT COUNT(*) FROM repairs")->fetchColumn() : 0;
    $pending_repairs = $canRepairManage ? $pdo->query("SELECT COUNT(*) FROM repairs WHERE status = 'รอดำเนินการ'")->fetchColumn() : 0;
    $total_users     = $canViewUsers ? $pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn() : 0;
else:
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM repairs WHERE user_id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $total_user_repairs = $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM repairs WHERE user_id = ? AND status = 'รอดำเนินการ'");
    $stmt->execute([$_SESSION['user_id']]);
    $total_user_pending = $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM repairs WHERE user_id = ? AND status = 'ซ่อมเสร็จ'");
    $stmt->execute([$_SESSION['user_id']]);
    $total_user_completed = $stmt->fetchColumn();
endif;

$homeSuccess = $_SESSION['success'] ?? null;
$homeError   = $_SESSION['error'] ?? null;
unset($_SESSION['success'], $_SESSION['error']);

$myWaitingHandoverCount = 0;
if (!empty($userId) && (can('repair.repair.view_own') || can('repair.repair.create'))) {
    try {
        $whStmt = $pdo->prepare("SELECT COUNT(*) FROM repairs WHERE user_id = ? AND status = 'รอตรวจรับงาน'");
        $whStmt->execute([(int)$userId]);
        $myWaitingHandoverCount = (int)$whStmt->fetchColumn();
    } catch (Throwable $e) {
        $myWaitingHandoverCount = 0;
    }
}

include __DIR__ . '/../src/header.php';

$toneForColor = static function (string $c): string {
    return match ($c) {
        'emerald', 'green' => 'fl-tone-ok',
        'amber', 'orange'  => 'fl-tone-warn',
        'rose', 'red'      => 'fl-tone-bad',
        'sky', 'blue'      => 'fl-tone-info',
        'indigo', 'violet' => 'fl-tone-brand',
        default            => 'fl-tone-neutral',
    };
};

if ($canViewAdminStats) {
    if ($canViewUsers)    $homeQuickLinks[] = ['label' => 'จัดการผู้ใช้',  'icon' => 'fa-solid fa-users',   'href' => 'users'];
    if ($canViewSettings) $homeQuickLinks[] = ['label' => 'ตั้งค่าระบบ',  'icon' => 'fa-solid fa-sliders', 'href' => 'settings'];
}
?>

<style>
.home-kpis { margin-bottom: 0; }
.home-tile-sm { width: 36px; height: 36px; font-size: 14px; border-radius: 10px; }
.home-row-link { transition: background-color 0.15s ease; }
.home-row-link:hover { background-color: var(--sunken); }
.home-cta { transition: transform 0.15s ease, box-shadow 0.15s ease; }
.home-cta:hover { transform: translateY(-1px); box-shadow: var(--shadow-hover); }
.home-quick-link { background: var(--surface); transition: background-color 0.15s ease, border-color 0.15s ease, transform 0.15s ease; }
.home-quick-link:hover { background: var(--sunken); border-color: var(--card-border); transform: translateY(-1px); }
</style>

<div class="space-y-6 max-w-7xl mx-auto">

    <?php if ($homeSuccess): ?>
        <?php echo renderFlash('ok', (string)$homeSuccess); ?>
    <?php endif; ?>

    <?php if ($homeError): ?>
        <?php echo renderFlash('bad', (string)$homeError); ?>
    <?php endif; ?>

    <?php if ($myWaitingHandoverCount > 0): ?>
    <div class="fl-flash fl-flash-info flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3" role="status">
        <div class="flex items-center gap-2.5">
            <i class="fa-solid fa-clipboard-check" aria-hidden="true"></i>
            <span>คุณมีงานซ่อมที่ช่างดำเนินการเสร็จแล้ว <strong class="pm-num"><?php echo number_format($myWaitingHandoverCount); ?></strong> รายการ รอตรวจรับเครื่องคืนและประเมินความพึงพอใจ</span>
        </div>
        <a href="my_repairs?status=<?php echo urlencode('รอตรวจรับงาน'); ?>" class="cc-btn cc-btn-primary cc-btn-sm whitespace-nowrap">
            <i class="fa-solid fa-star text-xs" aria-hidden="true"></i>ตรวจรับงานซ่อม
        </a>
    </div>
    <?php endif; ?>

    <!-- Welcome Hero Banner -->
    <div class="fl-banner fl-hero">
        <div class="min-w-0">
            <span class="fl-eyebrow">
                <i class="fa-solid fa-hand-sparkles text-xs"></i>
                สวัสดี<?php echo date('H') < 12 ? 'ตอนเช้า' : (date('H') < 17 ? 'ตอนบ่าย' : 'ตอนเย็น'); ?>
            </span>
            <h1><?php echo htmlspecialchars((string)($_SESSION['fullname'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></h1>
            <p>
                <?php echo htmlspecialchars((string)($_SESSION['position'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?>
                · แผนก<?php echo htmlspecialchars((string)($_SESSION['department'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?>
            </p>
        </div>
        <div class="fl-hero-actions">
            <?php if (can('core.scan.use')): ?>
            <a href="scan" class="fl-hero-btn">
                <i class="fa-solid fa-barcode text-xs"></i>
                ค้นหาเลขครุภัณฑ์
            </a>
            <?php endif; ?>
            <?php if (can('report.dashboard.view')): ?>
            <a href="dashboard" class="fl-hero-btn fl-solid">
                <i class="fa-solid fa-chart-pie text-xs"></i>
                Dashboard แจ้งซ่อม
            </a>
            <?php elseif (can('repair.repair.create')): ?>
            <a href="repair" class="fl-hero-btn fl-solid">
                <i class="fa-solid fa-plus text-xs"></i>
                แจ้งซ่อมใหม่
            </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($dashboardPending)): ?>
    <!-- ============= ต้องดำเนินการ ============= -->
    <section>
        <div class="flex items-center justify-between mb-3">
            <h2 class="text-base font-bold fl-t-strong flex items-center gap-2">
                <i class="fa-solid fa-bell fl-t-brand text-sm"></i>
                ต้องดำเนินการ
            </h2>
        </div>
        <div class="fl-kpis home-kpis">
            <?php foreach ($dashboardPending as $w):
                $tone = $toneForColor((string)($w['color'] ?? 'rose'));
            ?>
            <a href="<?php echo htmlspecialchars($w['href'], ENT_QUOTES, 'UTF-8'); ?>" class="fl-kpi <?php echo $tone; ?>">
                <div class="fl-tile"><i class="<?php echo htmlspecialchars($w['icon'], ENT_QUOTES, 'UTF-8'); ?>"></i></div>
                <div class="fl-kpi-body">
                    <small><?php echo htmlspecialchars($w['label'], ENT_QUOTES, 'UTF-8'); ?></small>
                    <b class="pm-num"><?php echo number_format($w['count']); ?></b>
                    <em>คลิกเพื่อดำเนินการ</em>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if (!empty($dashboardKpis)): ?>
    <!-- ============= ภาพรวมระบบพัสดุ ============= -->
    <section>
        <div class="flex items-center justify-between mb-3">
            <h2 class="text-base font-bold fl-t-strong flex items-center gap-2">
                <i class="fa-solid fa-boxes-stacked fl-t-brand text-sm"></i>
                ภาพรวมระบบพัสดุ
            </h2>
        </div>
        <div class="fl-kpis home-kpis">
            <?php foreach ($dashboardKpis as $t):
                $tone = $toneForColor((string)($t['color'] ?? 'indigo'));
            ?>
            <a href="<?php echo htmlspecialchars($t['href'], ENT_QUOTES, 'UTF-8'); ?>" class="fl-kpi <?php echo $tone; ?>">
                <div class="fl-tile"><i class="<?php echo htmlspecialchars($t['icon'], ENT_QUOTES, 'UTF-8'); ?>"></i></div>
                <div class="fl-kpi-body">
                    <small><?php echo htmlspecialchars($t['label'], ENT_QUOTES, 'UTF-8'); ?></small>
                    <b class="pm-num"><?php echo number_format($t['value']); ?></b>
                    <?php if ($t['warn'] !== null): ?>
                    <em style="color: var(--warn-soft-ink);"><i class="fa-solid fa-triangle-exclamation mr-1"></i><?php echo htmlspecialchars($t['warn'], ENT_QUOTES, 'UTF-8'); ?></em>
                    <?php endif; ?>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($canViewAdminStats): ?>
    <!-- ============= Admin / Manager Stat Cards ============= -->
    <?php
    $stats = [];
    if ($canAssetView)    $stats[] = ['ครุภัณฑ์ทั้งหมด', $total_assets, 'fa-boxes-stacked', 'fl-tone-brand', 'asset_list'];
    if ($canRepairManage) $stats[] = ['รายการซ่อมทั้งหมด', $total_repairs, 'fa-screwdriver-wrench', 'fl-tone-warn', 'repair_list'];
    if ($canRepairManage) $stats[] = ['รอดำเนินการ', $pending_repairs, 'fa-clock', 'fl-tone-bad', 'repair_list?status=' . urlencode('รอดำเนินการ')];
    if ($canViewUsers)    $stats[] = ['ผู้ใช้งาน', $total_users, 'fa-users', 'fl-tone-ok', 'users'];
    ?>
    <?php if (!empty($stats)): ?>
    <section>
        <div class="flex items-center justify-between mb-3">
            <h2 class="text-base font-bold fl-t-strong flex items-center gap-2">
                <i class="fa-solid fa-chart-simple fl-t-brand text-sm"></i>
                สถิติภาพรวม
            </h2>
        </div>
        <div class="fl-kpis home-kpis">
            <?php foreach ($stats as [$label, $value, $icon, $tone, $href]): ?>
            <a href="<?php echo htmlspecialchars($href, ENT_QUOTES, 'UTF-8'); ?>" class="fl-kpi <?php echo $tone; ?>">
                <div class="fl-tile"><i class="fa-solid <?php echo $icon; ?>"></i></div>
                <div class="fl-kpi-body">
                    <small><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></small>
                    <b class="pm-num"><?php echo number_format($value); ?></b>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php elseif (can('repair.repair.view_own') || can('repair.repair.create')): ?>
    <!-- ============= User View ============= -->
    <div class="fl-kpis home-kpis">
        <a href="my_repairs" class="fl-kpi fl-tone-brand">
            <div class="fl-tile"><i class="fa-solid fa-screwdriver-wrench"></i></div>
            <div class="fl-kpi-body">
                <small>รายการซ่อมของฉัน</small>
                <b class="pm-num"><?php echo number_format($total_user_repairs); ?></b>
                <em>ดูทั้งหมด</em>
            </div>
        </a>

        <div class="fl-kpi fl-tone-warn">
            <div class="fl-tile"><i class="fa-solid fa-clock"></i></div>
            <div class="fl-kpi-body">
                <small>รอดำเนินการ</small>
                <b class="pm-num"><?php echo number_format($total_user_pending); ?></b>
                <em>กำลังรอรับเรื่อง</em>
            </div>
        </div>

        <div class="fl-kpi fl-tone-ok">
            <div class="fl-tile"><i class="fa-solid fa-circle-check"></i></div>
            <div class="fl-kpi-body">
                <small>ซ่อมเสร็จสิ้น</small>
                <b class="pm-num"><?php echo number_format($total_user_completed); ?></b>
                <em>ปิดงานแล้ว</em>
            </div>
        </div>
    </div>

    <!-- CTA: New repair -->
    <a href="repair" class="fl-box home-cta block p-5">
        <div class="flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl fl-grad flex items-center justify-center text-lg flex-shrink-0">
                <i class="fa-solid fa-plus"></i>
            </div>
            <div class="flex-1 min-w-0">
                <h3 class="text-base font-bold fl-t-strong">แจ้งซ่อมใหม่</h3>
                <p class="text-sm fl-t-sub mt-0.5">แจ้งปัญหาครุภัณฑ์ที่พบ — ทีมช่างจะรับเรื่องดำเนินการ</p>
            </div>
            <i class="fa-solid fa-arrow-right fl-t-sub text-sm flex-shrink-0"></i>
        </div>
    </a>

    <!-- Recent repairs -->
    <div class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-clock-rotate-left fl-t-brand text-sm"></i> รายการซ่อมล่าสุดของฉัน</h3>
            <a href="my_repairs" class="cc-btn cc-btn-ghost cc-btn-sm">
                ดูทั้งหมด <i class="fa-solid fa-arrow-right text-[10px]"></i>
            </a>
        </div>

        <?php
        $recent_stmt = $pdo->prepare("
            SELECT r.*, a.name AS computer_model
            FROM repairs r
            LEFT JOIN assets a ON r.asset_id = a.id
            WHERE r.user_id = ?
            ORDER BY r.created_at DESC
            LIMIT 5
        ");
        $recent_stmt->execute([$_SESSION['user_id']]);
        $recent_repairs = $recent_stmt->fetchAll(PDO::FETCH_ASSOC);

        $statusToneMap = [
            'รอดำเนินการ'  => 'fl-tone-warn',
            'รับงานแล้ว'   => 'fl-tone-info',
            'กำลังซ่อม'    => 'fl-tone-warn',
            'รออะไหล่'     => 'fl-tone-brand',
            'ส่งต่อภายนอก' => 'fl-tone-brand',
            'ซ่อมเสร็จ'    => 'fl-tone-ok',
        ];
        ?>

        <?php if (empty($recent_repairs)): ?>
        <div class="fl-empty p-10 text-center">
            <i class="fa-regular fa-folder-open text-2xl fl-t-sub mb-2 block"></i>
            <p class="text-sm fl-t-sub">ยังไม่มีรายการซ่อม</p>
            <a href="repair" class="cc-btn cc-btn-primary cc-btn-sm mt-3">
                <i class="fa-solid fa-plus text-xs"></i> แจ้งซ่อมแรกของคุณ
            </a>
        </div>
        <?php else: ?>
        <ul class="divide-y fl-bd">
            <?php foreach ($recent_repairs as $r):
                $st = $r['status'] ?? 'รอดำเนินการ';
                $stTone = $statusToneMap[$st] ?? 'fl-tone-neutral';
            ?>
            <li>
                <a href="my_repairs" class="flex items-center gap-3 px-5 py-3.5 home-row-link">
                    <div class="fl-tile fl-tone-brand home-tile-sm flex-shrink-0">
                        <i class="fa-solid fa-screwdriver-wrench"></i>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($r['model'] ?: $r['computer_model'] ?: 'ไม่ระบุรุ่น', ENT_QUOTES, 'UTF-8'); ?></p>
                        <p class="text-xs fl-t-sub mt-0.5 truncate">
                            <?php echo htmlspecialchars($r['repair_location'] ?? '-', ENT_QUOTES, 'UTF-8'); ?>
                            · <?php echo htmlspecialchars(thaiDate($r['created_at'], true), ENT_QUOTES, 'UTF-8'); ?>
                        </p>
                    </div>
                    <span class="fl-status <?php echo $stTone; ?>"><?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?></span>
                </a>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (!empty($homeQuickLinks)): ?>
    <!-- ============= ทางลัด ============= -->
    <section class="fl-box">
        <div class="fl-box-head">
            <h3><i class="fa-solid fa-bolt fl-t-brand text-sm"></i> ทางลัด</h3>
            <span class="text-xs fl-t-sub">เข้าถึงเมนูที่ใช้บ่อย</span>
        </div>
        <div class="fl-box-body">
            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
                <?php foreach ($homeQuickLinks as $l): ?>
                <a href="<?php echo htmlspecialchars($l['href'], ENT_QUOTES, 'UTF-8'); ?>"
                   class="group flex items-center gap-3 px-3.5 py-2.5 rounded-xl border fl-bd home-quick-link">
                    <div class="fl-tile fl-tone-brand home-tile-sm flex-shrink-0">
                        <i class="<?php echo htmlspecialchars($l['icon'], ENT_QUOTES, 'UTF-8'); ?>"></i>
                    </div>
                    <span class="text-sm font-semibold fl-t-strong truncate">
                        <?php echo htmlspecialchars($l['label'], ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

</div>

<?php include __DIR__ . '/../src/footer.php'; ?>
