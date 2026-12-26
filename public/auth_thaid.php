<?php
// public/auth_thaid.php — เริ่มต้นการเข้าสู่ระบบด้วย ThaiD (กรมการปกครอง — DOPA)
require_once __DIR__ . '/../src/init.php';
require_once __DIR__ . '/../src/modules/shared/oauth.php';

if (isLoggedIn()) {
    header('Location: index');
    exit;
}

$cfg = oauthGetConfig();
$t   = $cfg['thaid'];

if (empty($t['enabled'])) {
    $_SESSION['oauth_error'] = 'ระบบยังไม่ได้เปิดใช้งานการเข้าสู่ระบบด้วย ThaiD';
    header('Location: login');
    exit;
}

if ($t['client_id'] === '' || $t['client_secret'] === '') {
    $_SESSION['oauth_error'] = 'ยังตั้งค่า ThaiD ไม่ครบถ้วน กรุณาติดต่อผู้ดูแลระบบ';
    header('Location: login');
    exit;
}

$state   = oauthGenerateState('thaid');
$authUrl = oauthThaidBuildAuthUrl($state, $cfg);

header('Location: ' . $authUrl);
exit;
