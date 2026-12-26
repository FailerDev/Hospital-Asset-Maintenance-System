<?php
// =============================================================================
// audit_log.php — ดูประวัติ action ในระบบ (admin only)
// =============================================================================
$pageTitle = "Audit Log";
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn() || !can('system.audit.view')) {
    http_response_code(403);
    exit('Forbidden');
}

// ---- Filter ----
$knownActions = [
    'login','login_failed','logout',
    'twofa_enable','twofa_disable','twofa_regen_codes','update_user_2fa_force',
    'create_user','update_user_status','update_user_role','update_user_department',
    'create_asset','update_asset','delete_asset',
    'create_department','update_department','delete_department',
    'update_repair_status','reset_auto_increment',
    'save_settings','upload_logo','reset_logo',
    'fiscal_year_create','fiscal_year_status','fiscal_year_set_current',
    'master_create','master_update','master_toggle',
    'attachment_upload','attachment_download','attachment_delete',
    'metrics_capture',
];
try {
    $dbActions = $pdo->query("SELECT DISTINCT action FROM audit_logs WHERE action IS NOT NULL AND action <> '' ORDER BY action")->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    $dbActions = [];
}
$validActions = array_values(array_unique(array_merge($knownActions, $dbActions)));

$datePattern = '/^\d{4}-\d{2}-\d{2}$/';
$start_date  = $_GET['start_date'] ?? date('Y-m-d', strtotime('-7 days'));
$end_date    = $_GET['end_date']   ?? date('Y-m-d');
if (!preg_match($datePattern, $start_date)) $start_date = date('Y-m-d', strtotime('-7 days'));
if (!preg_match($datePattern, $end_date))   $end_date   = date('Y-m-d');
$action_filter = in_array($_GET['action'] ?? '', $validActions, true) ? $_GET['action'] : 'all';
$user_filter   = trim((string)($_GET['user'] ?? ''));
$page          = max(1, (int)($_GET['page'] ?? 1));
$per_page      = 50;

$where  = ["created_at BETWEEN ? AND ?"];
$params = [$start_date . ' 00:00:00', $end_date . ' 23:59:59'];
if ($action_filter !== 'all') { $where[] = "action = ?"; $params[] = $action_filter; }
if ($user_filter !== '')      { $where[] = "(username LIKE ? OR description LIKE ?)"; $params[] = "%$user_filter%"; $params[] = "%$user_filter%"; }
$where_sql = implode(' AND ', $where);

$count_stmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE $where_sql");
$count_stmt->execute($params);
$total = (int)$count_stmt->fetchColumn();
$total_pages = max(1, (int)ceil($total / $per_page));
if ($page > $total_pages) $page = $total_pages;
$offset = ($page - 1) * $per_page;

