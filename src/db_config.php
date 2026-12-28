<?php
// src/db_config.php — Database Configuration (อ่านจาก .env)

// ถ้ายังไม่ได้โหลด env (กรณีถูก require ตรงๆ ไม่ผ่าน init.php)
if (!function_exists('env')) {
    require_once __DIR__ . '/env.php';
    loadEnv(__DIR__ . '/../.env');
}

/**
 * คำนวณ base URL ของฝั่ง public รองรับทั้ง XAMPP root rewrite (/KNHRE/...),
 * path ตรง (/KNHRE/public/...), ซับโฟลเดอร์ลึก (/KNHRE/pm/inventory/...) และ Linux vhost (/)
 */
if (!function_exists('resolveStandalonePublicBase')) {
    function resolveStandalonePublicBase(): string
    {
        $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $reqPath    = str_replace('\\', '/', (string)(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: ''));
        $pubPos     = strpos($scriptName, '/public/');
        if ($pubPos !== false) {
            $appRoot = substr($scriptName, 0, $pubPos);
            if ($reqPath !== '' && strpos($reqPath, '/public/') === false && ($appRoot === '' || strpos($reqPath, $appRoot . '/') === 0 || $reqPath === $appRoot)) {
                return ($appRoot !== '' ? $appRoot : '') . '/';
            }
            return $appRoot . '/public/';
        }
        $dir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        if ($dir === '' || $dir === '.' || strpos($dir, ':') !== false) {
            return '/';
        }
        return $dir . '/';
    }
}

/**
 * แสดงหน้าแจ้งเตือนระดับระบบแบบ Standalone (Executive Bento Design Language)
 * Self-contained 100%: ไม่พึ่งพา CDN ภายนอกหรือไฟล์ CSS/ไอคอนที่อาจโหลดไม่ได้เมื่อระบบขัดข้อง
 * รองรับ Light Mode & Dark Mode (อ่าน knhre-theme จาก localStorage + prefers-color-scheme)
 *
 * @param array<string,mixed> $opts
 */
