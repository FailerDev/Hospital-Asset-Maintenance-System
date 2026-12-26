<?php
$pageTitle = "ตั้งค่าระบบ";
require_once __DIR__ . '/../src/init.php';
require_once __DIR__ . '/../src/modules/shared/attachments.php';

// Defense-in-depth: หน้านี้สำหรับ admin เท่านั้น (มี sensitive data เช่น Telegram token, MOPH/OAuth credentials)
if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    exit('Forbidden');
}

if (!isset($pdo) || $pdo === null) {
    $_SESSION['error'] = "ไม่สามารถเชื่อมต่อฐานข้อมูลได้";
    header("Location: setup"); exit;
}

$allowedTabs = ['general', 'appearance', 'auth', 'notifications'];
$activeTab = (isset($_GET['tab']) && in_array((string)$_GET['tab'], $allowedTabs, true))
    ? (string)$_GET['tab']
    : 'general';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirectTab = (isset($_POST['active_tab']) && in_array((string)$_POST['active_tab'], $allowedTabs, true))
        ? (string)$_POST['active_tab']
        : 'general';
    $redirectUrl = 'settings?tab=' . rawurlencode($redirectTab);

    if (empty($_POST['csrf_token']) || empty($_SESSION['csrf_token']) ||
        !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        $_SESSION['error'] = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่อีกครั้ง";
        header("Location: " . $redirectUrl); exit;
    }

    if (isset($_POST['save_settings'])) {
        $in = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
        $payload = [
            'hospital_name'             => trim((string)($in['hospital_name'] ?? '')),
            'department_name'           => trim((string)($in['department_name'] ?? '')),
            'items_per_page'            => (string)max(5, min(200, (int)($in['items_per_page'] ?? 20))),
            'moph_client_id'            => trim((string)($in['moph_client_id'] ?? '')),
            'enable_line_notifications' => isset($in['enable_line_notifications']) ? '1' : '0',
            'telegram_chat_id'          => trim((string)($in['telegram_chat_id'] ?? '')),
            'enable_telegram'           => isset($in['enable_telegram']) ? '1' : '0',
        ];
        // เว้นว่างในช่อง secret / bot token แปลว่าไม่เปลี่ยนค่าเดิม
        $mophSecretIn = trim((string)($in['moph_secret'] ?? ''));
        if ($mophSecretIn !== '') {
            $payload['moph_secret'] = $mophSecretIn;
        }
        $tgTokenIn = trim((string)($in['telegram_bot_token'] ?? ''));
        if ($tgTokenIn !== '') {
            $payload['telegram_bot_token'] = $tgTokenIn;
        }
        $ok = 0; $err = 0;
        foreach ($payload as $k => $v) {
            if (saveSetting($k, $v)) $ok++; else $err++;
        }
        if ($ok > 0) {
            logAudit('save_settings', 'settings', null, 'บันทึกการตั้งค่าระบบทั้งหมด (' . implode(', ', array_keys($payload)) . ')');
            $_SESSION['success'] = "บันทึกการตั้งค่าเรียบร้อยแล้ว ($ok รายการ)";
        }
        if ($err > 0) $_SESSION['error'] = "เกิดข้อผิดพลาดในการบันทึกบางรายการ ($err รายการ)";
        header("Location: " . $redirectUrl); exit;
    }

    if (isset($_POST['save_hospital_settings'])) {
        $in = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
        $payload = [
            'hospital_name'   => trim((string)($in['hospital_name']   ?? '')),
            'department_name' => trim((string)($in['department_name'] ?? '')),
            'items_per_page'  => max(5, min(200, (int)($in['items_per_page'] ?? 20))),
        ];
        $ok = 0;
        foreach ($payload as $k => $v) if (saveSetting($k, (string)$v)) $ok++;
        if ($ok > 0) logAudit('save_settings', 'settings', null, 'บันทึกข้อมูลโรงพยาบาล');
        $_SESSION[$ok > 0 ? 'success' : 'error'] = $ok > 0 ? "บันทึกข้อมูลโรงพยาบาลเรียบร้อยแล้ว" : "ไม่สามารถบันทึกได้";
        header("Location: " . $redirectUrl); exit;
    }

    if (isset($_POST['save_oauth_settings'])) {
        $in = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];

        $providerEnv = trim((string)($in['oauth_provider_env'] ?? 'uat'));
        if (!in_array($providerEnv, ['uat', 'prd'], true)) {
            $providerEnv = 'uat';
        }
        $thaidEnv = trim((string)($in['oauth_thaid_env'] ?? 'sandbox'));
        if (!in_array($thaidEnv, ['sandbox', 'prd'], true)) {
            $thaidEnv = 'sandbox';
        }
        $newUserStatus = trim((string)($in['oauth_new_user_status'] ?? 'pending'));
        if (!in_array($newUserStatus, ['pending', 'active'], true)) {
            $newUserStatus = 'pending';
        }
        $thaidScope = trim((string)($in['oauth_thaid_scope'] ?? ''));
        if ($thaidScope === '') {
            $thaidScope = 'pid name name_en title given_name family_name openid';
        }

        $payload = [
            'oauth_provider_enabled'        => isset($in['oauth_provider_enabled']) ? '1' : '0',
            'oauth_provider_env'            => $providerEnv,
            'oauth_health_id_client_id'     => trim((string)($in['oauth_health_id_client_id'] ?? '')),
            'oauth_provider_client_id'      => trim((string)($in['oauth_provider_client_id'] ?? '')),
            'oauth_provider_redirect_uri'   => trim((string)($in['oauth_provider_redirect_uri'] ?? '')),
            'oauth_allowed_hcodes'          => trim((string)($in['oauth_allowed_hcodes'] ?? '')),
            'oauth_thaid_enabled'           => isset($in['oauth_thaid_enabled']) ? '1' : '0',
            'oauth_thaid_env'               => $thaidEnv,
            'oauth_thaid_client_id'         => trim((string)($in['oauth_thaid_client_id'] ?? '')),
            'oauth_thaid_redirect_uri'      => trim((string)($in['oauth_thaid_redirect_uri'] ?? '')),
            'oauth_thaid_scope'             => $thaidScope,
            'oauth_thaid_verify_id_token'   => isset($in['oauth_thaid_verify_id_token']) ? '1' : '0',
            'oauth_new_user_status'         => $newUserStatus,
        ];

        // Secret keys: เว้นว่างเพื่อคงค่าเดิมที่บันทึกไว้ในฐานข้อมูล
        $secretFields = [
            'oauth_health_id_client_secret',
            'oauth_provider_secret_key',
            'oauth_thaid_client_secret',
            'oauth_thaid_api_key',
        ];
        foreach ($secretFields as $sf) {
            $val = trim((string)($in[$sf] ?? ''));
            if ($val !== '') {
                $payload[$sf] = $val;
            }
        }

        $ok = 0; $err = 0;
        foreach ($payload as $k => $v) {
            if (saveSetting($k, $v)) $ok++; else $err++;
        }
        if ($ok > 0) {
            logAudit('save_settings', 'settings', null, 'บันทึกการตั้งค่าการเข้าสู่ระบบภายนอก (' . implode(', ', array_keys($payload)) . ')');
            $_SESSION['success'] = "บันทึกการตั้งค่าการเข้าสู่ระบบ (Provider ID / ThaiD) เรียบร้อยแล้ว";
        }
        if ($err > 0) {
            $_SESSION['error'] = "เกิดข้อผิดพลาดในการบันทึกบางรายการ ($err รายการ)";
        }
        header("Location: " . $redirectUrl); exit;
    }

    if (isset($_POST['save_line_settings'])) {
        $in = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
        $payload = [
            'moph_client_id'            => trim((string)($in['moph_client_id'] ?? '')),
            'enable_line_notifications' => isset($in['enable_line_notifications']) ? '1' : '0',
        ];
        $mophSecretIn = trim((string)($in['moph_secret'] ?? ''));
        if ($mophSecretIn !== '') {
            $payload['moph_secret'] = $mophSecretIn;
        }
        $ok = 0;
        foreach ($payload as $k => $v) if (saveSetting($k, $v)) $ok++;
        if ($ok > 0) logAudit('save_settings', 'settings', null, 'บันทึก ' . implode(', ', array_keys($payload)));
        $_SESSION[$ok > 0 ? 'success' : 'error'] = $ok > 0 ? "บันทึกการตั้งค่า Line เรียบร้อยแล้ว" : "ไม่สามารถบันทึกการตั้งค่า Line ได้";
        header("Location: " . $redirectUrl); exit;
    }

    if (isset($_POST['save_telegram_settings'])) {
        $in = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
        $payload = [
            'telegram_chat_id' => trim((string)($in['telegram_chat_id'] ?? '')),
            'enable_telegram'  => isset($in['enable_telegram']) ? '1' : '0',
        ];
        $tgTokenIn = trim((string)($in['telegram_bot_token'] ?? ''));
        if ($tgTokenIn !== '') {
            $payload['telegram_bot_token'] = $tgTokenIn;
        }
        $ok = 0;
        foreach ($payload as $k => $v) if (saveSetting($k, $v)) $ok++;
        if ($ok > 0) logAudit('save_settings', 'settings', null, 'บันทึก ' . implode(', ', array_keys($payload)));
        $_SESSION[$ok > 0 ? 'success' : 'error'] = $ok > 0 ? "บันทึกการตั้งค่า Telegram เรียบร้อยแล้ว" : "ไม่สามารถบันทึกการตั้งค่า Telegram ได้";
        header("Location: " . $redirectUrl); exit;
    }

    if (isset($_POST['save_appearance_settings'])) {
        require_once __DIR__ . '/../src/palette.php';
        $palettes = getAvailablePalettes();
        $in = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
        $pal = (string)($in['default_palette'] ?? 'harmony');
        if (!isset($palettes[$pal])) {
            $pal = 'harmony';
        }
        $pInfo = $palettes[$pal];

        $ok = (int)saveSetting('default_palette', $pal)
            + (int)saveSetting('color_primary', $pInfo['primary'])
            + (int)saveSetting('color_accent', $pInfo['accent']);
        if ($ok > 0) {
            logAudit('save_settings', 'settings', null, "บันทึกโทนสีเริ่มต้นของระบบ ({$pal}: {$pInfo['name']})");
            $_SESSION['clear_local_palette'] = true;
        }
        $_SESSION[$ok > 0 ? 'success' : 'error'] = $ok > 0
            ? "บันทึกโทนสีเริ่มต้นของโรงพยาบาล ({$pInfo['name']}) เรียบร้อยแล้ว"
            : "ไม่สามารถบันทึกโทนสีได้";
        header("Location: " . $redirectUrl); exit;
    }

    if (isset($_POST['reset_logo'])) {
        try {
            resetSystemLogo();
            logAudit('reset_logo', 'settings', null, 'คืนค่าโลโก้เริ่มต้น');
            $_SESSION['success'] = "คืนค่าโลโก้เริ่มต้นแล้ว";
        } catch (Throwable $e) {
            error_log("Logo reset error: " . $e->getMessage());
            $_SESSION['error'] = "ไม่สามารถคืนค่าโลโก้เริ่มต้นได้";
        }
        header("Location: " . $redirectUrl); exit;
    }

    if (isset($_POST['upload_logo'])) {
        if (!isset($_FILES['logo_file'])) {
            $_SESSION['error'] = "กรุณาเลือกไฟล์โลโก้ก่อนกดอัปโหลด";
            header("Location: " . $redirectUrl); exit;
        }
        try {
            $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
            saveSystemLogo($_FILES['logo_file'], $userId);
            logAudit('upload_logo', 'settings', null, 'อัปโหลดโลโก้ระบบใหม่');
            $_SESSION['success'] = "อัปโหลดโลโก้เรียบร้อยแล้ว";
        } catch (RuntimeException $e) {
            error_log("Logo upload error: " . $e->getMessage());
            $_SESSION['error'] = $e->getMessage();
        } catch (Throwable $e) {
            error_log("Logo upload unexpected error: " . $e->getMessage());
            $_SESSION['error'] = "ไม่สามารถประมวลผลรูปภาพได้";
        }

        header("Location: " . $redirectUrl); exit;
    }
}

