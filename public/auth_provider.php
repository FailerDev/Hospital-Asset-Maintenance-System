<?php
// public/auth_provider.php — เริ่มต้นการเข้าสู่ระบบด้วย Provider ID (MOPH Health ID)
require_once __DIR__ . '/../src/init.php';
require_once __DIR__ . '/../src/modules/shared/oauth.php';

if (isLoggedIn()) {
    header('Location: index');
    exit;
}

$cfg = oauthGetConfig();
$p   = $cfg['provider_id'];

if (empty($p['enabled'])) {
    $_SESSION['oauth_error'] = 'ระบบยังไม่ได้เปิดใช้งานการเข้าสู่ระบบด้วย Provider ID';
    header('Location: login');
    exit;
}

if (
    $p['health_id_client_id'] === '' ||
    $p['health_id_client_secret'] === '' ||
    $p['provider_id_client_id'] === '' ||
    $p['provider_id_secret_key'] === ''
) {
    $_SESSION['oauth_error'] = 'ยังตั้งค่า Provider ID ไม่ครบถ้วน กรุณาติดต่อผู้ดูแลระบบ';
    header('Location: login');
    exit;
}

$state   = oauthGenerateState('provider_id');
$authUrl = oauthProviderBuildAuthUrl($state, $cfg);

header('Location: ' . $authUrl);
exit;
