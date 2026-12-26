<?php
require_once __DIR__ . '/../src/init.php';
if (isset($_SESSION['user_id'])) {
    logAudit('logout', 'session', (int)$_SESSION['user_id'], 'ออกจากระบบ');
}
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params['path'], $params['domain'],
        $params['secure'], $params['httponly']
    );
}
session_destroy();
header('Location: ' . publicUrl('login'));
exit;