include __DIR__ . '/../src/header.php';

// General / Notifications state
$enable_line     = getSetting('enable_line_notifications', '0');
$enable_tg       = getSetting('enable_telegram', '0');
$has_moph_secret = getSetting('moph_secret', '') !== '';
$has_tg_token    = getSetting('telegram_bot_token', '') !== '';

// Appearance state
require_once __DIR__ . '/../src/palette.php';
$available_palettes  = getAvailablePalettes();
$default_palette     = getDefaultPalette();
$clear_local_palette = !empty($_SESSION['clear_local_palette']);
unset($_SESSION['clear_local_palette']);

$logoMeta = getSystemLogoMeta();
$logoFile = __DIR__ . '/assets/img/logo.png';
$logoVer  = !empty($logoMeta['sha256'])
    ? substr((string)$logoMeta['sha256'], 0, 12)
    : (file_exists($logoFile) ? (string)filemtime($logoFile) : '0');
$logoUrl  = 'logo.php?v=' . rawurlencode($logoVer);

// OAuth (Provider ID / ThaiD) state
$oauth_provider_enabled        = getSetting('oauth_provider_enabled', '0');
$oauth_provider_env            = getSetting('oauth_provider_env', 'uat');
$oauth_health_id_client_id     = getSetting('oauth_health_id_client_id', '');
$has_health_id_secret          = getSetting('oauth_health_id_client_secret', '') !== '';
$oauth_provider_client_id      = getSetting('oauth_provider_client_id', '');
$has_provider_secret           = getSetting('oauth_provider_secret_key', '') !== '';
$oauth_provider_redirect_uri   = getSetting('oauth_provider_redirect_uri', '');
$oauth_allowed_hcodes          = getSetting('oauth_allowed_hcodes', '');

