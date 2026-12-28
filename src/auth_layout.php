<?php
/**
 * src/auth_layout.php — Shared layout helper สำหรับหน้า Auth / Standalone
 * (login.php, register.php, twofa_setup.php, twofa_verify.php, setup.php)
 *
 * ใช้ Design Token จาก tokens.css + kit.css (FL-CLAIM Aqua Gold / Emerald Gold)
 * รองรับสลับ Light/Dark และสลับ Palette อัตโนมัติ พร้อม ambient glow canvas
 */

if (!function_exists('authLayoutStart')) {
    /**
     * เริ่มต้นหน้า Auth / Standalone
     *
     * @param string $title ชื่อหน้า (แสดงใน <title> และหัวการ์ดถ้าไม่ได้ปิด hideHeader)
     * @param array  $opts  ตัวเลือกเสริม:
     *   - subtitle (string): คำอธิบายบรรทัดแรกใต้หัวข้อ
     *   - subtitle2 (string): คำอธิบายบรรทัดที่สองใต้หัวข้อ (เช่น ชื่อระบบภาษาไทย)
     *   - icon (string): Font Awesome class เช่น 'fa-solid fa-shield-halved' (ถ้าไม่ระบุจะแสดงโลโก้ รพ.)
     *   - wide (bool): true = max-w-md, false (default) = max-w-sm
     *   - hideHeader (bool): true = ไม่พิมพ์ส่วนหัวโลโก้/ชื่อด้านบนการ์ด (ให้หน้าคุมเอง)
     *   - footerHtml (string): HTML ใต้การ์ด (ลิงก์กลับ/ออกจากระบบ)
     */
    function authLayoutStart(string $title, array $opts = []): void
    {
        $hospitalName   = $GLOBALS['hospitalName']   ?? (function_exists('defaultHospitalName') ? defaultHospitalName() : 'โรงพยาบาลแก่งสนามนาง');
        $departmentName = $GLOBALS['departmentName'] ?? (function_exists('defaultDepartmentName') ? defaultDepartmentName() : 'กลุ่มงานสุขภาพดิจิทัล');
        $wide           = !empty($opts['wide']);
        $hideHeader     = !empty($opts['hideHeader']);
        $subtitle       = (string)($opts['subtitle'] ?? '');
        $subtitle2      = (string)($opts['subtitle2'] ?? '');
        $icon           = (string)($opts['icon'] ?? '');

        $logoFile = __DIR__ . '/../public/assets/img/logo.png';
        $logoVer  = file_exists($logoFile) ? (string)filemtime($logoFile) : '1';
        $logoUrl  = 'logo.php?v=' . rawurlencode($logoVer);

        $ver = static function (string $rel): string {
            $p = __DIR__ . '/../public/' . $rel;
            return file_exists($p) ? (string)filemtime($p) : '1';
        };

        require_once __DIR__ . '/palette.php';
        $palettes       = getAvailablePalettes();
        $defaultPalette = getDefaultPalette();
        $GLOBALS['__authLayoutPalettes']       = $palettes;
        $GLOBALS['__authLayoutDefaultPalette'] = $defaultPalette;
        $GLOBALS['__authLayoutFooterHtml'] = (string)($opts['footerHtml'] ?? '');
        ?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?> · <?php echo htmlspecialchars($hospitalName, ENT_QUOTES, 'UTF-8'); ?></title>
    <link rel="icon" type="image/png" href="<?php echo htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#14626B">

    <link rel="stylesheet" href="assets/css/fontawesome.min.css?v=<?php echo $ver('assets/css/fontawesome.min.css'); ?>">
    <link rel="stylesheet" href="assets/css/tailwind.min.css?v=<?php echo $ver('assets/css/tailwind.min.css'); ?>">
    <link rel="stylesheet" href="assets/css/tokens.css?v=<?php echo $ver('assets/css/tokens.css'); ?>">
    <link rel="stylesheet" href="assets/css/kit.css?v=<?php echo $ver('assets/css/kit.css'); ?>">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?php echo $ver('assets/css/fonts.css'); ?>">
    <script src="assets/js/sweetalert2.min.js?v=<?php echo $ver('assets/js/sweetalert2.min.js'); ?>"></script>
    <style>
        #authThemeToggle .auth-icon-dark.hidden,
        #authThemeToggle .auth-icon-light.hidden { display: none !important; }
    </style>

    <script>
    (function() {
        try {
            var saved = localStorage.getItem('knhre-theme');
            var sysDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
            if (saved === 'dark' || (!saved && sysDark)) {
                document.documentElement.classList.add('dark');
            }
            var validPalettes = <?php echo json_encode(array_keys($palettes)); ?>;
            var defaultPal = <?php echo json_encode($defaultPalette); ?>;
            var pal = localStorage.getItem('knhre-palette');
            document.documentElement.dataset.palette = (pal && validPalettes.indexOf(pal) !== -1) ? pal : defaultPal;
        } catch (e) {}
    })();
    </script>
</head>
<body class="fl-page antialiased">
    <!-- Floating Theme & Palette Controls -->
    <div class="fixed top-4 right-4 z-30 flex items-center gap-2 no-print">
        <button id="authPaletteToggle" type="button" class="fl-iconbtn" title="สลับโทนสี (Aqua Gold / Emerald Gold)" aria-label="สลับโทนสี">
            <i class="fa-solid fa-palette"></i>
        </button>
        <button id="authThemeToggle" type="button" class="fl-iconbtn" title="สลับโหมดสว่าง/มืด" aria-label="สลับโหมดสว่าง/มืด">
            <i class="fa-solid fa-moon auth-icon-dark"></i>
            <i class="fa-solid fa-sun auth-icon-light hidden"></i>
        </button>
    </div>

    <main class="min-h-screen flex items-center justify-center p-4 sm:p-6">
        <div class="w-full <?php echo $wide ? 'max-w-md' : 'max-w-sm'; ?>">
            <?php if (!$hideHeader): ?>
            <div class="text-center mb-6">
                <?php if ($icon !== ''): ?>
                <div class="mx-auto mb-3 w-14 h-14 rounded-2xl fl-grad flex items-center justify-center text-2xl shadow-card">
                    <i class="<?php echo htmlspecialchars($icon, ENT_QUOTES, 'UTF-8'); ?>"></i>
                </div>
                <?php else: ?>
                <div class="mx-auto mb-3 w-16 h-16 rounded-2xl flex items-center justify-center p-2" style="background: var(--surface); border: 1.5px solid var(--card-border); box-shadow: var(--shadow-tile);">
                    <img src="<?php echo htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="Logo" class="w-12 h-12 object-contain">
                </div>
                <?php endif; ?>
                <h1 class="text-xl font-bold fl-t-strong"><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></h1>
                <?php if ($subtitle !== ''): ?>
                <p class="mt-1 <?php echo $subtitle2 !== '' ? 'text-xs font-medium fl-t-brand' : 'text-sm fl-t-sub'; ?>"><?php echo htmlspecialchars($subtitle, ENT_QUOTES, 'UTF-8'); ?></p>
                <?php if ($subtitle2 !== ''): ?>
                <p class="mt-0.5 text-sm fl-t-sub"><?php echo htmlspecialchars($subtitle2, ENT_QUOTES, 'UTF-8'); ?></p>
                <?php endif; ?>
                <?php elseif ($subtitle2 !== ''): ?>
                <p class="mt-1 text-sm fl-t-sub"><?php echo htmlspecialchars($subtitle2, ENT_QUOTES, 'UTF-8'); ?></p>
                <?php elseif ($departmentName !== ''): ?>
                <p class="mt-1 text-xs fl-t-sub"><?php echo htmlspecialchars($hospitalName . ' · ' . $departmentName, ENT_QUOTES, 'UTF-8'); ?></p>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <div class="fl-box p-6">
        <?php
    }
}

