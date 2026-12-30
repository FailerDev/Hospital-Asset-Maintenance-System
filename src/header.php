<?php
// ตรวจสอบการ login
if (!isset($_SESSION['user_id'])) {
    header("Location: " . (function_exists('publicUrl') ? publicUrl('login') : 'login'));
    exit;
}

if (!function_exists('renderNav')) {
    require_once __DIR__ . '/modules/shared/nav.php';
}
require_once __DIR__ . '/palette.php';
$__palettes       = getAvailablePalettes();
$__defaultPalette = getDefaultPalette();

$hospitalName   = $GLOBALS['hospitalName']   ?? (function_exists('defaultHospitalName') ? defaultHospitalName() : 'โรงพยาบาลแก่งสนามนาง');
$departmentName = $GLOBALS['departmentName'] ?? (function_exists('defaultDepartmentName') ? defaultDepartmentName() : 'กลุ่มงานสุขภาพดิจิทัล');
$systemName     = $GLOBALS['systemName']     ?? 'H-AMS';

$current_page = basename($_SERVER['PHP_SELF'], '.php');

// คำนวณ <base href> สำหรับหน้าที่อยู่ใต้โฟลเดอร์ย่อย (เช่น public/pm/*)
// ข้ามเมื่อ $__depth === 0 เพื่อไม่ให้ href="?page=2" เพี้ยนบน clean URL
$__publicDir = realpath(__DIR__ . '/../public');
$__scriptDir = isset($_SERVER['SCRIPT_FILENAME']) ? realpath(dirname($_SERVER['SCRIPT_FILENAME'])) : $__publicDir;
$__baseHref  = './';
$__depth     = 0;
if ($__publicDir && $__scriptDir && str_starts_with($__scriptDir, $__publicDir)) {
    $__rel = str_replace('\\', '/', trim(substr($__scriptDir, strlen($__publicDir)), '\\/'));
    $__depth = ($__rel === '') ? 0 : (substr_count($__rel, '/') + 1);
    if ($__depth > 0) {
        $__baseHref = str_repeat('../', $__depth);
    }
}

$isAdmin   = function_exists('isAdmin')   ? isAdmin()   : false;
$isEditor  = function_exists('isEditor')  ? isEditor()  : false;
if (!isset($canManage)) {
    $canManage = function_exists('canManage') ? canManage() : $isAdmin;
}

// Logo cache-bust
if (!function_exists('getSystemLogoMeta')) {
    require_once __DIR__ . '/modules/shared/attachments.php';
}
$logoMeta = function_exists('getSystemLogoMeta') ? getSystemLogoMeta() : null;
$logoFile = __DIR__ . '/../public/assets/img/logo.png';
$logoVer  = !empty($logoMeta['sha256'])
    ? substr((string)$logoMeta['sha256'], 0, 12)
    : (file_exists($logoFile) ? (string)filemtime($logoFile) : '0');
$logoUrl  = 'logo.php?v=' . rawurlencode($logoVer);

$__assetVer = static function (string $rel): string {
    $p = __DIR__ . '/../public/' . $rel;
    return file_exists($p) ? (string)filemtime($p) : '1';
};

/**
 * helper: render nav item with active state
 */