$oauth_thaid_enabled           = getSetting('oauth_thaid_enabled', '0');
$oauth_thaid_env               = getSetting('oauth_thaid_env', 'sandbox');
$oauth_thaid_client_id         = getSetting('oauth_thaid_client_id', '');
$has_thaid_secret              = getSetting('oauth_thaid_client_secret', '') !== '';
$has_thaid_api_key             = getSetting('oauth_thaid_api_key', '') !== '';
$oauth_thaid_redirect_uri      = getSetting('oauth_thaid_redirect_uri', '');
$oauth_thaid_scope             = getSetting('oauth_thaid_scope', 'pid name name_en title given_name family_name openid');
if (trim($oauth_thaid_scope) === '') {
    $oauth_thaid_scope = 'pid name name_en title given_name family_name openid';
}
$oauth_thaid_verify_id_token   = getSetting('oauth_thaid_verify_id_token', '1');
$oauth_new_user_status         = getSetting('oauth_new_user_status', 'pending');

// Auto-suggested OAuth Callback URLs based on current request
$reqIsHttps = (
    (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443)
    || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
);
$reqScheme = $reqIsHttps ? 'https' : 'http';
$reqHost   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$reqDir    = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '')));
$reqBase   = rtrim($reqDir, '/');
$suggestedProviderCallback = $reqScheme . '://' . $reqHost . $reqBase . '/auth_provider_callback';
$suggestedThaidCallback    = $reqScheme . '://' . $reqHost . $reqBase . '/auth_thaid_callback';

$hasUpgradePage = file_exists(__DIR__ . '/upgrade.php');
$csrfToken      = generateCsrfToken();

$tabsMeta = [
    'general' => [
        'label' => 'ข้อมูลโรงพยาบาล',
        'icon'  => 'fa-solid fa-building',
    ],
    'appearance' => [
        'label' => 'หน้าตาและโลโก้',
        'icon'  => 'fa-solid fa-palette',
    ],
    'auth' => [
        'label' => 'เข้าสู่ระบบ (Provider ID / ThaiD)',
        'icon'  => 'fa-solid fa-id-card',
    ],
    'notifications' => [
        'label' => 'การแจ้งเตือน',
        'icon'  => 'fa-solid fa-bell',
    ],
];
?>

<style>
.st-tabs-wrap {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 16px;
    padding: 6px;
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.st-tab {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 16px;
    border-radius: 12px;
    font-size: 0.875rem;
    font-weight: 600;
    color: var(--ink-subtle);
    background: transparent;
    border: 1px solid transparent;
    text-decoration: none;
    transition: background-color 0.16s ease, color 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;
    white-space: nowrap;
}
.st-tab:hover {
    background: var(--sunken);
    color: var(--ink-strong);
}
.st-tab.is-active {
    background: linear-gradient(135deg, var(--from), var(--to));
    color: var(--on-grad);
    box-shadow: 0 4px 12px rgba(20, 98, 107, 0.22);
}
.st-tab.is-active i {
    color: var(--on-grad);
}
.st-tab-badge {
    display: inline-flex;
    align-items: center;
    padding: 2px 7px;
    border-radius: 999px;
    font-size: 0.7rem;
    font-weight: 700;
    background: var(--sunken);
    color: var(--ink-strong);
    border: 1px solid var(--border);
}
.st-tab.is-active .st-tab-badge {
    background: rgba(255, 255, 255, 0.2);
    color: var(--on-grad);
    border-color: rgba(255, 255, 255, 0.28);
}

/* Self-contained toggle switch synced with FL-CLAIM tokens */
.st-switch {
    position: relative;
    display: inline-flex;
    align-items: center;
    width: 44px;
    height: 24px;
    flex-shrink: 0;
    cursor: pointer;
}
.st-switch input {
    position: absolute;
    opacity: 0;
    width: 0;
    height: 0;
}
.st-switch-track {
    position: absolute;
    inset: 0;
    border-radius: 999px;
    background: var(--sunken);
    border: 1px solid var(--border);
    transition: background 0.18s ease, border-color 0.18s ease;
}
.st-switch-track::after {
    content: '';
    position: absolute;
    top: 2px;
    left: 2px;
    width: 18px;
    height: 18px;
    border-radius: 999px;
    background: var(--surface);
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.22);
    transition: transform 0.18s ease;
}
.st-switch input:checked + .st-switch-track {
    background: linear-gradient(135deg, var(--from), var(--to));
    border-color: transparent;
}
.st-switch input:checked + .st-switch-track::after {
    transform: translateX(20px);
    background: var(--on-grad);
}
.st-switch input:focus-visible + .st-switch-track {
    outline: 2px solid var(--from);
    outline-offset: 2px;
}

.st-input-group {
    display: flex;
    align-items: stretch;
    gap: 8px;
}
.st-input-group .cc-input {
    flex: 1 1 auto;
    min-width: 0;
}
.st-tile-sm {
    width: 36px;
    height: 36px;
    font-size: 14px;
}
.st-file-input {
    font-size: 0.875rem;
    color: var(--ink);
    cursor: pointer;
}
.st-file-input::file-selector-button {
    margin-right: 12px;
    padding: 8px 14px;
    border-radius: 10px;
    border: 1px solid var(--border);
    background: var(--sunken);
    color: var(--ink-strong);
    font-size: 12.5px;
    font-weight: 600;
    font-family: inherit;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease;
}
.st-file-input::file-selector-button:hover {
    background: var(--surface);
    border-color: var(--card-border);
}
.st-copy-btn {
    flex-shrink: 0;
    white-space: nowrap;
}
@media (max-width: 640px) {
    .st-tabs-wrap {
        flex-wrap: nowrap;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }
    .st-input-group {
        flex-direction: column;
    }
}
</style>

