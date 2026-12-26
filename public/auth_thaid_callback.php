<?php
// public/auth_thaid_callback.php — รับ Callback จาก ThaiD (กรมการปกครอง — DOPA)
require_once __DIR__ . '/../src/init.php';
require_once __DIR__ . '/../src/modules/shared/oauth.php';

$cfg = oauthGetConfig();
if (empty($cfg['thaid']['enabled'])) {
    $_SESSION['oauth_error'] = 'ระบบยังไม่ได้เปิดใช้งานการเข้าสู่ระบบด้วย ThaiD';
    header('Location: login');
    exit;
}

$oauthError = trim((string) ($_GET['error'] ?? ''));
if ($oauthError !== '') {
    $errDesc = trim((string) ($_GET['error_description'] ?? ''));
    logAudit('oauth_login_failed', 'session', null, 'ThaiD error=' . $oauthError . ($errDesc !== '' ? ' (' . $errDesc . ')' : ''));
    $_SESSION['oauth_error'] = ($oauthError === 'access_denied')
        ? 'ท่านได้ยกเลิกการเข้าสู่ระบบด้วย ThaiD'
        : 'การยืนยันตัวตนผ่าน ThaiD ไม่สำเร็จ กรุณาลองใหม่อีกครั้ง';
    header('Location: login');
    exit;
}

$code  = trim((string) ($_GET['code'] ?? ''));
$state = trim((string) ($_GET['state'] ?? ''));

if (!oauthConsumeState('thaid', $state)) {
    logAudit('oauth_login_failed', 'session', null, 'ThaiD state ไม่ถูกต้องหรือหมดอายุ');
    $_SESSION['oauth_error'] = 'เซสชันการเข้าสู่ระบบไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
    header('Location: login');
    exit;
}

if ($code === '') {
    logAudit('oauth_login_failed', 'session', null, 'ThaiD ไม่พบ authorization code');
    $_SESSION['oauth_error'] = 'ไม่ได้รับรหัสยืนยันตัวตนจาก ThaiD กรุณาลองใหม่อีกครั้ง';
    header('Location: login');
    exit;
}

try {
    $profile = oauthThaidExchangeCode($code, $cfg);
    $result  = oauthCompleteLogin($pdo, $profile, $cfg);

    if ($result['status'] === 'ok') {
        $user = $result['user'];
        logAudit('oauth_login', 'session', (int) $user['id'], 'เข้าสู่ระบบด้วย ThaiD (match=' . ($result['match_mode'] ?? '') . ')');
        finishLogin($user);
    }

    if ($result['status'] === 'pending') {
        $user = $result['user'];
        logAudit('oauth_pending', 'user', (int) $user['id'], 'บัญชี ThaiD รอการอนุมัติ');
        $_SESSION['oauth_info'] = $result['message'];
        header('Location: login');
        exit;
    }

    $user = $result['user'];
    logAudit('oauth_blocked', 'user', (int) $user['id'], 'บัญชีถูกระงับ (ThaiD)');
    $_SESSION['oauth_error'] = $result['message'];
    header('Location: login');
    exit;
} catch (Throwable $e) {
    error_log('auth_thaid_callback error: ' . $e->getMessage());
    logAudit('oauth_login_failed', 'session', null, 'ThaiD ล้มเหลว: ' . $e->getMessage());
    $_SESSION['oauth_error'] = ($e instanceof RuntimeException)
        ? $e->getMessage()
        : 'เกิดข้อผิดพลาดในการเข้าสู่ระบบด้วย ThaiD กรุณาลองใหม่อีกครั้ง';
    header('Location: login');
    exit;
}
