<?php
// tools/verify_totp.php — verifies src/totp.php in isolation (no DB).
// Run: /c/xampp/php/php.exe tools/verify_totp.php
require_once __DIR__ . '/../src/totp.php';

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) exit(1);
}

// Known RFC 4226/6238 base32 test secret ("12345678901234567890" in ASCII, base32-encoded)
$secret = totpBase32Encode('12345678901234567890');
check('base32 encode/decode round-trips', totpBase32Decode($secret) === '12345678901234567890');

// Fixed Unix timestamps from RFC 6238 Appendix B (these produce known SHA1/8-digit codes in
// the RFC; this implementation truncates to 6 digits, so we assert against the low-order 6
// digits of the RFC's published 8-digit values instead of re-deriving them independently).
$rfcVectors = [
    59          => '94287082',
    1111111109  => '07081804',
    1111111111  => '14050471',
];
foreach ($rfcVectors as $ts => $expected8Digit) {
    $expected6Digit = substr($expected8Digit, -6);
    $actual = totpCode($secret, $ts, 30, 6);
    check("totpCode at ts={$ts} matches RFC vector (last 6 digits of {$expected8Digit})", $actual === $expected6Digit);
}

// Window tolerance behavior — totpVerifyCode() calls the real time() internally, so these
// checks generate codes relative to the actual current time, not a fixed fake timestamp.
$now = time();
$codeAtNow = totpCode($secret, $now);
check('code at current time verifies', totpVerifyCode($secret, $codeAtNow, 1, 30));

$codeOneStepBack = totpCode($secret, $now - 30);
check('code from 1 step back verifies within window=1', totpVerifyCode($secret, $codeOneStepBack, 1, 30));

$codeThreeStepsBack = totpCode($secret, $now - 90);
check('code from 3 steps back does NOT verify within window=1', totpVerifyCode($secret, $codeThreeStepsBack, 1, 30) === false);

check('non-numeric code rejected', totpVerifyCode($secret, 'abcdef', 1, 30) === false);
check('wrong-length code rejected', totpVerifyCode($secret, '123', 1, 30) === false);

$uri = totpProvisioningUri($secret, 'testuser', 'KNHRE');
check('provisioning URI has otpauth scheme', str_starts_with($uri, 'otpauth://totp/'));
check('provisioning URI contains secret', str_contains($uri, $secret));

echo "ALL PASS\n";
