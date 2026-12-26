<?php
// src/totp.php — RFC 6238 TOTP, implemented from scratch (no Composer/vendor in this project).
// Every function in this file must stay pure — no DB/session/getSetting() access.

if (!function_exists('totpBase32Encode')) {
function totpBase32Encode(string $binary): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($binary) as $char) {
        $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
    }
    $output = '';
    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) < 5) $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        $output .= $alphabet[bindec($chunk)];
    }
    return $output;
}
}

if (!function_exists('totpBase32Decode')) {
function totpBase32Decode(string $base32): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $base32 = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $base32));
    $bits = '';
    foreach (str_split($base32) as $char) {
        $pos = strpos($alphabet, $char);
        if ($pos === false) continue;
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $binary = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) < 8) break;
        $binary .= chr(bindec($byte));
    }
    return $binary;
}
}

if (!function_exists('totpGenerateSecret')) {
function totpGenerateSecret(int $bytes = 20): string {
    return totpBase32Encode(random_bytes($bytes));
}
}

if (!function_exists('totpCode')) {
function totpCode(string $base32Secret, ?int $timestamp = null, int $step = 30, int $digits = 6): string {
    $timestamp = $timestamp ?? time();
    $counter = (int)floor($timestamp / $step);
    $binCounter = pack('N*', 0) . pack('N*', $counter);

    $key = totpBase32Decode($base32Secret);
    $hash = hash_hmac('sha1', $binCounter, $key, true);

    $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
    $truncated = (
        ((ord($hash[$offset])     & 0x7F) << 24) |
        ((ord($hash[$offset + 1]) & 0xFF) << 16) |
        ((ord($hash[$offset + 2]) & 0xFF) << 8)  |
        (ord($hash[$offset + 3])  & 0xFF)
    );

    $code = $truncated % (10 ** $digits);
    return str_pad((string)$code, $digits, '0', STR_PAD_LEFT);
}
}

if (!function_exists('totpVerifyCode')) {
function totpVerifyCode(string $base32Secret, string $code, int $window = 1, int $step = 30): bool {
    $code = trim($code);
    if (!preg_match('/^\d{6}$/', $code)) return false;
    $now = time();
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(totpCode($base32Secret, $now + ($i * $step), $step), $code)) {
            return true;
        }
    }
    return false;
}
}

if (!function_exists('totpProvisioningUri')) {
function totpProvisioningUri(string $base32Secret, string $accountName, string $issuer): string {
    $label = rawurlencode($issuer . ':' . $accountName);
    $params = http_build_query([
        'secret'    => $base32Secret,
        'issuer'    => $issuer,
        'algorithm' => 'SHA1',
        'digits'    => 6,
        'period'    => 30,
    ]);
    return "otpauth://totp/{$label}?{$params}";
}
}