<div class="space-y-6 max-w-5xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'ตั้งค่าระบบ'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ตั้งค่าระบบ</h2>
            <p class="text-sm fl-t-sub mt-0.5">จัดการข้อมูลโรงพยาบาล โลโก้ ธีมสี การเข้าสู่ระบบภายนอก และการแจ้งเตือน (DB ตั้งผ่าน .env)</p>
        </div>
        <?php if ($hasUpgradePage): ?>
        <div class="flex-shrink-0">
            <a href="upgrade" class="cc-btn cc-btn-ghost cc-btn-sm">
                <i class="fa-solid fa-database text-xs"></i> ตรวจสอบ/อัปเกรดฐานข้อมูล
            </a>
        </div>
        <?php endif; ?>
    </div>

    <?php if (isset($_SESSION['success'])): ?>
        <?php echo renderFlash('ok', (string)$_SESSION['success']); unset($_SESSION['success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['error'])): ?>
        <?php echo renderFlash('bad', (string)$_SESSION['error']); unset($_SESSION['error']); ?>
    <?php endif; ?>

    <!-- Tab Bar (URL-synced via ?tab=...) -->
    <nav class="st-tabs-wrap" role="tablist" aria-label="หมวดหมู่การตั้งค่าระบบ">
        <?php foreach ($tabsMeta as $tabKey => $tabInfo):
            $isActive = ($activeTab === $tabKey);
        ?>
        <a href="settings?tab=<?php echo htmlspecialchars($tabKey, ENT_QUOTES, 'UTF-8'); ?>"
           role="tab"
           aria-selected="<?php echo $isActive ? 'true' : 'false'; ?>"
           class="st-tab<?php echo $isActive ? ' is-active' : ''; ?>">
            <i class="<?php echo htmlspecialchars($tabInfo['icon'], ENT_QUOTES, 'UTF-8'); ?>"></i>
            <span><?php echo htmlspecialchars($tabInfo['label'], ENT_QUOTES, 'UTF-8'); ?></span>
            <?php if ($tabKey === 'auth' && ($oauth_provider_enabled === '1' || $oauth_thaid_enabled === '1')): ?>
                <span class="st-tab-badge">เปิดใช้งาน</span>
            <?php endif; ?>
        </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($activeTab === 'general'): ?>
    <!-- ==================== TAB 1: ข้อมูลโรงพยาบาล ==================== -->
    <form method="POST" class="space-y-6">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="active_tab" value="general">

        <section class="fl-box">
            <div class="fl-box-head">
                <div class="flex items-center gap-3">
                    <div class="fl-tile fl-tone-info st-tile-sm">
                        <i class="fa-solid fa-building"></i>
                    </div>
                    <div>
                        <h3>ข้อมูลโรงพยาบาล</h3>
                        <p class="text-xs fl-t-sub">ชื่อโรงพยาบาล กลุ่มงาน และจำนวนรายการต่อหน้า</p>
                    </div>
                </div>
            </div>
            <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 gap-4">
                <div class="fl-field">
                    <label for="set_hospital_name" class="cc-label">ชื่อโรงพยาบาล</label>
                    <input type="text" id="set_hospital_name" name="settings[hospital_name]" value="<?php echo htmlspecialchars(getSetting('hospital_name', ''), ENT_QUOTES, 'UTF-8'); ?>" class="cc-input">
                </div>
                <div class="fl-field">
                    <label for="set_dept_name" class="cc-label">ชื่อกลุ่มงาน</label>
                    <input type="text" id="set_dept_name" name="settings[department_name]" value="<?php echo htmlspecialchars(getSetting('department_name', ''), ENT_QUOTES, 'UTF-8'); ?>" class="cc-input">
                </div>
                <div class="fl-field">
                    <label for="set_per_page" class="cc-label">จำนวนรายการต่อหน้า</label>
                    <input type="number" id="set_per_page" min="5" max="200" name="settings[items_per_page]" value="<?php echo htmlspecialchars(getSetting('items_per_page', '20'), ENT_QUOTES, 'UTF-8'); ?>" class="cc-input pm-num">
                </div>
                <div class="md:col-span-2 flex flex-wrap justify-end gap-2 pt-2">
                    <button type="submit" name="save_hospital_settings" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk text-xs"></i> บันทึกข้อมูลโรงพยาบาล
                    </button>
                </div>
            </div>
        </section>
    </form>

    <?php elseif ($activeTab === 'appearance'): ?>
    <!-- ==================== TAB 2: หน้าตาและโลโก้ ==================== -->
    <section class="fl-box">
        <div class="fl-box-head">
            <div class="flex items-center gap-3">
                <div class="fl-tile fl-tone-brand st-tile-sm">
                    <i class="fa-solid fa-palette"></i>
                </div>
                <div>
                    <h3>ปรับแต่งหน้าตาและโลโก้</h3>
                    <p class="text-xs fl-t-sub">โลโก้ของระบบและโทนสีเริ่มต้นของโรงพยาบาล</p>
                </div>
            </div>
        </div>
        <div class="fl-box-body space-y-6">
            <!-- 1) Logo upload form (multipart, standalone) -->
            <div class="flex flex-col sm:flex-row sm:items-start gap-5">
                <div class="flex-shrink-0">
                    <span class="cc-label">โลโก้ระบบ</span>
                    <div class="w-24 h-24 rounded-2xl fl-bg-sunken border fl-bd flex items-center justify-center overflow-hidden">
                        <img src="<?php echo htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="Logo" class="w-full h-full object-contain p-2" id="logoPreview">
                    </div>
                </div>
                <div class="flex-1 min-w-0">
                    <p class="text-sm fl-t mb-1">เปลี่ยนโลโก้ที่แสดงในหน้าเข้าสู่ระบบ แถบเมนู และทุกที่ในระบบ</p>
                    <p class="text-xs fl-t-sub mb-3">รองรับ PNG, JPG, WEBP · ขนาดไม่เกิน 2 MB · แปลงเป็น PNG อัตโนมัติ</p>

                    <form method="POST" enctype="multipart/form-data" class="flex flex-wrap items-center gap-2" id="logoUploadForm">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="active_tab" value="appearance">
                        <input type="file" name="logo_file" accept="image/png,image/jpeg,image/webp" id="logoFileInput" aria-label="เลือกไฟล์โลโก้"
                               class="st-file-input">
                        <button type="submit" name="upload_logo" id="uploadLogoBtn" class="cc-btn cc-btn-primary">
                            <i class="fa-solid fa-cloud-arrow-up text-xs"></i> อัปโหลด
                        </button>
                    </form>
                </div>
            </div>

            <!-- 2) Reset logo form (standalone) -->
            <form method="POST" id="resetLogoForm" class="inline-flex">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="active_tab" value="appearance">
                <input type="hidden" name="reset_logo" value="1">
                <button type="button" id="resetLogoBtn" class="cc-btn cc-btn-ghost cc-btn-sm">
                    <i class="fa-solid fa-rotate-left text-xs"></i> คืนค่าโลโก้เริ่มต้น
                </button>
            </form>

            <hr class="fl-bd">

            <!-- 3) Color theme form (standalone, no file inputs) -->
            <form method="POST" class="space-y-5" id="colorThemeForm">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="active_tab" value="appearance">

                <div>
                    <span class="cc-label mb-1">โทนสีเริ่มต้นของโรงพยาบาล</span>
                    <p class="text-xs fl-t-sub mb-3">ใช้เป็นค่าเริ่มต้นทั้งระบบ (รองรับ Light/Dark mode) — คลิกเพื่อดูตัวอย่างทันที และผู้ใช้แต่ละคนยังสลับเฉพาะเครื่องตัวเองได้จากปุ่มจานสีมุมขวาบน</p>
                    <input type="hidden" name="settings[default_palette]" id="defaultPaletteInput" value="<?php echo htmlspecialchars($default_palette, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
                        <?php foreach ($available_palettes as $pKey => $pInfo):
                            $isSelected = ($pKey === $default_palette);
                        ?>
                        <button type="button"
                                data-palette-choice="<?php echo htmlspecialchars($pKey, ENT_QUOTES, 'UTF-8'); ?>"
                                class="palette-choice-btn flex items-center gap-3 px-3.5 py-3 rounded-xl border transition-all text-left"
                                style="background: <?php echo $isSelected ? 'var(--t-brand)' : 'var(--surface)'; ?>; border-color: <?php echo $isSelected ? 'var(--k-brand)' : 'var(--border)'; ?>;">
                            <span class="w-7 h-7 rounded-full flex-shrink-0" style="background: linear-gradient(135deg, <?php echo htmlspecialchars($pInfo['primary'], ENT_QUOTES, 'UTF-8'); ?> 55%, <?php echo htmlspecialchars($pInfo['accent'], ENT_QUOTES, 'UTF-8'); ?> 55%); border: 2px solid var(--surface); box-shadow: 0 0 0 1px var(--border);"></span>
                            <span class="flex-1 min-w-0">
                                <span class="block text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($pInfo['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="block text-xs fl-t-sub truncate"><?php echo htmlspecialchars($pInfo['desc'], ENT_QUOTES, 'UTF-8'); ?></span>
                            </span>
                            <i class="fa-solid fa-check text-xs palette-choice-check" style="color: var(--k-brand); opacity: <?php echo $isSelected ? '1' : '0'; ?>;"></i>
                        </button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="flex justify-end">
                    <button type="submit" name="save_appearance_settings" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk text-xs"></i> บันทึกโทนสีเริ่มต้น
                    </button>
                </div>
            </form>
        </div>
    </section>

    <?php elseif ($activeTab === 'auth'): ?>
    <!-- ==================== TAB 3: เข้าสู่ระบบ (Provider ID / ThaiD) ==================== -->
    <form method="POST" class="space-y-6">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="active_tab" value="auth">

        <!-- Card A: Provider ID (Health ID — กระทรวงสาธารณสุข) -->
        <section class="fl-box">
            <div class="fl-box-head">
                <div class="flex items-center gap-3">
                    <div class="fl-tile fl-tone-ok st-tile-sm">
                        <i class="fa-solid fa-user-doctor"></i>
                    </div>
                    <div>
                        <h3>Provider ID (Health ID — กระทรวงสาธารณสุข)</h3>
                        <p class="text-xs fl-t-sub">ยืนยันตัวตนบุคลากรทางการแพทย์และสาธารณสุขผ่าน Health ID &amp; Provider ID</p>
                    </div>
                </div>
                <label class="st-switch" title="เปิดหรือปิดการเข้าสู่ระบบด้วย Provider ID">
                    <input type="checkbox" name="settings[oauth_provider_enabled]" value="1" aria-label="เปิดใช้งาน Provider ID" <?php echo $oauth_provider_enabled === '1' ? 'checked' : ''; ?>>
                    <span class="st-switch-track"></span>
                </label>
            </div>
            <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 gap-4">
                <div class="fl-field">
                    <label for="set_oauth_provider_env" class="cc-label">สภาพแวดล้อม (Environment)</label>
                    <select id="set_oauth_provider_env" name="settings[oauth_provider_env]" class="cc-select">
                        <option value="uat" <?php echo $oauth_provider_env === 'uat' ? 'selected' : ''; ?>>UAT / ทดสอบ (uat-moph.id.th)</option>
                        <option value="prd" <?php echo $oauth_provider_env === 'prd' ? 'selected' : ''; ?>>Production / ใช้งานจริง (moph.id.th)</option>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="set_oauth_allowed_hcodes" class="cc-label">รหัสหน่วยบริการที่อนุญาต (HCode)</label>
                    <input type="text" id="set_oauth_allowed_hcodes" name="settings[oauth_allowed_hcodes]"
                           value="<?php echo htmlspecialchars($oauth_allowed_hcodes, ENT_QUOTES, 'UTF-8'); ?>"
                           placeholder="เช่น 10978, 0010978 (เว้นว่าง = อนุญาตทุกหน่วยบริการ)"
                           class="cc-input font-mono">
                </div>
                <div class="fl-field">
                    <label for="set_oauth_health_id_cid" class="cc-label">Health ID Client ID</label>
                    <input type="text" id="set_oauth_health_id_cid" name="settings[oauth_health_id_client_id]"
                           value="<?php echo htmlspecialchars($oauth_health_id_client_id, ENT_QUOTES, 'UTF-8'); ?>"
                           placeholder="กรอก Health ID Client ID"
                           class="cc-input font-mono">
                </div>
                <div class="fl-field">
                    <label for="set_oauth_health_id_secret" class="cc-label">Health ID Client Secret</label>
                    <input type="password" id="set_oauth_health_id_secret" name="settings[oauth_health_id_client_secret]"
                           autocomplete="new-password"
                           placeholder="<?php echo $has_health_id_secret ? 'ตั้งค่าไว้แล้ว — เว้นว่างเพื่อไม่เปลี่ยน' : 'กรอก Health ID Client Secret'; ?>"
                           class="cc-input font-mono">
                </div>
                <div class="fl-field">
                    <label for="set_oauth_provider_cid" class="cc-label">Provider ID Client ID</label>
                    <input type="text" id="set_oauth_provider_cid" name="settings[oauth_provider_client_id]"
                           value="<?php echo htmlspecialchars($oauth_provider_client_id, ENT_QUOTES, 'UTF-8'); ?>"
                           placeholder="กรอก Provider ID Client ID"
                           class="cc-input font-mono">
                </div>
                <div class="fl-field">
                    <label for="set_oauth_provider_secret" class="cc-label">Provider ID Secret Key</label>
                    <input type="password" id="set_oauth_provider_secret" name="settings[oauth_provider_secret_key]"
                           autocomplete="new-password"
                           placeholder="<?php echo $has_provider_secret ? 'ตั้งค่าไว้แล้ว — เว้นว่างเพื่อไม่เปลี่ยน' : 'กรอก Provider ID Secret Key'; ?>"
                           class="cc-input font-mono">
                </div>
                <div class="fl-field md:col-span-2">
                    <label for="set_oauth_provider_redirect" class="cc-label">Redirect / Callback URL</label>
                    <div class="st-input-group">
                        <input type="text" id="set_oauth_provider_redirect" name="settings[oauth_provider_redirect_uri]"
                               value="<?php echo htmlspecialchars($oauth_provider_redirect_uri, ENT_QUOTES, 'UTF-8'); ?>"
                               placeholder="<?php echo htmlspecialchars($suggestedProviderCallback, ENT_QUOTES, 'UTF-8'); ?>"
                               class="cc-input font-mono">
                        <button type="button"
                                class="cc-btn cc-btn-ghost st-copy-btn"
                                data-copy-target="set_oauth_provider_redirect"
                                data-copy-fallback="<?php echo htmlspecialchars($suggestedProviderCallback, ENT_QUOTES, 'UTF-8'); ?>">
                            <i class="fa-regular fa-copy text-xs"></i> คัดลอก URL
                        </button>
                    </div>
                    <p class="text-xs fl-t-sub mt-1">เว้นว่างเพื่อใช้ค่าอัตโนมัติ: <code class="font-mono"><?php echo htmlspecialchars($suggestedProviderCallback, ENT_QUOTES, 'UTF-8'); ?></code> (นำไปลงทะเบียนใน MOPH Portal)</p>
                </div>
            </div>
        </section>

        <!-- Card B: ThaiD (กรมการปกครอง — DOPA) -->
        <section class="fl-box">
            <div class="fl-box-head">
                <div class="flex items-center gap-3">
                    <div class="fl-tile fl-tone-info st-tile-sm">
                        <i class="fa-solid fa-id-card-clip"></i>
                    </div>
                    <div>
                        <h3>ThaiD (กรมการปกครอง — DOPA)</h3>
                        <p class="text-xs fl-t-sub">ยืนยันตัวตนดิจิทัลผ่านแอปพลิเคชัน ThaiD (OpenID Connect)</p>
                    </div>
                </div>
                <label class="st-switch" title="เปิดหรือปิดการเข้าสู่ระบบด้วย ThaiD">
                    <input type="checkbox" name="settings[oauth_thaid_enabled]" value="1" aria-label="เปิดใช้งาน ThaiD" <?php echo $oauth_thaid_enabled === '1' ? 'checked' : ''; ?>>
                    <span class="st-switch-track"></span>
                </label>
            </div>
            <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 gap-4">
                <div class="fl-field">
                    <label for="set_oauth_thaid_env" class="cc-label">สภาพแวดล้อม (Environment)</label>
                    <select id="set_oauth_thaid_env" name="settings[oauth_thaid_env]" class="cc-select">
                        <option value="sandbox" <?php echo $oauth_thaid_env === 'sandbox' ? 'selected' : ''; ?>>Sandbox / ทดสอบ (imauthsbx.bora.dopa.go.th)</option>
                        <option value="prd" <?php echo $oauth_thaid_env === 'prd' ? 'selected' : ''; ?>>Production / ใช้งานจริง (imauth.bora.dopa.go.th)</option>
                    </select>
                </div>
                <div class="fl-field">
                    <label for="set_oauth_thaid_cid" class="cc-label">ThaiD Client ID</label>
                    <input type="text" id="set_oauth_thaid_cid" name="settings[oauth_thaid_client_id]"
                           value="<?php echo htmlspecialchars($oauth_thaid_client_id, ENT_QUOTES, 'UTF-8'); ?>"
                           placeholder="กรอก ThaiD Client ID"
                           class="cc-input font-mono">
                </div>
                <div class="fl-field">
                    <label for="set_oauth_thaid_secret" class="cc-label">ThaiD Client Secret</label>
                    <input type="password" id="set_oauth_thaid_secret" name="settings[oauth_thaid_client_secret]"
                           autocomplete="new-password"
                           placeholder="<?php echo $has_thaid_secret ? 'ตั้งค่าไว้แล้ว — เว้นว่างเพื่อไม่เปลี่ยน' : 'กรอก ThaiD Client Secret'; ?>"
                           class="cc-input font-mono">
                </div>
                <div class="fl-field">
                    <label for="set_oauth_thaid_apikey" class="cc-label">ThaiD API Key (x-api-key · ไม่บังคับ)</label>
                    <input type="password" id="set_oauth_thaid_apikey" name="settings[oauth_thaid_api_key]"
                           autocomplete="new-password"
                           placeholder="<?php echo $has_thaid_api_key ? 'ตั้งค่าไว้แล้ว — เว้นว่างเพื่อไม่เปลี่ยน' : 'กรอก x-api-key (ถ้ามี)'; ?>"
                           class="cc-input font-mono">
                </div>
                <div class="fl-field md:col-span-2">
                    <label for="set_oauth_thaid_redirect" class="cc-label">Redirect / Callback URL</label>
                    <div class="st-input-group">
                        <input type="text" id="set_oauth_thaid_redirect" name="settings[oauth_thaid_redirect_uri]"
                               value="<?php echo htmlspecialchars($oauth_thaid_redirect_uri, ENT_QUOTES, 'UTF-8'); ?>"
                               placeholder="<?php echo htmlspecialchars($suggestedThaidCallback, ENT_QUOTES, 'UTF-8'); ?>"
                               class="cc-input font-mono">
                        <button type="button"
                                class="cc-btn cc-btn-ghost st-copy-btn"
                                data-copy-target="set_oauth_thaid_redirect"
                                data-copy-fallback="<?php echo htmlspecialchars($suggestedThaidCallback, ENT_QUOTES, 'UTF-8'); ?>">
                            <i class="fa-regular fa-copy text-xs"></i> คัดลอก URL
                        </button>
                    </div>
                    <p class="text-xs fl-t-sub mt-1">เว้นว่างเพื่อใช้ค่าอัตโนมัติ: <code class="font-mono"><?php echo htmlspecialchars($suggestedThaidCallback, ENT_QUOTES, 'UTF-8'); ?></code></p>
                </div>
                <div class="fl-field md:col-span-2">
                    <label for="set_oauth_thaid_scope" class="cc-label">Scope</label>
                    <input type="text" id="set_oauth_thaid_scope" name="settings[oauth_thaid_scope]"
                           value="<?php echo htmlspecialchars($oauth_thaid_scope, ENT_QUOTES, 'UTF-8'); ?>"
                           placeholder="pid name name_en title given_name family_name openid"
                           class="cc-input font-mono">
                </div>
                <div class="md:col-span-2 flex items-center justify-between gap-4 pt-2">
                    <div>
                        <span class="text-sm font-semibold fl-t-strong block">ตรวจสอบลายเซ็น ID Token (JWKS Verification)</span>
                        <span class="text-xs fl-t-sub">แนะนำให้เปิดใช้งานเสมอเพื่อตรวจสอบความถูกต้องของ OIDC ID Token ด้วย OpenSSL</span>
                    </div>
                    <label class="st-switch" title="เปิดหรือปิดการตรวจสอบ ID Token">
                        <input type="checkbox" name="settings[oauth_thaid_verify_id_token]" value="1" aria-label="ตรวจสอบลายเซ็น ID Token" <?php echo $oauth_thaid_verify_id_token === '1' ? 'checked' : ''; ?>>
                        <span class="st-switch-track"></span>
                    </label>
                </div>
            </div>
        </section>

        <!-- Card C: นโยบายผู้ใช้งานใหม่จากภายนอก -->
        <section class="fl-box">
            <div class="fl-box-head">
                <div class="flex items-center gap-3">
                    <div class="fl-tile fl-tone-brand st-tile-sm">
                        <i class="fa-solid fa-user-shield"></i>
                    </div>
                    <div>
                        <h3>นโยบายผู้ใช้งานใหม่จากภายนอก</h3>
                        <p class="text-xs fl-t-sub">กำหนดสถานะเริ่มต้นเมื่อผู้ใช้เข้าสู่ระบบผ่าน Provider ID หรือ ThaiD เป็นครั้งแรก</p>
                    </div>
                </div>
            </div>
            <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 gap-4 items-end">
                <div class="fl-field">
                    <label for="set_oauth_new_user_status" class="cc-label">สถานะบัญชีผู้ใช้ใหม่</label>
                    <select id="set_oauth_new_user_status" name="settings[oauth_new_user_status]" class="cc-select">
                        <option value="pending" <?php echo $oauth_new_user_status === 'pending' ? 'selected' : ''; ?>>รอผู้ดูแลระบบอนุมัติ (แนะนำ)</option>
                        <option value="active" <?php echo $oauth_new_user_status === 'active' ? 'selected' : ''; ?>>เข้าใช้งานได้ทันที</option>
                    </select>
                </div>
                <div class="flex justify-end">
                    <button type="submit" name="save_oauth_settings" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk text-xs"></i> บันทึกการตั้งค่าเข้าสู่ระบบ
                    </button>
                </div>
            </div>
        </section>
    </form>

    <?php elseif ($activeTab === 'notifications'): ?>
    <!-- ==================== TAB 4: การแจ้งเตือน ==================== -->
    <div class="space-y-6">
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="active_tab" value="notifications">

            <section class="fl-box">
                <div class="fl-box-head">
                    <div class="flex items-center gap-3">
                        <div class="fl-tile fl-tone-ok st-tile-sm">
                            <i class="fa-brands fa-line"></i>
                        </div>
                        <div>
                            <h3>MOPH Line Notify</h3>
                            <p class="text-xs fl-t-sub">การแจ้งเตือนผ่าน MOPH Notify API</p>
                        </div>
                    </div>
                    <label class="st-switch" title="เปิดหรือปิด MOPH Line Notify">
                        <input type="checkbox" name="settings[enable_line_notifications]" value="1" aria-label="เปิดใช้งาน MOPH Line Notify" <?php echo $enable_line === '1' ? 'checked' : ''; ?>>
                        <span class="st-switch-track"></span>
                    </label>
                </div>
                <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div class="fl-field">
                        <label for="set_moph_cid" class="cc-label">Client ID</label>
                        <input type="text" id="set_moph_cid" name="settings[moph_client_id]" value="<?php echo htmlspecialchars(getSetting('moph_client_id', ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="กรุณากรอก Client ID" class="cc-input font-mono">
                    </div>
                    <div class="fl-field">
                        <label for="set_moph_secret" class="cc-label">Secret Key</label>
                        <input type="password" id="set_moph_secret" name="settings[moph_secret]" autocomplete="new-password"
                               placeholder="<?php echo $has_moph_secret ? 'ตั้งค่าไว้แล้ว — เว้นว่างไว้เพื่อไม่เปลี่ยน' : 'กรุณากรอก Secret Key'; ?>"
                               class="cc-input font-mono">
                    </div>
                    <div class="md:col-span-2 flex flex-wrap gap-2 pt-2">
                        <button type="submit" name="save_line_settings" class="cc-btn cc-btn-primary">
                            <i class="fa-solid fa-floppy-disk text-xs"></i> บันทึก
                        </button>
                        <button type="button" onclick="testMophNotify()" class="cc-btn cc-btn-ghost">
                            <i class="fa-solid fa-paper-plane text-xs"></i> ทดสอบ MOPH
                        </button>
                    </div>
                </div>
            </section>
        </form>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="active_tab" value="notifications">

            <section class="fl-box">
                <div class="fl-box-head">
                    <div class="flex items-center gap-3">
                        <div class="fl-tile fl-tone-info st-tile-sm">
                            <i class="fa-brands fa-telegram"></i>
                        </div>
                        <div>
                            <h3>Telegram</h3>
                            <p class="text-xs fl-t-sub">การแจ้งเตือนผ่าน Telegram Bot</p>
                        </div>
                    </div>
                    <label class="st-switch" title="เปิดหรือปิด Telegram">
                        <input type="checkbox" name="settings[enable_telegram]" value="1" aria-label="เปิดใช้งานการแจ้งเตือน Telegram" <?php echo $enable_tg === '1' ? 'checked' : ''; ?>>
                        <span class="st-switch-track"></span>
                    </label>
                </div>
                <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div class="fl-field">
                        <label for="set_tg_token" class="cc-label">Bot Token</label>
                        <input type="password" id="set_tg_token" name="settings[telegram_bot_token]" autocomplete="new-password"
                               placeholder="<?php echo $has_tg_token ? 'ตั้งค่าไว้แล้ว — เว้นว่างไว้เพื่อไม่เปลี่ยน' : 'ได้รับจาก BotFather'; ?>"
                               class="cc-input font-mono">
                    </div>
                    <div class="fl-field">
                        <label for="set_tg_chat" class="cc-label">Chat ID</label>
                        <input type="text" id="set_tg_chat" name="settings[telegram_chat_id]" value="<?php echo htmlspecialchars(getSetting('telegram_chat_id', ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="ใช้ @userinfobot" class="cc-input font-mono">
                    </div>
                    <div class="md:col-span-2 flex flex-wrap gap-2 pt-2">
                        <button type="submit" name="save_telegram_settings" class="cc-btn cc-btn-primary">
                            <i class="fa-solid fa-floppy-disk text-xs"></i> บันทึก
                        </button>
                        <button type="button" onclick="testTelegram()" class="cc-btn cc-btn-ghost">
                            <i class="fa-solid fa-paper-plane text-xs"></i> ทดสอบ Telegram
                        </button>
                    </div>
                </div>
            </section>
        </form>
    </div>
    <?php endif; ?>
