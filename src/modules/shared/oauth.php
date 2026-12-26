<?php
/**
 * src/modules/shared/oauth.php — Provider ID (MOPH) & ThaiD (DOPA) OAuth2 / OIDC
 *
 * PHP 7.4+ procedural implementation (zero Composer dependencies, pure-PHP OpenSSL JWKS verifier).
 * Depends on: getSetting(), detectBaseUrl(), assignRoleByCode() (loaded via src/init.php).
 */

if (!function_exists('oauthDefaultRedirectUri')) {

/**
 * สร้าง Default Callback URL จาก host/scheme/base ปัจจุบัน
 */
function oauthDefaultRedirectUri(string $callbackSlug): string
{
    $slug = ltrim($callbackSlug, '/');
    $base = function_exists('detectBaseUrl') ? trim((string) detectBaseUrl()) : '';

    if ($base !== '') {
        return rtrim($base, '/') . '/' . $slug;
    }

    // Fallback สำหรับกรณีรันจาก CLI หรือไม่มี Host header
    return 'http://localhost/' . $slug;
}

/**
 * อ่านค่าตั้งค่า OAuth (Provider ID & ThaiD) จากตาราง settings
 *
 * @return array
 */
function oauthGetConfig(): array
{
    $providerEnv = strtolower(trim((string) getSetting('oauth_provider_env', 'uat')));
    if ($providerEnv !== 'prd') {
        $providerEnv = 'uat';
    }

    $healthIdUrl   = $providerEnv === 'prd' ? 'https://moph.id.th' : 'https://uat-moph.id.th';
    $providerIdUrl = $providerEnv === 'prd' ? 'https://provider.id.th' : 'https://uat-provider.id.th';

    $providerRedirect = trim((string) getSetting('oauth_provider_redirect_uri', ''));
    if ($providerRedirect === '') {
        $providerRedirect = oauthDefaultRedirectUri('auth_provider_callback');
    }

    $allowedRaw = trim((string) getSetting('oauth_allowed_hcodes', ''));
    $allowedHcodes = [];
    if ($allowedRaw !== '') {
        foreach (preg_split('/[\s,;]+/', $allowedRaw) as $code) {
            $code = trim((string) $code);
            if ($code !== '') {
                $allowedHcodes[] = $code;
            }
        }
        $allowedHcodes = array_values(array_unique($allowedHcodes));
    }

    $thaidEnv = strtolower(trim((string) getSetting('oauth_thaid_env', 'sandbox')));
    if ($thaidEnv !== 'prd') {
        $thaidEnv = 'sandbox';
    }

    $thaidIssuer = $thaidEnv === 'prd'
        ? 'https://imauth.bora.dopa.go.th'
        : 'https://imauthsbx.bora.dopa.go.th';

    $thaidRedirect = trim((string) getSetting('oauth_thaid_redirect_uri', ''));
    if ($thaidRedirect === '') {
        $thaidRedirect = oauthDefaultRedirectUri('auth_thaid_callback');
    }

    $thaidScope = trim((string) getSetting('oauth_thaid_scope', 'pid name name_en title given_name family_name openid'));
    if ($thaidScope === '') {
        $thaidScope = 'pid name name_en title given_name family_name openid';
    }

    $newUserStatus = strtolower(trim((string) getSetting('oauth_new_user_status', 'pending')));
    if (!in_array($newUserStatus, ['pending', 'active'], true)) {
        $newUserStatus = 'pending';
    }

    return [
        'provider_id' => [
            'enabled'                 => getSetting('oauth_provider_enabled', '0') === '1',
            'env'                     => $providerEnv,
            'health_id_url'           => $healthIdUrl,
            'provider_id_url'         => $providerIdUrl,
            'health_id_client_id'     => trim((string) getSetting('oauth_health_id_client_id', '')),
            'health_id_client_secret' => trim((string) getSetting('oauth_health_id_client_secret', '')),
            'provider_id_client_id'   => trim((string) getSetting('oauth_provider_client_id', '')),
            'provider_id_secret_key'  => trim((string) getSetting('oauth_provider_secret_key', '')),
            'redirect_uri'            => $providerRedirect,
            'allowed_hcodes'          => $allowedHcodes,
        ],
        'thaid' => [
            'enabled'         => getSetting('oauth_thaid_enabled', '0') === '1',
            'env'             => $thaidEnv,
            'issuer'          => $thaidIssuer,
            'jwks_uri'        => $thaidIssuer . '/jwks/',
            'auth_url'        => $thaidIssuer . '/api/v2/oauth2/auth/',
            'token_url'       => $thaidIssuer . '/api/v2/oauth2/token/',
            'client_id'       => trim((string) getSetting('oauth_thaid_client_id', '')),
            'client_secret'   => trim((string) getSetting('oauth_thaid_client_secret', '')),
            'api_key'         => trim((string) getSetting('oauth_thaid_api_key', '')),
            'redirect_uri'    => $thaidRedirect,
            'scope'           => $thaidScope,
            'verify_id_token' => getSetting('oauth_thaid_verify_id_token', '1') !== '0',
        ],
        'policy' => [
            'new_user_status' => $newUserStatus,
            'allowed_hcodes'  => $allowedHcodes,
        ],
    ];
}

/**
 * ส่งคำขอ HTTP ผ่าน cURL (ตรวจสอบ SSL เสมอ, connect timeout 5s, timeout 15s)
 *
 * @param string $method  GET|POST|...
 * @param string $url
 * @param array  $options headers, json, form, body, connect_timeout, timeout
 * @return array{status:int,headers:array,body:string}
 */
function oauthHttpRequest(string $method, string $url, array $options = []): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('เซิร์ฟเวอร์ยังไม่เปิดใช้งานส่วนขยาย PHP cURL');
    }

    $ch = curl_init();
    if ($ch === false) {
        throw new RuntimeException('ไม่สามารถเริ่มต้นการเชื่อมต่อ cURL ได้');
    }

    $headers = isset($options['headers']) && is_array($options['headers']) ? $options['headers'] : [];
    $body    = isset($options['body']) ? (string) $options['body'] : null;

    if (array_key_exists('json', $options)) {
        $encoded = json_encode($options['json'], JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            curl_close($ch);
            throw new RuntimeException('ไม่สามารถแปลงข้อมูล JSON สำหรับส่งคำขอได้');
        }
        $body = $encoded;
        if (!isset($headers['Content-Type']) && !isset($headers['Content-type'])) {
            $headers['Content-Type'] = 'application/json';
        }
    } elseif (array_key_exists('form', $options) && is_array($options['form'])) {
        $body = http_build_query($options['form']);
        if (!isset($headers['Content-Type']) && !isset($headers['Content-type'])) {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
        }
    }

    $headerLines = [];
    foreach ($headers as $k => $v) {
        $headerLines[] = $k . ': ' . $v;
    }

    $connectTimeout = isset($options['connect_timeout']) ? max(1, (int) $options['connect_timeout']) : 5;
    $timeout        = isset($options['timeout']) ? max(1, (int) $options['timeout']) : 15;
    $verifySsl      = array_key_exists('verify_ssl', $options) ? (bool) $options['verify_ssl'] : true;

    $responseHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => $verifySsl,
        CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        CURLOPT_HTTPHEADER     => $headerLines,
        CURLOPT_HEADERFUNCTION => function ($curl, $headerLine) use (&$responseHeaders) {
            $len = strlen($headerLine);
            $parts = explode(':', $headerLine, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return $len;
        },
    ]);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    $rawBody = curl_exec($ch);
    if ($rawBody === false) {
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        error_log("oauthHttpRequest failed ({$errno}) {$method} {$url}: {$error}");
        throw new RuntimeException("HTTP request failed ({$errno}): {$error}");
    }

    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'status'  => $status,
        'headers' => $responseHeaders,
        'body'    => (string) $rawBody,
    ];
}

