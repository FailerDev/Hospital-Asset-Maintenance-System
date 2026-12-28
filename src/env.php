<?php
/**
 * Minimal .env loader (no composer dependency)
 *
 * ใช้:
 *   require_once __DIR__ . '/env.php';
 *   loadEnv(__DIR__ . '/../.env');
 *   $host = env('DB_HOST', '127.0.0.1');
 */

if (!function_exists('loadEnv')) {
    function loadEnv(string $path): void
    {
        if (!is_readable($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key   = trim(substr($line, 0, $eq));
            $value = trim(substr($line, $eq + 1));

            // ตัด inline comment (# ที่ไม่อยู่ในเครื่องหมายคำพูด)
            if ($value !== '' && $value[0] !== '"' && $value[0] !== "'") {
                $hash = strpos($value, ' #');
                if ($hash !== false) {
                    $value = trim(substr($value, 0, $hash));
                }
            }

            // ตัดเครื่องหมายคำพูดรอบๆ
            $len = strlen($value);
            if ($len >= 2) {
                $first = $value[0];
                $last  = $value[$len - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            // ไม่เขียนทับถ้า env ตั้งไว้แล้ว (เช่น Apache SetEnv)
            if (!array_key_exists($key, $_ENV) && getenv($key) === false) {
                $_ENV[$key] = $value;
                putenv("$key=$value");
            }
        }
    }
}

if (!function_exists('env')) {
    function env(string $key, $default = null)
    {
        $value = $_ENV[$key] ?? getenv($key);
        if ($value === false || $value === null || $value === '') {
            return $default;
        }
        // แปลง boolean strings
        $lower = strtolower($value);
        if ($lower === 'true')  return true;
        if ($lower === 'false') return false;
        if ($lower === 'null')  return null;
        return $value;
    }
}

// PHP 8.0 string polyfills สำหรับรองรับ PHP 7.4
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool
    {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}

if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return true;
        }
        $len = strlen($needle);
        return strlen($haystack) >= $len && substr($haystack, -$len) === $needle;
    }
}

if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}

if (!function_exists('defaultHospitalName')) {
    function defaultHospitalName(): string
    {
        $fromEnv = env('APP_HOSPITAL_NAME', env('HOSPITAL_NAME', ''));
        if (is_string($fromEnv) && trim($fromEnv) !== '' && !preg_match('/xxx$/iu', trim($fromEnv))) {
            return trim($fromEnv);
        }
        return 'โรงพยาบาลแก่งสนามนาง';
    }
}

if (!function_exists('defaultDepartmentName')) {
    function defaultDepartmentName(): string
    {
        $fromEnv = env('APP_DEPARTMENT_NAME', env('DEPARTMENT_NAME', ''));
        if (is_string($fromEnv) && trim($fromEnv) !== '') {
            return trim($fromEnv);
        }
        return 'กลุ่มงานสุขภาพดิจิทัล';
    }
}