</div>

<script>
// ========== Default hospital palette selector (live preview on actual page) ==========
(function() {
    <?php if ($clear_local_palette): ?>
    try { localStorage.removeItem('knhre-palette'); } catch (e) {}
    document.documentElement.dataset.palette = <?php echo json_encode($default_palette); ?>;
    <?php endif; ?>

    const input = document.getElementById('defaultPaletteInput');
    const btns  = document.querySelectorAll('.palette-choice-btn');
    if (!input || !btns.length) return;

    function selectChoice(palKey) {
        input.value = palKey;
        document.documentElement.dataset.palette = palKey;
        btns.forEach(btn => {
            const active = btn.getAttribute('data-palette-choice') === palKey;
            btn.style.background  = active ? 'var(--t-brand)' : 'var(--surface)';
            btn.style.borderColor = active ? 'var(--k-brand)' : 'var(--border)';
            const chk = btn.querySelector('.palette-choice-check');
            if (chk) chk.style.opacity = active ? '1' : '0';
        });
    }

    btns.forEach(btn => {
        btn.addEventListener('click', () => {
            const key = btn.getAttribute('data-palette-choice');
            if (key) selectChoice(key);
        });
    });
})();

// ========== Logo upload: live preview + guard against empty submit ==========
(function() {
    const input = document.getElementById('logoFileInput');
    const preview = document.getElementById('logoPreview');
    const form = document.getElementById('logoUploadForm');
    if (!input || !preview || !form) return;

    input.addEventListener('change', (e) => {
        const f = e.target.files[0];
        if (!f) return;
        if (f.size > 2 * 1024 * 1024) {
            Swal.fire({ icon: 'warning', title: 'ไฟล์ใหญ่เกินไป', text: 'ขนาดไฟล์ไม่ควรเกิน 2 MB' });
            input.value = '';
            return;
        }
        const reader = new FileReader();
        reader.onload = (ev) => preview.src = ev.target.result;
        reader.readAsDataURL(f);
    });

    form.addEventListener('submit', (e) => {
        if (!input.files || input.files.length === 0) {
            e.preventDefault();
            pmAlert('เลือกไฟล์โลโก้ที่ต้องการอัปโหลดก่อน', 'info', 'กรุณาเลือกไฟล์');
        }
    });

    document.getElementById('resetLogoBtn')?.addEventListener('click', async () => {
        const ok = await pmConfirm('ต้องการคืนค่าโลโก้กลับเป็นค่าเริ่มต้นใช่หรือไม่?', {
            title: 'คืนค่าโลโก้เริ่มต้น',
            confirmText: 'คืนค่า'
        });
        if (ok) document.getElementById('resetLogoForm')?.submit();
    });
})();

