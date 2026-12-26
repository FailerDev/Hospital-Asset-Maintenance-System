<?php
// tools/verify_schema_2fa.php — verifies the 2FA schema upgrade against the real dev DB.
// Run: /c/xampp/php/php.exe tools/verify_schema_2fa.php
require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/upgrade_runner.php';

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) exit(1);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

$before = dbUpgradeCheck($pdo);
$result = dbUpgradeApply($pdo);
check('apply produced no errors', empty($result['errors']));

$after = dbUpgradeCheck($pdo);
$remainingTwofaIssues = array_filter($after, fn($i) => str_contains($i['label'] ?? '', 'twofa') || str_contains($i['label'] ?? '', 'user_2fa_recovery_codes'));
check('no remaining 2FA schema issues after apply', count($remainingTwofaIssues) === 0);

// idempotency: running apply again must not error and must not re-apply anything
$result2 = dbUpgradeApply($pdo);
check('second apply produced no errors', empty($result2['errors']));

foreach (['twofa_method','twofa_secret','twofa_line_cid','twofa_confirmed_at','twofa_force'] as $col) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = ?");
    $stmt->execute([$col]);
    check("users.{$col} exists", (int)$stmt->fetchColumn() === 1);
}

check('user_2fa_recovery_codes table exists', (bool)$pdo->query("SHOW TABLES LIKE 'user_2fa_recovery_codes'")->fetchColumn());

foreach (['twofa_enabled','twofa_required_roles','twofa_totp_issuer','twofa_line_setup_message','moph_alert_api_url','moph_alert_client_key','moph_alert_secret_key'] as $key) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    check("settings key {$key} exists", (int)$stmt->fetchColumn() === 1);
}

echo "ALL PASS\n";