function navItem($href, $page, $current, $icon, $label, $extraCls = '') {
    $active = ($current === $page);
    $cls = trim('pm-nav-item ' . $extraCls . ($active ? ' pm-nav-active' : ''));
    echo '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" class="' . $cls . '" title="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '"' . ($active ? ' aria-current="page"' : '') . '>';
    echo '<i class="' . htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') . '"></i>';
    echo '<span class="fl-side-text truncate">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
    echo '</a>';
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <?php if ($__depth > 0): ?>
    <base href="<?php echo htmlspecialchars($__baseHref, ENT_QUOTES, 'UTF-8'); ?>">
    <?php endif; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?php echo htmlspecialchars($hospitalName, ENT_QUOTES, 'UTF-8'); ?> · <?php echo htmlspecialchars(strip_tags($pageTitle ?? 'ระบบจัดการครุภัณฑ์'), ENT_QUOTES, 'UTF-8'); ?></title>

    <link rel="icon" type="image/png" href="<?php echo htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="apple-touch-icon" href="<?php echo htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#14626B">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="KNHRE">
    <meta name="application-name" content="KNHRE">

    <link rel="stylesheet" href="assets/css/fontawesome.min.css?v=<?php echo $__assetVer('assets/css/fontawesome.min.css'); ?>">
    <link rel="stylesheet" href="assets/css/tailwind.min.css?v=<?php echo $__assetVer('assets/css/tailwind.min.css'); ?>">
    <link rel="stylesheet" href="assets/css/tokens.css?v=<?php echo $__assetVer('assets/css/tokens.css'); ?>">
    <link rel="stylesheet" href="assets/css/kit.css?v=<?php echo $__assetVer('assets/css/kit.css'); ?>">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?php echo $__assetVer('assets/css/fonts.css'); ?>">
    <script src="assets/js/sweetalert2.min.js?v=<?php echo $__assetVer('assets/js/sweetalert2.min.js'); ?>"></script>

    <!-- Theme & Palette FOUC prevention (runs before first paint) -->
    <script>
    (function() {
        try {
            var saved = localStorage.getItem('knhre-theme');
            var sysDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
            if (saved === 'dark' || (!saved && sysDark)) {
                document.documentElement.classList.add('dark');
            }
            var validPalettes = <?php echo json_encode(array_keys($__palettes)); ?>;
            var defaultPal = <?php echo json_encode($__defaultPalette); ?>;
            var pal = localStorage.getItem('knhre-palette');
            document.documentElement.dataset.palette = (pal && validPalettes.indexOf(pal) !== -1) ? pal : defaultPal;
        } catch (e) {}
    })();
    </script>

    <style>
        /* ===== Token-based Legacy Tailwind Compatibility Layer =====
           ทำให้หน้าเดิมที่ใช้ bg-white / bg-slate-50 / text-slate-* / border-slate-*
           รองรับ FL-CLAIM Light & Dark Mode ได้ทันทีโดยไม่พัง (ไม่แตะ bg-slate-900 ของกรอบกล้อง QR) */
        .text-slate-400 { color: var(--ink-subtle) !important; }

        /* กัน kit.css (.fl-iconbtn) และ fontawesome (.fa-solid) ทับ .hidden / .lg:hidden ของ Tailwind */
        #themeToggle .theme-icon-dark.hidden,
        #themeToggle .theme-icon-light.hidden { display: none !important; }
        @media (min-width: 1024px) {
            .fl-iconbtn.lg\:hidden { display: none !important; }
        }

        /* Palette Switcher Dropdown */
        .fl-pal-wrap { position: relative; }
        .fl-pal-menu {
            position: absolute;
            top: calc(100% + 8px);
            right: 0;
            width: 230px;
            padding: 6px;
            border-radius: 14px;
            background: var(--surface);
            border: 1px solid var(--border);
            box-shadow: 0 12px 28px -8px rgba(8, 41, 46, 0.18), 0 4px 10px -4px rgba(8, 41, 46, 0.08);
            z-index: 60;
            display: none;
        }
        .fl-pal-menu.open { display: block; }
        .fl-pal-title {
            padding: 6px 10px 4px;
            font-size: 11px;
            font-weight: 600;
            color: var(--ink-subtle);
            letter-spacing: 0.02em;
        }
        .fl-pal-item {
            width: 100%;
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 8px 10px;
            border: 0;
            border-radius: 10px;
            background: transparent;
            color: var(--ink-strong);
            text-align: left;
            cursor: pointer;
            transition: background 0.15s ease;
        }
        .fl-pal-item:hover { background: var(--sunken); }
        .fl-pal-item.active { background: var(--t-brand); }
        .fl-pal-swatch {
            width: 22px;
            height: 22px;
            border-radius: 9999px;
            flex-shrink: 0;
            border: 2px solid var(--surface);
            box-shadow: 0 0 0 1px var(--border);
        }
        .fl-pal-meta { flex: 1; min-width: 0; }
        .fl-pal-name { display: block; font-size: 13px; font-weight: 600; line-height: 1.2; color: var(--ink-strong); }
        .fl-pal-desc { display: block; font-size: 11px; line-height: 1.3; color: var(--ink-subtle); }
        .fl-pal-check { font-size: 12px; color: var(--k-brand); opacity: 0; flex-shrink: 0; }
        .fl-pal-item.active .fl-pal-check { opacity: 1; }

        .dark .bg-white,
        .dark .bg-white\/80 { background-color: var(--surface) !important; }
        .dark .bg-slate-50,
        .dark .bg-slate-50\/50,
        .dark .bg-slate-50\/60,
        .dark .bg-slate-100 { background-color: var(--sunken) !important; }
        .dark .text-slate-900,
        .dark .text-slate-800 { color: var(--ink-strong) !important; }
        .dark .text-slate-700 { color: var(--ink) !important; }
        .dark .text-slate-600,
        .dark .text-slate-500 { color: var(--ink-subtle) !important; }
        .dark .border-slate-100,
        .dark .border-slate-200,
        .dark .border-slate-200\/60,
        .dark .border-slate-200\/80,
        .dark .border-slate-300 { border-color: var(--border) !important; }
        .dark .divide-slate-100 > * + *,
        .dark .divide-slate-200 > * + * { border-top-color: var(--border) !important; }
        .dark .hover\:bg-slate-50:hover,
        .dark .hover\:bg-slate-100:hover { background-color: var(--sunken) !important; }
        .dark input:not([type="checkbox"]):not([type="radio"]),
        .dark select,
        .dark textarea {
            background-color: var(--sunken) !important;
            border-color: var(--border) !important;
            color: var(--ink-strong) !important;
        }
        .dark input::placeholder,
        .dark textarea::placeholder { color: var(--ink-subtle) !important; }

        /* SweetAlert2 Theme Integration */
        .swal2-popup {
            background: var(--surface) !important;
            color: var(--ink) !important;
            border: 1.5px solid var(--card-border) !important;
            border-radius: calc(var(--radius-card) + 2px) !important;
            box-shadow: var(--shadow-hover) !important;
            font-family: var(--font) !important;
        }
        .swal2-title { color: var(--ink-strong) !important; font-size: 1.15rem !important; }
        .swal2-html-container { color: var(--ink) !important; font-size: 0.92rem !important; }

        /* ===== Sidebar Navigation (FL-CLAIM Style + renderNav() Compatibility) ===== */
        .pm-nav-group {
            margin-top: 4px;
            border-radius: 14px;
            transition: background-color 0.2s ease;
        }
        .pm-nav-top { margin-top: 8px; }
        .pm-nav-top:first-child { margin-top: 0; }
        .pm-nav-top.pm-nav-open {
            background: color-mix(in srgb, var(--from) 5%, transparent);
            padding-bottom: 4px;
        }
        .pm-nav-group-label {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 8px 10px;
            font-size: 13.5px;
            font-weight: 600;
            color: var(--ink);
            border-radius: 12px;
        }
        button.pm-nav-toggle {
            width: 100%;
            background: none;
            border: none;
            font: inherit;
            cursor: pointer;
            text-align: left;
            transition: background-color 0.15s ease, color 0.15s ease;
        }
        button.pm-nav-toggle:hover {
            background: var(--sunken);
            color: var(--ink-strong);
        }
        .pm-nav-group-label span { flex: 1; min-width: 0; }
        .pm-nav-chevron {
            font-size: 11px !important;
            width: auto !important;
            opacity: 0.55;
            transition: transform 0.2s ease;
        }
        .pm-nav-group.pm-nav-open > .pm-nav-toggle .pm-nav-chevron {
            transform: rotate(180deg);
        }
        .pm-nav-top > .pm-nav-group-label {
            font-size: 13.5px;
            font-weight: 700;
            color: var(--ink-strong);
        }
        .pm-nav-top > .pm-nav-group-label i:first-child {
            width: 30px;
            height: 30px;
            border-radius: 9px;
            display: inline-grid;
            place-items: center;
            font-size: 13px;
            flex-shrink: 0;
            background: var(--t-brand);
            color: var(--k-brand);
            transition: background 0.2s ease, color 0.2s ease;
        }
        .pm-nav-top.pm-nav-open > .pm-nav-group-label i:first-child {
            background: linear-gradient(125deg, var(--from), var(--to));
            color: var(--on-grad);
        }
        .pm-nav-top > .pm-nav-children {
            padding: 2px 6px 2px 16px;
        }
        .pm-nav-group .pm-nav-group {
            margin-left: 8px;
            padding-left: 8px;
            margin-top: 2px;
            border-left: 2px solid color-mix(in srgb, var(--from) 18%, transparent);
            border-radius: 0;
        }
        .pm-nav-group .pm-nav-group > .pm-nav-group-label {
            font-size: 12.5px;
            font-weight: 600;
            color: var(--ink-subtle);
            padding: 6px 8px;
        }
        .pm-nav-group .pm-nav-group > .pm-nav-group-label i:first-child {
            width: 16px;
            text-align: center;
            font-size: 12px;
            color: var(--heading);
            opacity: 0.8;
        }
        .pm-nav-group .pm-nav-group > .pm-nav-children { padding-left: 10px; }

        .pm-nav-item {
            position: relative;
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 7px 10px;
            margin: 1px 0;
            border-radius: 10px;
            font-size: 13.5px;
            font-weight: 500;
            color: var(--ink);
            text-decoration: none;
            transition: background-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
        }
        .pm-nav-item i {
            width: 18px;
            text-align: center;
            font-size: 14px;
            color: var(--heading);
            opacity: 0.78;
            flex-shrink: 0;
        }
        .pm-nav-item:hover {
            background: color-mix(in srgb, var(--from) 9%, transparent);
            color: var(--ink-strong);
        }
        .pm-nav-item-top {
            font-weight: 700;
            padding: 9px 10px;
            border-radius: 12px;
            margin-bottom: 4px;
        }
        .pm-nav-item-top i {
            width: 30px;
            height: 30px;
            border-radius: 9px;
            display: inline-grid;
            place-items: center;
            background: var(--t-brand);
            color: var(--k-brand);
            opacity: 1;
        }
        .pm-nav-active, .pm-nav-active:hover {
            background: color-mix(in srgb, var(--from) 14%, transparent);
            color: var(--heading);
            font-weight: 700;
        }
        .pm-nav-active i, .pm-nav-active:hover i {
            color: var(--heading);
            opacity: 1;
        }
        .pm-nav-active::before {
            content: '';
            position: absolute;
            left: 0;
            top: 7px;
            bottom: 7px;
            width: 3px;
            border-radius: 3px;
            background: linear-gradient(var(--from), var(--to));
        }
        .pm-nav-item-top.pm-nav-active {
            background: linear-gradient(125deg, var(--from), var(--to));
            color: var(--on-grad);
            box-shadow: var(--brand-shadow);
        }
        .pm-nav-item-top.pm-nav-active::before { display: none; }
        .pm-nav-item-top.pm-nav-active i {
            background: rgba(255, 255, 255, 0.22);
            color: var(--on-grad);
        }

        /* Palette indicator dot */
        .fl-pal-dot {
            position: absolute;
            right: 5px;
            bottom: 5px;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: linear-gradient(135deg, var(--from) 50%, var(--accent-gold) 50%);
            box-shadow: 0 0 0 1.5px var(--surface);
        }
        .fl-pal-reset {
            width: 100%;
            margin-top: 4px;
            padding: 6px 10px;
            border: 0;
            border-top: 1px solid var(--border);
            background: transparent;
            color: var(--ink-subtle);
            font-size: 11px;
            text-align: left;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .fl-pal-reset:hover { color: var(--ink-strong); }

        .scroll-clean::-webkit-scrollbar { width: 6px; }
        .scroll-clean::-webkit-scrollbar-thumb { background: var(--border); border-radius: 3px; }
        .scroll-clean::-webkit-scrollbar-track { background: transparent; }

        .dot { display: inline-block; width: 6px; height: 6px; border-radius: 9999px; }
    </style>
</head>
<body class="fl-page antialiased">
    <!-- ============= Full-Width Sticky Frosted Topbar ============= -->
    <header class="fl-hdr no-print">
        <button id="sidebarToggle" type="button" class="fl-iconbtn hidden" aria-label="เปิดเมนู">
            <i class="fa-solid fa-bars"></i>
        </button>

        <a href="index.php" class="fl-brand">
            <span class="fl-logo">
                <img src="<?php echo htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="Logo">
            </span>
            <span class="fl-brand-text hidden lg:block">
                <b><?php echo htmlspecialchars($hospitalName, ENT_QUOTES, 'UTF-8'); ?></b>
                <small><?php echo htmlspecialchars($departmentName, ENT_QUOTES, 'UTF-8'); ?></small>
            </span>
            <span class="fl-brand-text lg:hidden min-w-0">
                <b class="truncate"><?php echo htmlspecialchars(strip_tags($pageTitle ?? 'ระบบจัดการครุภัณฑ์'), ENT_QUOTES, 'UTF-8'); ?></b>
                <small class="truncate"><?php echo htmlspecialchars($hospitalName, ENT_QUOTES, 'UTF-8'); ?></small>
            </span>
        </a>

        <div class="hidden lg:flex items-center gap-3 min-w-0 ml-2 pl-4 border-l fl-bd">
            <div class="min-w-0">
                <h1 class="text-sm font-bold fl-t-strong truncate leading-tight"><?php echo htmlspecialchars(strip_tags($pageTitle ?? 'ระบบจัดการครุภัณฑ์'), ENT_QUOTES, 'UTF-8'); ?></h1>
                <p class="text-xs fl-t-sub leading-tight"><span id="realTimeClock"><?php echo date('d/m/Y H:i'); ?></span></p>
            </div>
        </div>

        <div class="ml-auto flex items-center gap-2">
            <!-- Quick Search trigger (focuses search input or Ctrl+K) -->
            <button id="quickSearchBtn" type="button" class="hidden xl:inline-flex items-center gap-2 h-[38px] px-3 rounded-full border fl-bd text-xs fl-t-sub transition-colors" style="background: var(--surface);" title="ค้นหาด่วน (Ctrl+K)">
                <i class="fa-solid fa-magnifying-glass"></i>
                <span>ค้นหา…</span>
                <kbd class="px-1.5 py-0.5 rounded-full text-[10px] font-semibold" style="background: var(--sunken); color: var(--ink);">Ctrl K</kbd>
            </button>

            <!-- Palette Switcher Dropdown -->
            <div class="fl-pal-wrap" id="paletteWrap">
                <button id="paletteToggle" type="button" class="fl-iconbtn" title="เลือกโทนสี" aria-label="เลือกโทนสี" aria-haspopup="true" aria-expanded="false" aria-controls="paletteMenu">
                    <i class="fa-solid fa-palette"></i>
                    <span class="fl-pal-dot" aria-hidden="true"></span>
                </button>
                <div id="paletteMenu" class="fl-pal-menu" role="menu" aria-label="เลือกโทนสีระบบ">
                    <div class="fl-pal-title">เลือกโทนสี (เฉพาะเครื่องนี้)</div>
                    <?php foreach ($__palettes as $pKey => $pInfo): ?>
                    <button type="button" class="fl-pal-item" role="menuitemradio" data-palette-opt="<?php echo htmlspecialchars($pKey, ENT_QUOTES, 'UTF-8'); ?>" aria-checked="false">
                        <span class="fl-pal-swatch" style="background: linear-gradient(135deg, <?php echo htmlspecialchars($pInfo['primary'], ENT_QUOTES, 'UTF-8'); ?> 55%, <?php echo htmlspecialchars($pInfo['accent'], ENT_QUOTES, 'UTF-8'); ?> 55%);"></span>
                        <span class="fl-pal-meta">
                            <span class="fl-pal-name"><?php echo htmlspecialchars($pInfo['name'], ENT_QUOTES, 'UTF-8'); ?><?php if ($pKey === $__defaultPalette): ?> <span style="font-size:10px;font-weight:500;color:var(--ink-subtle);">(ค่า รพ.)</span><?php endif; ?></span>
                            <span class="fl-pal-desc"><?php echo htmlspecialchars($pInfo['desc'], ENT_QUOTES, 'UTF-8'); ?></span>
                        </span>
                        <i class="fa-solid fa-check fl-pal-check" aria-hidden="true"></i>
                    </button>
                    <?php endforeach; ?>
                    <button type="button" id="paletteResetBtn" class="fl-pal-reset" style="display:none;">
                        <i class="fa-solid fa-rotate-left"></i> กลับไปใช้โทนสีเริ่มต้นของโรงพยาบาล
                    </button>
                </div>
            </div>

            <!-- Light / Dark Toggle -->
            <button id="themeToggle" type="button" class="fl-iconbtn" title="สลับโหมดสว่าง/มืด" aria-label="สลับโหมดสว่าง/มืด">
                <i class="fa-solid fa-moon theme-icon-dark"></i>
                <i class="fa-solid fa-sun theme-icon-light hidden"></i>
            </button>

            <!-- Profile Pill (desktop only; mobile uses bottom dock) -->
            <?php $__hdrAvatarUrl = function_exists('userAvatarUrl') ? userAvatarUrl(function_exists('currentSessionAvatarPath') ? currentSessionAvatarPath() : ($_SESSION['avatar_path'] ?? '')) : ''; ?>
            <a href="profile" class="hidden lg:inline-flex items-center gap-2 h-[38px] px-3 rounded-full border fl-bd text-xs font-semibold fl-t-strong transition-colors" style="background: var(--surface);" title="โปรไฟล์ผู้ใช้">
                <?php if ($__hdrAvatarUrl !== ''): ?>
                <img src="<?php echo htmlspecialchars($__hdrAvatarUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" class="w-6 h-6 rounded-full object-cover flex-shrink-0">
                <?php else: ?>
                <span class="w-6 h-6 rounded-full flex items-center justify-center text-[11px] font-bold" style="background: var(--t-gold); color: var(--k-gold);">
                    <?php echo htmlspecialchars(mb_substr($_SESSION['fullname'] ?? '?', 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>
                </span>
                <?php endif; ?>
                <span class="max-w-[130px] truncate"><?php echo htmlspecialchars($_SESSION['fullname'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span>
            </a>

            <!-- Logout -->
            <a href="logout" class="fl-iconbtn" title="ออกจากระบบ" aria-label="ออกจากระบบ">
                <i class="fa-solid fa-arrow-right-from-bracket"></i>
            </a>
        </div>
    </header>

    <!-- Mobile sidebar backdrop -->
    <div id="sidebarBackdrop" class="fixed inset-0 bg-slate-900/50 z-30 hidden lg:hidden no-print"></div>

    <!-- ============= App Shell (Sidebar + Content) ============= -->
    <div class="fl-shell">
        <aside id="appSidebar" class="sidebar fl-side no-print" aria-label="เมนูระบบ">
            <!-- Collapse control (desktop) -->
            <div class="hidden lg:flex items-center justify-end px-3 pt-2.5 pb-1 fl-side-collapse-bar">
                <button id="sidebarCollapseBtn" type="button" class="fl-iconbtn" style="width: 30px; height: 30px; font-size: 12px;" title="ย่อ/ขยายเมนู" aria-label="ย่อ/ขยายเมนู">
                    <i class="fa-solid fa-chevron-left" id="sidebarCollapseIcon"></i>
                </button>
            </div>

            <!-- Navigation (4 กลุ่มหลัก) -->
            <nav class="flex-1 overflow-y-auto scroll-clean px-2.5 py-2 space-y-1">
                <?php
                $__curPageKey = function_exists('currentPageKey') ? currentPageKey() : ($current_page . '.php');
                navItem('index.php', 'index.php', $__curPageKey, 'fa-solid fa-chart-pie', 'Dashboard', 'pm-nav-item-top');
                ?>

                <?php
                    $canRepMgr = (function_exists('canManageRepairs') && canManageRepairs()) || (function_exists('can') && can('repair.repair.manage'));
                    $repairItems = [];
                    if (function_exists('can') && can('report.dashboard.view')) {
                        $repairItems[] = ['dashboard.php', 'dashboard', 'fa-solid fa-chart-pie', 'Dashboard แจ้งซ่อม'];
                    }
                    if ($canRepMgr) {
                        $repairItems[] = ['repair_list.php', 'repair_list', 'fa-solid fa-clipboard-list', 'รายการส่งซ่อม'];
                    }
                    if (function_exists('can') && can('repair.repair.create')) {
                        $repairItems[] = ['repair.php', 'repair', 'fa-solid fa-screwdriver-wrench', 'แจ้งซ่อม'];
                    }
                    if (function_exists('can') && (can('repair.repair.view_own') || can('repair.repair.create'))) {
                        $repairItems[] = ['my_repairs.php', 'my_repairs', 'fa-solid fa-list-check', 'รายการแจ้งซ่อมของฉัน'];
                    }
                    if (function_exists('can') && can('report.cost.view')) {
                        $repairItems[] = ['repair_cost_report.php', 'repair_cost_report', 'fa-solid fa-coins', 'รายงานค่าใช้จ่าย (TCO)'];
                    }
                    if ($canRepMgr) {
                        $repairItems[] = ['pm_schedule.php', 'pm_schedule', 'fa-solid fa-stethoscope', 'PM และสอบเทียบ HA'];
                        $repairItems[] = ['repair_locations.php', 'repair_locations', 'fa-solid fa-building-circle-check', 'จุดติดตั้งและอาคาร QR'];
                        $repairItems[] = ['repair_settings.php', 'repair_settings', 'fa-solid fa-gear', 'ตั้งค่าระบบแจ้งซ่อม'];
                    }
                    $repairPages = array_column($repairItems, 1);
                    $repairOpen = ($__depth === 0) && in_array($current_page, $repairPages, true);
                ?>
                <?php if (!empty($repairItems)): ?>
                <div class="pm-nav-group pm-nav-top<?php echo $repairOpen ? ' pm-nav-open' : ''; ?>" data-nav-key="repair">
                    <button type="button" class="pm-nav-group-label pm-nav-toggle" title="ระบบแจ้งซ่อม" aria-expanded="<?php echo $repairOpen ? 'true' : 'false'; ?>" aria-controls="pm-nav-grp-repair">
                        <i class="fa-solid fa-screwdriver-wrench"></i><span class="fl-side-text truncate">ระบบแจ้งซ่อม</span>
                        <i class="fa-solid fa-chevron-down pm-nav-chevron"></i>
                    </button>
                    <div class="pm-nav-children" id="pm-nav-grp-repair"<?php echo $repairOpen ? '' : ' hidden'; ?>>
                        <?php foreach ($repairItems as [$rHref, $rPage, $rIcon, $rLabel]): ?>
                            <?php navItem($rHref, $rPage, $__depth === 0 ? $current_page : '', $rIcon, $rLabel); ?>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php
                if (function_exists('renderNav') && function_exists('currentPageKey')):
                    $__pmNavHtml = renderNav(null, currentPageKey());
                    if ($__pmNavHtml !== ''):
                ?>
                <div class="pm-nav-wrap">
                    <?php echo $__pmNavHtml; ?>
                </div>
                <?php
                    endif;
                endif;
                ?>

                <?php
                    $adminPages = ['users', 'roles', 'departments', 'audit_log', 'security', 'settings', 'upgrade'];
                    $adminOpen  = ($__depth === 0) && in_array($current_page, $adminPages, true);
                ?>
                <?php if ($isAdmin): ?>
                <div class="pm-nav-group pm-nav-top<?php echo $adminOpen ? ' pm-nav-open' : ''; ?>" data-nav-key="admin">
                    <button type="button" class="pm-nav-group-label pm-nav-toggle" title="ผู้ดูแลระบบ" aria-expanded="<?php echo $adminOpen ? 'true' : 'false'; ?>" aria-controls="pm-nav-grp-admin">
                        <i class="fa-solid fa-user-shield"></i><span class="fl-side-text truncate">ผู้ดูแลระบบ</span>
                        <i class="fa-solid fa-chevron-down pm-nav-chevron"></i>
                    </button>
                    <div class="pm-nav-children" id="pm-nav-grp-admin"<?php echo $adminOpen ? '' : ' hidden'; ?>>
                        <?php navItem('settings.php', 'settings', $current_page, 'fa-solid fa-sliders', 'ตั้งค่าระบบ'); ?>
                        <?php navItem('users.php', 'users', $current_page, 'fa-solid fa-users', 'จัดการผู้ใช้'); ?>
                        <?php navItem('roles.php', 'roles', $current_page, 'fa-solid fa-user-shield', 'บทบาทและสิทธิ์'); ?>
                        <?php navItem('departments.php', 'departments', $current_page, 'fa-solid fa-building', 'จัดการแผนก'); ?>
                        <?php navItem('security.php', 'security', $current_page, 'fa-solid fa-shield-halved', 'ความปลอดภัย'); ?>
                        <?php navItem('upgrade.php', 'upgrade', $current_page, 'fa-solid fa-database', 'ตรวจสอบ DB'); ?>
                        <?php navItem('audit_log.php', 'audit_log', $current_page, 'fa-solid fa-clock-rotate-left', 'Audit Log'); ?>
                    </div>
                </div>
                <?php endif; ?>
            </nav>

            <!-- Sidebar Footer Profile -->
            <div class="border-t fl-bd p-2.5 fl-side-footer">
                <!-- Mobile drawer header utilities (Dark mode + Logout when top bar is hidden on mobile) -->
                <div class="flex lg:hidden items-center gap-1.5 mb-2">
                    <button type="button" onclick="document.getElementById('themeToggle')?.click()" class="cc-btn cc-btn-ghost cc-btn-sm flex-1" title="สลับโหมดมืด/สว่าง">
                        <i class="fa-solid fa-circle-half-stroke text-xs"></i> สลับธีม
                    </button>
                    <a href="logout" class="cc-btn cc-btn-ghost cc-btn-sm flex-1" style="color: var(--bad-ink);" title="ออกจากระบบ">
                        <i class="fa-solid fa-arrow-right-from-bracket text-xs"></i> ออกระบบ
                    </a>
                </div>
                <a href="profile" class="flex items-center gap-2.5 px-2 py-1.5 rounded-xl fl-side-profile-card" style="background: var(--sunken);" title="<?php echo htmlspecialchars($_SESSION['fullname'] ?? 'โปรไฟล์ผู้ใช้', ENT_QUOTES, 'UTF-8'); ?>">
                    <?php if ($__hdrAvatarUrl !== ''): ?>
                    <img src="<?php echo htmlspecialchars($__hdrAvatarUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" class="w-8 h-8 rounded-full object-cover flex-shrink-0">
                    <?php else: ?>
                    <div class="w-8 h-8 rounded-full flex items-center justify-center text-xs font-bold flex-shrink-0" style="background: var(--t-gold); color: var(--k-gold);">
                        <?php echo htmlspecialchars(mb_substr($_SESSION['fullname'] ?? '?', 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <?php endif; ?>
                    <div class="flex-1 min-w-0 fl-side-profile-info">
                        <p class="text-xs font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($_SESSION['fullname'] ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
                        <p class="text-[11px] fl-t-sub truncate flex items-center gap-1.5">
                            <span class="dot" style="background: var(--ok-soft-ink);"></span>
                            <?php echo $isAdmin ? 'ผู้ดูแลระบบ' : ($isEditor ? 'ผู้จัดการข้อมูล' : 'ผู้ใช้งาน'); ?>
                        </p>
                    </div>
                </a>
                <button id="pwaInstallBtn" type="button" style="display:none" class="cc-btn cc-btn-ghost cc-btn-sm w-full mt-2 fl-side-text">
                    <i class="fa-solid fa-download"></i>ติดตั้งแอป
                </button>
                <p class="fl-side-text mt-2 text-center text-[11px] fl-t-sub" title="เวอร์ชันของระบบ" style="opacity: .75;">
                    <i class="fa-solid fa-code-branch" aria-hidden="true"></i>
                    v<?php echo htmlspecialchars(appVersion(), ENT_QUOTES, 'UTF-8'); ?>
                </p>
            </div>
        </aside>

        <!-- Page Content -->
        <main class="fl-content main-content">

<script>
// Sidebar mobile drawer + desktop collapse
(function() {
    var side = document.getElementById('appSidebar');
    var backdrop = document.getElementById('sidebarBackdrop');
    var mobBtn = document.getElementById('sidebarToggle');
    var colBtn = document.getElementById('sidebarCollapseBtn');
    var colIcon = document.getElementById('sidebarCollapseIcon');

    function setCollapsed(mini) {
        if (!side) return;
        side.classList.toggle('fl-side-mini', mini);
        if (colIcon) {
            colIcon.classList.toggle('fa-chevron-left', !mini);
            colIcon.classList.toggle('fa-chevron-right', mini);
        }
        try { localStorage.setItem('knhre-sidebar', mini ? 'mini' : 'open'); } catch (e) {}
    }

    try {
        if (localStorage.getItem('knhre-sidebar') === 'mini') setCollapsed(true);
    } catch (e) {}

    colBtn && colBtn.addEventListener('click', function() {
        setCollapsed(!side.classList.contains('fl-side-mini'));
    });

    mobBtn && mobBtn.addEventListener('click', function() {
        side && side.classList.toggle('open');
        backdrop && backdrop.classList.toggle('hidden');
    });
    backdrop && backdrop.addEventListener('click', function() {
        side && side.classList.remove('open');
        backdrop.classList.add('hidden');
    });

    // Quick search button focuses first search input
    var qBtn = document.getElementById('quickSearchBtn');
    qBtn && qBtn.addEventListener('click', function() {
        var search = document.querySelector('input[type="search"], input[name="search"], input[name="q"]');
        if (search) search.focus();
    });
})();

// Sidebar accordion groups (persisted per group in localStorage)
(function() {
    var STORAGE_PREFIX = 'pmNavOpen:';
    var side = document.getElementById('appSidebar');

    function readSaved(key) {
        try { return localStorage.getItem(STORAGE_PREFIX + key); } catch (e) { return null; }
    }
    function writeSaved(key, open) {
        try { localStorage.setItem(STORAGE_PREFIX + key, open ? '1' : '0'); } catch (e) {}
    }
    function setGroupState(group, btn, children, open) {
        children.hidden = !open;
        group.classList.toggle('pm-nav-open', open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    document.querySelectorAll('.pm-nav-group[data-nav-key]').forEach(function(group) {
        var key = group.getAttribute('data-nav-key');
        var btn = group.querySelector(':scope > .pm-nav-toggle');
        if (!btn) return;
        var children = document.getElementById(btn.getAttribute('aria-controls'));
        if (!children) return;
        var saved = readSaved(key);
        if (saved === '1' || saved === '0') {
            setGroupState(group, btn, children, saved === '1');
        }
    });

    document.querySelectorAll('.pm-nav-toggle').forEach(function(btn) {
        btn.addEventListener('click', function() {
            if (side && side.classList.contains('fl-side-mini')) {
                side.classList.remove('fl-side-mini');
                try { localStorage.setItem('knhre-sidebar', 'open'); } catch (e) {}
            }
            var group = btn.closest('.pm-nav-group');
            var children = document.getElementById(btn.getAttribute('aria-controls'));
            if (!group || !children) return;
            var willOpen = children.hidden;
            setGroupState(group, btn, children, willOpen);
            var key = group.getAttribute('data-nav-key');
            if (key) writeSaved(key, willOpen);
        });
    });
})();

// Theme (Light/Dark) + Palette (Aqua Gold / Emerald Gold) toggles
(function() {
    var html = document.documentElement;
    var themeBtn = document.getElementById('themeToggle');
    var palBtn = document.getElementById('paletteToggle');
    var iconDark = document.querySelector('.theme-icon-dark');
    var iconLight = document.querySelector('.theme-icon-light');

    function syncIcon() {
        var isDark = html.classList.contains('dark');
        if (iconDark) iconDark.classList.toggle('hidden', isDark);
        if (iconLight) iconLight.classList.toggle('hidden', !isDark);
    }
    syncIcon();

    themeBtn && themeBtn.addEventListener('click', function() {
        var isDark = html.classList.toggle('dark');
        try { localStorage.setItem('knhre-theme', isDark ? 'dark' : 'light'); } catch (e) {}
        syncIcon();
    });

    var palWrap = document.getElementById('paletteWrap');
    var palMenu = document.getElementById('paletteMenu');
    var palResetBtn = document.getElementById('paletteResetBtn');
    var palOpts = palMenu ? palMenu.querySelectorAll('[data-palette-opt]') : [];
    var defaultPalette = <?php echo json_encode($__defaultPalette); ?>;

    function syncPaletteUI() {
        var cur = html.dataset.palette || defaultPalette;
        palOpts.forEach(function(opt) {
            var isAct = opt.getAttribute('data-palette-opt') === cur;
            opt.classList.toggle('active', isAct);
            opt.setAttribute('aria-checked', isAct ? 'true' : 'false');
        });
        if (palResetBtn) {
            var hasOverride = false;
            try { hasOverride = !!localStorage.getItem('knhre-palette'); } catch (e) {}
            palResetBtn.style.display = hasOverride ? 'flex' : 'none';
        }
    }
    function setPaletteMenu(open) {
        if (!palMenu || !palBtn) return;
        palMenu.classList.toggle('open', open);
        palBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    syncPaletteUI();

    palBtn && palBtn.addEventListener('click', function(e) {
        e.stopPropagation();
        setPaletteMenu(!palMenu.classList.contains('open'));
    });

    palOpts.forEach(function(opt) {
        opt.addEventListener('click', function() {
            var next = opt.getAttribute('data-palette-opt') || defaultPalette;
            html.dataset.palette = next;
            try { localStorage.setItem('knhre-palette', next); } catch (e) {}
            syncPaletteUI();
            setPaletteMenu(false);
        });
    });

    palResetBtn && palResetBtn.addEventListener('click', function() {
        try { localStorage.removeItem('knhre-palette'); } catch (e) {}
        html.dataset.palette = defaultPalette;
        syncPaletteUI();
        setPaletteMenu(false);
    });

    document.addEventListener('click', function(e) {
        if (palMenu && palMenu.classList.contains('open') && palWrap && !palWrap.contains(e.target)) {
            setPaletteMenu(false);
        }
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && palMenu && palMenu.classList.contains('open')) {
            setPaletteMenu(false);
        }
    });

    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function(e) {
        try {
            if (!localStorage.getItem('knhre-theme')) {
                html.classList.toggle('dark', e.matches);
                syncIcon();
            }
        } catch (err) {}
    });
})();
</script>
