<?php
// tools/verify_2fa_functions.php — verifies the 2FA functions in src/functions.php
// against the real dev database. Creates and deletes a throwaway test user.
// Run: /c/xampp/php/php.exe tools/verify_2fa_functions.php
session_start();
require_once __DIR__ . '/../src/env.php';
loadEnv(__DIR__ . '/../.env');
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/shared/permission.php'; // userRoleCodes(), assignRoleByCode() — ใช้ทดสอบนโยบาย 2FA ตามบทบาท
require_once __DIR__ . '/../src/totp.php';
require_once __DIR__ . '/../src/functions.php';

// ใช้ throw แทน exit(1) เมื่อเทสต์ล้ม เพราะ exit() ข้าม finally block ของ PHP ไปเลย
// (ยืนยันแล้วด้วยการทดลองจริง) ถ้าเทสต์ด้านล่างที่แก้ค่า twofa_enabled/twofa_required_roles
// ล้มกลางคันแล้วสคริปต์ exit() ตรงจุดนั้น ค่าตั้งค่าจริงของระบบจะค้างอยู่ในสถานะที่เทสต์ตั้งไว้
// ไม่ใช่ค่าเดิม — ธุรกิจอ่านนี้ต้องคืนค่าเสมอ จึงต้องให้ finally ได้ทำงานจริง
class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