/**
 * สร้าง OAuth state แบบสุ่ม (10 นาที, เก็บใน session)
 */
function oauthGenerateState(string $provider): string
{
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        $_SESSION = [];
    }
    if (!isset($_SESSION['oauth_states']) || !is_array($_SESSION['oauth_states'])) {
        $_SESSION['oauth_states'] = [];
    }

    $state = bin2hex(random_bytes(24));
    $_SESSION['oauth_states'][$provider] = [
        'value'      => $state,
        'expires_at' => time() + 600,
    ];

    return $state;
}

/**
 * ตรวจสอบและใช้ OAuth state แบบครั้งเดียว (timing-safe, TTL 10 นาที)
 */
function oauthConsumeState(string $provider, string $state): bool
{
    if (!isset($_SESSION['oauth_states'][$provider]) || !is_array($_SESSION['oauth_states'][$provider])) {
        return false;
    }

    $record = $_SESSION['oauth_states'][$provider];
    unset($_SESSION['oauth_states'][$provider]); // one-time use เสมอ

    $expected  = (string) ($record['value'] ?? '');
    $expiresAt = (int) ($record['expires_at'] ?? 0);

    if ($state === '' || $expected === '' || time() > $expiresAt) {
        return false;
    }

    return hash_equals($expected, $state);
}

// =============================================================================
// Pure-PHP OIDC ID Token Verifier (JWKS RSA/EC + iss/aud/exp/iat/at_hash)
// =============================================================================

function _oauthB64UrlDecode(string $input): ?string
{
    $replaced = strtr($input, '-_', '+/');
    $pad = strlen($replaced) % 4;
    if ($pad > 0) {
        $replaced .= str_repeat('=', 4 - $pad);
    }
    $decoded = base64_decode($replaced, true);
    return $decoded === false ? null : $decoded;
}