if (!function_exists('authLayoutEnd')) {
    function authLayoutEnd(): void
    {
        $footerHtml = (string)($GLOBALS['__authLayoutFooterHtml'] ?? '');
        ?>
            </div>
            <?php if ($footerHtml !== ''): ?>
            <div class="mt-5 text-center text-xs fl-t-sub">
                <?php echo $footerHtml; ?>
            </div>
            <?php endif; ?>
            <div class="mt-3 text-center text-[11px] fl-t-sub" style="opacity: .75;">
                v<?php echo htmlspecialchars(function_exists('appVersion') ? appVersion() : '', ENT_QUOTES, 'UTF-8'); ?>
            </div>
        </div>
    </main>

    <script>
    (function() {
        var html = document.documentElement;
        var themeBtn = document.getElementById('authThemeToggle');
        var palBtn = document.getElementById('authPaletteToggle');
        var iDark = document.querySelector('.auth-icon-dark');
        var iLight = document.querySelector('.auth-icon-light');

        function syncThemeIcon() {
            var isDark = html.classList.contains('dark');
            if (iDark) iDark.classList.toggle('hidden', isDark);
            if (iLight) iLight.classList.toggle('hidden', !isDark);
        }
        syncThemeIcon();

        themeBtn && themeBtn.addEventListener('click', function() {
            var isDark = html.classList.toggle('dark');
            try { localStorage.setItem('knhre-theme', isDark ? 'dark' : 'light'); } catch (e) {}
            syncThemeIcon();
        });

        var paletteKeys = <?php echo json_encode(array_keys($GLOBALS['__authLayoutPalettes'] ?? ['harmony' => true, 'emerald' => true])); ?>;
        var defaultPal = <?php echo json_encode($GLOBALS['__authLayoutDefaultPalette'] ?? 'harmony'); ?>;
        palBtn && palBtn.addEventListener('click', function() {
            var cur = html.dataset.palette || defaultPal;
            var idx = paletteKeys.indexOf(cur);
            var next = paletteKeys[(idx + 1) % paletteKeys.length] || defaultPal;
            html.dataset.palette = next;
            try { localStorage.setItem('knhre-palette', next); } catch (e) {}
        });
    })();
    </script>
</body>
</html>
        <?php
    }
}