$testUsername = 'verify_2fa_test_user_' . bin2hex(random_bytes(4));
$pdo->prepare("INSERT INTO users (username, password, fullname, position, department, status)
    VALUES (?, ?, 'Verify Test', 'Tester', 'IT', 'active')")
    ->execute([$testUsername, password_hash('irrelevant', PASSWORD_DEFAULT)]);
$userId = (int)$pdo->lastInsertId();
assignRoleByCode($pdo, $userId, 'staff'); // บทบาทเริ่มต้น — คงที่ตลอดสคริปต์ ไม่เปลี่ยนซ้ำ (ดูหมายเหตุ userRoleCodes() cache ด้านล่าง)

// ผู้ใช้ทดสอบเพิ่มเติมสำหรับ Step 7 (นโยบาย 2FA ตามบทบาท) — ใช้คนละ id ต่อบทบาทที่ต้องทดสอบ
// เจตนา: userRoleCodes() แคชผลต่อ user_id ไว้ตลอด request (static $cache ในตัวฟังก์ชัน) จึงไม่รู้
// ว่าบทบาทถูกเปลี่ยนกลางคันด้วย assignRoleByCode() บน id เดิม — ถ้าใช้ id เดียวกันแล้วสลับบทบาท
// ไปมาในสคริปต์นี้ ผลจะเพี้ยนเพราะอ่านค่าที่แคชไว้ตั้งแต่ครั้งแรก (พบระหว่างเขียนเทสต์นี้จริง ๆ)
// ในเว็บจริงไม่กระทบ เพราะเปลี่ยนบทบาทกับโหลดหน้าที่เช็ค 2FA เป็นคนละ request กันเสมอ
$extraUserIds = [];
function makeRoleTestUser(PDO $pdo, string $roleCode, array &$extraUserIds): int {
    $username = 'verify_2fa_roletest_' . $roleCode . '_' . bin2hex(random_bytes(4));
    $pdo->prepare("INSERT INTO users (username, password, fullname, position, department, status)
        VALUES (?, ?, 'Verify Role Test', 'Tester', 'IT', 'active')")
        ->execute([$username, password_hash('irrelevant', PASSWORD_DEFAULT)]);
    $id = (int)$pdo->lastInsertId();
    assignRoleByCode($pdo, $id, $roleCode);
    $extraUserIds[] = $id;
    return $id;
}

// Save real settings so this script can be safely re-run later (e.g. as a regression check)
// without clobbering whatever an admin configured via the Task 10 settings UI.
$savedSettings = [];
foreach (['twofa_enabled', 'twofa_required_roles', 'moph_alert_api_url', 'moph_alert_client_key', 'moph_alert_secret_key'] as $k) {
    $savedSettings[$k] = getSetting($k, '');
}

try {
    // twofaRequiredFor: disabled globally -> false regardless of force
    saveSetting('twofa_enabled', '0');
    check('not required when twofa_enabled=0', twofaRequiredFor(['id' => $userId, 'twofa_force' => 'require']) === false);

    saveSetting('twofa_enabled', '1');
    check('exempt overrides required roles', twofaRequiredFor(['id' => $userId, 'twofa_force' => 'exempt']) === false);
    check('require overrides missing role match', twofaRequiredFor(['id' => $userId, 'twofa_force' => 'require']) === true);

    saveSetting('twofa_required_roles', 'admin');
    $adminRoleUserId = makeRoleTestUser($pdo, 'admin', $extraUserIds);
    check('role match with default force', twofaRequiredFor(['id' => $adminRoleUserId, 'twofa_force' => 'default']) === true);

    check('non-matching role with default force', twofaRequiredFor(['id' => $userId, 'twofa_force' => 'default']) === false);

    // ==========================================================================
    // Finding 1 (Task 4): twofaRequiredFor() ต้อง fail-closed เมื่อไม่รู้ user id
    // ที่ใช้งานได้ — ต่างกับ "ผู้ใช้ไม่มีบทบาทตรงเงื่อนไข" ซึ่งคืน false ได้ตามปกติ
    // twofa_required_roles='admin' และ $adminRoleUserId ถือบทบาท admin จากด้านบน
    // ==========================================================================
    check('valid id + matching role ยังคืน true ตามปกติ', twofaRequiredFor(['id' => $adminRoleUserId, 'twofa_force' => 'default']) === true);
    check('valid id + non-matching role ยังคืน false ตามปกติ', twofaRequiredFor(['id' => $userId, 'twofa_force' => 'default']) === false);

    $tmpErrLog = tempnam(sys_get_temp_dir(), 'verify2fa_errlog_');
    $prevErrLog = ini_get('error_log');
    $prevLogErrors = ini_get('log_errors');
    ini_set('error_log', $tmpErrLog);
    ini_set('log_errors', '1');
    try {
        $noIdResult = twofaRequiredFor(['twofa_force' => 'default']); // ไม่มี key 'id' เลย
        $logContents = @file_get_contents($tmpErrLog);
        check('ไม่มี key \'id\' เลย -> คืน true (fail-closed)', $noIdResult === true);
        check('ไม่มี key \'id\' เลย -> มีการ error_log ระบุชื่อฟังก์ชัน', strpos((string)$logContents, 'twofaRequiredFor') !== false);

        file_put_contents($tmpErrLog, ''); // เคลียร์ก่อนเทสต์ถัดไป
        $zeroIdResult = twofaRequiredFor(['id' => 0, 'twofa_force' => 'default']);
        check("id => 0 -> คืน true (fail-closed)", $zeroIdResult === true);
    } finally {
        ini_set('error_log', $prevErrLog);
        ini_set('log_errors', $prevLogErrors);
        @unlink($tmpErrLog);
    }
    check('confirmed method forces requirement even without role match', twofaRequiredFor([
        'id' => $userId, 'twofa_force' => 'default', 'twofa_method' => 'totp', 'twofa_confirmed_at' => date('Y-m-d H:i:s'),
    ]) === true);
    check('confirmed method still exempt when force=exempt', twofaRequiredFor([
        'id' => $userId, 'twofa_force' => 'exempt', 'twofa_method' => 'totp', 'twofa_confirmed_at' => date('Y-m-d H:i:s'),
    ]) === false);
    check('unconfirmed method (no confirmed_at) does not force requirement', twofaRequiredFor([
        'id' => $userId, 'twofa_force' => 'default', 'twofa_method' => 'totp', 'twofa_confirmed_at' => null,
    ]) === false);

    // ==========================================================================
    // Step 7 (Task 4): นโยบายบังคับ 2FA ตามบทบาทหลังเลิกใช้ users.role — อ่านบทบาท
    // จากตาราง user_roles ผ่าน userRoleCodes() เท่านั้น ผู้ใช้หนึ่งคนถือได้หลายบทบาท
    //
    // แต่ละสถานการณ์ด้านล่างใช้ผู้ใช้ทดสอบคนละคน (makeRoleTestUser) แทนการเปลี่ยนบทบาทซ้ำ
    // บน id เดิม — ดูคอมเมนต์เรื่อง userRoleCodes() cache ที่จุดสร้างผู้ใช้ทดสอบด้านบน
    // ==========================================================================
    saveSetting('twofa_enabled', '1');

    // 1) required_roles='admin': ผู้ใช้บทบาท admin -> true, บทบาท staff -> false
    saveSetting('twofa_required_roles', 'admin');
    $staffRoleUserId = makeRoleTestUser($pdo, 'staff', $extraUserIds);
    check('บทบาท admin ตรงกับ required_roles=admin -> ต้องใช้ 2FA', twofaRequiredFor(['id' => $adminRoleUserId, 'twofa_force' => 'default']) === true);
    check('บทบาท staff ไม่ตรงกับ required_roles=admin -> ไม่ต้องใช้ 2FA', twofaRequiredFor(['id' => $staffRoleUserId, 'twofa_force' => 'default']) === false);

    // 2) required_roles='technician,supply_officer': ถือบทบาทใดบทบาทหนึ่งก็พอ
    saveSetting('twofa_required_roles', 'technician,supply_officer');
    $technicianRoleUserId = makeRoleTestUser($pdo, 'technician', $extraUserIds);
    check('ถือ technician อย่างเดียว ตรงกับ required_roles=technician,supply_officer -> ต้องใช้ 2FA', twofaRequiredFor(['id' => $technicianRoleUserId, 'twofa_force' => 'default']) === true);

    // 3) required_roles ว่าง -> false เสมอ ไม่ว่าบทบาทใด
    saveSetting('twofa_required_roles', '');
    check('required_roles ว่าง -> ไม่ต้องใช้ 2FA แม้บทบาทจะเป็น technician', twofaRequiredFor(['id' => $technicianRoleUserId, 'twofa_force' => 'default']) === false);

    // 4) twofa_force='require' -> true แม้บทบาทไม่ตรง (required_roles ยังว่างจากข้อ 3)
    check('twofa_force=require -> ต้องใช้ 2FA แม้บทบาทไม่ตรงเงื่อนไขใดเลย', twofaRequiredFor(['id' => $technicianRoleUserId, 'twofa_force' => 'require']) === true);

    // 5) twofa_force='exempt' -> false แม้บทบาทตรง
    saveSetting('twofa_required_roles', 'technician');
    check('twofa_force=exempt -> ไม่ต้องใช้ 2FA แม้บทบาทตรงเงื่อนไข', twofaRequiredFor(['id' => $technicianRoleUserId, 'twofa_force' => 'exempt']) === false);

    // twofaStatus on fresh user
    $status = twofaStatus($userId);
    check('fresh user has method=none', $status['method'] === 'none');
    check('fresh user not confirmed', $status['confirmed'] === false);

    // TOTP setup + confirm
    $secret = twofaSetupTotp($userId);
    check('setup returns a base32 secret', preg_match('/^[A-Z2-7]+$/', $secret) === 1);
    $badConfirm = twofaConfirmTotp($userId, '000000');
    check('wrong code does not confirm', $badConfirm['ok'] === false);
    $goodCode = totpCode($secret);
    $confirm = twofaConfirmTotp($userId, $goodCode);
    check('correct code confirms', $confirm['ok'] === true);
    check('confirm returns 10 recovery codes', is_array($confirm['recovery_codes']) && count($confirm['recovery_codes']) === 10);

    $status = twofaStatus($userId);
    check('status now method=totp', $status['method'] === 'totp');
    check('status now confirmed', $status['confirmed'] === true);

    // twofaVerifyCode via TOTP
    check('twofaVerifyCode accepts a fresh TOTP code', twofaVerifyCode($userId, totpCode($secret)) === true);
    check('twofaVerifyCode rejects garbage', twofaVerifyCode($userId, '999999') === false);

    // Recovery code consumption
    $recoveryCode = $confirm['recovery_codes'][0];
    check('twofaVerifyCode accepts an unused recovery code', twofaVerifyCode($userId, $recoveryCode) === true);
    check('the same recovery code cannot be reused', twofaVerifyCode($userId, $recoveryCode) === false);

    // Regenerate invalidates old codes
    $newCodes = twofaRegenerateRecoveryCodes($userId);
    check('regenerate returns 10 new codes', count($newCodes) === 10);
    check('old (still-unused) recovery code no longer works after regenerate', twofaVerifyCode($userId, $confirm['recovery_codes'][1]) === false);
    check('a fresh regenerated code works', twofaVerifyCode($userId, $newCodes[0]) === true);

    // twofaSendLineLoginOtp: user is still on TOTP method / has no LINE cid -> fails without any HTTP call
    $lineOtpNoCid = twofaSendLineLoginOtp($userId);
    check('sendLineLoginOtp fails when user has no line cid', $lineOtpNoCid['success'] === false && !empty($lineOtpNoCid['message']));

    // twofaConfirmLine: hand-seed a pending LINE setup (skip twofaSetupLine to avoid a real MOPH Alert HTTP call)
    $_SESSION['twofa_setup'] = ['user_id' => $userId, 'line_cid' => 'test-cid-123', 'line_code' => '654321', 'expires_at' => time() + 300];
    $badLineConfirm = twofaConfirmLine($userId, '000000');
    check('twofaConfirmLine rejects wrong code', $badLineConfirm['ok'] === false);
    $goodLineConfirm = twofaConfirmLine($userId, '654321');
    check('twofaConfirmLine accepts correct code', $goodLineConfirm['ok'] === true);
    check('twofaConfirmLine returns 10 recovery codes', is_array($goodLineConfirm['recovery_codes']) && count($goodLineConfirm['recovery_codes']) === 10);
    $status = twofaStatus($userId);
    check('status now method=line', $status['method'] === 'line');
    check('status now confirmed after line confirm', $status['confirmed'] === true);

    // Fix 3: confirming LINE after a prior TOTP confirmation must clear the stale twofa_secret
    // (user above was confirmed on TOTP earlier in this script, then just switched to LINE)
    $secretColStmt = $pdo->prepare("SELECT twofa_secret FROM users WHERE id = ?");
    $secretColStmt->execute([$userId]);
    check('confirming LINE clears previous twofa_secret', $secretColStmt->fetchColumn() === null);

    // Fix 3: now switch back to TOTP and confirm the twofa_line_cid set just above gets cleared
    $secret2 = twofaSetupTotp($userId);
    $confirmSwitchBack = twofaConfirmTotp($userId, totpCode($secret2));
    check('switching back to TOTP confirms ok', $confirmSwitchBack['ok'] === true);
    $lineCidColStmt = $pdo->prepare("SELECT twofa_line_cid FROM users WHERE id = ?");
    $lineCidColStmt->execute([$userId]);
    check('confirming TOTP clears previous twofa_line_cid', $lineCidColStmt->fetchColumn() === null);

    // twofaConfirmLine: expired pending setup rejects even with the correct code
    $_SESSION['twofa_setup'] = ['user_id' => $userId, 'line_cid' => 'test-cid-expired', 'line_code' => '654321', 'expires_at' => time() - 10];
    $expiredLineConfirm = twofaConfirmLine($userId, '654321');
    check('twofaConfirmLine rejects expired pending setup', $expiredLineConfirm['ok'] === false);

    // twofaVerifyCode: line_otp branch in pending_2fa
    $_SESSION['pending_2fa']['line_otp'] = ['code' => '111222', 'expires_at' => time() + 300];
    check('twofaVerifyCode accepts pending line_otp code', twofaVerifyCode($userId, '111222') === true);
    check('line_otp is unset after a successful match', !isset($_SESSION['pending_2fa']['line_otp']));
    check('twofaVerifyCode rejects the same line_otp code on replay', twofaVerifyCode($userId, '111222') === false);

    // Disable clears everything
    twofaDisable($userId);
    $status = twofaStatus($userId);
    check('disable resets method to none', $status['method'] === 'none');
    check('disable clears confirmed_at', $status['confirmed'] === false);
    $count = (int)$pdo->query("SELECT COUNT(*) FROM user_2fa_recovery_codes WHERE user_id = {$userId}")->fetchColumn();
    check('disable deletes recovery codes', $count === 0);

    // twofaLineAvailable / sendMophOtp without config
    saveSetting('moph_alert_api_url', '');
    saveSetting('moph_alert_client_key', '');
    saveSetting('moph_alert_secret_key', '');
    check('twofaLineAvailable false when unconfigured', twofaLineAvailable() === false);
    $otpResult = sendMophOtp('some-cid', '123456');
    check('sendMophOtp fails gracefully when unconfigured', $otpResult['success'] === false);

    // checkIpLockout on an IP with no attempts
    $lockout = checkIpLockout('203.0.113.99');
    check('checkIpLockout not locked with no attempts', $lockout['locked'] === false);

    // ==========================================================================
    // checkUsernameLockout: now scoped by `stage` (password vs twofa) instead of
    // a ceremony timestamp — fix for the username-lockout DoS. A time-bound
    // approach still let an attacker flood password guesses against a known
    // username (spoofed IPs, ~1 req/4s) and lock that username out of the 2FA
    // step indefinitely, because both steps wrote identical-shaped success=0
    // rows with no way to tell which step produced them. Distinguishing by
    // `stage` closes this: only stage='twofa' rows count toward the lockout.
    // ==========================================================================
    $lockoutUsername = 'verify_lockout_test_user_' . bin2hex(random_bytes(4));
    $spamIp = '198.51.100.50'; // an IP distinct from this script's own connection

    try {
        // Assertion 1: password-stage failures never count, no matter how many.
        // Omit `stage` on 2 of the 5 rows to also prove the column DEFAULT 'password' works.
        $pwdStmtDefault = $pdo->prepare("INSERT INTO login_attempts (ip, username, success, attempted_at) VALUES (?, ?, 0, NOW())");
        $pwdStmtExplicit = $pdo->prepare("INSERT INTO login_attempts (ip, username, success, stage, attempted_at) VALUES (?, ?, 0, 'password', NOW())");
        $pwdStmtDefault->execute([$spamIp, $lockoutUsername]);
        $pwdStmtDefault->execute([$spamIp, $lockoutUsername]);
        $pwdStmtExplicit->execute([$spamIp, $lockoutUsername]);
        $pwdStmtExplicit->execute([$spamIp, $lockoutUsername]);
        $pwdStmtExplicit->execute([$spamIp, $lockoutUsername]);
        $check1 = checkUsernameLockout($lockoutUsername);
        check('5 password-stage failures (incl. default-backfilled) never lock out 2FA', $check1['locked'] === false);

        // Assertion 2: 2FA-stage failures DO count and accumulate to the threshold.
        $twofaStmt = $pdo->prepare("INSERT INTO login_attempts (ip, username, success, stage, attempted_at) VALUES (?, ?, 0, 'twofa', NOW())");
        for ($i = 0; $i < 5; $i++) {
            $twofaStmt->execute([$spamIp, $lockoutUsername]);
        }
        $check2 = checkUsernameLockout($lockoutUsername);
        check('5 twofa-stage failures trigger lockout', $check2['locked'] === true);

        // Assertion 3 (closes the re-reviewed gap): with the 5 password-stage rows from
        // #1 still present, only 1 additional twofa-stage row (not enough on its own to
        // reach the threshold) must NOT be locked — proving password-stage rows never
        // contribute to the 2FA threshold count, no matter how many sit alongside real
        // 2FA attempts. Start from a clean slate so the 5 twofa rows from #2 don't interfere.
        $pdo->prepare("DELETE FROM login_attempts WHERE username = ?")->execute([$lockoutUsername]);
        $pwdStmtExplicit->execute([$spamIp, $lockoutUsername]);
        $pwdStmtExplicit->execute([$spamIp, $lockoutUsername]);
        $pwdStmtExplicit->execute([$spamIp, $lockoutUsername]);
        $pwdStmtExplicit->execute([$spamIp, $lockoutUsername]);
        $pwdStmtExplicit->execute([$spamIp, $lockoutUsername]);
        $twofaStmt->execute([$spamIp, $lockoutUsername]); // only 1 — below threshold on its own
        $check3 = checkUsernameLockout($lockoutUsername);
        check('mixed: 5 password-stage + 1 twofa-stage row still NOT locked (password rows never contribute)', $check3['locked'] === false);
    } finally {
        $pdo->prepare("DELETE FROM login_attempts WHERE username = ?")->execute([$lockoutUsername]);
    }

    echo "ALL PASS\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // ทำงานเสมอไม่ว่าเทสต์ด้านบนจะผ่านหรือโยน exception กลางคัน (user_roles ของผู้ใช้ทดสอบ
    // ถูกลบตาม ON DELETE CASCADE จาก fk_ur_user โดยอัตโนมัติเมื่อลบแถวใน users)
    $pdo->prepare("DELETE FROM user_2fa_recovery_codes WHERE user_id = ?")->execute([$userId]);
    $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
    foreach ($extraUserIds as $eid) {
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$eid]);
    }
    foreach ($savedSettings as $k => $v) {
        saveSetting($k, $v);
    }
}

exit(!empty($anyFail) ? 1 : 0);
