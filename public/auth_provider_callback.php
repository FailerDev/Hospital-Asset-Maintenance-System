<?php
// public/auth_provider_callback.php — รับ Callback จาก Health ID / Provider ID
require_once __DIR__ . '/../src/init.php';
require_once __DIR__ . '/../src/modules/shared/oauth.php';

$cfg = oauthGetConfig();
if (empty($cfg['provider_id']['enabled'])) {
    $_SESSION['oauth_error'] = 'ระบบยังไม่ได้เปิดใช้งานการเข้าสู่ระบบด้วย Provider ID';
    header('Location: login');
    exit;
}

$oauthError = trim((string) ($_GET['error'] ?? ''));
if ($oauthError !== '') {
    $errDesc = trim((string) ($_GET['error_description'] ?? ''));
    logAudit('oauth_login_failed', 'session', null, 'Provider ID error=' . $oauthError . ($errDesc !== '' ? ' (' . $errDesc . ')' : ''));
    $_SESSION['oauth_error'] = ($oauthError === 'access_denied')
        ? 'ท่านได้ยกเลิกการเข้าสู่ระบบด้วย Provider ID'
        : 'การยืนยันตัวตนผ่าน Provider ID ไม่สำเร็จ กรุณาลองใหม่อีกครั้ง';
    header('Location: login');
    exit;
}

$code  = trim((string) ($_GET['code'] ?? ''));
$state = trim((string) ($_GET['state'] ?? ''));

if (!oauthConsumeState('provider_id', $state)) {
    logAudit('oauth_login_failed', 'session', null, 'Provider ID state ไม่ถูกต้องหรือหมดอายุ');
    $_SESSION['oauth_error'] = 'เซสชันการเข้าสู่ระบบไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    header('Location: login');
    exit;
}

if ($code === '') {
    logAudit('oauth_login_failed', 'session', null, 'Provider ID ไม่พบ authorization code');
    $_SESSION['oauth_error'] = 'ไม่ได้รับรหัสยืนยันตัวตนจาก Provider ID กรุณาลองใหม่อีกครั้ง';
    header('Location: login');
    exit;
}

try {
    $profile = oauthProviderExchangeCode($code, $cfg);
    $result  = oauthCompleteLogin($pdo, $profile, $cfg);

    if ($result['status'] === 'ok') {
        $user = $result['user'];
        logAudit('oauth_login', 'session', (int) $user['id'], 'เข้าสู่ระบบด้วย Provider ID (match=' . ($result['match_mode'] ?? '') . ')');
        finishLogin($user);
    }

    if ($result['status'] === 'pending') {
        $user = $result['user'];
        logAudit('oauth_pending', 'user', (int) $user['id'], 'บัญชี Provider ID รอการอนุมัติ');
        $_SESSION['oauth_info'] = $result['message'];
        header('Location: login');
        exit;
    }

    $user = $result['user'];
    logAudit('oauth_blocked', 'user', (int) $user['id'], 'บัญชีถูกระงับ (Provider ID)');
    $_SESSION['oauth_error'] = $result['message'];
    header('Location: login');
    exit;
} catch (Throwable $e) {
    error_log('auth_provider_callback error: ' . $e->getMessage());
    logAudit('oauth_login_failed', 'session', null, 'Provider ID ล้มเหลว: ' . $e->getMessage());
    $_SESSION['oauth_error'] = ($e instanceof RuntimeException)
        ? $e->getMessage()
        : 'เกิดข้อผิดพลาดในการเข้าสู่ระบบด้วย Provider ID กรุณาลองใหม่อีกครั้ง';
    header('Location: login');
    exit;
}