// ========== Copy Callback URL buttons (Auth tab) ==========
(function() {
    const copyBtns = document.querySelectorAll('.st-copy-btn');
    if (!copyBtns.length) return;

    function fallbackCopy(text) {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        let ok = false;
        try { ok = document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(ta);
        return ok;
    }

    copyBtns.forEach(btn => {
        btn.addEventListener('click', async () => {
            const targetId = btn.getAttribute('data-copy-target');
            const fallback = btn.getAttribute('data-copy-fallback') || '';
            const input = targetId ? document.getElementById(targetId) : null;
            const text = (input && input.value.trim() !== '') ? input.value.trim() : fallback;
            if (!text) return;

            let copied = false;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                try {
                    await navigator.clipboard.writeText(text);
                    copied = true;
                } catch (e) {
                    copied = fallbackCopy(text);
                }
            } else {
                copied = fallbackCopy(text);
            }

            if (copied) {
                const origHtml = btn.innerHTML;
                btn.innerHTML = '<i class="fa-solid fa-check text-xs"></i> คัดลอกแล้ว';
                btn.disabled = true;
                setTimeout(() => {
                    btn.innerHTML = origHtml;
                    btn.disabled = false;
                }, 1800);
            } else {
                Swal.fire({ icon: 'info', title: 'คัดลอก URL', text: text });
            }
        });
    });
})();