$stmt = $pdo->prepare("
    SELECT * FROM audit_logs
    WHERE $where_sql
    ORDER BY id DESC
    LIMIT ? OFFSET ?
");
$pos = 1;
foreach ($params as $p) {
    $stmt->bindValue($pos++, $p, PDO::PARAM_STR);
}
$stmt->bindValue($pos++, $per_page, PDO::PARAM_INT);
$stmt->bindValue($pos++, $offset, PDO::PARAM_INT);
$stmt->execute();
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Action meta สำหรับ badge
function actionMeta($action) {
    $map = [
        'login'                   => ['emerald', 'fa-right-to-bracket',   'เข้าสู่ระบบ'],
        'login_failed'            => ['rose',    'fa-circle-xmark',       'เข้าระบบล้มเหลว'],
        'logout'                  => ['slate',   'fa-right-from-bracket', 'ออกจากระบบ'],
        'twofa_enable'            => ['emerald', 'fa-shield-halved',      'เปิดใช้ 2FA'],
        'twofa_disable'           => ['amber',   'fa-shield-halved',      'ปิดใช้ 2FA'],
        'twofa_regen_codes'       => ['indigo',  'fa-key',                'สร้างรหัสสำรอง 2FA'],
        'update_user_2fa_force'   => ['violet',  'fa-shield-halved',      'ตั้งค่าบังคับ 2FA'],
        'create_user'             => ['emerald', 'fa-user-plus',          'เพิ่มผู้ใช้'],
        'update_user_status'      => ['amber',   'fa-toggle-on',          'เปลี่ยนสถานะผู้ใช้'],
        'update_user_role'        => ['violet',  'fa-shield-halved',      'เปลี่ยนสิทธิ์'],
        'update_user_department'  => ['indigo',  'fa-sitemap',            'เปลี่ยนแผนกผู้ใช้'],
        'create_asset'            => ['emerald', 'fa-plus',               'เพิ่มครุภัณฑ์'],
        'update_asset'            => ['sky',     'fa-pen',                'แก้ไขครุภัณฑ์'],
        'delete_asset'            => ['rose',    'fa-trash',              'ลบครุภัณฑ์'],
        'create_department'       => ['emerald', 'fa-plus',               'เพิ่มแผนก'],
        'update_department'       => ['sky',     'fa-pen',                'แก้ไขแผนก'],
        'delete_department'       => ['rose',    'fa-trash',              'ลบแผนก'],
        'update_repair_status'    => ['indigo',  'fa-screwdriver-wrench', 'เปลี่ยนสถานะการซ่อม'],
        'reset_auto_increment'    => ['amber',   'fa-hashtag',            'รีเซ็ตเลขรันงานซ่อม'],
        'save_settings'           => ['slate',   'fa-sliders',            'บันทึกการตั้งค่า'],
        'upload_logo'             => ['sky',     'fa-image',              'อัปโหลดโลโก้'],
        'reset_logo'              => ['slate',   'fa-rotate-left',        'คืนค่าโลโก้เริ่มต้น'],
        'fiscal_year_create'      => ['emerald', 'fa-calendar-plus',      'เพิ่มปีงบประมาณ'],
        'fiscal_year_status'      => ['amber',   'fa-calendar-check',     'เปลี่ยนสถานะปีงบประมาณ'],
        'fiscal_year_set_current' => ['indigo',  'fa-flag',               'ตั้งปีงบประมาณปัจจุบัน'],
        'master_create'           => ['emerald', 'fa-database',           'เพิ่มข้อมูลหลัก'],
        'master_update'           => ['sky',     'fa-database',           'แก้ไขข้อมูลหลัก'],
        'master_toggle'           => ['amber',   'fa-toggle-on',          'เปิด/ปิดข้อมูลหลัก'],
        'attachment_upload'       => ['emerald', 'fa-paperclip',          'อัปโหลดไฟล์แนบ'],
        'attachment_download'     => ['sky',     'fa-download',           'ดาวน์โหลดไฟล์แนบ'],
        'attachment_delete'       => ['rose',    'fa-trash',              'ลบไฟล์แนบ'],
        'metrics_capture'         => ['slate',   'fa-heart-pulse',        'เก็บตัววัดสุขภาพระบบ'],
    ];
    return $map[$action] ?? ['slate', 'fa-circle-info', $action];
}

include __DIR__ . '/../src/header.php';

$auditTone = static function (string $c): string {
    return match ($c) {
        'emerald'          => 'fl-tone-ok',
        'amber'            => 'fl-tone-warn',
        'rose'             => 'fl-tone-bad',
        'sky'              => 'fl-tone-info',
        'indigo', 'violet' => 'fl-tone-brand',
        default            => 'fl-tone-neutral',
    };
};
?>

<div class="space-y-6 max-w-7xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'Audit Log'],
    ]); ?>

    <div>
        <h2 class="text-xl font-bold fl-t-strong tracking-tight">Audit Log</h2>
        <p class="text-sm fl-t-sub mt-0.5">ประวัติการเปลี่ยนแปลงและกิจกรรมสำคัญในระบบ</p>
    </div>

    <!-- Filter -->
    <div class="fl-box">
        <div class="fl-box-body">
            <form method="GET" class="grid grid-cols-1 md:grid-cols-5 gap-3 items-end">
                <div class="fl-field">
                    <label for="audit_start" class="cc-label">ตั้งแต่</label>
                    <input type="date" id="audit_start" name="start_date" value="<?php echo htmlspecialchars($start_date, ENT_QUOTES, 'UTF-8'); ?>" class="cc-input">
                </div>
                <div class="fl-field">
                    <label for="audit_end" class="cc-label">ถึง</label>
                    <input type="date" id="audit_end" name="end_date" value="<?php echo htmlspecialchars($end_date, ENT_QUOTES, 'UTF-8'); ?>" class="cc-input">
                </div>
                <div class="fl-field">
                    <label for="audit_action" class="cc-label">Action</label>
                    <select id="audit_action" name="action" class="cc-select">
                        <option value="all">ทั้งหมด</option>
                        <?php foreach ($validActions as $a):
                            $m = actionMeta($a); ?>
                        <option value="<?php echo htmlspecialchars($a, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $action_filter === $a ? 'selected' : ''; ?>><?php echo htmlspecialchars($m[2], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="audit_user" class="cc-label">ผู้ใช้ / รายละเอียด</label>
                    <input type="text" id="audit_user" name="user" value="<?php echo htmlspecialchars($user_filter, ENT_QUOTES, 'UTF-8'); ?>" placeholder="username, คำในรายละเอียด" class="cc-input">
                </div>
                <div class="flex gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary flex-1">
                        <i class="fa-solid fa-magnifying-glass text-xs"></i> ค้นหา
                    </button>
                    <a href="audit_log" class="cc-btn cc-btn-ghost" title="ล้างตัวกรอง" aria-label="ล้างตัวกรอง">
                        <i class="fa-solid fa-rotate-left text-xs"></i>
                    </a>
                </div>
            </form>
        </div>
    </div>

    <p class="text-sm fl-t-sub">พบทั้งหมด <strong class="fl-t-strong pm-num"><?php echo number_format($total); ?></strong> รายการ</p>

    <!-- Desktop Logs table -->
    <div class="hidden md:block fl-box">
        <div class="fl-table-wrap">
            <table class="fl-table">
                <thead>
                    <tr>
                        <th>เวลา</th>
                        <th>ผู้ใช้</th>
                        <th>Action</th>
                        <th>รายละเอียด</th>
                        <th>IP</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                    <tr><td colspan="5" class="py-12 text-center fl-t-sub">ไม่พบ log ในช่วงที่เลือก</td></tr>
                    <?php else: foreach ($logs as $l):
                        $am = actionMeta($l['action']);
                        $tone = $auditTone($am[0]);
                    ?>
                    <tr>
                        <td class="whitespace-nowrap fl-t-sub font-mono text-xs pm-num"><?php echo htmlspecialchars(thaiDate($l['created_at'], true), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td class="whitespace-nowrap">
                            <span class="fl-t-strong font-semibold"><?php echo htmlspecialchars($l['username'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span>
                            <span class="text-xs fl-t-sub font-mono">#<?php echo (int)($l['user_id'] ?? 0); ?></span>
                        </td>
                        <td class="whitespace-nowrap">
                            <span class="fl-status <?php echo $tone; ?>">
                                <i class="fa-solid <?php echo $am[1]; ?> text-[10px]"></i>
                                <?php echo htmlspecialchars($am[2], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </td>
                        <td class="fl-t"><?php echo htmlspecialchars($l['description'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                        <td class="fl-t-sub font-mono text-xs"><?php echo htmlspecialchars($l['ip'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Mobile card view -->
    <div class="md:hidden space-y-3">
        <?php if (empty($logs)): ?>
        <div class="fl-box fl-empty p-10 text-center">
            <i class="fa-solid fa-clock-rotate-left text-2xl fl-t-sub mb-2 block"></i>
            <p class="text-sm fl-t-sub">ไม่พบ log ในช่วงที่เลือก</p>
        </div>
        <?php else: foreach ($logs as $l):
            $am = actionMeta($l['action']);
            $tone = $auditTone($am[0]);
        ?>
        <div class="fl-box p-4 space-y-2">
            <div class="flex items-center justify-between gap-2">
                <span class="fl-status <?php echo $tone; ?>">
                    <i class="fa-solid <?php echo $am[1]; ?> text-[10px]"></i>
                    <?php echo htmlspecialchars($am[2], ENT_QUOTES, 'UTF-8'); ?>
                </span>
                <span class="text-[11px] fl-t-sub font-mono pm-num"><?php echo htmlspecialchars(thaiDate($l['created_at'], true), ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <p class="text-sm fl-t-strong"><?php echo htmlspecialchars($l['description'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></p>
            <div class="flex items-center justify-between text-xs fl-t-sub pt-2 border-t fl-bd">
                <span><strong class="fl-t-strong"><?php echo htmlspecialchars($l['username'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></strong> #<?php echo (int)($l['user_id'] ?? 0); ?></span>
                <span class="font-mono"><?php echo htmlspecialchars($l['ip'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
        </div>
        <?php endforeach; endif; ?>
    </div>

    <!-- Pagination -->
    <?php if ($total_pages > 1):
        $pageLink = function($p) use ($start_date, $end_date, $action_filter, $user_filter) {
            $qs = http_build_query(array_filter([
                'start_date' => $start_date, 'end_date' => $end_date,
                'action' => $action_filter !== 'all' ? $action_filter : '',
                'user' => $user_filter, 'page' => $p > 1 ? $p : '',
            ], fn($v) => $v !== '' && $v !== null));
            return "?$qs";
        };
    ?>
    <nav class="flex items-center justify-between gap-3 flex-wrap" aria-label="การแบ่งหน้า">
        <p class="text-xs fl-t-sub pm-num">หน้า <?php echo $page; ?> จาก <?php echo $total_pages; ?></p>
        <div class="inline-flex items-center gap-1">
            <a href="<?php echo $page > 1 ? $pageLink($page - 1) : '#'; ?>" aria-label="หน้าก่อนหน้า"
               class="cc-btn cc-btn-ghost cc-btn-sm <?php echo $page > 1 ? '' : 'opacity-40 pointer-events-none'; ?>">
                <i class="fa-solid fa-chevron-left text-xs"></i>
            </a>
            <?php
            $startP = max(1, $page - 2);
            $endP   = min($total_pages, $page + 2);
            for ($p = $startP; $p <= $endP; $p++): ?>
            <a href="<?php echo $pageLink($p); ?>"
               <?php echo $p === $page ? 'aria-current="page"' : ''; ?>
               class="cc-btn cc-btn-sm pm-num <?php echo $p === $page ? 'cc-btn-primary' : 'cc-btn-ghost'; ?>"><?php echo $p; ?></a>
            <?php endfor; ?>
            <a href="<?php echo $page < $total_pages ? $pageLink($page + 1) : '#'; ?>" aria-label="หน้าถัดไป"
               class="cc-btn cc-btn-ghost cc-btn-sm <?php echo $page < $total_pages ? '' : 'opacity-40 pointer-events-none'; ?>">
                <i class="fa-solid fa-chevron-right text-xs"></i>
            </a>
        </div>
    </nav>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../src/footer.php'; ?>