function _oauthDecodeJsonB64Url(string $input): ?array
{
    $raw = _oauthB64UrlDecode($input);
    if ($raw === null) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function _oauthAsn1Length(int $length): string
{
    if ($length < 0x80) {
        return chr($length);
    }
    $encoded = '';
    while ($length > 0) {
        $encoded = chr($length & 0xff) . $encoded;
        $length >>= 8;
    }
    return chr(0x80 | strlen($encoded)) . $encoded;
}

function _oauthAsn1Sequence(string $content): string
{
    return "\x30" . _oauthAsn1Length(strlen($content)) . $content;
}

function _oauthAsn1Integer(string $bytes): string
{
    $bytes = ltrim($bytes, "\x00");
    if ($bytes === '') {
        $bytes = "\x00";
    }
    if ((ord($bytes[0]) & 0x80) !== 0) {
        $bytes = "\x00" . $bytes;
    }
    return "\x02" . _oauthAsn1Length(strlen($bytes)) . $bytes;
}

function _oauthJoseToDer(string $signature, string $alg): string
{
    switch ($alg) {
        case 'ES256':
            $partLen = 32;
            break;
        case 'ES384':
            $partLen = 48;
            break;
        case 'ES512':
            $partLen = 66;
            break;
        default:
            $partLen = 32;
            break;
    }

    if (strlen($signature) !== $partLen * 2) {
        throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
    }

    $r = substr($signature, 0, $partLen);
    $s = substr($signature, $partLen, $partLen);
    return _oauthAsn1Sequence(_oauthAsn1Integer($r) . _oauthAsn1Integer($s));
}

function _oauthJwkToPem(array $jwk): string
{
    $kty = (string) ($jwk['kty'] ?? '');

    if ($kty === 'RSA') {
        $n = _oauthB64UrlDecode((string) ($jwk['n'] ?? ''));
        $e = _oauthB64UrlDecode((string) ($jwk['e'] ?? ''));
        if ($n === null || $e === null) {
            error_log('oauthVerifyIdToken: invalid RSA JWK');
            throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
        }

        $modulus      = _oauthAsn1Integer($n);
        $exponent     = _oauthAsn1Integer($e);
        $rsaPublicKey = _oauthAsn1Sequence($modulus . $exponent);

        // rsaEncryption OID 1.2.840.113549.1.1.1 + NULL
        $algId     = _oauthAsn1Sequence("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
        $bitString = "\x03" . _oauthAsn1Length(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;
        $spki      = _oauthAsn1Sequence($algId . $bitString);

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    if ($kty === 'EC') {
        $crv = (string) ($jwk['crv'] ?? '');
        $x   = _oauthB64UrlDecode((string) ($jwk['x'] ?? ''));
        $y   = _oauthB64UrlDecode((string) ($jwk['y'] ?? ''));

        $curveOid = null;
        switch ($crv) {
            case 'P-256':
                $curveOid = "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07"; // prime256v1
                break;
            case 'P-384':
                $curveOid = "\x06\x05\x2b\x81\x04\x00\x22"; // secp384r1
                break;
            case 'P-521':
                $curveOid = "\x06\x05\x2b\x81\x04\x00\x23"; // secp521r1
                break;
        }

        if ($curveOid === null || $x === null || $y === null) {
            error_log("oauthVerifyIdToken: unsupported EC JWK curve={$crv}");
            throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
        }

        // id-ecPublicKey OID 1.2.840.10045.2.1
        $algId     = _oauthAsn1Sequence("\x06\x07\x2a\x86\x48\xce\x3d\x02\x01" . $curveOid);
        $ecPoint   = "\x04" . $x . $y;
        $bitString = "\x03" . _oauthAsn1Length(strlen($ecPoint) + 1) . "\x00" . $ecPoint;
        $spki      = _oauthAsn1Sequence($algId . $bitString);

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    error_log("oauthVerifyIdToken: unsupported JWK kty={$kty}");
    throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
}

function _oauthSelectJwk(array $keys, ?string $kid, string $alg): array
{
    $expectedKty = strpos($alg, 'RS') === 0 ? 'RSA' : 'EC';

    if ($kid !== null && $kid !== '') {
        foreach ($keys as $key) {
            if (is_array($key) && (string) ($key['kid'] ?? '') === $kid) {
                return $key;
            }
        }
    }

    foreach ($keys as $key) {
        if (is_array($key) && (string) ($key['kty'] ?? '') === $expectedKty) {
            return $key;
        }
    }

    error_log("oauthVerifyIdToken: no matching JWK for kid={$kid}, alg={$alg}");
    throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
}

/**
 * คำนวณค่า OIDC at_hash (base64url ของครึ่งแรกของ digest)
 */
function oauthComputeAtHash(string $accessToken, string $alg): string
{
    switch ($alg) {
        case 'RS256':
        case 'ES256':
            $hashAlg = 'sha256';
            break;
        case 'RS384':
        case 'ES384':
            $hashAlg = 'sha384';
            break;
        case 'RS512':
        case 'ES512':
            $hashAlg = 'sha512';
            break;
        default:
            error_log("oauthComputeAtHash: unsupported alg={$alg}");
            throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
    }

    $digest = hash($hashAlg, $accessToken, true);
    $half   = substr($digest, 0, (int) (strlen($digest) / 2));
    return rtrim(strtr(base64_encode($half), '+/', '-_'), '=');
}

/**
 * ตรวจสอบ OIDC ID Token ด้วย JWKS (ลายเซ็น RSA/EC + iss + aud + exp + iat + at_hash)
 *
 * @return array Verified claims
 */
function oauthVerifyIdToken(
    string $idToken,
    string $accessToken,
    string $jwksUri,
    string $expectedIssuer,
    string $expectedAudience,
    int $leewaySeconds = 60
): array {
    $parts = explode('.', $idToken);
    if (count($parts) !== 3) {
        error_log('oauthVerifyIdToken: malformed JWT segments');
        throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
    }

    $headerB64  = $parts[0];
    $payloadB64 = $parts[1];
    $sigB64     = $parts[2];

    $header    = _oauthDecodeJsonB64Url($headerB64);
    $claims    = _oauthDecodeJsonB64Url($payloadB64);
    $signature = _oauthB64UrlDecode($sigB64);

    if ($header === null || $claims === null || $signature === null) {
        error_log('oauthVerifyIdToken: invalid JWT base64url/json');
        throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
    }

    $alg = (string) ($header['alg'] ?? '');
    $kid = isset($header['kid']) ? (string) $header['kid'] : null;

    switch ($alg) {
        case 'RS256':
        case 'ES256':
            $opensslAlg = OPENSSL_ALGO_SHA256;
            break;
        case 'RS384':
        case 'ES384':
            $opensslAlg = OPENSSL_ALGO_SHA384;
            break;
        case 'RS512':
        case 'ES512':
            $opensslAlg = OPENSSL_ALGO_SHA512;
            break;
        default:
            error_log("oauthVerifyIdToken: unsupported JWT alg={$alg}");
            throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
    }

    try {
        $res = oauthHttpRequest('GET', $jwksUri, [
            'headers' => ['Accept' => 'application/json'],
        ]);
    } catch (Throwable $e) {
        error_log('oauthVerifyIdToken JWKS fetch error: ' . $e->getMessage());
        throw new RuntimeException('ไม่สามารถดึง Public Key (JWKS) จาก ThaiD ได้ในขณะนี้');
    }

    $jwksJson = json_decode($res['body'], true);
    if ($res['status'] !== 200 || !is_array($jwksJson) || !isset($jwksJson['keys']) || !is_array($jwksJson['keys'])) {
        error_log('oauthVerifyIdToken: invalid JWKS HTTP ' . $res['status']);
        throw new RuntimeException('ไม่สามารถดึง Public Key (JWKS) จาก ThaiD ได้');
    }

    $jwk = _oauthSelectJwk($jwksJson['keys'], $kid, $alg);
    $pem = _oauthJwkToPem($jwk);

    $signingInput = $headerB64 . '.' . $payloadB64;
    $verifySig    = strpos($alg, 'ES') === 0 ? _oauthJoseToDer($signature, $alg) : $signature;

    $verified = openssl_verify($signingInput, $verifySig, $pem, $opensslAlg);
    if ($verified !== 1) {
        error_log('oauthVerifyIdToken: JWT signature verification failed');
        throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
    }

    $now = time();
    foreach (['exp', 'iat', 'iss', 'aud', 'sub'] as $required) {
        if (!array_key_exists($required, $claims)) {
            error_log("oauthVerifyIdToken: missing required claim {$required}");
            throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
        }
    }

    $iss = rtrim((string) $claims['iss'], '/');
    if ($iss !== rtrim($expectedIssuer, '/')) {
        error_log("oauthVerifyIdToken: issuer mismatch got={$iss} expected={$expectedIssuer}");
        throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
    }

    $aud = $claims['aud'];
    $audMatched = is_array($aud)
        ? in_array($expectedAudience, $aud, true)
        : ((string) $aud === $expectedAudience);
    if (!$audMatched) {
        error_log('oauthVerifyIdToken: audience mismatch');
        throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
    }

    if ((int) $claims['exp'] + $leewaySeconds < $now) {
        throw new RuntimeException('โทเคนยืนยันตัวตนหมดอายุแล้ว กรุณาเข้าสู่ระบบใหม่อีกครั้ง');
    }

    if ((int) $claims['iat'] - $leewaySeconds > $now) {
        error_log('oauthVerifyIdToken: iat is in the future');
        throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
    }

    if (isset($claims['at_hash']) && is_string($claims['at_hash']) && $claims['at_hash'] !== '') {
        $computed = oauthComputeAtHash($accessToken, $alg);
        if (!hash_equals($computed, $claims['at_hash'])) {
            error_log('oauthVerifyIdToken: at_hash mismatch');
            throw new RuntimeException('ยืนยันความถูกต้องของ ID Token ไม่ผ่าน');
        }
    }

    return $claims;
}

// =============================================================================
// Internal helpers
// =============================================================================

function _oauthNonEmpty($value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $trimmed = trim($value);
    return $trimmed !== '' ? $trimmed : null;
}

function _oauthDecodeJwtPayloadUnverified(string $jwt): array
{
    $parts = explode('.', $jwt);
    if (count($parts) < 2) {
        return [];
    }
    $decoded = _oauthDecodeJsonB64Url($parts[1]);
    return is_array($decoded) ? $decoded : [];
}

function _oauthSanitizeProviderProfile(array $data): array
{
    $clean = [];
    foreach ($data as $key => $val) {
        $kLower = strtolower((string) $key);
        if (strpos($kLower, 'token') !== false || strpos($kLower, 'secret') !== false) {
            continue;
        }
        $clean[$key] = $val;
    }

    if (isset($clean['organization']) && is_array($clean['organization'])) {
        foreach ($clean['organization'] as $idx => $org) {
            if (!is_array($org)) {
                continue;
            }
            foreach (array_keys($org) as $orgKey) {
                $okLower = strtolower((string) $orgKey);
                if (strpos($okLower, 'token') !== false || strpos($okLower, 'secret') !== false) {
                    unset($clean['organization'][$idx][$orgKey]);
                }
            }
        }
    }

    return $clean;
}

function _oauthSanitizeThaidClaims(array $claims): array
{
    $sensitiveKeys = ['pid', 'access_token', 'refresh_token', 'id_token', 'token', 'smartcard_code'];
    $clean = [];
    foreach ($claims as $k => $v) {
        if (in_array(strtolower((string) $k), $sensitiveKeys, true)) {
            continue;
        }
        $clean[$k] = $v;
    }
    return $clean;
}

// =============================================================================
// Provider ID (MOPH Health ID -> Provider ID Token -> Profile)
// =============================================================================

function oauthProviderBuildAuthUrl(string $state, ?array $config = null): string
{
    $cfg = $config !== null ? $config : oauthGetConfig();
    $p   = isset($cfg['provider_id']) ? $cfg['provider_id'] : $cfg;

    $base  = rtrim((string) ($p['health_id_url'] ?? 'https://uat-moph.id.th'), '/');
    $query = http_build_query([
        'client_id'     => (string) ($p['health_id_client_id'] ?? ''),
        'redirect_uri'  => (string) ($p['redirect_uri'] ?? ''),
        'response_type' => 'code',
        'state'         => $state,
    ]);

    return $base . '/oauth/redirect?' . $query;
}

function oauthProviderExchangeCode(string $code, ?array $config = null): array
{
    $cfg = $config !== null ? $config : oauthGetConfig();
    $p   = isset($cfg['provider_id']) ? $cfg['provider_id'] : $cfg;

    $healthBase   = rtrim((string) ($p['health_id_url'] ?? ''), '/');
    $providerBase = rtrim((string) ($p['provider_id_url'] ?? ''), '/');

    // 1. Exchange code for Health ID access_token
    try {
        $healthRes = oauthHttpRequest('POST', $healthBase . '/api/v1/token', [
            'form' => [
                'grant_type'    => 'authorization_code',
                'code'          => $code,
                'redirect_uri'  => (string) ($p['redirect_uri'] ?? ''),
                'client_id'     => (string) ($p['health_id_client_id'] ?? ''),
                'client_secret' => (string) ($p['health_id_client_secret'] ?? ''),
            ],
        ]);
    } catch (Throwable $e) {
        throw new RuntimeException('ไม่สามารถเชื่อมต่อระบบ Health ID ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง');
    }

    $healthJson = json_decode($healthRes['body'], true);
    if (!is_array($healthJson)) {
        $healthJson = [];
    }
    if ($healthRes['status'] !== 200) {
        $upstreamMsg = (string) ($healthJson['message'] ?? '');
        error_log("Provider ID Health token HTTP {$healthRes['status']}: {$upstreamMsg}");
        switch ($healthRes['status']) {
            case 422:
                throw new RuntimeException('รหัสยืนยันตัวตน (Code) ไม่ถูกต้องหรือหมดอายุ กรุณาเข้าสู่ระบบใหม่อีกครั้ง');
            case 401:
                throw new RuntimeException('การตั้งค่า Client ของ Health ID ไม่ถูกต้อง กรุณาติดต่อผู้ดูแลระบบ');
            default:
                throw new RuntimeException('ไม่สามารถเชื่อมต่อระบบ Health ID ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง');
        }
    }

    $healthData        = isset($healthJson['data']) && is_array($healthJson['data']) ? $healthJson['data'] : $healthJson;
    $healthAccessToken = (string) ($healthData['access_token'] ?? '');
    $healthAccountId   = isset($healthData['account_id']) ? (string) $healthData['account_id'] : null;

    if ($healthAccessToken === '') {
        throw new RuntimeException('ไม่ได้รับ Access Token จากระบบ Health ID');
    }

    // 2. Exchange Health ID token for Provider ID access_token
    try {
        $provRes = oauthHttpRequest('POST', $providerBase . '/api/v1/services/token', [
            'json' => [
                'client_id'  => (string) ($p['provider_id_client_id'] ?? ''),
                'secret_key' => (string) ($p['provider_id_secret_key'] ?? ''),
                'token_by'   => 'Health ID',
                'token'      => $healthAccessToken,
            ],
        ]);
    } catch (Throwable $e) {
        throw new RuntimeException('ไม่สามารถเชื่อมต่อระบบ Provider ID ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง');
    }

    $provJson = json_decode($provRes['body'], true);
    if (!is_array($provJson)) {
        $provJson = [];
    }
    if ($provRes['status'] !== 200) {
        $upstreamMsg = (string) ($provJson['message'] ?? '');
        error_log("Provider ID service token HTTP {$provRes['status']}: {$upstreamMsg}");
        if ($provRes['status'] === 400 && stripos($upstreamMsg, 'not provider id') !== false) {
            throw new RuntimeException('บัญชี Health ID ของท่านยังไม่ได้ลงทะเบียน Provider ID กรุณาสมัคร Provider ID ก่อนเข้าใช้งาน');
        }
        if ($provRes['status'] === 401) {
            throw new RuntimeException('การตั้งค่า Client ของ Provider ID ไม่ถูกต้อง กรุณาติดต่อผู้ดูแลระบบ');
        }
        throw new RuntimeException('ไม่สามารถยืนยันสิทธิ์กับระบบ Provider ID ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง');
    }

    $provData        = isset($provJson['data']) && is_array($provJson['data']) ? $provJson['data'] : $provJson;
    $provAccessToken = (string) ($provData['access_token'] ?? '');
    if ($provAccessToken === '') {
        throw new RuntimeException('ไม่ได้รับ Access Token จากระบบ Provider ID');
    }

    // 3. Fetch Provider ID profile
    try {
        $profRes = oauthHttpRequest('GET', $providerBase . '/api/v1/services/profile', [
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $provAccessToken,
                'client-id'     => (string) ($p['provider_id_client_id'] ?? ''),
                'secret-key'    => (string) ($p['provider_id_secret_key'] ?? ''),
            ],
        ]);
    } catch (Throwable $e) {
        throw new RuntimeException('ไม่สามารถดึงข้อมูลโปรไฟล์จากระบบ Provider ID ได้ในขณะนี้');
    }

    $profJson = json_decode($profRes['body'], true);
    if (!is_array($profJson)) {
        $profJson = [];
    }
    if ($profRes['status'] !== 200) {
        $upstreamMsg = (string) ($profJson['message'] ?? '');
        error_log("Provider ID profile HTTP {$profRes['status']}: {$upstreamMsg}");
        if ($profRes['status'] === 404) {
            throw new RuntimeException('ไม่พบข้อมูลโปรไฟล์ Provider ID ของท่านในระบบ');
        }
        throw new RuntimeException('ไม่สามารถดึงข้อมูลโปรไฟล์จากระบบ Provider ID ได้ในขณะนี้');
    }

    $profileData = isset($profJson['data']) && is_array($profJson['data']) ? $profJson['data'] : null;
    if ($profileData === null) {
        throw new RuntimeException('รูปแบบข้อมูลโปรไฟล์จาก Provider ID ไม่ถูกต้อง');
    }

    $accountId  = isset($profileData['account_id']) ? (string) $profileData['account_id'] : $healthAccountId;
    $providerId = trim((string) ($profileData['provider_id'] ?? ''));
    $subject    = $providerId !== '' ? $providerId : (string) $accountId;

    if ($subject === '') {
        throw new RuntimeException('ข้อมูลบัญชีจาก Provider ID ไม่สมบูรณ์ กรุณาลองใหม่อีกครั้ง');
    }

    $hashCidRaw = trim((string) ($profileData['hash_cid'] ?? ''));
    $hashCid    = $hashCidRaw !== '' ? strtolower($hashCidRaw) : null;

    $titleTh     = _oauthNonEmpty($profileData['special_title_th'] ?? null);
    if ($titleTh === null) {
        $titleTh = _oauthNonEmpty($profileData['title_th'] ?? null);
    }
    $firstnameTh = _oauthNonEmpty($profileData['firstname_th'] ?? null);
    $lastnameTh  = _oauthNonEmpty($profileData['lastname_th'] ?? null);

    $fullnameTh = _oauthNonEmpty($profileData['name_th'] ?? null);
    if ($fullnameTh === null) {
        $joined = trim(implode(' ', array_filter([$titleTh, $firstnameTh, $lastnameTh])));
        $fullnameTh = $joined !== '' ? $joined : 'บุคลากรทางการแพทย์';
    }

    $fullnameEn = _oauthNonEmpty($profileData['name_eng'] ?? null);
    if ($fullnameEn === null) {
        $fullnameEn = _oauthNonEmpty(trim(implode(' ', array_filter([
            $profileData['firstname_en'] ?? null,
            $profileData['lastname_en'] ?? null,
        ]))));
    }

    $organizations = [];
    if (isset($profileData['organization']) && is_array($profileData['organization'])) {
        foreach ($profileData['organization'] as $org) {
            if (!is_array($org)) {
                continue;
            }
            $organizations[] = [
                'hcode'             => _oauthNonEmpty($org['hcode'] ?? null),
                'hcode9'            => _oauthNonEmpty($org['hcode9'] ?? null),
                'code9'             => _oauthNonEmpty($org['code9'] ?? null),
                'hname_th'          => _oauthNonEmpty($org['hname_th'] ?? null),
                'hname_eng'         => _oauthNonEmpty($org['hname_eng'] ?? null),
                'position'          => _oauthNonEmpty($org['position'] ?? null),
                'position_type'     => _oauthNonEmpty($org['position_type'] ?? null),
                'license_id'        => _oauthNonEmpty($org['license_id'] ?? null),
                'license_id_verify' => !empty($org['license_id_verify']),
                'is_hr_admin'       => !empty($org['is_hr_admin']),
                'is_director'       => !empty($org['is_director']),
            ];
        }
    }

    return [
        'provider'         => 'provider_id',
        'provider_subject' => $subject,
        'account_id'       => $accountId,
        'hash_cid'         => $hashCid,
        'title_th'         => $titleTh,
        'firstname_th'     => $firstnameTh,
        'lastname_th'      => $lastnameTh,
        'fullname_th'      => $fullnameTh,
        'fullname_en'      => $fullnameEn,
        'email'            => _oauthNonEmpty($profileData['email'] ?? null),
        'organizations'    => $organizations,
        'sanitized_raw'    => _oauthSanitizeProviderProfile($profileData),
    ];
}

// =============================================================================
// ThaiD (DOPA) OAuth2 / OIDC v2
// =============================================================================

function oauthThaidBuildAuthUrl(string $state, ?array $config = null): string
{
    $cfg = $config !== null ? $config : oauthGetConfig();
    $t   = isset($cfg['thaid']) ? $cfg['thaid'] : $cfg;

    $authUrl = (string) ($t['auth_url'] ?? 'https://imauthsbx.bora.dopa.go.th/api/v2/oauth2/auth/');
    $query   = http_build_query([
        'response_type' => 'code',
        'client_id'     => (string) ($t['client_id'] ?? ''),
        'redirect_uri'  => (string) ($t['redirect_uri'] ?? ''),
        'scope'         => (string) ($t['scope'] ?? 'pid name name_en title given_name family_name openid'),
        'state'         => $state,
    ], '', '&', PHP_QUERY_RFC3986);

    $sep = strpos($authUrl, '?') !== false ? '&' : '?';
    return $authUrl . $sep . $query;
}

function oauthThaidExchangeCode(string $code, ?array $config = null): array
{
    $cfg = $config !== null ? $config : oauthGetConfig();
    $t   = isset($cfg['thaid']) ? $cfg['thaid'] : $cfg;

    $headers = [
        'Content-Type'  => 'application/x-www-form-urlencoded',
        'Authorization' => 'Basic ' . base64_encode(
            (string) ($t['client_id'] ?? '') . ':' . (string) ($t['client_secret'] ?? '')
        ),
    ];
    $apiKey = trim((string) ($t['api_key'] ?? ''));
    if ($apiKey !== '') {
        $headers['x-api-key'] = $apiKey;
    }

    try {
        $res = oauthHttpRequest('POST', (string) ($t['token_url'] ?? ''), [
            'headers' => $headers,
            'form'    => [
                'grant_type'   => 'authorization_code',
                'code'         => $code,
                'redirect_uri' => (string) ($t['redirect_uri'] ?? ''),
            ],
        ]);
    } catch (Throwable $e) {
        throw new RuntimeException('ไม่สามารถเชื่อมต่อระบบ ThaiD ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง');
    }

    $json = json_decode($res['body'], true);
    if (!is_array($json) || $res['status'] !== 200) {
        $err = is_array($json) ? (string) ($json['error_description'] ?? $json['error'] ?? '') : '';
        error_log("ThaiD token HTTP {$res['status']}: {$err}");
        throw new RuntimeException('การยืนยันตัวตนผ่าน ThaiD ไม่สำเร็จ หรือรหัสยืนยันหมดอายุ กรุณาลองใหม่อีกครั้ง');
    }

    $accessToken = (string) ($json['access_token'] ?? '');
    if ($accessToken === '') {
        throw new RuntimeException('ไม่ได้รับ Access Token จากระบบ ThaiD');
    }

    $claims = [];
    if (isset($json['id_token']) && is_string($json['id_token']) && $json['id_token'] !== '') {
        $shouldVerify = !empty($t['verify_id_token']);
        $jwksUri      = trim((string) ($t['jwks_uri'] ?? ''));
        $issuer       = trim((string) ($t['issuer'] ?? ''));
        $clientId     = trim((string) ($t['client_id'] ?? ''));

        if ($shouldVerify && $jwksUri !== '' && $issuer !== '' && $clientId !== '') {
            $claims = oauthVerifyIdToken(
                $json['id_token'],
                $accessToken,
                $jwksUri,
                $issuer,
                $clientId
            );
        } else {
            $claims = _oauthDecodeJwtPayloadUnverified($json['id_token']);
        }
    }

    $claims = array_merge($claims, $json);

    // แปลง 13-digit pid เป็น SHA-256 ทันที และห้ามเก็บ raw pid เด็ดขาด
    $hashCid = null;
    if (isset($claims['pid']) && (is_string($claims['pid']) || is_int($claims['pid']))) {
        $digits = preg_replace('/\D/', '', (string) $claims['pid']);
        if (is_string($digits) && strlen($digits) === 13) {
            $hashCid = hash('sha256', $digits);
        }
    }

    $sub     = _oauthNonEmpty($claims['sub'] ?? null);
    $subject = $sub !== null ? $sub : $hashCid;

    if ($subject === null) {
        throw new RuntimeException('ไม่ได้รับข้อมูลระบุตัวตนจาก ThaiD กรุณาตรวจสอบสิทธิ์ (Scope) ที่อนุญาต');
    }

    $titleTh = _oauthNonEmpty($claims['title'] ?? null);
    if ($titleTh === null) {
        $titleTh = _oauthNonEmpty($claims['titleTh'] ?? null);
    }
    $firstnameTh = _oauthNonEmpty($claims['given_name'] ?? null);
    $middleTh    = _oauthNonEmpty($claims['middle_name'] ?? null);
    $lastnameTh  = _oauthNonEmpty($claims['family_name'] ?? null);

    $fullnameTh = _oauthNonEmpty($claims['name'] ?? null);
    if ($fullnameTh === null) {
        $joined = trim(implode(' ', array_filter([$titleTh, $firstnameTh, $middleTh, $lastnameTh])));
        $fullnameTh = $joined !== '' ? $joined : 'ผู้ใช้งาน ThaiD';
    }

    $titleEn = _oauthNonEmpty($claims['title_en'] ?? null);
    if ($titleEn === null) {
        $titleEn = _oauthNonEmpty($claims['titleEn'] ?? null);
    }
    $fullnameEn = _oauthNonEmpty($claims['name_en'] ?? null);
    if ($fullnameEn === null) {
        $fullnameEn = _oauthNonEmpty(trim(implode(' ', array_filter([
            $titleEn,
            $claims['given_name_en'] ?? null,
            $claims['middle_name_en'] ?? null,
            $claims['family_name_en'] ?? null,
        ]))));
    }

    return [
        'provider'         => 'thaid',
        'provider_subject' => $subject,
        'account_id'       => null,
        'hash_cid'         => $hashCid,
        'title_th'         => $titleTh,
        'firstname_th'     => $firstnameTh,
        'lastname_th'      => $lastnameTh,
        'fullname_th'      => $fullnameTh,
        'fullname_en'      => $fullnameEn,
        'email'            => _oauthNonEmpty($claims['email'] ?? null),
        'organizations'    => [],
        'sanitized_raw'    => _oauthSanitizeThaidClaims($claims),
    ];
}

// =============================================================================
// Account Resolution, Provisioning & Linking
// =============================================================================

function _oauthPickPrimaryOrgIndex(array $organizations, array $allowedHcodes): int
{
    if (empty($organizations)) {
        return -1;
    }
    if (!empty($allowedHcodes)) {
        foreach ($organizations as $idx => $org) {
            if (!is_array($org)) {
                continue;
            }
            $hcode  = trim((string) ($org['hcode'] ?? ''));
            $hcode9 = trim((string) ($org['hcode9'] ?? ''));
            $code9  = trim((string) ($org['code9'] ?? ''));
            if (
                ($hcode !== '' && in_array($hcode, $allowedHcodes, true)) ||
                ($hcode9 !== '' && in_array($hcode9, $allowedHcodes, true)) ||
                ($code9 !== '' && in_array($code9, $allowedHcodes, true))
            ) {
                return (int) $idx;
            }
        }
    }
    return 0;
}

function _oauthOrgAllowed(array $organizations, array $allowedHcodes): bool
{
    if (empty($allowedHcodes)) {
        return true;
    }
    foreach ($organizations as $org) {
        if (!is_array($org)) {
            continue;
        }
        $hcode  = trim((string) ($org['hcode'] ?? ''));
        $hcode9 = trim((string) ($org['hcode9'] ?? ''));
        $code9  = trim((string) ($org['code9'] ?? ''));
        if (
            ($hcode !== '' && in_array($hcode, $allowedHcodes, true)) ||
            ($hcode9 !== '' && in_array($hcode9, $allowedHcodes, true)) ||
            ($code9 !== '' && in_array($code9, $allowedHcodes, true))
        ) {
            return true;
        }
    }
    return false;
}

function _oauthTruncate(string $text, int $maxLen): string
{
    $text = trim($text);
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $maxLen, 'UTF-8');
    }
    return substr($text, 0, $maxLen);
}

function _oauthGenerateUniqueUsername(PDO $pdo, string $provider): string
{
    $prefix = $provider === 'provider_id' ? 'pid_' : 'thaid_';
    $check  = $pdo->prepare('SELECT 1 FROM users WHERE username = ? LIMIT 1');

    for ($i = 0; $i < 10; $i++) {
        $candidate = $prefix . bin2hex(random_bytes(5));
        $check->execute([$candidate]);
        if ($check->fetchColumn() === false) {
            return $candidate;
        }
    }

    return $prefix . bin2hex(random_bytes(8));
}

function _oauthUpsertIdentity(
    PDO $pdo,
    int $userId,
    string $provider,
    string $subject,
    ?string $accountId,
    array $sanitizedRaw
): void {
    $now  = date('Y-m-d H:i:s');
    $json = json_encode($sanitizedRaw, JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        $json = '{}';
    }

    $stmt = $pdo->prepare('SELECT id FROM user_identities WHERE user_id = ? AND provider = ? LIMIT 1');
    $stmt->execute([$userId, $provider]);
    $existingId = $stmt->fetchColumn();

    if ($existingId !== false) {
        $upd = $pdo->prepare(
            'UPDATE user_identities
             SET provider_subject = ?, account_id = ?, raw_profile_json = ?, last_synced_at = ?, updated_at = ?
             WHERE id = ?'
        );
        $upd->execute([$subject, $accountId, $json, $now, $now, (int) $existingId]);
        return;
    }

    $ins = $pdo->prepare(
        'INSERT INTO user_identities
            (user_id, provider, provider_subject, account_id, raw_profile_json, last_synced_at, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $ins->execute([$userId, $provider, $subject, $accountId, $json, $now, $now, $now]);
}

function _oauthReplaceOrganizations(PDO $pdo, int $userId, array $organizations, array $allowedHcodes): void
{
    $del = $pdo->prepare('DELETE FROM user_organizations WHERE user_id = ?');
    $del->execute([$userId]);

    if (empty($organizations)) {
        return;
    }

    $primaryIndex = _oauthPickPrimaryOrgIndex($organizations, $allowedHcodes);
    $now          = date('Y-m-d H:i:s');

    $ins = $pdo->prepare(
        'INSERT INTO user_organizations
            (user_id, hcode, hcode9, code9, hname_th, hname_eng,
             position, position_type, license_id, license_id_verify,
             is_hr_admin, is_director, is_primary, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    foreach ($organizations as $idx => $org) {
        if (!is_array($org)) {
            continue;
        }
        $ins->execute([
            $userId,
            isset($org['hcode']) ? _oauthTruncate((string) $org['hcode'], 20) : null,
            isset($org['hcode9']) ? _oauthTruncate((string) $org['hcode9'], 20) : null,
            isset($org['code9']) ? _oauthTruncate((string) $org['code9'], 20) : null,
            isset($org['hname_th']) ? _oauthTruncate((string) $org['hname_th'], 255) : null,
            isset($org['hname_eng']) ? _oauthTruncate((string) $org['hname_eng'], 255) : null,
            isset($org['position']) ? _oauthTruncate((string) $org['position'], 150) : null,
            isset($org['position_type']) ? _oauthTruncate((string) $org['position_type'], 100) : null,
            isset($org['license_id']) ? _oauthTruncate((string) $org['license_id'], 100) : null,
            !empty($org['license_id_verify']) ? 1 : 0,
            !empty($org['is_hr_admin']) ? 1 : 0,
            !empty($org['is_director']) ? 1 : 0,
            ((int) $idx === $primaryIndex) ? 1 : 0,
            $now,
        ]);
    }
}

/**
 * ดำเนินการจับคู่/สร้างผู้ใช้ + ผูก identity + บันทึกหน่วยงาน (Transaction-aware)
 *
 * @param PDO        $pdo
 * @param array      $profile Normalized profile จาก oauthProviderExchangeCode / oauthThaidExchangeCode
 * @param array|null $config  Optional config override
 * @return array{status:string,user:array,message:string,is_new:bool,match_mode:string}
 */
function oauthCompleteLogin(PDO $pdo, array $profile, ?array $config = null): array
{
    $cfg           = $config !== null ? $config : oauthGetConfig();
    $allowedHcodes = $cfg['policy']['allowed_hcodes'] ?? [];
    $newUserStatus = $cfg['policy']['new_user_status'] ?? 'pending';
    if (!in_array($newUserStatus, ['pending', 'active'], true)) {
        $newUserStatus = 'pending';
    }

    $provider = trim((string) ($profile['provider'] ?? ''));
    $subject  = trim((string) ($profile['provider_subject'] ?? ''));
    if ($provider === '' || $subject === '') {
        throw new RuntimeException('ข้อมูลยืนยันตัวตนจากระบบภายนอกไม่สมบูรณ์');
    }

    $hashCidRaw = trim((string) ($profile['hash_cid'] ?? ''));
    $hashCid    = $hashCidRaw !== '' ? strtolower($hashCidRaw) : null;
    $accountId  = isset($profile['account_id']) && $profile['account_id'] !== '' ? (string) $profile['account_id'] : null;
    $orgs       = isset($profile['organizations']) && is_array($profile['organizations']) ? $profile['organizations'] : [];
    $sanitized  = isset($profile['sanitized_raw']) && is_array($profile['sanitized_raw']) ? $profile['sanitized_raw'] : [];

    // 1. ค้นหาผู้ใช้เดิม: identity -> users.hash_cid -> users.twofa_line_cid
    $existingUser = null;
    $matchMode    = 'new';

    $idStmt = $pdo->prepare('SELECT user_id FROM user_identities WHERE provider = ? AND provider_subject = ? LIMIT 1');
    $idStmt->execute([$provider, $subject]);
    $linkedUserId = $idStmt->fetchColumn();

    if ($linkedUserId !== false) {
        $uStmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([(int) $linkedUserId]);
        $row = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $existingUser = $row;
            $matchMode    = 'identity';
        }
    }

    if ($existingUser === null && $hashCid !== null) {
        $cidStmt = $pdo->prepare('SELECT * FROM users WHERE hash_cid = ? LIMIT 1');
        $cidStmt->execute([$hashCid]);
        $row = $cidStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $existingUser = $row;
            $matchMode    = 'hash_cid';
        }
    }

    if ($existingUser === null && $hashCid !== null) {
        $lineStmt = $pdo->query("SELECT * FROM users WHERE twofa_line_cid IS NOT NULL AND twofa_line_cid <> ''");
        while ($row = $lineStmt->fetch(PDO::FETCH_ASSOC)) {
            $digits = preg_replace('/\D/', '', (string) $row['twofa_line_cid']);
            if (is_string($digits) && strlen($digits) === 13 && hash_equals($hashCid, hash('sha256', $digits))) {
                $existingUser = $row;
                $matchMode    = 'twofa_line_cid';
                break;
            }
        }
    }

    // 2. ตรวจสอบนโยบาย oauth_allowed_hcodes สำหรับ provider_id ก่อนสร้างผู้ใช้ใหม่
    if ($provider === 'provider_id' && !empty($allowedHcodes)) {
        $isExistingActive = ($existingUser !== null && ($existingUser['status'] ?? '') === 'active');
        if (!$isExistingActive && !_oauthOrgAllowed($orgs, $allowedHcodes)) {
            throw new RuntimeException('หน่วยบริการของท่านไม่ได้รับอนุญาตให้เข้าใช้งานระบบนี้ กรุณาติดต่อผู้ดูแลระบบ');
        }
    }

    // 3. สร้าง/อัปเดตผู้ใช้ + identity + organizations ภายใต้ transaction
    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }

    $isNew = ($existingUser === null);

    try {
        if ($isNew) {
            $username   = _oauthGenerateUniqueUsername($pdo, $provider);
            $pwHash     = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
            $fullname   = _oauthTruncate((string) ($profile['fullname_th'] ?? ''), 100);
            if ($fullname === '') {
                $fullname = $provider === 'provider_id' ? 'บุคลากรทางการแพทย์' : 'ผู้ใช้งาน ThaiD';
            }

            $primaryIdx = _oauthPickPrimaryOrgIndex($orgs, $allowedHcodes);
            $primaryOrg = ($primaryIdx >= 0 && isset($orgs[$primaryIdx]) && is_array($orgs[$primaryIdx])) ? $orgs[$primaryIdx] : null;

            $position   = $primaryOrg !== null && !empty($primaryOrg['position'])
                ? _oauthTruncate((string) $primaryOrg['position'], 100)
                : '-';
            $department = $primaryOrg !== null && !empty($primaryOrg['hname_th'])
                ? _oauthTruncate((string) $primaryOrg['hname_th'], 100)
                : '-';

            $insUser = $pdo->prepare(
                'INSERT INTO users (username, password, fullname, position, department, hash_cid, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $insUser->execute([
                $username,
                $pwHash,
                $fullname,
                $position,
                $department,
                $hashCid,
                $newUserStatus,
            ]);
            $userId = (int) $pdo->lastInsertId();

            if (function_exists('assignRoleByCode')) {
                assignRoleByCode($pdo, $userId, 'staff');
            }
        } else {
            $userId = (int) $existingUser['id'];
            if ($hashCid !== null && empty($existingUser['hash_cid'])) {
                $dupCheck = $pdo->prepare('SELECT id FROM users WHERE hash_cid = ? AND id <> ? LIMIT 1');
                $dupCheck->execute([$hashCid, $userId]);
                if ($dupCheck->fetchColumn() === false) {
                    $updCid = $pdo->prepare('UPDATE users SET hash_cid = ? WHERE id = ?');
                    $updCid->execute([$hashCid, $userId]);
                }
            }
        }

        _oauthUpsertIdentity($pdo, $userId, $provider, $subject, $accountId, $sanitized);

        if ($provider === 'provider_id') {
            _oauthReplaceOrganizations($pdo, $userId, $orgs, $allowedHcodes);
        }

        if ($ownsTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $refetch = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $refetch->execute([$userId]);
    $user = $refetch->fetch(PDO::FETCH_ASSOC);
    if (!is_array($user)) {
        throw new RuntimeException('ไม่พบข้อมูลผู้ใช้หลังบันทึก กรุณาลองใหม่อีกครั้ง');
    }

    $status = (string) ($user['status'] ?? '');
    if ($status === 'active') {
        return [
            'status'     => 'ok',
            'user'       => $user,
            'message'    => 'เข้าสู่ระบบสำเร็จ',
            'is_new'     => $isNew,
            'match_mode' => $matchMode,
        ];
    }

    if ($status === 'pending') {
        return [
            'status'     => 'pending',
            'user'       => $user,
            'message'    => 'ลงทะเบียนสำเร็จแล้ว ขณะนี้บัญชีของท่านอยู่ระหว่างรอผู้ดูแลระบบอนุมัติการใช้งาน',
            'is_new'     => $isNew,
            'match_mode' => $matchMode,
        ];
    }

    return [
        'status'     => 'inactive',
        'user'       => $user,
        'message'    => 'บัญชีของท่านถูกระงับการใช้งาน กรุณาติดต่อผู้ดูแลระบบ',
        'is_new'     => $isNew,
        'match_mode' => $matchMode,
    ];
}

} // end if (!function_exists('oauthDefaultRedirectUri'))