function testTelegram() {
    Swal.fire({
        title: 'ทดสอบ Telegram?', icon: 'info',
        showCancelButton: true, confirmButtonText: 'ส่ง', cancelButtonText: 'ยกเลิก'
    }).then(r => {
        if (!r.isConfirmed) return;
        fetch('api/test_telegram', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
                csrf_token: '<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, "UTF-8"); ?>'
            })
        }).then(x => x.json()).then(d => {
            Swal.fire({ icon: d.success ? 'success' : 'error', title: d.success ? 'ส่งสำเร็จ' : 'ส่งไม่สำเร็จ', text: d.message });
        }).catch(e => Swal.fire({ icon: 'error', title: 'ผิดพลาด', text: e.message }));
    });
}

const HAS_MOPH_SECRET = <?php echo $has_moph_secret ? 'true' : 'false'; ?>;

function testMophNotify() {
    const cid = document.querySelector('input[name="settings[moph_client_id]"]').value.trim();
    const sec = document.querySelector('input[name="settings[moph_secret]"]').value.trim();
    if (!cid || (!sec && !HAS_MOPH_SECRET)) {
        Swal.fire({ icon: 'warning', title: 'ข้อมูลไม่ครบ', text: 'กรุณากรอก Client ID และ Secret' });
        return;
    }
    Swal.fire({ title: 'กำลังทดสอบ...', didOpen: () => Swal.showLoading() });
    fetch('api/test_moph_notify', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            client_id: cid, secret: sec, system_key: 'knh',
            csrf_token: '<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, "UTF-8"); ?>'
        })
    })
    .then(r => r.json())
    .then(d => {
        Swal.close();
        Swal.fire({ icon: d.success ? 'success' : 'error', title: d.success ? 'ส่งสำเร็จ' : 'ส่งไม่สำเร็จ', text: d.message || d.error || '' });
    })
    .catch(e => { Swal.close(); Swal.fire({ icon: 'error', title: 'ผิดพลาด', text: e.message }); });
}
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