if (!function_exists('renderStandaloneSystemPage')) {
    function renderStandaloneSystemPage(array $opts): void
    {
        $httpCode   = (int)($opts['http_code'] ?? 503);
        $retryAfter = (int)($opts['retry_after'] ?? 0);
        if (!headers_sent()) {
            http_response_code($httpCode);
            if ($retryAfter > 0) {
                header('Retry-After: ' . $retryAfter);
            }
            header('Content-Type: text/html; charset=UTF-8');
        }

        $tone       = (string)($opts['tone'] ?? 'danger'); // 'danger' | 'warn'
        $eyebrow    = (string)($opts['eyebrow'] ?? 'SYSTEM NOTICE');
        $title      = (string)($opts['title'] ?? 'ระบบไม่สามารถให้บริการได้ชั่วคราว');
        $messageHtml = (string)($opts['message_html'] ?? '');
        $checkTitle = (string)($opts['check_title'] ?? 'แนวทางตรวจสอบระบบ');
        $stepsHtml  = is_array($opts['steps_html'] ?? null) ? $opts['steps_html'] : [];
        $detailText = (string)($opts['detail_text'] ?? '');
        $iconSvg    = (string)($opts['icon_svg'] ?? '');
        $actions    = is_array($opts['actions'] ?? null) ? $opts['actions'] : [];
        $statusTag  = (string)($opts['status_tag'] ?? ('HTTP ' . $httpCode));

        $fallbackHosp = function_exists('defaultHospitalName') ? defaultHospitalName() : 'โรงพยาบาลแก่งสนามนาง';
        $fallbackDept = function_exists('defaultDepartmentName') ? defaultDepartmentName() : 'กลุ่มงานสุขภาพดิจิทัล';

        $sessHosp = isset($_SESSION['hospital_name']) ? trim((string)$_SESSION['hospital_name']) : '';
        $globHosp = isset($GLOBALS['hospitalName']) ? trim((string)$GLOBALS['hospitalName']) : '';
        $hospitalName = ($sessHosp !== '' && !preg_match('/xxx$/iu', $sessHosp))
            ? $sessHosp
            : (($globHosp !== '' && !preg_match('/xxx$/iu', $globHosp)) ? $globHosp : $fallbackHosp);

        $sessDept = isset($_SESSION['department_name']) ? trim((string)$_SESSION['department_name']) : '';
        $globDept = isset($GLOBALS['departmentName']) ? trim((string)$GLOBALS['departmentName']) : '';
        $departmentName = $sessDept !== '' ? $sessDept : ($globDept !== '' ? $globDept : $fallbackDept);

        $pubBase   = resolveStandalonePublicBase();
        $fontsHref = htmlspecialchars($pubBase . 'assets/css/fonts.css', ENT_QUOTES, 'UTF-8');
        $iconHref  = htmlspecialchars($pubBase . 'assets/img/logo.png', ENT_QUOTES, 'UTF-8');

        if ($iconSvg === '') {
            $iconSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
                . '<ellipse cx="12" cy="5" rx="8" ry="3"></ellipse>'
                . '<path d="M4 5v6c0 1.66 3.58 3 8 3s8-1.34 8-3V5"></path>'
                . '<path d="M4 11v6c0 1.66 3.58 3 8 3 1.77 0 3.41-.22 4.74-.58"></path>'
                . '<line x1="19" y1="16" x2="19" y2="20"></line>'
                . '<line x1="19" y1="22.5" x2="19.01" y2="22.5"></line>'
                . '</svg>';
        }

        $toneClass = $tone === 'warn' ? 'eb-tone-warn' : 'eb-tone-danger';

        $stepsMarkup = '';
        if (!empty($stepsHtml)) {
            $items = '';
            $idx = 1;
            foreach ($stepsHtml as $stepItemHtml) {
                $items .= '<li class="eb-step"><span class="eb-step-num">' . $idx . '</span><div class="eb-step-body">' . $stepItemHtml . '</div></li>';
                $idx++;
            }
            $stepsMarkup = '<section class="eb-check-card" aria-label="' . htmlspecialchars($checkTitle, ENT_QUOTES, 'UTF-8') . '">'
                . '<div class="eb-check-head">'
                . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 11l3 3L22 4"></path><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path></svg>'
                . '<span>' . htmlspecialchars($checkTitle, ENT_QUOTES, 'UTF-8') . '</span>'
                . '</div>'
                . '<ol class="eb-steps">' . $items . '</ol>'
                . '</section>';
        }

        $detailMarkup = '';
        if ($detailText !== '') {
            $detailMarkup = '<div class="eb-debug-box">'
                . '<div class="eb-debug-head">DEBUG DIAGNOSTIC (APP_DEBUG=true)</div>'
                . '<pre class="eb-debug-pre">' . htmlspecialchars($detailText, ENT_QUOTES, 'UTF-8') . '</pre>'
                . '</div>';
        }

        $actionsMarkup = '';
        if (!empty($actions)) {
            $btns = '';
            foreach ($actions as $act) {
                $label   = htmlspecialchars((string)($act['label'] ?? ''), ENT_QUOTES, 'UTF-8');
                $variant = (($act['variant'] ?? 'ghost') === 'primary') ? 'eb-btn eb-btn-primary' : 'eb-btn eb-btn-ghost';
                $svg     = (string)($act['svg'] ?? '');
                if (!empty($act['onclick'])) {
                    $onclick = htmlspecialchars((string)$act['onclick'], ENT_QUOTES, 'UTF-8');
                    $btns .= '<button type="button" onclick="' . $onclick . '" class="' . $variant . '">' . $svg . '<span>' . $label . '</span></button>';
                } else {
                    $href = htmlspecialchars((string)($act['href'] ?? '#'), ENT_QUOTES, 'UTF-8');
                    $btns .= '<a href="' . $href . '" class="' . $variant . '">' . $svg . '<span>' . $label . '</span></a>';
                }
            }
            $actionsMarkup = '<div class="eb-actions">' . $btns . '</div>';
        }

        $footerLeft = 'ระบบ KNHRE &middot; '
            . htmlspecialchars($hospitalName, ENT_QUOTES, 'UTF-8')
            . ' &middot; '
            . htmlspecialchars($departmentName, ENT_QUOTES, 'UTF-8');

        echo '<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . ' · KNHRE</title>
<link rel="icon" type="image/png" href="' . $iconHref . '">
<link rel="stylesheet" href="' . $fontsHref . '">
<script>
(function() {
    try {
        var saved = localStorage.getItem("knhre-theme");
        var sysDark = window.matchMedia && window.matchMedia("(prefers-color-scheme: dark)").matches;
        if (saved === "dark" || (!saved && sysDark)) {
            document.documentElement.classList.add("dark");
        } else if (saved === "light") {
            document.documentElement.classList.add("light");
        }
    } catch (e) {}
})();
</script>
<style>
:root {
    --eb-bg: #F4F8F8;
    --eb-surface: #FFFFFF;
    --eb-sunken: #F6FAFA;
    --eb-foot: #F9FCFC;
    --eb-bd: #D9E6E8;
    --eb-bd-soft: #E7F0F1;
    --eb-ink-strong: #082429;
    --eb-ink: #2E4B52;
    --eb-ink-sub: #607D84;
    --eb-code-bg: #FFFFFF;
    --eb-code-bd: #D5E4E7;
    --eb-code-ink: #0F3A42;
    --eb-step-bg: #E7F1F2;
    --eb-step-ink: #124E57;
    --eb-pri-bg: #0B2228;
    --eb-pri-hover: #14363F;
    --eb-pri-ink: #FFFFFF;
    --eb-ghost-bg: #FFFFFF;
    --eb-ghost-hover: #F2F8F8;
    --eb-ghost-bd: #CFDDE0;
    --eb-ghost-ink: #17343A;
    --eb-shadow: 0 1px 2px rgba(15, 23, 42, 0.04), 0 18px 42px -20px rgba(8, 41, 46, 0.11);
    --eb-glow-a: rgba(20, 98, 107, 0.06);
    --eb-glow-b: rgba(225, 29, 72, 0.045);
    --eb-tone-wash: rgba(225, 29, 72, 0.075);
    --eb-tone-wash2: rgba(20, 98, 107, 0.025);
    --eb-badge-bg: #FDF2F4;
    --eb-badge-bd: #F4CED7;
    --eb-badge-ink: #9F1239;
    --eb-dot: #E11D48;
    --eb-tile-bg: #FFF5F7;
    --eb-tile-bd: #F4CFD8;
    --eb-tile-ink: #BE123C;
}
.eb-tone-warn {
    --eb-glow-b: rgba(217, 119, 6, 0.055);
    --eb-tone-wash: rgba(217, 119, 6, 0.085);
    --eb-badge-bg: #FEF7E6;
    --eb-badge-bd: #F5DC9C;
    --eb-badge-ink: #92560C;
    --eb-dot: #D97706;
    --eb-tile-bg: #FFF9EB;
    --eb-tile-bd: #F3DC9E;
    --eb-tile-ink: #B45309;
}
@media (prefers-color-scheme: dark) {
    :root:not(.light) {
        color-scheme: dark;
        --eb-bg: #071215;
        --eb-surface: #0D1D22;
        --eb-sunken: #091519;
        --eb-foot: #0A171B;
        --eb-bd: #1C343B;
        --eb-bd-soft: #162B31;
        --eb-ink-strong: #ECF7F8;
        --eb-ink: #B7CFD3;
        --eb-ink-sub: #7A9BA1;
        --eb-code-bg: #11242A;
        --eb-code-bd: #213E47;
        --eb-code-ink: #9FE2EA;
        --eb-step-bg: #142D34;
        --eb-step-ink: #8CD9E2;
        --eb-pri-bg: #EAF6F7;
        --eb-pri-hover: #FFFFFF;
        --eb-pri-ink: #081C20;
        --eb-ghost-bg: #11242A;
        --eb-ghost-hover: #162F37;
        --eb-ghost-bd: #23424B;
        --eb-ghost-ink: #DCEEEF;
        --eb-shadow: 0 1px 2px rgba(0, 0, 0, 0.38), 0 24px 50px -22px rgba(0, 0, 0, 0.65);
        --eb-glow-a: rgba(34, 146, 158, 0.11);
        --eb-glow-b: rgba(244, 63, 94, 0.08);
        --eb-tone-wash: rgba(244, 63, 94, 0.13);
        --eb-tone-wash2: rgba(34, 146, 158, 0.045);
        --eb-badge-bg: rgba(244, 63, 94, 0.14);
        --eb-badge-bd: rgba(244, 63, 94, 0.30);
        --eb-badge-ink: #FDA4AF;
        --eb-dot: #FB7185;
        --eb-tile-bg: rgba(244, 63, 94, 0.12);
        --eb-tile-bd: rgba(244, 63, 94, 0.28);
        --eb-tile-ink: #FDA4AF;
    }
    :root:not(.light) .eb-tone-warn {
        --eb-glow-b: rgba(245, 158, 11, 0.09);
        --eb-tone-wash: rgba(245, 158, 11, 0.13);
        --eb-badge-bg: rgba(245, 158, 11, 0.14);
        --eb-badge-bd: rgba(245, 158, 11, 0.30);
        --eb-badge-ink: #FCD34D;
        --eb-dot: #FBBF24;
        --eb-tile-bg: rgba(245, 158, 11, 0.12);
        --eb-tile-bd: rgba(245, 158, 11, 0.28);
        --eb-tile-ink: #FCD34D;
    }
}
html.dark {
    color-scheme: dark;
    --eb-bg: #071215;
    --eb-surface: #0D1D22;
    --eb-sunken: #091519;
    --eb-foot: #0A171B;
    --eb-bd: #1C343B;
    --eb-bd-soft: #162B31;
    --eb-ink-strong: #ECF7F8;
    --eb-ink: #B7CFD3;
    --eb-ink-sub: #7A9BA1;
    --eb-code-bg: #11242A;
    --eb-code-bd: #213E47;
    --eb-code-ink: #9FE2EA;
    --eb-step-bg: #142D34;
    --eb-step-ink: #8CD9E2;
    --eb-pri-bg: #EAF6F7;
    --eb-pri-hover: #FFFFFF;
    --eb-pri-ink: #081C20;
    --eb-ghost-bg: #11242A;
    --eb-ghost-hover: #162F37;
    --eb-ghost-bd: #23424B;
    --eb-ghost-ink: #DCEEEF;
    --eb-shadow: 0 1px 2px rgba(0, 0, 0, 0.38), 0 24px 50px -22px rgba(0, 0, 0, 0.65);
    --eb-glow-a: rgba(34, 146, 158, 0.11);
    --eb-glow-b: rgba(244, 63, 94, 0.08);
    --eb-tone-wash: rgba(244, 63, 94, 0.13);
    --eb-tone-wash2: rgba(34, 146, 158, 0.045);
    --eb-badge-bg: rgba(244, 63, 94, 0.14);
    --eb-badge-bd: rgba(244, 63, 94, 0.30);
    --eb-badge-ink: #FDA4AF;
    --eb-dot: #FB7185;
    --eb-tile-bg: rgba(244, 63, 94, 0.12);
    --eb-tile-bd: rgba(244, 63, 94, 0.28);
    --eb-tile-ink: #FDA4AF;
}
html.dark .eb-tone-warn {
    --eb-glow-b: rgba(245, 158, 11, 0.09);
    --eb-tone-wash: rgba(245, 158, 11, 0.13);
    --eb-badge-bg: rgba(245, 158, 11, 0.14);
    --eb-badge-bd: rgba(245, 158, 11, 0.30);
    --eb-badge-ink: #FCD34D;
    --eb-dot: #FBBF24;
    --eb-tile-bg: rgba(245, 158, 11, 0.12);
    --eb-tile-bd: rgba(245, 158, 11, 0.28);
    --eb-tile-ink: #FCD34D;
}
*, *::before, *::after { box-sizing: border-box; }
html, body { margin: 0; padding: 0; }
body {
    font-family: "Prompt", "IBM Plex Sans Thai", "Noto Sans Thai", "Sarabun", system-ui, -apple-system, "Segoe UI", sans-serif;
    background-color: var(--eb-bg);
    background-image:
        radial-gradient(620px 320px at 14% 0%, var(--eb-glow-a), transparent 70%),
        radial-gradient(540px 300px at 86% 6%, var(--eb-glow-b), transparent 70%);
    background-attachment: fixed;
    color: var(--eb-ink);
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px 16px;
    -webkit-font-smoothing: antialiased;
}
.eb-card {
    width: 100%;
    max-width: 540px;
    background: var(--eb-surface);
    border: 1px solid var(--eb-bd);
    border-radius: 22px;
    box-shadow: var(--eb-shadow);
    overflow: hidden;
}
.eb-hero {
    padding: 20px 22px 18px;
    background: linear-gradient(135deg, var(--eb-tone-wash) 0%, var(--eb-tone-wash2) 52%, transparent 82%);
    border-bottom: 1px solid var(--eb-bd-soft);
}
.eb-meta-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 14px;
}
.eb-badge {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 4px 11px;
    border-radius: 999px;
    background: var(--eb-badge-bg);
    border: 1px solid var(--eb-badge-bd);
    color: var(--eb-badge-ink);
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    line-height: 1.2;
}
.eb-badge-dot {
    width: 6px;
    height: 6px;
    border-radius: 999px;
    background: var(--eb-dot);
    flex-shrink: 0;
}
.eb-meta-right {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.eb-code-pill {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 11px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    color: var(--eb-ink-sub);
    background: var(--eb-sunken);
    border: 1px solid var(--eb-bd);
    border-radius: 999px;
    padding: 3px 9px;
}
.eb-theme-btn {
    width: 30px;
    height: 30px;
    border-radius: 999px;
    border: 1px solid var(--eb-bd);
    background: var(--eb-surface);
    color: var(--eb-ink-sub);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    padding: 0;
    transition: border-color 0.15s ease, color 0.15s ease, background-color 0.15s ease;
}
.eb-theme-btn:hover {
    color: var(--eb-ink-strong);
    border-color: var(--eb-ghost-bd);
    background: var(--eb-ghost-hover);
}
.eb-theme-btn svg { width: 14px; height: 14px; }
.eb-icon-sun { display: none; }
html.dark .eb-icon-moon { display: none; }
html.dark .eb-icon-sun { display: block; }
@media (prefers-color-scheme: dark) {
    :root:not(.light) .eb-icon-moon { display: none; }
    :root:not(.light) .eb-icon-sun { display: block; }
}
.eb-head-row {
    display: flex;
    align-items: flex-start;
    gap: 14px;
}
.eb-icon-tile {
    width: 46px;
    height: 46px;
    border-radius: 14px;
    background: var(--eb-tile-bg);
    border: 1px solid var(--eb-tile-bd);
    color: var(--eb-tile-ink);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.eb-icon-tile svg { width: 22px; height: 22px; }
.eb-head-text { min-width: 0; flex: 1; }
.eb-title {
    margin: 0;
    font-size: 1.25rem;
    font-weight: 700;
    color: var(--eb-ink-strong);
    letter-spacing: -0.01em;
    line-height: 1.35;
}
.eb-sub {
    margin: 4px 0 0;
    font-size: 0.875rem;
    color: var(--eb-ink);
    line-height: 1.6;
}
.eb-body {
    padding: 18px 22px 20px;
}
.eb-check-card {
    background: var(--eb-sunken);
    border: 1px solid var(--eb-bd);
    border-radius: 16px;
    padding: 14px 16px;
}
.eb-check-head {
    display: flex;
    align-items: center;
    gap: 7px;
    font-size: 0.8125rem;
    font-weight: 700;
    color: var(--eb-ink-strong);
    margin-bottom: 10px;
}
.eb-check-head svg {
    width: 15px;
    height: 15px;
    color: var(--eb-step-ink);
    flex-shrink: 0;
}
.eb-steps {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 9px;
}
.eb-step {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    font-size: 0.8125rem;
    line-height: 1.58;
    color: var(--eb-ink);
}
.eb-step-num {
    width: 20px;
    height: 20px;
    border-radius: 999px;
    background: var(--eb-step-bg);
    color: var(--eb-step-ink);
    font-size: 11px;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    margin-top: 1px;
}
.eb-step-body {
    min-width: 0;
    flex: 1;
    word-break: break-word;
}
code {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 11.5px;
    padding: 1px 6px;
    border-radius: 6px;
    background: var(--eb-code-bg);
    border: 1px solid var(--eb-code-bd);
    color: var(--eb-code-ink);
    word-break: break-word;
}
.eb-os-tag {
    font-weight: 600;
    color: var(--eb-ink-strong);
}
.eb-debug-box {
    margin-top: 14px;
    padding: 12px 14px;
    border-radius: 14px;
    background: #0B161A;
    border: 1px solid #1E3740;
    color: #D7ECEF;
}
.eb-debug-head {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 10.5px;
    font-weight: 700;
    letter-spacing: 0.04em;
    color: #82A7B0;
    margin-bottom: 6px;
}
.eb-debug-pre {
    margin: 0;
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 11.5px;
    line-height: 1.55;
    white-space: pre-wrap;
    word-break: break-word;
    overflow-x: auto;
}
.eb-actions {
    margin-top: 18px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}
.eb-btn {
    height: 40px;
    padding: 0 18px;
    border-radius: 999px;
    font-family: inherit;
    font-size: 0.84375rem;
    font-weight: 600;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, transform 0.12s ease;
}
.eb-btn svg { width: 15px; height: 15px; flex-shrink: 0; }
.eb-btn:active { transform: translateY(1px); }
.eb-btn-primary {
    background: var(--eb-pri-bg);
    color: var(--eb-pri-ink);
    border: 1px solid var(--eb-pri-bg);
}
.eb-btn-primary:hover {
    background: var(--eb-pri-hover);
    border-color: var(--eb-pri-hover);
}
.eb-btn-ghost {
    background: var(--eb-ghost-bg);
    color: var(--eb-ghost-ink);
    border: 1px solid var(--eb-ghost-bd);
}
.eb-btn-ghost:hover {
    background: var(--eb-ghost-hover);
}
.eb-foot {
    padding: 12px 22px;
    background: var(--eb-foot);
    border-top: 1px solid var(--eb-bd-soft);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    flex-wrap: wrap;
    font-size: 0.75rem;
    color: var(--eb-ink-sub);
}
.eb-foot-tag {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 11px;
    font-variant-numeric: tabular-nums;
}
@media (max-width: 480px) {
    body { padding: 14px 12px; }
    .eb-hero { padding: 18px 16px 15px; }
    .eb-body { padding: 15px 16px 18px; }
    .eb-foot { padding: 11px 16px; }
    .eb-title { font-size: 1.125rem; }
    .eb-actions .eb-btn { flex: 1 1 calc(50% - 5px); min-width: 132px; }
}
@media (prefers-reduced-motion: reduce) {
    .eb-btn, .eb-theme-btn { transition: none; }
}
</style>
</head>
<body>
<main class="eb-card ' . $toneClass . '" role="main">
    <header class="eb-hero">
        <div class="eb-meta-row">
            <span class="eb-badge"><span class="eb-badge-dot"></span>' . htmlspecialchars($eyebrow, ENT_QUOTES, 'UTF-8') . '</span>
            <div class="eb-meta-right">
                <span class="eb-code-pill">' . htmlspecialchars($statusTag, ENT_QUOTES, 'UTF-8') . '</span>
                <button type="button" class="eb-theme-btn" id="ebThemeToggle" title="สลับโหมดสว่างและมืด" aria-label="สลับโหมดสว่างและมืด">
                    <svg class="eb-icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>
                    <svg class="eb-icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="5"></circle><line x1="12" y1="1" x2="12" y2="3"></line><line x1="12" y1="21" x2="12" y2="23"></line><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line><line x1="1" y1="12" x2="3" y2="12"></line><line x1="21" y1="12" x2="23" y2="12"></line><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line></svg>
                </button>
            </div>
        </div>
        <div class="eb-head-row">
            <div class="eb-icon-tile" aria-hidden="true">' . $iconSvg . '</div>
            <div class="eb-head-text">
                <h1 class="eb-title">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>
                ' . ($messageHtml !== '' ? '<p class="eb-sub">' . $messageHtml . '</p>' : '') . '
            </div>
        </div>
    </header>

    <div class="eb-body">
        ' . $stepsMarkup . '
        ' . $detailMarkup . '
        ' . $actionsMarkup . '
    </div>

    <footer class="eb-foot">
        <span>' . $footerLeft . '</span>
        ' . ($retryAfter > 0 ? '<span class="eb-foot-tag">Retry-After ' . $retryAfter . 's</span>' : '') . '
    </footer>
</main>
<script>
document.getElementById("ebThemeToggle")?.addEventListener("click", function() {
    var root = document.documentElement;
    var isDark = root.classList.contains("dark")
        || (!root.classList.contains("light") && window.matchMedia && window.matchMedia("(prefers-color-scheme: dark)").matches);
    if (isDark) {
        root.classList.remove("dark");
        root.classList.add("light");
        try { localStorage.setItem("knhre-theme", "light"); } catch (e) {}
    } else {
        root.classList.remove("light");
        root.classList.add("dark");
        try { localStorage.setItem("knhre-theme", "dark"); } catch (e) {}
    }
});
</script>
</body>
</html>';
        exit;
    }
}

/**
 * แสดงหน้าแจ้งเตือนเมื่อเชื่อมต่อฐานข้อมูลไม่ได้ — exit หลังแสดง
 *
 * @param string $reason เหตุผลย่อ ("missing-env" | "connect-failed")
 * @param string $detail ข้อความ error เต็ม (จะแสดงเฉพาะเมื่อ APP_DEBUG=true)
 */
function showDatabaseError(string $reason = 'connect-failed', string $detail = ''): void
{
    $isDebug = function_exists('env') && env('APP_DEBUG', false) === true;

    $isMissingEnv = ($reason === 'missing-env');
    $eyebrow = $isMissingEnv ? 'CONFIGURATION REQUIRED' : 'DATABASE ERROR';
    $titles = [
        'missing-env'    => 'ยังไม่ได้ตั้งค่าฐานข้อมูล',
        'connect-failed' => 'เชื่อมต่อฐานข้อมูลไม่ได้',
    ];
    $title = $titles[$reason] ?? 'เกิดข้อผิดพลาดกับฐานข้อมูล';

    $messages = [
        'missing-env'    => 'ระบบยังไม่พบไฟล์ <code>.env</code> หรือยังไม่ได้กำหนดค่าเชื่อมต่อฐานข้อมูลให้ครบถ้วน',
        'connect-failed' => 'ระบบไม่สามารถติดต่อกับเซิร์ฟเวอร์ฐานข้อมูลได้ในขณะนี้ กรุณาตรวจสอบบริการฐานข้อมูลหรือค่าการเชื่อมต่อ',
    ];
    $messageHtml = $messages[$reason] ?? 'เกิดข้อผิดพลาดในการเชื่อมต่อฐานข้อมูล';

    $steps = $isMissingEnv
        ? [
            'คัดลอกไฟล์ต้นแบบ <code>.env.example</code> ที่โฟลเดอร์หลักของโปรเจกต์เป็นไฟล์ <code>.env</code>',
            'กำหนดค่า <code>DB_HOST</code>, <code>DB_PORT</code>, <code>DB_NAME</code>, <code>DB_USER</code> และ <code>DB_PASS</code> ให้ตรงกับเซิร์ฟเวอร์',
            'จำกัดสิทธิ์อ่านไฟล์บนเซิร์ฟเวอร์ Linux ด้วยคำสั่ง <code>chmod 640 .env</code> เพื่อความปลอดภัย',
            'กดปุ่ม <strong class="eb-os-tag">ไปหน้าติดตั้ง</strong> ด้านล่างเพื่อตรวจสอบสภาพแวดล้อมและติดตั้งโครงสร้างตาราง',
        ]
        : [
            'ตรวจสอบค่า <code>DB_HOST</code>, <code>DB_PORT</code>, <code>DB_NAME</code>, <code>DB_USER</code>, <code>DB_PASS</code> ในไฟล์ <code>.env</code> ให้ถูกต้อง',
            'ตรวจสอบบริการ MySQL / MariaDB — <span class="eb-os-tag">XAMPP (Windows):</span> เปิด MySQL ใน Control Panel &middot; <span class="eb-os-tag">Linux:</span> <code>systemctl status mariadb</code>',
            'ตรวจสอบสิทธิ์ผู้ใช้ฐานข้อมูล ชื่อฐานข้อมูล และ Firewall / เครือข่ายพอร์ต <code>3306</code>',
            'ดูบันทึกข้อผิดพลาด — <span class="eb-os-tag">XAMPP:</span> <code>xampp/apache/logs/error.log</code> &middot; <span class="eb-os-tag">Linux:</span> <code>/var/log/apache2/error.log</code>',
        ];

    $pubBase   = resolveStandalonePublicBase();
    $setupHref = $pubBase . 'setup';

    $refreshSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<polyline points="23 4 23 10 17 10"></polyline>'
        . '<path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path>'
        . '</svg>';
    $setupSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<circle cx="12" cy="12" r="3"></circle>'
        . '<path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>'
        . '</svg>';

    renderStandaloneSystemPage([
        'http_code'    => 503,
        'retry_after'  => 60,
        'tone'         => $isMissingEnv ? 'warn' : 'danger',
        'eyebrow'      => $eyebrow,
        'title'        => $title,
        'message_html' => $messageHtml,
        'check_title'  => 'วิธีตรวจสอบสำหรับผู้ดูแลระบบ',
        'steps_html'   => $steps,
        'detail_text'  => ($isDebug && $detail !== '') ? $detail : '',
        'status_tag'   => 'HTTP 503',
        'actions'      => [
            [
                'label'   => 'ลองใหม่',
                'variant' => 'primary',
                'onclick' => 'location.reload()',
                'svg'     => $refreshSvg,
            ],
            [
                'label'   => 'ไปหน้าติดตั้ง',
                'variant' => 'ghost',
                'href'    => $setupHref,
                'svg'     => $setupSvg,
            ],
        ],
    ]);
}

/**
 * อ่าน config ฐานข้อมูลจาก .env เท่านั้น (.env เป็น single source of truth)
 *
 * NOTE: เคยมี override จาก settings table — ถูกลบออกเพราะทำให้เกิด bug
 * (ค่าใน settings table ผิดจะทำให้ระบบ connect ไม่ได้แม้ .env ถูก)
 */
function getDatabaseConfig(): array
{
    $base = [
        'host'     => env('DB_HOST', '127.0.0.1'),
        'port'     => env('DB_PORT', '3306'),
        'username' => env('DB_USER', ''),
        'password' => env('DB_PASS', ''),
        'dbname'   => env('DB_NAME', ''),
    ];

    if (empty($base['host']) || empty($base['username']) || empty($base['dbname'])) {
        return [];
    }
    return $base;
}

function connectToDatabase(): ?PDO
{
    $current_page     = basename($_SERVER['PHP_SELF'] ?? '');
    $is_settings_page = ($current_page === 'settings.php');
    $is_setup_page    = ($current_page === 'setup.php');

    $config = getDatabaseConfig();

    if (empty($config) || empty($config['host'])) {
        // settings/setup ต้องการเข้าได้แม้ DB ยังไม่พร้อม -> throw ให้ caller จัดการ
        if ($is_settings_page || $is_setup_page) {
            throw new Exception(".env ยังไม่ได้ตั้งค่า DB credentials");
        }
        showDatabaseError('missing-env');
    }

    try {
        $pdo = new PDO(
            "mysql:host={$config['host']};port={$config['port']};dbname={$config['dbname']};charset=utf8mb4",
            $config['username'],
            $config['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]
        );

        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        return $pdo;
    } catch (PDOException $e) {
        error_log("DB connection error: " . $e->getMessage());
        if ($is_settings_page || $is_setup_page) {
            throw new Exception("การเชื่อมต่อฐานข้อมูลล้มเหลว: " . $e->getMessage());
        }
        showDatabaseError('connect-failed', $e->getMessage());
    }
    return null;
}

try {
    $pdo = connectToDatabase();
} catch (Exception $e) {
    // เกิดที่หน้า settings/setup เท่านั้น — caller มี handler ของตัวเอง
    $current_page = basename($_SERVER['PHP_SELF'] ?? '');
    if ($current_page !== 'settings.php' && $current_page !== 'setup.php') {
        showDatabaseError('connect-failed', $e->getMessage());
    }
}
