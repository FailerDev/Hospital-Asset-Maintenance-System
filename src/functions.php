<?php
// includes/functions.php - ฟังก์ชันช่วยเหลือต่างๆ

// ตรวจสอบว่าฟังก์ชันถูกประกาศแล้วหรือยัง
if (!function_exists('getSetting')) {

// ฟังก์ชันดึงค่าตั้งค่า
function getSetting($key, $default = '') {
    global $pdo;
    
    // ตรวจสอบการเชื่อมต่อก่อน
    if (!$pdo) {
        error_log("Database connection not available in getSetting for key: {$key}");
        return $default;
    }
    
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? $result['setting_value'] : $default;
    } catch (PDOException $e) {
        error_log("Error getting setting {$key}: " . $e->getMessage());
        return $default;
    }
}

// ฟังก์ชันบันทึกค่าตั้งค่า
function saveSetting($key, $value) {
    global $pdo;
    
    // ตรวจสอบการเชื่อมต่อก่อน
    if (!$pdo) {
        error_log("Database connection not available in saveSetting for key: {$key}");
        return false;
    }
    
    try {
        $stmt = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) 
                              ON DUPLICATE KEY UPDATE setting_value = ?, updated_at = NOW()");
        return $stmt->execute([$key, $value, $value]);
    } catch (PDOException $e) {
        error_log("Error saving setting {$key}: " . $e->getMessage());
        return false;
    }
}

// ฟังก์ชันสำหรับการจัดการ error
function handleError($error, $context = '') {
    error_log("Error" . ($context ? " in {$context}: " : ": ") . $error);
    
    // สามารถเพิ่มการบันทึก error ลง database หรือส่ง notification ได้ที่นี่
    if (function_exists('sendErrorNotification')) {
        sendErrorNotification($error, $context);
    }
}

// =============================================================================
// Asset (ครุภัณฑ์ทุกประเภท) helpers
// =============================================================================

// รายการ category ที่ระบบรองรับ (slug -> label ภาษาไทย — ตรงกับ DB/seeds/pm_master.sql)
function assetCategories() {
    return [
        'computer'         => 'ครุภัณฑ์คอมพิวเตอร์',
        'office'           => 'ครุภัณฑ์สำนักงาน',
        'vehicle'          => 'ครุภัณฑ์ยานพาหนะและขนส่ง',
        'medical'          => 'ครุภัณฑ์การแพทย์',
        'durable'          => 'ครุภัณฑ์งานบ้านทั่วไป',
        'structure'        => 'ครุภัณฑ์โรงงาน',
        'construction'     => 'ครุภัณฑ์ก่อสร้าง',
        'agriculture'      => 'ครุภัณฑ์การเกษตร',
        'electrical_radio' => 'ครุภัณฑ์ไฟฟ้าและวิทยุ',
        'kitchen'          => 'ครุภัณฑ์เครื่องครัว',
        'advertising'      => 'ครุภัณฑ์โฆษณาและเผยแพร่',
        'other'            => 'ครุภัณฑ์อื่น ๆ',
    ];
}

// Meta สำหรับแสดงผล category (color/icon/label) — ใช้กับ badge + filter tabs
function assetCategoryMeta($category) {
    $map = [
        'computer'         => ['color' => 'indigo',  'label' => 'ครุภัณฑ์คอมพิวเตอร์',         'icon' => 'fa-display'],
        'office'           => ['color' => 'slate',   'label' => 'ครุภัณฑ์สำนักงาน',            'icon' => 'fa-briefcase'],
        'vehicle'          => ['color' => 'sky',     'label' => 'ครุภัณฑ์ยานพาหนะและขนส่ง',     'icon' => 'fa-truck'],
        'medical'          => ['color' => 'rose',    'label' => 'ครุภัณฑ์การแพทย์',            'icon' => 'fa-stethoscope'],
        'durable'          => ['color' => 'amber',   'label' => 'ครุภัณฑ์งานบ้านทั่วไป',        'icon' => 'fa-cube'],
        'structure'        => ['color' => 'zinc',    'label' => 'ครุภัณฑ์โรงงาน',              'icon' => 'fa-building'],
        'construction'     => ['color' => 'orange',  'label' => 'ครุภัณฑ์ก่อสร้าง',            'icon' => 'fa-hammer'],
        'agriculture'      => ['color' => 'emerald', 'label' => 'ครุภัณฑ์การเกษตร',            'icon' => 'fa-tractor'],
        'electrical_radio' => ['color' => 'blue',    'label' => 'ครุภัณฑ์ไฟฟ้าและวิทยุ',        'icon' => 'fa-tower-broadcast'],
        'kitchen'          => ['color' => 'pink',    'label' => 'ครุภัณฑ์เครื่องครัว',          'icon' => 'fa-utensils'],
        'advertising'      => ['color' => 'violet',  'label' => 'ครุภัณฑ์โฆษณาและเผยแพร่',       'icon' => 'fa-bullhorn'],
        'other'            => ['color' => 'gray',    'label' => 'ครุภัณฑ์อื่น ๆ',               'icon' => 'fa-box'],
    ];
    return $map[$category] ?? ['color' => 'slate', 'label' => $category, 'icon' => 'fa-box'];
}

// Whitelist สถานะของครุภัณฑ์
function assetStatuses() {
    return ['ใช้งานได้', 'ส่งซ่อม', 'ชำรุด', 'จำหน่าย'];
}

// =============================================================================
// Detect public base URL (สำหรับสร้าง absolute URL — QR code, notifications)
//   priority:
//     1. ทำงานบน CLI → คืน '' (caller ใช้ APP_URL fallback)
//     2. รองรับ reverse proxy: X-Forwarded-Proto / X-Forwarded-Host
//     3. fallback: HTTPS + HTTP_HOST + SCRIPT_NAME prefix
// =============================================================================
// ตรวจว่า request มาจาก reverse proxy ที่เชื่อถือได้หรือไม่ (กำหนดผ่าน TRUSTED_PROXIES ใน .env)
// =============================================================================
function _isTrustedProxy(): bool {
    $remoteAddr = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remoteAddr === '') return false;
    $raw = function_exists('env') ? (string)env('TRUSTED_PROXIES', '') : '';
    if ($raw === '') return false;
    $trusted = array_values(array_filter(array_map('trim', explode(',', $raw))));
    return in_array($remoteAddr, $trusted, true);
}

// =============================================================================
// ป้องกัน CSV Formula Injection (Excel/Calc) — เติม ' นำหน้าเซลล์ที่ขึ้นต้นด้วย = + - @ \t \r
// =============================================================================
function csvSafeCell($value): string {
    $str = (string)$value;
    if ($str !== '' && (in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true) || preg_match('/^[\s\x00-\x1F]+[=+\-@]/', $str))) {
        return "'" . $str;
    }
    return $str;
}

// =============================================================================
// ตรวจว่า URL เป็น HTTPS ภายนอกที่ปลอดภัย (ป้องกัน SSRF ไปยัง loopback/private/link-local/metadata)
// =============================================================================
function validateSafeExternalHttpsUrl(string $url): array {
    $url = trim($url);
    if ($url === '') {
        return ['ok' => false, 'message' => 'URL ว่างเปล่า'];
    }
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return ['ok' => false, 'message' => 'รูปแบบ URL ไม่ถูกต้อง'];
    }
    if (strtolower($parts['scheme']) !== 'https') {
        return ['ok' => false, 'message' => 'อนุญาตเฉพาะ URL ที่ขึ้นต้นด้วย https:// เท่านั้น'];
    }
    $host = strtolower(trim($parts['host'], '[]'));
    if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
        return ['ok' => false, 'message' => 'ไม่อนุญาตให้เชื่อมต่อโฮสต์ภายใน'];
    }
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
        $resolved = @gethostbynamel($host);
        if (is_array($resolved)) {
            $ips = array_merge($ips, $resolved);
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (!empty($rec['ipv6'])) $ips[] = $rec['ipv6'];
                }
            }
        }
    }
    if (empty($ips)) {
        return ['ok' => false, 'message' => 'ไม่สามารถแปลงชื่อโดเมนของ URL ได้'];
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return ['ok' => false, 'message' => 'ไม่อนุญาตให้เชื่อมต่อ IP ภายในหรือเครือข่ายสงวน (SSRF protection)'];
        }
    }
    return ['ok' => true, 'message' => ''];
}

// =============================================================================
// Detect public base URL (สำหรับสร้าง absolute URL — QR code, notifications)
//   priority:
//     1. APP_URL (จาก .env หากไม่ใช่ค่าตัวอย่าง example.com) หรือ system_url (จาก settings)
//     2. CLI หรือไม่มี Host header → คืน ''
//     3. HTTPS + validated HTTP_HOST (+ X-Forwarded-* เฉพาะเมื่อมาจาก TRUSTED_PROXIES)
// =============================================================================
function detectBaseUrl() {
    // 1. ใช้ค่าที่ตั้งไว้อย่างเป็นทางการก่อน (กัน Host header injection)
    $candidates = [];
    if (function_exists('env')) {
        $appUrl = trim((string)env('APP_URL', ''));
        if ($appUrl !== '' && stripos($appUrl, 'example.com') === false) {
            $candidates[] = $appUrl;
        }
    }
    $sysUrl = trim((string)getSetting('system_url', ''));
    if ($sysUrl !== '' && stripos($sysUrl, 'example.com') === false) {
        $candidates[] = $sysUrl;
    }
    foreach ($candidates as $cand) {
        $p = parse_url($cand);
        if ($p && !empty($p['scheme']) && in_array(strtolower($p['scheme']), ['http', 'https'], true) && !empty($p['host'])) {
            return rtrim($cand, '/');
        }
    }

    // 2. CLI หรือไม่มี Host header → return empty
    $trustedProxy = _isTrustedProxy();
    $rawHost = ($trustedProxy && !empty($_SERVER['HTTP_X_FORWARDED_HOST']))
        ? $_SERVER['HTTP_X_FORWARDED_HOST']
        : ($_SERVER['HTTP_HOST'] ?? '');
    if (empty($rawHost)) {
        return '';
    }

    // Scheme
    $scheme = 'http';
    if ($trustedProxy && !empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        $proto = strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
        if (in_array($proto, ['http', 'https'], true)) {
            $scheme = $proto;
        }
    } elseif (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') {
        $scheme = 'https';
    } elseif (($_SERVER['SERVER_PORT'] ?? '') == 443) {
        $scheme = 'https';
    }

    // Host validation (กัน Host header injection)
    $host = trim(explode(',', $rawHost)[0]);
    if (!preg_match('/^[a-zA-Z0-9.\-]+(:\d{1,5})?$/', $host)) {
        return '';
    }

    // Path prefix
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
    $prefix = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
    if ($prefix === '/' || $prefix === '.') $prefix = '';

    return $scheme . '://' . $host . $prefix;
}

// =============================================================================
// คืน IP ของ client จริง — อ่าน REMOTE_ADDR เป็นค่าหลัก
// เชื่อถือ X-Forwarded-For เฉพาะเมื่อ REMOTE_ADDR อยู่ใน TRUSTED_PROXIES (.env) เท่านั้น
// เพื่อป้องกันการปลอม header ข้าม login rate-limit และปลอม IP ใน audit log
// =============================================================================
function getClientIp() {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (_isTrustedProxy() && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $forwarded = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($forwarded, FILTER_VALIDATE_IP)) {
            return substr($forwarded, 0, 45);
        }
    }
    return substr(trim($remote), 0, 45);
}

// =============================================================================
// Audit log — บันทึก action สำคัญในระบบ (silent: ไม่ throw error)
// =============================================================================
function logAudit($action, $entity_type = null, $entity_id = null, $description = null) {
    global $pdo;
    if (!$pdo) return;
    try {
        $ip = getClientIp();
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : null;
        $stmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, username, action, entity_type, entity_id, description, ip, user_agent)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $_SESSION['user_id'] ?? null,
            $_SESSION['username'] ?? null,
            $action,
            $entity_type,
            $entity_id !== null ? (int)$entity_id : null,
            $description,
            $ip,
            $ua,
        ]);
    } catch (Throwable $e) {
        error_log("logAudit failed: " . $e->getMessage());
    }
}

// =============================================================================
// Department helpers (canonical lookup จากตาราง departments)
// =============================================================================

// ดึง departments ที่เปิดใช้งาน (สำหรับ dropdown) — caching ในระดับ request
function getActiveDepartments() {
    static $cache = null;
    if ($cache !== null) return $cache;
    global $pdo;
    if (!$pdo) return $cache = [];
    $rows = $pdo->query("SELECT id, name FROM departments WHERE active = 1 ORDER BY sort_order, name")->fetchAll(PDO::FETCH_ASSOC);
    return $cache = $rows;
}

// ดึงชื่อแผนกจาก id — fallback คืน null ถ้าไม่พบ
function getDepartmentNameById($id) {
    if (!$id) return null;
    foreach (getActiveDepartments() as $d) {
        if ((int)$d['id'] === (int)$id) return $d['name'];
    }
    // เผื่อ inactive — query ตรง
    global $pdo;
    $st = $pdo->prepare("SELECT name FROM departments WHERE id = ?");
    $st->execute([(int)$id]);
    $name = $st->fetchColumn();
    return $name !== false ? $name : null;
}

// validate department_id ว่ามีอยู่จริง + active — คืน int หรือ null
function validateDepartmentId($id) {
    $id = (int)$id;
    if ($id <= 0) return null;
    foreach (getActiveDepartments() as $d) {
        if ((int)$d['id'] === $id) return $id;
    }
    return null;
}

// Meta สำหรับ status badge ของครุภัณฑ์
function assetStatusMeta($status) {
    $map = [
        'ใช้งานได้' => ['color' => 'emerald', 'label' => 'ใช้งานได้', 'icon' => 'fa-circle-check'],
        'ส่งซ่อม'   => ['color' => 'amber',   'label' => 'ส่งซ่อม',   'icon' => 'fa-screwdriver-wrench'],
        'ชำรุด'    => ['color' => 'rose',    'label' => 'ชำรุด',    'icon' => 'fa-triangle-exclamation'],
        'จำหน่าย'  => ['color' => 'slate',   'label' => 'จำหน่าย',  'icon' => 'fa-box-archive'],
    ];
    return $map[$status] ?? ['color' => 'slate', 'label' => $status, 'icon' => 'fa-circle-question'];
}

// คืนชื่อ child table ของ spec ตาม category — null ถ้า category นั้นไม่มี spec table
// มี spec table แค่ 3 ประเภท: computer, medical, vehicle (อื่นๆ ใช้ common fields เท่านั้น)
function assetSpecsTable($category) {
    $map = [
        'computer' => 'computer_specs',
        'medical'  => 'medical_specs',
        'vehicle'  => 'vehicle_specs',
    ];
    return $map[$category] ?? null;
}

// คืน schema ของ spec fields ต่อ category (สำหรับ render form แบบ dynamic + validate)
// แต่ละ field: ['name' => col, 'label' => Thai label, 'type' => text|number|date|select, 'options' => [], 'placeholder' => '']
function assetSpecFields($category) {
    switch ($category) {
        case 'computer':
            return [
                ['name' => 'computer_type', 'label' => 'ประเภท', 'type' => 'select',
                 'options' => ['Desktop','Notebook','All-in-One','Tablet','Server','Workstation','Printer','Monitor','Scanner','UPS','Network','อื่นๆ']],
                ['name' => 'cpu',         'label' => 'CPU',                'type' => 'text', 'placeholder' => 'Intel Core i5-10500'],
                ['name' => 'ram',         'label' => 'RAM',                'type' => 'text', 'placeholder' => '8 GB DDR4'],
                ['name' => 'hdd',         'label' => 'HDD/SSD',            'type' => 'text', 'placeholder' => '256 GB SSD'],
                ['name' => 'os',          'label' => 'ระบบปฏิบัติการ',     'type' => 'text', 'placeholder' => 'Windows 10 Pro'],
                ['name' => 'vga',         'label' => 'การ์ดจอ (VGA)',      'type' => 'text', 'placeholder' => 'Intel UHD 630'],
                ['name' => 'monitor',     'label' => 'หน้าจอ',             'type' => 'text', 'placeholder' => 'Dell 24"'],
                ['name' => 'peripheral',  'label' => 'อุปกรณ์ต่อพ่วง',     'type' => 'text', 'placeholder' => 'Keyboard, Mouse'],
            ];
        case 'medical':
            return [
                ['name' => 'device_type',      'label' => 'ประเภทเครื่องมือ', 'type' => 'text', 'placeholder' => 'เตียงตรวจ, ECG, Infusion pump ...'],
                ['name' => 'brand',            'label' => 'ยี่ห้อ',             'type' => 'text'],
                ['name' => 'model_number',     'label' => 'หมายเลขรุ่น',       'type' => 'text'],
                ['name' => 'manufacturer',     'label' => 'ผู้ผลิต',            'type' => 'text'],
                ['name' => 'calibration_date', 'label' => 'วันสอบเทียบล่าสุด', 'type' => 'date'],
                ['name' => 'next_calibration', 'label' => 'วันสอบเทียบครั้งถัดไป','type' => 'date'],
            ];
        case 'vehicle':
            return [
                ['name' => 'vehicle_type',      'label' => 'ประเภท',         'type' => 'text', 'placeholder' => 'รถพยาบาล, จักรยานยนต์, เตียงเข็น ...'],
                ['name' => 'license_plate',    'label' => 'ทะเบียน',         'type' => 'text', 'placeholder' => 'นข 1234 นครราชสีมา'],
                ['name' => 'brand',            'label' => 'ยี่ห้อ',            'type' => 'text', 'placeholder' => 'Toyota, Isuzu ...'],
                ['name' => 'model',            'label' => 'รุ่น',              'type' => 'text'],
                ['name' => 'year',             'label' => 'ปี (ค.ศ.)',         'type' => 'number'],
                ['name' => 'fuel_type',        'label' => 'เชื้อเพลิง',         'type' => 'select', 'options' => ['ดีเซล','เบนซิน','LPG','NGV','ไฟฟ้า','ไฮบริด','-']],
                ['name' => 'mileage',          'label' => 'เลขไมล์ (km)',     'type' => 'number'],
                ['name' => 'last_service_date','label' => 'วันที่ตรวจสภาพล่าสุด','type' => 'date'],
            ];
        case 'other':
        default:
            return [];
    }
}

// ดึงข้อมูล asset + spec ของ category นั้น (LEFT JOIN child table) — return null ถ้าไม่พบ
function getAssetWithSpecs(PDO $pdo, $id) {
    $stmt = $pdo->prepare("SELECT * FROM assets WHERE id = ? LIMIT 1");
    $stmt->execute([(int)$id]);
    $asset = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$asset) return null;

    $specTable = assetSpecsTable($asset['category']);
    if ($specTable) {
        $sstmt = $pdo->prepare("SELECT * FROM `{$specTable}` WHERE asset_id = ? LIMIT 1");
        $sstmt->execute([(int)$id]);
        $spec = $sstmt->fetch(PDO::FETCH_ASSOC);
        if ($spec) {
            unset($spec['asset_id']);
            $asset = array_merge($asset, $spec);
        }
    }
    return $asset;
}

// บันทึก asset + spec แบบ atomic (ใช้ transaction) — $isEdit=true หมายถึง update
// $data ต้องมี: asset_code, name, category, location, responsible_person, status,
//              fiscal_year, received_date, quantity, price, notes
//              + spec fields ตาม category (cpu, ram, ฯลฯ)
// คืน asset id ของแถวที่บันทึก
function saveAssetWithSpecs(PDO $pdo, array $data, $isEdit = false, $assetId = null) {
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $catSlug = (string)($data['category'] ?? 'other');
        $catRow = null;
        try {
            $catSt = $pdo->prepare("SELECT id, default_life_years, default_salvage_rate FROM asset_categories WHERE code = ? LIMIT 1");
            $catSt->execute([$catSlug]);
            $catRow = $catSt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $catRow = null;
        }

        $existingRow = null;
        if ($isEdit && $assetId) {
            $exSt = $pdo->prepare("SELECT * FROM assets WHERE id = ? LIMIT 1");
            $exSt->execute([(int)$assetId]);
            $existingRow = $exSt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        $qty = isset($data['quantity']) && (int)$data['quantity'] > 0 ? (int)$data['quantity'] : (int)($existingRow['quantity'] ?? 1);
        $price = ($data['price'] !== null && $data['price'] !== '') ? round((float)$data['price'], 2) : null;
        $unitPrice = isset($data['unit_price']) && $data['unit_price'] !== '' && $data['unit_price'] !== null
            ? round((float)$data['unit_price'], 2)
            : ($price !== null ? round($price / max(1, $qty), 2) : null);

        $categoryId = !empty($data['category_id'])
            ? (int)$data['category_id']
            : (!empty($existingRow['category_id']) ? (int)$existingRow['category_id'] : ($catRow ? (int)$catRow['id'] : null));

        $assetClass = !empty($data['asset_class'])
            ? (string)$data['asset_class']
            : (($unitPrice !== null && $unitPrice > 0 && $unitPrice < 10000.0) ? 'low_value' : ($existingRow['asset_class'] ?? 'capital'));

        if (array_key_exists('life_years', $data) && $data['life_years'] !== null && $data['life_years'] !== '') {
            $lifeYears = max(0, (int)$data['life_years']);
        } elseif ($isEdit && $existingRow !== null && (int)($existingRow['life_years'] ?? 0) > 0) {
            $lifeYears = (int)$existingRow['life_years'];
        } elseif ($assetClass === 'low_value') {
            $lifeYears = 0;
        } else {
            $lifeYears = $catRow ? (int)$catRow['default_life_years'] : 5;
        }

        if (array_key_exists('salvage_value', $data) && $data['salvage_value'] !== null && $data['salvage_value'] !== '') {
            $salvageVal = round(max(0.0, (float)$data['salvage_value']), 2);
        } elseif ($isEdit && $existingRow !== null && (float)($existingRow['salvage_value'] ?? 0) > 0) {
            $salvageVal = round((float)$existingRow['salvage_value'], 2);
        } elseif ($assetClass === 'low_value' || $lifeYears === 0) {
            $salvageVal = 0.00;
        } else {
            $rate = $catRow ? (float)$catRow['default_salvage_rate'] : 0.0;
            $salvageVal = ($rate > 0 && $price !== null && $price > 0) ? round($price * $rate / 100.0, 2) : 1.00;
        }

        $fyBe = !empty($data['fiscal_year']) ? (int)$data['fiscal_year'] : null;
        if ($fyBe === null && !empty($data['received_date'])) {
            $ts = strtotime((string)$data['received_date']);
            if ($ts) {
                $yBe = (int)date('Y', $ts) + 543;
                $fyBe = ((int)date('n', $ts) >= 10) ? ($yBe + 1) : $yBe;
            }
        }
        $fyId = !empty($data['fiscal_year_id']) ? (int)$data['fiscal_year_id'] : ($existingRow['fiscal_year_id'] ?? null);
        if (!$fyId && $fyBe) {
            try {
                $fySt = $pdo->prepare("SELECT id FROM fiscal_years WHERE year_be = ? LIMIT 1");
                $fySt->execute([$fyBe]);
                $foundFy = $fySt->fetchColumn();
                if ($foundFy !== false) {
                    $fyId = (int)$foundFy;
                }
            } catch (Throwable $e) { /* ignore */ }
        }

        $syncBrand = isset($data['brand']) && trim((string)$data['brand']) !== ''
            ? trim((string)$data['brand'])
            : ($existingRow['brand'] ?? null);
        $syncModel = isset($data['model']) && trim((string)$data['model']) !== ''
            ? trim((string)$data['model'])
            : (isset($data['model_number']) && trim((string)$data['model_number']) !== ''
                ? trim((string)$data['model_number'])
                : ($existingRow['model'] ?? null));

        $assetCols = [
            'asset_code','name','category','location','responsible_person','department_id',
            'status','fiscal_year','fiscal_year_id','received_date','quantity','price',
            'category_id','life_years','salvage_value','brand','model','notes',
        ];
        $extraOptional = ['unit_price','asset_class','risk_level','serial_number','warranty_expiry','funding_source_id','acquisition_type','custodian_user_id','vendor_id','contract_id'];
        try {
            $hasUnitPrice = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets' AND COLUMN_NAME = 'unit_price'")->fetchColumn() > 0;
        } catch (Throwable $e) {
            $hasUnitPrice = false;
        }

        $assetVals = [
            'asset_code'         => $data['asset_code'] ?? null,
            'name'               => $data['name'] ?? '',
            'category'           => $catSlug,
            'location'           => $data['location'] ?? null,
            'responsible_person' => $data['responsible_person'] ?? '',
            'department_id'      => $data['department_id'] ?? null,
            'status'             => $data['status'] ?? 'ใช้งานได้',
            'fiscal_year'        => $fyBe,
            'fiscal_year_id'     => $fyId,
            'received_date'      => $data['received_date'] ?? null,
            'quantity'           => $qty,
            'price'              => $price,
            'category_id'        => $categoryId,
            'life_years'         => $lifeYears,
            'salvage_value'      => $salvageVal,
            'brand'              => $syncBrand,
            'model'              => $syncModel,
            'notes'              => $data['notes'] ?? null,
        ];

        if ($hasUnitPrice) {
            $assetCols[] = 'unit_price';
            $assetVals['unit_price'] = $unitPrice;
            $assetCols[] = 'asset_class';
            $assetVals['asset_class'] = $assetClass;
            foreach (['risk_level','serial_number','warranty_expiry','funding_source_id','acquisition_type','custodian_user_id','vendor_id','contract_id'] as $optCol) {
                if (array_key_exists($optCol, $data)) {
                    $assetCols[] = $optCol;
                    $assetVals[$optCol] = ($data[$optCol] === '') ? null : $data[$optCol];
                }
            }
        }

        if ($isEdit && $assetId) {
            $set = implode(', ', array_map(fn($c) => "`$c` = ?", $assetCols));
            $stmt = $pdo->prepare("UPDATE assets SET $set WHERE id = ?");
            $stmt->execute(array_merge(array_values($assetVals), [(int)$assetId]));
            $resultId = (int)$assetId;
        } else {
            $cols = implode(', ', array_map(fn($c) => "`$c`", $assetCols));
            $placeholders = implode(', ', array_fill(0, count($assetCols), '?'));
            $stmt = $pdo->prepare("INSERT INTO assets ($cols) VALUES ($placeholders)");
            $stmt->execute(array_values($assetVals));
            $resultId = (int)$pdo->lastInsertId();
        }

        $specTable = assetSpecsTable($catSlug);
        if ($specTable) {
            $specFields = array_map(fn($f) => $f['name'], assetSpecFields($catSlug));
            $specVals = [];
            foreach ($specFields as $f) {
                $v = $data[$f] ?? null;
                if (($v === null || $v === '') && $f === 'brand' && $syncBrand !== null) {
                    $v = $syncBrand;
                }
                if (($v === null || $v === '') && ($f === 'model' || $f === 'model_number') && $syncModel !== null) {
                    $v = $syncModel;
                }
                if ($v === '') $v = null;
                $specVals[$f] = $v;
            }
            if ($isEdit) {
                $pdo->prepare("DELETE FROM `{$specTable}` WHERE asset_id = ?")->execute([$resultId]);
            }
            $cols = '`asset_id`, ' . implode(', ', array_map(fn($c) => "`$c`", $specFields));
            $placeholders = '?, ' . implode(', ', array_fill(0, count($specFields), '?'));
            $sstmt = $pdo->prepare("INSERT INTO `{$specTable}` ($cols) VALUES ($placeholders)");
            $sstmt->execute(array_merge([$resultId], array_values($specVals)));
        }

        if ($owns) {
            $pdo->commit();
        }
        return $resultId;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// แปลงวันที่รูปแบบ พ.ศ. หรือ ค.ศ. (วว-ดด-ปปปป, วว/ดด/ปปปป, yyyy-mm-dd) -> ค.ศ. (yyyy-mm-dd) พร้อมตรวจ checkdate()
function thaiDateToMysql($d) {
    if ($d === null) return null;
    $d = trim((string)$d);
    if ($d === '') return null;
    $p = preg_split('/[-\/]/', $d);
    if (count($p) !== 3 || !ctype_digit($p[0]) || !ctype_digit($p[1]) || !ctype_digit($p[2])) {
        return null;
    }
    if (strlen($p[0]) === 4) {
        $y = (int)$p[0];
        $m = (int)$p[1];
        $day = (int)$p[2];
    } else {
        $day = (int)$p[0];
        $m = (int)$p[1];
        $y = (int)$p[2];
    }
    if ($y > 2400) {
        $y -= 543;
    }
    if ($y < 1900 || $y > 2200 || !checkdate($m, $day, $y)) {
        return null;
    }
    return sprintf('%04d-%02d-%02d', $y, $m, $day);
}

// CSV import: parse rows ตาม category + insert ผ่าน saveAssetWithSpecs (skip ถ้า asset_code ซ้ำ)
// คืน ['imported' => int, 'skipped' => int, 'errors' => [string], 'total' => int]
function importAssetsFromCSV(PDO $pdo, string $filePath, string $category): array {
    $result = ['imported' => 0, 'skipped' => 0, 'errors' => [], 'total' => 0];

    if (!array_key_exists($category, assetCategories())) {
        $result['errors'][] = 'ประเภทครุภัณฑ์ไม่ถูกต้อง';
        return $result;
    }

    $handle = @fopen($filePath, 'r');
    if ($handle === false) {
        $result['errors'][] = 'ไม่สามารถเปิดไฟล์ CSV ได้';
        return $result;
    }

    // ลำดับ column ใน CSV: common 12 ตัว + spec fields ตาม category (สอดคล้องกับ download_template.php)
    // common: 0=asset_code, 1=name, 2=category, 3=location, 4=department, 5=responsible_person,
    //         6=status, 7=fiscal_year, 8=received_date, 9=quantity, 10=price, 11=notes
    $specFields = array_map(fn($f) => $f['name'], assetSpecFields($category));
    $commonCount = 12;

    // สร้าง lookup map: ชื่อแผนก → id (รวมทุก department ไม่จำกัด active เพื่อรองรับ legacy)
    $deptMap = [];
    foreach ($pdo->query("SELECT id, name FROM departments") as $d) {
        $deptMap[$d['name']] = (int)$d['id'];
    }

    $row = 0;
    while (($cols = fgetcsv($handle, 10000, ',')) !== false) {
        $row++;
        if ($row === 1) continue; // skip header

        // ข้ามแถวว่างทั้งหมด
        $allEmpty = true;
        foreach ($cols as $v) if (trim((string)$v) !== '') { $allEmpty = false; break; }
        if ($allEmpty) continue;

        // ข้ามแถวหมายเหตุ/คำแนะนำในไฟล์ template (ขึ้นต้นด้วย # หรือ "คำแนะนำ")
        $firstCell = ltrim(trim((string)($cols[0] ?? '')), "\xEF\xBB\xBF");
        if (str_starts_with($firstCell, '#') || str_starts_with($firstCell, 'คำแนะนำ')) {
            continue;
        }

        $result['total']++;

        // pad ให้ครบ column ของ template (common 12 + spec)
        $cols = array_pad($cols, $commonCount + count($specFields), '');

        $deptName = trim((string)$cols[4]);
        $rawStatus = trim((string)$cols[6]);
        if ($rawStatus === 'จำหน่าย') {
            $result['skipped']++;
            $result['errors'][] = "แถวที่ $row: ไม่อนุญาตให้นำเข้าครุภัณฑ์ด้วยสถานะ 'จำหน่าย' (ต้องผ่านขั้นตอนจำหน่ายพัสดุ)";
            continue;
        }
        $allowedImportStatuses = ['ใช้งานได้', 'ส่งซ่อม', 'ชำรุด'];

        $data = [
            'asset_code'         => trim($cols[0]) ?: null,
            'name'               => trim($cols[1]),
            'category'           => $category,
            'location'           => trim($cols[3]) ?: null,
            'department_id'      => $deptName !== '' ? ($deptMap[$deptName] ?? null) : null,
            'responsible_person' => trim($cols[5]),
            'status'             => in_array($rawStatus, $allowedImportStatuses, true) ? $rawStatus : 'ใช้งานได้',
            'fiscal_year'        => trim($cols[7]) !== '' ? (int)trim($cols[7]) : null,
            'received_date'      => thaiDateToMysql($cols[8]),
            'quantity'           => trim($cols[9]) !== '' ? max(1, (int)$cols[9]) : 1,
            'price'              => trim($cols[10]) !== '' ? (float)$cols[10] : null,
            'notes'              => trim($cols[11]) ?: null,
        ];

        // spec fields เริ่มต้นจาก index 12
        foreach ($specFields as $i => $field) {
            $val = trim((string)($cols[$commonCount + $i] ?? ''));
            $data[$field] = $val !== '' ? $val : null;
        }

        // validate required
        $missing = [];
        if (empty($data['name']))               $missing[] = 'ชื่อ/รุ่น';
        if (empty($data['responsible_person'])) $missing[] = 'ผู้รับผิดชอบ';
        if ($deptName === '')                   $missing[] = 'แผนก';
        if (!empty($missing)) {
            $result['skipped']++;
            $result['errors'][] = "แถวที่ $row: ขาดข้อมูล (" . implode(', ', $missing) . ")";
            continue;
        }

        // validate department ว่ามีอยู่ในระบบ
        if ($data['department_id'] === null) {
            $result['skipped']++;
            $result['errors'][] = "แถวที่ $row: ไม่พบแผนก \"$deptName\" ในระบบ (ตรวจสอบที่หน้าจัดการแผนก)";
            continue;
        }

        // skip ถ้า asset_code ซ้ำ
        if (!empty($data['asset_code'])) {
            $check = $pdo->prepare("SELECT COUNT(*) FROM assets WHERE asset_code = ? AND deleted_at IS NULL");
            $check->execute([$data['asset_code']]);
            if ((int)$check->fetchColumn() > 0) {
                $result['skipped']++;
                $result['errors'][] = "แถวที่ $row: เลข ครุภัณฑ์ '{$data['asset_code']}' มีอยู่แล้ว";
                continue;
            }
        }

        try {
            saveAssetWithSpecs($pdo, $data, false);
            $result['imported']++;
        } catch (Throwable $e) {
            error_log("CSV import row {$row} error: " . $e->getMessage());
            $result['skipped']++;
            $result['errors'][] = "แถวที่ $row: บันทึกข้อมูลไม่สำเร็จ กรุณาตรวจสอบรูปแบบข้อมูล";
        }
    }

    fclose($handle);
    return $result;
}

// Whitelist สถานะการซ่อมที่ระบบรองรับ — ใช้ทั้งใน UI dropdown และ server-side validation
function repairStatuses(bool $includeExtended = true) {
    $base = ['รอดำเนินการ', 'รับงานแล้ว', 'กำลังซ่อม', 'รออะไหล่', 'ส่งต่อภายนอก', 'รอตรวจรับงาน', 'ซ่อมเสร็จ', 'ซ่อมไม่ได้', 'ยกเลิก'];
    if (!$includeExtended) {
        return ['รอดำเนินการ', 'รับงานแล้ว', 'กำลังซ่อม', 'รออะไหล่', 'ส่งต่อภายนอก', 'ซ่อมเสร็จ'];
    }
    return $base;
}

// Meta สำหรับแสดงสถานะการซ่อม (สี + label + ไอคอน FA6) — ใช้กับ badge/progress ทั่วระบบ
function repairStatusMeta($status) {
    $map = [
        'รอดำเนินการ'  => ['color' => 'amber',   'label' => 'รอดำเนินการ',  'icon' => 'fa-clock'],
        'รับงานแล้ว'   => ['color' => 'sky',     'label' => 'รับงานแล้ว',   'icon' => 'fa-user-check'],
        'กำลังซ่อม'    => ['color' => 'orange',  'label' => 'กำลังซ่อม',    'icon' => 'fa-screwdriver-wrench'],
        'รออะไหล่'     => ['color' => 'violet',  'label' => 'รออะไหล่',     'icon' => 'fa-box-open'],
        'ส่งต่อภายนอก' => ['color' => 'indigo',  'label' => 'ส่งต่อภายนอก', 'icon' => 'fa-truck'],
        'รอตรวจรับงาน' => ['color' => 'sky',     'label' => 'รอตรวจรับงาน', 'icon' => 'fa-clipboard-check'],
        'ซ่อมเสร็จ'    => ['color' => 'emerald', 'label' => 'ซ่อมเสร็จ',    'icon' => 'fa-circle-check'],
        'ซ่อมไม่ได้'   => ['color' => 'rose',    'label' => 'ซ่อมไม่ได้',   'icon' => 'fa-ban'],
        'ยกเลิก'       => ['color' => 'slate',   'label' => 'ยกเลิก',       'icon' => 'fa-xmark'],
    ];
    return $map[$status] ?? ['color' => 'slate', 'label' => $status, 'icon' => 'fa-circle-question'];
}

// Meta สำหรับแสดงระดับความเร่งด่วน
function repairUrgencyMeta($urgency) {
    $map = [
        'ด่วนมาก' => ['color' => 'rose',    'label' => 'ด่วนมาก', 'icon' => 'fa-triangle-exclamation'],
        'ด่วน'    => ['color' => 'amber',   'label' => 'ด่วน',    'icon' => 'fa-circle-exclamation'],
        'ปกติ'    => ['color' => 'emerald', 'label' => 'ปกติ',    'icon' => 'fa-circle-check'],
    ];
    return $map[$urgency] ?? ['color' => 'slate', 'label' => $urgency, 'icon' => 'fa-circle-question'];
}

// ฟังก์ชันสำหรับการจัดรูปแบบวันที่ (พ.ศ. 4 หลัก)
function thaiDate($datetime, $includeTime = true) {
    if ($datetime === null || $datetime === '') return '-';
    $thai_months = [
        'มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน',
        'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม',
        'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'
    ];
    
    $timestamp = strtotime((string)$datetime);
    if (!$timestamp) return (string)$datetime;
    
    $day = date('j', $timestamp);
    $month = $thai_months[date('n', $timestamp) - 1];
    $year = date('Y', $timestamp) + 543;
    $time = date('H:i', $timestamp);
    
    if ($includeTime) {
        return "$day $month $year เวลา $time น.";
    } else {
        return "$day $month $year";
    }
}

// ฟังก์ชันจัดรูปแบบวันที่แบบสั้น
function thaiShortDate($datetime, $includeTime = false) {
    $thai_short_months = [
        'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.',
        'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'
    ];
    
    $timestamp = strtotime($datetime);
    if (!$timestamp) return $datetime;
    
    $day = date('j', $timestamp);
    $month = $thai_short_months[date('n', $timestamp) - 1];
    $year = (date('Y', $timestamp) + 543) % 100;
    $time = date('H:i', $timestamp);
    
    if ($includeTime) {
        return "$day $month '$year $time";
    } else {
        return "$day $month '$year";
    }
}

// ฟังก์ชันตรวจสอบว่าเป็น email ที่ถูกต้องหรือไม่
function isValidEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

// ฟังก์ชันตรวจสอบว่าเป็นเบอร์โทรศัพท์ที่ถูกต้องหรือไม่
function isValidPhone($phone) {
    // รูปแบบเบอร์โทรศัพท์ไทย
    $pattern = '/^0[0-9]{1,2}-?[0-9]{3}-?[0-9]{4}$/';
    return preg_match($pattern, $phone);
}

// ฟังก์ชันสร้างรหัสแบบสุ่ม
function generateRandomString($length = 10) {
    $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $randomString = '';
    
    for ($i = 0; $i < $length; $i++) {
        $randomString .= $characters[rand(0, strlen($characters) - 1)];
    }
    
    return $randomString;
}

// ฟังก์ชันจัดรูปแบบไฟล์ไซส์
function formatFileSize($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    } else {
        return $bytes . ' bytes';
    }
}

} // End of function_exists check for getSetting


// =============================================================================
// MOPH Notify Functions (รูปแบบใหม่ตามตัวอย่างระบบอื่น)
// =============================================================================

if (!function_exists('sendMophNotify')) {

/**
 * ส่ง Payload ดิบไปยัง MOPH Notify API (ใช้ร่วมกันทั้งข้อความ text ธรรมดาและ Flex Message)
 * คืนค่า true เมื่อสำเร็จ, string ข้อความ error เมื่อไม่สำเร็จ
 */
function sendMophNotifyPayload($payloadData, $systemKey = 'knh', $overrideClientId = null, $overrideSecret = null) {
    // 1. ดึงคีย์จากฐานข้อมูลตาม System Key
    $clientKey = $overrideClientId ?? getSetting('moph_client_id');
    $secretKey = $overrideSecret ?? getSetting('moph_secret');

    // ตรวจสอบว่ามีการตั้งค่าหรือไม่
    if (empty($clientKey) || empty($secretKey)) {
        error_log("MOPH Notify ({$systemKey}): Client ID or Secret Key not configured.");
        return "Client ID หรือ Secret Key สำหรับระบบ {$systemKey} ไม่ถูกตั้งค่า";
    }

    // MOPH Notify API URL
    $apiUrl = 'https://morpromt2f.moph.go.th/api/notify/send';
    $payload = json_encode($payloadData, JSON_UNESCAPED_UNICODE);

    // 2. ตั้งค่า cURL
    $ch = curl_init($apiUrl);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);

    // 4. ตั้งค่า HTTP headers ตามรูปแบบใหม่
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'client-key: ' . $clientKey,
        'secret-key: ' . $secretKey,
        'Content-Length: ' . strlen($payload)
    ]);
    
    // 5. ตรวจสอบ SSL ตามมาตรฐาน (production)
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

    // 6. ส่ง request
    $apiResponse = curl_exec($ch);
    $curl_error = curl_error($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($apiResponse === false) {
        error_log("MOPH Notify ({$systemKey}) cURL Error: " . $curl_error);
        return "cURL Error: " . $curl_error;
    }

    $responseData = json_decode($apiResponse, true);

    // 7. วิเคราะห์ผลลัพธ์ (ตามรูปแบบใหม่)
    if ($http_code == 200) {
        // ตรวจสอบทั้งสองรูปแบบการตอบกลับ
        $success = false;
        
        if (isset($responseData['status']) && $responseData['status'] === true) {
            $success = true;
        } elseif (strpos($apiResponse, 'Succesfully') !== false || strpos($apiResponse, 'successfully') !== false) {
            $success = true;
        } elseif (isset($responseData['success']) && $responseData['success'] === true) {
            $success = true;
        }
        
        if ($success) {
            error_log("MOPH Notify ({$systemKey}) sent successfully (HTTP $http_code)");
            return true; // ส่งสำเร็จ
        }
    }
    
    // ถ้าไม่สำเร็จ
    $moph_msg = $responseData['message'] ?? $responseData['error'] ?? $apiResponse;
    error_log("MOPH Notify ({$systemKey}) API Error (HTTP $http_code): " . $moph_msg);
    return "MOPH API Error (HTTP $http_code): " . $moph_msg;
}

/**
 * ส่งการแจ้งเตือนผ่าน MOPH Notify แบบข้อความล้วน (รูปแบบใหม่)
 */
function sendMophNotify($text, $systemKey = 'knh', $overrideClientId = null, $overrideSecret = null) {
    $payloadData = ["messages" => [["type" => "text", "text" => $text]]];
    return sendMophNotifyPayload($payloadData, $systemKey, $overrideClientId, $overrideSecret);
}

/**
 * ฟังก์ชันทดสอบการเชื่อมต่อ MOPH Notify
 */
function testMophNotifyConnection($clientId = null, $secret = null, $systemKey = 'knh') {
    $enableKey = 'enable_line_notifications';
    $enableMoph = getSetting($enableKey);
    
    // ถ้าไม่ได้ส่งค่าทดสอบมา และระบบถูกปิดใช้งาน
    if ($enableMoph !== '1' && $clientId === null) {
        return ['success' => false, 'message' => "MOPH Notify ถูกปิดใช้งาน"];
    }
    
    $systemName = getSetting('hospital_name', 'โรงพยาบาล');
    $department = getSetting('department_name', 'กลุ่มงานสุขภาพดิจิทัล');
    
    $testMessage = "[แจ้งเตือน] ทดสอบการเชื่อมต่อ MOPH Notify สำเร็จ\n\n"
                  . "ระบบ: ระบบจัดการครุภัณฑ์\n"
                  . "เวลาทดสอบ: " . thaiDate(date('Y-m-d H:i:s')) . "\n\n"
                  . "[OK] การตั้งค่า MOPH Notify ทำงานปกติ";
    
    // ใช้ฟังก์ชัน sendMophNotify ใหม่
    $result = sendMophNotify($testMessage, $systemKey, $clientId, $secret);
    
    if ($result === true) {
        return ['success' => true, 'message' => "ส่งข้อความทดสอบไปยัง MOPH Notify สำเร็จ"];
    } else {
        return ['success' => false, 'message' => $result];
    }
}

} // End of function_exists check for sendMophNotify


// =============================================================================
// MOPH Notify — Flex Message Builders สำหรับแจ้งซ่อมครุภัณฑ์ (โทนขาวฟ้าพาสเทล Healthcare)
// =============================================================================

if (!function_exists('mophFlexPastel')) {
function mophFlexPastel($colorName) {
    $map = [
        'sky'     => ['bg' => '#E0F2FE', 'text' => '#0369A1'],
        'amber'   => ['bg' => '#FEF3C7', 'text' => '#B45309'],
        'orange'  => ['bg' => '#FFEDD5', 'text' => '#C2410C'],
        'violet'  => ['bg' => '#EDE9FE', 'text' => '#6D28D9'],
        'indigo'  => ['bg' => '#E0E7FF', 'text' => '#4338CA'],
        'emerald' => ['bg' => '#D1FAE5', 'text' => '#047857'],
        'rose'    => ['bg' => '#FFE4E6', 'text' => '#BE123C'],
        'slate'   => ['bg' => '#F1F5F9', 'text' => '#475569'],
    ];
    return $map[$colorName] ?? $map['slate'];
}
}

if (!function_exists('mophFlexUrgencyMeta')) {
function mophFlexUrgencyMeta($urgency) {
    $meta   = repairUrgencyMeta($urgency);
    $pastel = mophFlexPastel($meta['color']);
    $pastel['label'] = $meta['label'];
    return $pastel;
}
}

if (!function_exists('mophFlexStatusMeta')) {
function mophFlexStatusMeta($status) {
    $meta   = repairStatusMeta($status);
    $pastel = mophFlexPastel($meta['color']);
    $pastel['label'] = $meta['label'];
    return $pastel;
}
}

if (!function_exists('mophFlexInfoRow')) {
function mophFlexInfoRow($icon, $label, $value) {
    $value = trim((string)$value);
    $contents = [];
    if ($icon !== '') {
        $contents[] = ['type' => 'text', 'text' => $icon, 'size' => 'sm', 'flex' => 0];
    }
    $contents[] = ['type' => 'text', 'text' => $label, 'size' => 'xs', 'color' => '#64748B', 'flex' => 2];
    $contents[] = ['type' => 'text', 'text' => $value !== '' ? $value : '-', 'size' => 'xs', 'color' => '#0F172A', 'weight' => 'bold', 'flex' => 4, 'wrap' => true];
    return [
        'type' => 'box', 'layout' => 'baseline', 'spacing' => 'sm',
        'contents' => $contents,
    ];
}
}

if (!function_exists('buildRepairNewFlexPayload')) {
function buildRepairNewFlexPayload($repairData, $acceptUrl) {
    $refNo    = !empty($repairData['doc_no']) ? (string)$repairData['doc_no'] : ('R' . str_pad((string)($repairData['id'] ?? 0), 4, '0', STR_PAD_LEFT));
    $hospital = getSetting('hospital_name', 'โรงพยาบาล');
    $urgency  = mophFlexUrgencyMeta($repairData['urgency'] ?? 'ปกติ');

    $altText = "[แจ้งซ่อมใหม่] {$refNo} | " . ($repairData['model'] ?? '-')
             . " | ความเร่งด่วน: " . ($repairData['urgency'] ?? '-');

    $badges = [
        'type' => 'box', 'layout' => 'horizontal', 'spacing' => 'sm', 'margin' => 'md',
        'contents' => [
            [
                'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#E0F2FE', 'cornerRadius' => 'md',
                'paddingAll' => '8px', 'flex' => 1,
                'contents' => [['type' => 'text', 'text' => $refNo, 'size' => 'xs', 'weight' => 'bold', 'color' => '#0369A1', 'align' => 'center']],
            ],
            [
                'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => $urgency['bg'], 'cornerRadius' => 'md',
                'paddingAll' => '8px', 'flex' => 1,
                'contents' => [['type' => 'text', 'text' => $urgency['label'], 'size' => 'xs', 'weight' => 'bold', 'color' => $urgency['text'], 'align' => 'center']],
            ],
        ],
    ];

    $equipmentRows = [
        mophFlexInfoRow('-', 'อุปกรณ์', $repairData['model'] ?? '-'),
        mophFlexInfoRow('-', 'ประเภท', $repairData['asset_category_label'] ?? '-'),
        mophFlexInfoRow('-', 'เลขครุภัณฑ์', $repairData['serial_number'] ?? '-'),
    ];

    $reporterRows = [
        mophFlexInfoRow('-', 'ผู้แจ้ง', $repairData['staff_name'] ?? '-'),
        mophFlexInfoRow('-', 'แผนก', $repairData['department'] ?? '-'),
        mophFlexInfoRow('-', 'เบอร์ติดต่อ', $repairData['contact_phone'] ?? '-'),
        mophFlexInfoRow('-', 'สถานที่', $repairData['repair_location'] ?? '-'),
    ];

    $problemBox = [
        'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#F0F9FF', 'cornerRadius' => 'md',
        'paddingAll' => '10px', 'margin' => 'md',
        'contents' => [
            ['type' => 'text', 'text' => 'รายละเอียดปัญหา', 'size' => 'xxs', 'weight' => 'bold', 'color' => '#0369A1'],
            ['type' => 'text', 'text' => trim((string)($repairData['problem_description'] ?? '-')) ?: '-', 'size' => 'xs', 'color' => '#334155', 'wrap' => true, 'margin' => 'xs'],
        ],
    ];

    $contents = [
        'type' => 'bubble',
        'size' => 'mega',
        'header' => [
            'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#E0F2FE', 'paddingAll' => '16px',
            'contents' => [
                ['type' => 'text', 'text' => 'แจ้งซ่อมครุภัณฑ์และสถานที่ใหม่', 'weight' => 'bold', 'size' => 'md', 'color' => '#0C4A6E'],
                ['type' => 'text', 'text' => "{$hospital} - " . thaiDate($repairData['created_at'] ?? date('Y-m-d H:i:s')), 'size' => 'xxs', 'color' => '#0369A1', 'margin' => 'xs', 'wrap' => true],
            ],
        ],
        'body' => [
            'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#FFFFFF', 'paddingAll' => '14px',
            'contents' => array_merge(
                [$badges, ['type' => 'separator', 'color' => '#DBEAFE', 'margin' => 'md']],
                [['type' => 'text', 'text' => 'ข้อมูลรายการ', 'size' => 'xxs', 'weight' => 'bold', 'color' => '#0369A1', 'margin' => 'md']],
                [['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'margin' => 'sm', 'contents' => $equipmentRows]],
                [['type' => 'separator', 'color' => '#DBEAFE', 'margin' => 'md']],
                [['type' => 'text', 'text' => 'ผู้แจ้งซ่อม', 'size' => 'xxs', 'weight' => 'bold', 'color' => '#0369A1', 'margin' => 'md']],
                [['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'margin' => 'sm', 'contents' => $reporterRows]],
                [$problemBox]
            ),
        ],
        'footer' => [
            'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#F0F9FF', 'paddingAll' => '12px', 'spacing' => 'xs',
            'contents' => [
                [
                    'type' => 'button', 'style' => 'primary', 'color' => '#0284C7', 'height' => 'sm',
                    'action' => ['type' => 'uri', 'label' => 'กดรับงานนี้', 'uri' => $acceptUrl],
                ],
                ['type' => 'text', 'text' => 'แตะปุ่มด้านบนเพื่อเข้าสู่ระบบและรับเรื่อง', 'size' => 'xxs', 'color' => '#94A3B8', 'align' => 'center', 'margin' => 'sm'],
            ],
        ],
    ];

    return ['messages' => [['type' => 'flex', 'altText' => mb_substr($altText, 0, 400), 'contents' => $contents]]];
}
}

if (!function_exists('buildRepairStatusFlexPayload')) {
function buildRepairStatusFlexPayload($repairData, $oldStatus, $viewUrl) {
    $refNo    = !empty($repairData['doc_no']) ? (string)$repairData['doc_no'] : ('R' . str_pad((string)($repairData['id'] ?? 0), 4, '0', STR_PAD_LEFT));
    $hospital = getSetting('hospital_name', 'โรงพยาบาล');
    $newStatus = $repairData['status'] ?? '';
    $statusMeta = mophFlexStatusMeta($newStatus);

    $altText = "[{$statusMeta['label']}] {$refNo} | " . ($repairData['model'] ?? '-') . " | {$oldStatus} -> {$newStatus}";

    $rows = [
        mophFlexInfoRow('-', 'อุปกรณ์', $repairData['model'] ?? '-'),
        mophFlexInfoRow('-', 'ผู้แจ้ง', $repairData['staff_name'] ?? '-'),
        mophFlexInfoRow('-', 'แผนก', $repairData['department'] ?? '-'),
    ];
    if (!empty($repairData['assigned_to']))     { $rows[] = mophFlexInfoRow('-', 'ผู้รับงาน', $repairData['assigned_to']); }
    if (!empty($repairData['external_vendor'])) { $rows[] = mophFlexInfoRow('-', 'ผู้ให้บริการภายนอก', $repairData['external_vendor']); }

    $statusFlow = [
        'type' => 'box', 'layout' => 'horizontal', 'spacing' => 'sm', 'margin' => 'md', 'alignItems' => 'center',
        'contents' => [
            ['type' => 'text', 'text' => $oldStatus, 'size' => 'xs', 'color' => '#94A3B8', 'flex' => 3, 'align' => 'center', 'wrap' => true],
            ['type' => 'text', 'text' => '->', 'size' => 'xs', 'color' => '#CBD5E1', 'flex' => 0],
            [
                'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => $statusMeta['bg'], 'cornerRadius' => 'md',
                'paddingAll' => '6px', 'flex' => 4,
                'contents' => [['type' => 'text', 'text' => $statusMeta['label'], 'size' => 'xs', 'weight' => 'bold', 'color' => $statusMeta['text'], 'align' => 'center', 'wrap' => true]],
            ],
        ],
    ];

    $bodyContents = array_merge(
        [['type' => 'text', 'text' => $refNo, 'size' => 'xs', 'weight' => 'bold', 'color' => '#0369A1']],
        [$statusFlow],
        [['type' => 'separator', 'color' => '#DBEAFE', 'margin' => 'md']],
        [['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'margin' => 'md', 'contents' => $rows]]
    );

    if (!empty($repairData['repair_notes'])) {
        $bodyContents[] = [
            'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#F0F9FF', 'cornerRadius' => 'md',
            'paddingAll' => '10px', 'margin' => 'md',
            'contents' => [
                ['type' => 'text', 'text' => 'บันทึก', 'size' => 'xxs', 'weight' => 'bold', 'color' => '#0369A1'],
                ['type' => 'text', 'text' => $repairData['repair_notes'], 'size' => 'xs', 'color' => '#334155', 'wrap' => true, 'margin' => 'xs'],
            ],
        ];
    }

    $contents = [
        'type' => 'bubble',
        'size' => 'mega',
        'header' => [
            'type' => 'box', 'layout' => 'vertical', 'paddingAll' => '16px',
            'backgroundColor' => '#E0F2FE',
            'background' => ['type' => 'linearGradient', 'angle' => '120deg', 'startColor' => '#BAE6FD', 'endColor' => '#F0F9FF'],
            'contents' => [
                ['type' => 'text', 'text' => 'อัปเดตสถานะการซ่อม', 'weight' => 'bold', 'size' => 'md', 'color' => '#0C4A6E'],
                ['type' => 'text', 'text' => "{$hospital} - " . thaiDate(date('Y-m-d H:i:s')), 'size' => 'xxs', 'color' => '#0369A1', 'margin' => 'xs', 'wrap' => true],
            ],
        ],
        'body' => [
            'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#FFFFFF', 'paddingAll' => '14px',
            'contents' => $bodyContents,
        ],
        'footer' => [
            'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#F0F9FF', 'paddingAll' => '12px',
            'contents' => [[
                'type' => 'button', 'style' => 'secondary', 'color' => '#DBEAFE', 'height' => 'sm',
                'action' => ['type' => 'uri', 'label' => 'ดูรายละเอียด', 'uri' => $viewUrl],
            ]],
        ],
    ];

    return ['messages' => [['type' => 'flex', 'altText' => mb_substr($altText, 0, 400), 'contents' => $contents]]];
}
}

function sendAllRepairNotifications($repairData) {
    $results = [
        'telegram' => false,
        'moph' => false,
        'messages' => []
    ];
    
    $enableTelegram = getSetting('enable_telegram', '0');
    if ($enableTelegram === '1') {
        try {
            $telegramResult = sendRepairNotification($repairData);
            $results['telegram'] = (bool)$telegramResult;
            if ($telegramResult) {
                $results['messages'][] = 'Telegram: ส่งสำเร็จ';
            } else {
                $results['messages'][] = 'Telegram: ส่งไม่สำเร็จ';
            }
        } catch (Exception $e) {
            $results['messages'][] = 'Telegram: เกิดข้อผิดพลาด - ' . $e->getMessage();
            error_log("Telegram notification error: " . $e->getMessage());
        }
    }
    
    $enableMoph = getSetting('enable_line_notifications', '0');
    if ($enableMoph === '1') {
        try {
            $mophResult = sendMophNotifyRepair($repairData);
            $results['moph'] = ($mophResult === true);
            if ($mophResult === true) {
                $results['messages'][] = 'MOPH Line: ส่งสำเร็จ';
            } else {
                $results['messages'][] = 'MOPH Line: ' . $mophResult;
            }
        } catch (Exception $e) {
            $results['messages'][] = 'MOPH Line: เกิดข้อผิดพลาด - ' . $e->getMessage();
            error_log("MOPH notification error: " . $e->getMessage());
        }
    }
    
    return $results;
}

if (!function_exists('tgEscape')) {
    function tgEscape($text) {
        return htmlspecialchars((string)$text, ENT_NOQUOTES, 'UTF-8');
    }
}

function sendRepairStatusUpdate($repairData, $oldStatus) {
    $results = ['telegram' => false, 'moph' => false, 'messages' => []];

    $newStatus = $repairData['status'] ?? '';
    $refNo = !empty($repairData['doc_no']) ? (string)$repairData['doc_no'] : ('R' . str_pad($repairData['id'] ?? 0, 4, '0', STR_PAD_LEFT));

    $telegramMsg  = "<b>[อัปเดตสถานะการซ่อม]</b>\n\n";
    $telegramMsg .= "<b>เลขที่:</b> " . tgEscape($refNo) . "\n";
    $telegramMsg .= "<b>อุปกรณ์/สถานที่:</b> " . tgEscape($repairData['model'] ?? '-') . "\n";
    $telegramMsg .= "<b>ผู้แจ้ง:</b> " . tgEscape($repairData['staff_name'] ?? '-') . "\n";
    $telegramMsg .= "<b>แผนก:</b> " . tgEscape($repairData['department'] ?? '-') . "\n\n";
    $telegramMsg .= "<b>สถานะ:</b> " . tgEscape($oldStatus) . " -&gt; <b>" . tgEscape($newStatus) . "</b>\n";
    if (!empty($repairData['assigned_to'])) {
        $telegramMsg .= "<b>ผู้รับงาน:</b> " . tgEscape($repairData['assigned_to']) . "\n";
    }
    if (!empty($repairData['external_vendor'])) {
        $telegramMsg .= "<b>ผู้ให้บริการภายนอก:</b> " . tgEscape($repairData['external_vendor']) . "\n";
    }
    if (!empty($repairData['repair_notes'])) {
        $telegramMsg .= "<b>บันทึก:</b> " . tgEscape($repairData['repair_notes']) . "\n";
    }
    $telegramMsg .= "\nวันที่: " . thaiDate(date('Y-m-d H:i:s')) . "\n";
    $telegramMsg .= getSetting('hospital_name', 'โรงพยาบาล');

    if (getSetting('enable_telegram', '0') === '1') {
        try {
            $ok = sendTelegramNotification($telegramMsg);
            $results['telegram'] = (bool)$ok;
            $results['messages'][] = 'Telegram: ' . ($ok ? 'ส่งสำเร็จ' : 'ส่งไม่สำเร็จ');
        } catch (Exception $e) {
            $results['messages'][] = 'Telegram: ' . $e->getMessage();
            error_log("Telegram status-update error: " . $e->getMessage());
        }
    }

    if (getSetting('enable_line_notifications', '0') === '1') {
        try {
            $baseUrl = detectBaseUrl();
            $viewUrl = $baseUrl !== '' ? $baseUrl . '/repair_list.php?status=all&q=' . (int)($repairData['id'] ?? 0) : '';
            $flexPayload = buildRepairStatusFlexPayload($repairData, $oldStatus, $viewUrl);
            $r = sendMophNotifyPayload($flexPayload, 'knh');
            $results['moph'] = ($r === true);
            $results['messages'][] = 'MOPH: ' . ($r === true ? 'ส่งสำเร็จ' : $r);
        } catch (Exception $e) {
            $results['messages'][] = 'MOPH: ' . $e->getMessage();
            error_log("MOPH status-update error: " . $e->getMessage());
        }
    }

    return $results;
}

function sendRepairNotification($repairData) {
    $refNo = !empty($repairData['doc_no']) ? (string)$repairData['doc_no'] : ('R' . str_pad($repairData['id'], 4, '0', STR_PAD_LEFT));
    $message = "<b>[แจ้งเตือนการส่งซ่อมใหม่]</b>\n\n";
    $message .= "<b>เลขที่:</b> " . tgEscape($refNo) . "\n";
    $message .= "<b>เจ้าหน้าที่:</b> " . tgEscape($repairData['staff_name']) . "\n";
    $message .= "<b>แผนก:</b> " . tgEscape($repairData['department']) . "\n";
    $message .= "<b>เบอร์ติดต่อ:</b> " . tgEscape($repairData['contact_phone'] ?: 'ไม่ระบุ') . "\n";
    $message .= "<b>สถานที่ส่งซ่อม:</b> " . tgEscape($repairData['repair_location']) . "\n\n";

    $message .= "<b>ข้อมูลรายการ:</b>\n";
    $message .= "- ชื่อ/รุ่น: " . tgEscape($repairData['model']) . "\n";
    $message .= "- ประเภท: " . tgEscape($repairData['asset_category_label'] ?? '-') . "\n";
    $message .= "- เลขครุภัณฑ์/รหัสจุด: " . tgEscape($repairData['serial_number']) . "\n\n";

    $message .= "<b>ความเร่งด่วน:</b> [" . tgEscape($repairData['urgency']) . "]\n";
    $message .= "<b>วันที่แจ้ง:</b> " . thaiDate($repairData['created_at']) . "\n\n";

    $message .= "<b>รายละเอียดปัญหา:</b>\n";
    $message .= tgEscape($repairData['problem_description']) . "\n\n";

    $message .= "----------------\n";
    $message .= "#ส่งซ่อม #" . tgEscape($repairData['urgency']) . "\n";
    $message .= getSetting('hospital_name', 'โรงพยาบาล');

    return sendTelegramNotification($message);
}

function sendMophNotifyRepair($repairData) {
    $baseUrl   = detectBaseUrl();
    $acceptUrl = $baseUrl !== '' ? $baseUrl . '/repair_list.php?status=all&q=' . (int)($repairData['id'] ?? 0) : '';

    $flexPayload = buildRepairNewFlexPayload($repairData, $acceptUrl);

    return sendMophNotifyPayload($flexPayload, 'knh');
}

function sendTelegramNotification($message) {
    $telegramBotToken = getSetting('telegram_bot_token');
    $telegramChatID = getSetting('telegram_chat_id');
    $enableTelegram = getSetting('enable_telegram');
    
    if ($enableTelegram !== '1' || empty($telegramBotToken) || empty($telegramChatID)) {
        error_log("Telegram notification disabled or not configured");
        return false;
    }
    
    $url = "https://api.telegram.org/bot{$telegramBotToken}/sendMessage";
    
    $data = [
        'chat_id' => $telegramChatID,
        'text' => $message,
        'parse_mode' => 'HTML'
    ];
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);

    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    
    if ($curlError) {
        error_log("Telegram cURL Error: {$curlError}");
        return false;
    }
    
    if ($httpCode !== 200) {
        error_log("Telegram API error: HTTP {$httpCode} - " . $result);
        return false;
    }
    
    return true;
}

function formatNotificationResults($results) {
    if (empty($results['messages'])) {
        return "ไม่มีการส่งการแจ้งเตือน";
    }
    
    $summary = [];
    $successCount = 0;
    
    if ($results['telegram']) {
        $summary[] = 'Telegram';
        $successCount++;
    }
    
    if ($results['moph']) {
        $summary[] = 'MOPH Line';
        $successCount++;
    }
    
    if ($successCount === 0) {
        return "ไม่สามารถส่งการแจ้งเตือนได้ทั้งสองช่องทาง";
    }
    
    return "ส่งการแจ้งเตือนสำเร็จผ่าน: " . implode(', ', $summary);
}

function getNotificationStatus() {
    return [
        'telegram' => [
            'enabled' => getSetting('enable_telegram') === '1',
            'configured' => !empty(getSetting('telegram_bot_token')) && !empty(getSetting('telegram_chat_id')),
            'name' => 'Telegram'
        ],
        'moph' => [
            'enabled' => getSetting('enable_line_notifications') === '1',
            'configured' => !empty(getSetting('moph_client_id')) && !empty(getSetting('moph_secret')),
            'name' => 'MOPH Line Notify'
        ]
    ];
}

function displayNotificationStatus() {
    $status = getNotificationStatus();
    $html = '<div class="notification-status">';
    
    foreach ($status as $key => $info) {
        $statusClass = ($info['enabled'] && $info['configured']) ? 'active' : 'inactive';
        $statusIcon = ($info['enabled'] && $info['configured']) ? '[ON]' : '[OFF]';
        
        $html .= sprintf(
            '<div class="status-item %s">%s %s: %s</div>',
            $statusClass,
            $statusIcon,
            $info['name'],
            ($info['enabled'] && $info['configured']) ? 'เปิดใช้งาน' : 'ปิดใช้งาน'
        );
    }
    
    $html .= '</div>';
    return $html;
}

// =============================================================================
// Two-factor authentication (2FA) — TOTP + LINE OTP
// =============================================================================

function twofaRequiredFor(array $user): bool {
    if (getSetting('twofa_enabled', '0') !== '1') return false;

    $force = $user['twofa_force'] ?? 'default';
    if ($force === 'exempt') return false;
    if ($force === 'require') return true;

    if (($user['twofa_method'] ?? 'none') !== 'none' && !empty($user['twofa_confirmed_at'])) {
        return true;
    }

    $requiredRoles = array_values(array_filter(array_map('trim', explode(',', (string)getSetting('twofa_required_roles', '')))));
    if (!$requiredRoles) {
        return false;
    }
    // บทบาทมาจากตาราง user_roles ไม่ใช่คอลัมน์ users.role ที่ถูกลบไปแล้ว
    // ผู้ใช้หนึ่งคนถือได้หลายบทบาท ถ้าบทบาทใดตรงกับที่กำหนดก็ต้องใช้ 2FA
    //
    // ตั้งใจ fail-closed: ถ้าไม่มี $user['id'] ที่ใช้งานได้ แปลว่า caller ส่งข้อมูล
    // ผิดปกติ/ไม่สมบูรณ์ (เช่น session array แทนที่จะเป็นแถวจาก users) ไม่ใช่ว่าผู้ใช้
    // ไม่มีบทบาทจริง ๆ กรณีนี้ต่างจาก "ไม่มีบทบาทเลย" (ซึ่งจะถูกกันไว้ทุกหน้าอยู่แล้ว)
    // การบังคับ 2FA เกินความจำเป็นในสถานการณ์นี้ปลอดภัยกว่าการลืมบังคับทั้งที่ควรบังคับ
    $rawId = $user['id'] ?? null;
    if (!is_numeric($rawId) || (int)$rawId <= 0) {
        error_log('twofaRequiredFor(): missing or invalid $user[\'id\'] (got ' . var_export($rawId, true) . ') - failing closed, 2FA required');
        return true;
    }
    $userRoles = userRoleCodes((int)$rawId);
    return (bool)array_intersect($requiredRoles, $userRoles);
}

function twofaStatus(int $userId): array {
    global $pdo;
    $stmt = $pdo->prepare("SELECT twofa_method, twofa_confirmed_at, twofa_force FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['method' => 'none', 'confirmed' => false, 'force' => 'default'];
    return [
        'method'    => $row['twofa_method'] ?? 'none',
        'confirmed' => !empty($row['twofa_confirmed_at']),
        'force'     => $row['twofa_force'] ?? 'default',
    ];
}

function twofaSetupTotp(int $userId): string {
    $secret = totpGenerateSecret();
    $_SESSION['twofa_setup'] = ['user_id' => $userId, 'secret' => $secret];
    return $secret;
}

function twofaConfirmTotp(int $userId, string $code): array {
    global $pdo;
    $pending = $_SESSION['twofa_setup'] ?? null;
    if (!$pending || (int)($pending['user_id'] ?? 0) !== $userId || empty($pending['secret'])) {
        return ['ok' => false, 'recovery_codes' => null];
    }
    if (!totpVerifyCode($pending['secret'], $code)) {
        return ['ok' => false, 'recovery_codes' => null];
    }
    $stmt = $pdo->prepare("UPDATE users SET twofa_method = 'totp', twofa_secret = ?, twofa_line_cid = NULL, twofa_confirmed_at = NOW() WHERE id = ?");
    $stmt->execute([$pending['secret'], $userId]);
    unset($_SESSION['twofa_setup']);
    return ['ok' => true, 'recovery_codes' => twofaRegenerateRecoveryCodes($userId)];
}

function twofaSetupLine(int $userId, string $cid): array {
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $result = sendMophOtp($cid, $code);
    if ($result['success']) {
        $_SESSION['twofa_setup'] = ['user_id' => $userId, 'line_cid' => $cid, 'line_code' => $code, 'expires_at' => time() + 300];
    }
    return $result;
}

function twofaConfirmLine(int $userId, string $code): array {
    global $pdo;
    $pending = $_SESSION['twofa_setup'] ?? null;
    if (!$pending || (int)($pending['user_id'] ?? 0) !== $userId || empty($pending['line_cid'])) {
        return ['ok' => false, 'recovery_codes' => null];
    }
    if (time() > $pending['expires_at'] || !hash_equals($pending['line_code'], trim($code))) {
        return ['ok' => false, 'recovery_codes' => null];
    }
    $stmt = $pdo->prepare("UPDATE users SET twofa_method = 'line', twofa_line_cid = ?, twofa_secret = NULL, twofa_confirmed_at = NOW() WHERE id = ?");
    $stmt->execute([$pending['line_cid'], $userId]);
    unset($_SESSION['twofa_setup']);
    return ['ok' => true, 'recovery_codes' => twofaRegenerateRecoveryCodes($userId)];
}

function twofaConsumeRecoveryCode(int $userId, string $code): bool {
    global $pdo;
    $code = trim($code);
    if ($code === '') return false;

    $stmt = $pdo->prepare("SELECT id, code_hash FROM user_2fa_recovery_codes WHERE user_id = ? AND used_at IS NULL");
    $stmt->execute([$userId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (password_verify($code, $row['code_hash'])) {
            $mark = $pdo->prepare("UPDATE user_2fa_recovery_codes SET used_at = NOW() WHERE id = ?");
            $mark->execute([$row['id']]);
            return true;
        }
    }
    return false;
}

function twofaVerifyCode(int $userId, string $code): bool {
    global $pdo;
    $lineOtp = $_SESSION['pending_2fa']['line_otp'] ?? null;
    if ($lineOtp && time() <= $lineOtp['expires_at'] && hash_equals($lineOtp['code'], trim($code))) {
        unset($_SESSION['pending_2fa']['line_otp']);
        return true;
    }

    $stmt = $pdo->prepare("SELECT twofa_secret FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty($row['twofa_secret']) && totpVerifyCode($row['twofa_secret'], $code)) {
        return true;
    }
    return twofaConsumeRecoveryCode($userId, $code);
}

function twofaSendLineLoginOtp(int $userId): array {
    global $pdo;
    $stmt = $pdo->prepare("SELECT twofa_line_cid FROM users WHERE id = ? AND twofa_method = 'line'");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || empty($row['twofa_line_cid'])) {
        return ['success' => false, 'message' => 'บัญชีนี้ไม่ได้เปิดใช้ LINE OTP'];
    }
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $result = sendMophOtp($row['twofa_line_cid'], $code);
    if ($result['success']) {
        $_SESSION['pending_2fa']['line_otp'] = ['code' => $code, 'expires_at' => time() + 300];
    }
    return $result;
}

function twofaDisable(int $userId): void {
    global $pdo;
    $stmt = $pdo->prepare("UPDATE users SET twofa_method = 'none', twofa_secret = NULL, twofa_line_cid = NULL, twofa_confirmed_at = NULL WHERE id = ?");
    $stmt->execute([$userId]);
    $del = $pdo->prepare("DELETE FROM user_2fa_recovery_codes WHERE user_id = ?");
    $del->execute([$userId]);
}

function twofaRegenerateRecoveryCodes(int $userId): array {
    global $pdo;
    $del = $pdo->prepare("DELETE FROM user_2fa_recovery_codes WHERE user_id = ?");
    $del->execute([$userId]);

    $codes = [];
    $ins = $pdo->prepare("INSERT INTO user_2fa_recovery_codes (user_id, code_hash) VALUES (?, ?)");
    for ($i = 0; $i < 10; $i++) {
        $plain = strtoupper(bin2hex(random_bytes(5))); // 10 hex chars, e.g. "A1B2C3D4E5"
        $codes[] = $plain;
        $ins->execute([$userId, password_hash($plain, PASSWORD_DEFAULT)]);
    }
    return $codes;
}

function twofaLineAvailable(): bool {
    return getSetting('moph_alert_api_url', '') !== ''
        && getSetting('moph_alert_client_key', '') !== ''
        && getSetting('moph_alert_secret_key', '') !== '';
}

function sendMophOtp(string $cid, string $code): array {
    $apiUrl    = getSetting('moph_alert_api_url', '');
    $clientKey = getSetting('moph_alert_client_key', '');
    $secretKey = getSetting('moph_alert_secret_key', '');

    if ($apiUrl === '' || $clientKey === '' || $secretKey === '') {
        return ['success' => false, 'message' => 'ยังไม่ได้ตั้งค่า MOPH Alert API — ติดต่อผู้ดูแลระบบ'];
    }

    $urlCheck = validateSafeExternalHttpsUrl($apiUrl);
    if (!$urlCheck['ok']) {
        error_log("MOPH Alert OTP blocked unsafe URL ({$apiUrl}): {$urlCheck['message']}");
        return ['success' => false, 'message' => 'URL ของ MOPH Alert API ไม่ปลอดภัย (' . $urlCheck['message'] . ')'];
    }

    $title = getSetting('hospital_name', 'KNHRE');
    $bodyText = "รหัสยืนยันการเข้าสู่ระบบของคุณคือ {$code} (หมดอายุใน 5 นาที) ห้ามบอกรหัสนี้กับผู้อื่น";

    // MOPH Alert ต้องมี message_title/message_text/message_html ด้วย ไม่งั้น API ตอบ HTTP 200
    // (success) กลับมาได้ปกติ แต่ไม่ push แจ้งเตือนขึ้นแอปหมอพร้อมจริง — โครงสร้าง payload นี้
    // (รวมทั้ง 3 ฟิลด์ด้านล่าง) ยืนยันแล้วว่าใช้ได้จริงจากโปรเจกต์พี่น้อง (knh_center)
    $payload = json_encode([
        'cid'           => [$cid],
        'messages'      => [['type' => 'text', 'text' => "[{$title}] {$bodyText}"]],
        'message_title' => "รหัสยืนยันตัวตน (OTP) — {$title}",
        'message_text'  => $code,
        'message_html'  => '<div><strong>รหัสยืนยันตัวตน (OTP) — ' . htmlspecialchars($title) . '</strong></div>'
                          . '<div>OTP: ' . htmlspecialchars($code) . '</div>'
                          . '<div>รหัสมีอายุ 5 นาที</div>',
        'message_type'  => 'HPT',
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'client-key: ' . $clientKey, 'secret-key: ' . $secretKey],
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_TIMEOUT        => 15,
    ]);
    $response  = curl_exec($ch);
    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    if ($response === false) {
        error_log("MOPH Alert OTP cURL error: {$curlError}");
        return ['success' => false, 'message' => 'ส่งไม่สำเร็จ (network error)'];
    }
    if ($httpCode !== 200) {
        error_log("MOPH Alert OTP API error (HTTP {$httpCode}): {$response}");
        return ['success' => false, 'message' => "MOPH API Error (HTTP {$httpCode})"];
    }

    // MOPH Alert ตอบ HTTP 200 ได้แม้คำขอจะถูกปฏิเสธจริง (เช่น CID ยังไม่ผูก LINE) — ผลจริงอยู่ใน
    // message_code ของ response body ต้องเช็คซ้ำ ไม่งั้นจะบอกผู้ใช้ว่า "ส่งสำเร็จ" ทั้งที่ไม่ได้ส่งจริง
    $body = json_decode((string)$response, true);
    if (is_array($body) && isset($body['message_code']) && (int)$body['message_code'] !== 200) {
        $rawMessage = (string)($body['message'] ?? '');
        error_log("MOPH Alert OTP rejected (message_code={$body['message_code']}): {$rawMessage}");
        if (stripos($rawMessage, 'CID Not found') !== false) {
            return ['success' => false, 'message' => 'ไม่สามารถส่ง OTP ได้ เนื่องจากยังไม่ได้ลงทะเบียน/ผูกบัญชี LINE กับแอปหมอพร้อม กรุณาติดตั้งแอปหมอพร้อมและผูกบัญชี LINE ก่อน หรือเลือกใช้ TOTP Authenticator แทน'];
        }
        return ['success' => false, 'message' => $rawMessage !== '' ? $rawMessage : 'MOPH Alert API ปฏิเสธคำขอ'];
    }

    error_log("MOPH Alert OTP sent to CID {$cid} (HTTP 200)");
    return ['success' => true, 'message' => 'ส่งสำเร็จ'];
}

// =============================================================================
// Login-flow shared helpers (extracted so login.php, twofa_setup.php,
// twofa_verify.php don't each duplicate the IP-lockout check / session
// finalization logic)
// =============================================================================

function checkIpLockout(string $ip): array {
    global $pdo;
    $max_attempts = (int) env('LOGIN_MAX_ATTEMPTS', 5);
    $lock_minutes = (int) env('LOGIN_LOCK_MINUTES', 15);
    $locked = false;
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM login_attempts
            WHERE ip = ? AND success = 0
            AND attempted_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)");
        $stmt->execute([$ip, $lock_minutes]);
        $locked = (int)$stmt->fetchColumn() >= $max_attempts;
    } catch (PDOException $e) {
        error_log("IP lockout check error: " . $e->getMessage());
    }
    return ['locked' => $locked, 'lock_minutes' => $lock_minutes];
}

function checkUsernameLockout(string $username, string $stage = 'twofa'): array {
    global $pdo;
    $max_attempts = (int) env('LOGIN_MAX_ATTEMPTS', 5);
    $lock_minutes = (int) env('LOGIN_LOCK_MINUTES', 15);
    $locked = false;
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM login_attempts
            WHERE username = ? AND success = 0 AND stage = ?
            AND attempted_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)");
        $stmt->execute([$username, $stage, $lock_minutes]);
        $locked = (int)$stmt->fetchColumn() >= $max_attempts;
    } catch (PDOException $e) {
        error_log("Username lockout check error: " . $e->getMessage());
    }
    return ['locked' => $locked, 'lock_minutes' => $lock_minutes];
}

function finishLogin(array $user): void {
    global $pdo;
    session_regenerate_id(true);

    $_SESSION['user_id']       = (int)$user['id'];
    $_SESSION['username']      = $user['username'];
    $_SESSION['fullname']      = $user['fullname'];
    $_SESSION['department']    = $user['department'];
    $_SESSION['department_id'] = $user['department_id'] ?? null;
    $_SESSION['position']      = $user['position'];
    $_SESSION['phone']         = $user['phone'];
    unset($_SESSION['pending_2fa'], $_SESSION['twofa_setup']);

    try {
        $clearStmt = $pdo->prepare("DELETE FROM login_attempts WHERE ip = ? AND success = 0");
        $clearStmt->execute([getClientIp()]);
    } catch (PDOException $e) { /* ignore */ }

    try {
        $clearUsernameStmt = $pdo->prepare("DELETE FROM login_attempts WHERE username = ? AND success = 0");
        $clearUsernameStmt->execute([$user['username']]);
    } catch (PDOException $e) { /* ignore */ }

    logAudit('login', 'session', (int)$user['id'], 'login สำเร็จ (บทบาท: ' . implode(', ', userRoleCodes((int)$user['id'])) . ')');

    $next = $_SESSION['intended_url'] ?? '';
    unset($_SESSION['intended_url']);
    if ($next !== '' && preg_match('#^/[^/\\\\]#', $next) && strpos($next, "\n") === false) {
        header("Location: " . $next);
    } else {
        header("Location: index");
    }
    exit;
}

/**
 * จัดรูปแบบจำนวนตัวเลข โดยตัดทศนิยม .000 ที่ไม่จำเป็นออก (เช่น 10.000 -> 10, 2.500 -> 2.5)
 */
function formatQty($val, int $maxDecimals = 3): string {
    if ($val === null || $val === '') {
        return '0';
    }
    $num = (float)$val;
    $formatted = number_format($num, $maxDecimals, '.', ',');
    if (strpos($formatted, '.') !== false) {
        $formatted = rtrim(rtrim($formatted, '0'), '.');
    }
    return $formatted === '-0' ? '0' : $formatted;
}

/**
 * เรนเดอร์ Breadcrumb มาตรฐาน (.fl-breadcrumb)
 *
 * @param array<int, array{label: string, href?: ?string}> $items
 */
function renderBreadcrumb(array $items): string {
    if (empty($items)) {
        return '';
    }
    $html = '<nav class="fl-breadcrumb" aria-label="breadcrumb">';
    $lastIdx = count($items) - 1;
    foreach ($items as $idx => $item) {
        if ($idx > 0) {
            $html .= '<i class="fa-solid fa-chevron-right fl-bc-sep" aria-hidden="true"></i>';
        }
        $label = htmlspecialchars((string)($item['label'] ?? ''), ENT_QUOTES, 'UTF-8');
        $href  = isset($item['href']) && $item['href'] !== '' ? (string)$item['href'] : null;
        if ($href !== null && $idx < $lastIdx) {
            $html .= '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $label . '</a>';
        } else {
            $html .= '<span class="fl-bc-cur">' . $label . '</span>';
        }
    }
    $html .= '</nav>';
    return $html;
}

/**
 * เรนเดอร์แถบแจ้งเตือนมาตรฐาน (.fl-flash) รองรับ Light/Dark Mode
 *
 * @param string $type ok|success|warn|warning|bad|error|danger|info
 * @param string $msg  ข้อความแจ้งเตือน (escape อัตโนมัติ)
 */
function renderFlash(string $type, string $msg): string {
    if ($msg === '') {
        return '';
    }
    $map = [
        'ok'      => ['cls' => 'fl-flash-ok',   'icon' => 'fa-solid fa-circle-check'],
        'success' => ['cls' => 'fl-flash-ok',   'icon' => 'fa-solid fa-circle-check'],
        'warn'    => ['cls' => 'fl-flash-warn', 'icon' => 'fa-solid fa-triangle-exclamation'],
        'warning' => ['cls' => 'fl-flash-warn', 'icon' => 'fa-solid fa-triangle-exclamation'],
        'bad'     => ['cls' => 'fl-flash-bad',  'icon' => 'fa-solid fa-circle-exclamation'],
        'error'   => ['cls' => 'fl-flash-bad',  'icon' => 'fa-solid fa-circle-exclamation'],
        'danger'  => ['cls' => 'fl-flash-bad',  'icon' => 'fa-solid fa-circle-exclamation'],
        'info'    => ['cls' => 'fl-flash-info', 'icon' => 'fa-solid fa-circle-info'],
    ];
    $meta = $map[strtolower($type)] ?? $map['info'];
    return '<div class="fl-flash ' . $meta['cls'] . '" role="alert">'
        . '<i class="' . $meta['icon'] . '" aria-hidden="true"></i>'
        . '<span>' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</span>'
        . '</div>';
}

/**
 * เวอร์ชันของระบบ (Calendar Build YYYYMMDD-N เช่น 20261226-1) อ่านจากไฟล์ VERSION ที่ราก project
 * อ่านไฟล์ครั้งเดียวต่อ request (static cache) หากไม่พบหรือรูปแบบไม่ถูกต้องจะคืนค่า fallback
 */
if (!function_exists('appVersion')) {
    function appVersion(): string
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $cached = '20261226-1';
        $file = __DIR__ . '/../VERSION';
        if (is_file($file) && is_readable($file)) {
            $raw = trim((string)@file_get_contents($file));
            if (preg_match('/^\d{8}-\d+$/', $raw)) {
                $cached = $raw;
            }
        }
        return $cached;
    }
}

// =============================================================================
// User Avatar Photo Helpers (256x256 GD center-crop -> attachment_blobs LONGBLOB)
// =============================================================================

if (!function_exists('userAvatarDir')) {
    function userAvatarDir(): string
    {
        return __DIR__ . '/../public/assets/img/uploaded/avatars';
    }
}

if (!function_exists('userAvatarUrl')) {
    function userAvatarUrl(?string $avatarPath): string
    {
        $raw = trim((string)$avatarPath);
        if ($raw === '') {
            return '';
        }
        // รูปแบบใหม่: เก็บเป็น BLOB ใน attachment_blobs (token: "blob:{attachment_id}:{sha12}")
        if (preg_match('/^blob:(\d+):([a-f0-9]{6,64})$/i', $raw, $m)) {
            return 'avatar.php?id=' . (int)$m[1] . '&v=' . rawurlencode($m[2]);
        }
        // Fallback กรณีมีไฟล์เก่าค้างบนดิสก์
        $file = basename($raw);
        if ($file !== '' && preg_match('/^[a-zA-Z0-9._-]+$/', $file)) {
            $full = userAvatarDir() . DIRECTORY_SEPARATOR . $file;
            if (is_file($full)) {
                return 'assets/img/uploaded/avatars/' . rawurlencode($file);
            }
        }
        return '';
    }
}

if (!function_exists('deleteUserAvatar')) {
    function deleteUserAvatar(?string $oldPath, ?int $userId = null): void
    {
        global $pdo;
        $raw = trim((string)$oldPath);

        if ($pdo instanceof PDO) {
            try {
                if ($userId !== null && $userId > 0) {
                    $del = $pdo->prepare("DELETE FROM attachments WHERE entity_type = 'user_avatar' AND entity_id = ?");
                    $del->execute([$userId]);
                } elseif (preg_match('/^blob:(\d+):/i', $raw, $m)) {
                    $del = $pdo->prepare("DELETE FROM attachments WHERE id = ? AND entity_type = 'user_avatar'");
                    $del->execute([(int)$m[1]]);
                }
            } catch (Throwable $e) {
                error_log('deleteUserAvatar DB cleanup error: ' . $e->getMessage());
            }
        }

        // ลบไฟล์ดิสก์เก่าถ้ามี
        if ($raw !== '' && !str_starts_with($raw, 'blob:')) {
            $file = basename($raw);
            if ($file !== '' && preg_match('/^[a-zA-Z0-9._-]+$/', $file)) {
                $full = userAvatarDir() . DIRECTORY_SEPARATOR . $file;
                if (is_file($full)) {
                    @unlink($full);
                }
            }
        }
    }
}

if (!function_exists('saveUserAvatar')) {
    function saveUserAvatar(int $userId, array $file, ?string $oldPath = null): string
    {
        global $pdo;
        if (!($pdo instanceof PDO)) {
            throw new RuntimeException('ไม่สามารถเชื่อมต่อฐานข้อมูลเพื่อบันทึกรูปโปรไฟล์ได้');
        }

        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            throw new RuntimeException('อัปโหลดรูปโปรไฟล์ไม่สำเร็จ กรุณาลองใหม่');
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new RuntimeException('ไม่พบไฟล์รูปภาพที่อัปโหลด');
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > 3 * 1024 * 1024) {
            throw new RuntimeException('รูปโปรไฟล์ต้องมีขนาดไม่เกิน 3 MB');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = (string)$finfo->file($tmp);
        $allowed = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($mime, $allowed, true)) {
            throw new RuntimeException('รองรับเฉพาะไฟล์รูปภาพ JPG, PNG หรือ WEBP เท่านั้น');
        }

        $info = @getimagesize($tmp);
        if (!$info || empty($info[0]) || empty($info[1])) {
            throw new RuntimeException('ไฟล์รูปภาพไม่ถูกต้องหรือเสียหาย');
        }

        $finalBytes = null;
        $finalMime  = $mime;
        $finalExt   = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? 'jpg';

        if (function_exists('imagecreatetruecolor')) {
            $src = null;
            if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
                $src = @imagecreatefromjpeg($tmp);
            } elseif ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
                $src = @imagecreatefrompng($tmp);
            } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
                $src = @imagecreatefromwebp($tmp);
            }

            if ($src) {
                $w = imagesx($src);
                $h = imagesy($src);
                $side = min($w, $h);
                $srcX = (int)floor(($w - $side) / 2);
                $srcY = (int)floor(($h - $side) / 2);
                $target = 256;

                $dst = imagecreatetruecolor($target, $target);
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
                imagefilledrectangle($dst, 0, 0, $target, $target, $transparent);
                imagecopyresampled($dst, $src, 0, 0, $srcX, $srcY, $target, $target, $side, $side);

                ob_start();
                if (function_exists('imagewebp')) {
                    $ok = @imagewebp($dst, null, 84);
                    $finalMime = 'image/webp';
                    $finalExt  = 'webp';
                } else {
                    $ok = @imagejpeg($dst, null, 86);
                    $finalMime = 'image/jpeg';
                    $finalExt  = 'jpg';
                }
                $captured = ob_get_clean();

                imagedestroy($src);
                imagedestroy($dst);

                if ($ok && is_string($captured) && $captured !== '') {
                    $finalBytes = $captured;
                }
            }
        }

        if ($finalBytes === null) {
            $rawBytes = @file_get_contents($tmp);
            if ($rawBytes === false || $rawBytes === '') {
                throw new RuntimeException('ไม่สามารถอ่านไฟล์รูปโปรไฟล์ได้');
            }
            $finalBytes = $rawBytes;
        }

        $finalSize  = strlen($finalBytes);
        $sha256     = hash('sha256', $finalBytes);
        $storedName = 'u_' . $userId . '_' . bin2hex(random_bytes(8)) . '.' . $finalExt;
        $origName   = basename((string)($file['name'] ?? ('avatar.' . $finalExt)));
        if (mb_strlen($origName, 'UTF-8') > 200) {
            $origName = 'avatar.' . $finalExt;
        }
        $uploadedBy = !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : $userId;

        if (function_exists('attachmentCheckMaxAllowedPacket')) {
            attachmentCheckMaxAllowedPacket($pdo, $finalSize);
        }

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $delOld = $pdo->prepare("DELETE FROM attachments WHERE entity_type = 'user_avatar' AND entity_id = ?");
            $delOld->execute([$userId]);

            $insMeta = $pdo->prepare(
                "INSERT INTO attachments
                    (entity_type, entity_id, original_name, stored_name, mime_type, size_bytes, sha256, uploaded_by)
                 VALUES ('user_avatar', ?, ?, ?, ?, ?, ?, ?)"
            );
            $insMeta->execute([
                $userId,
                $origName,
                $storedName,
                $finalMime,
                $finalSize,
                $sha256,
                $uploadedBy,
            ]);
            $attachmentId = (int)$pdo->lastInsertId();

            $insBlob = $pdo->prepare("INSERT INTO attachment_blobs (attachment_id, content) VALUES (?, ?)");
            $insBlob->bindValue(1, $attachmentId, PDO::PARAM_INT);
            $insBlob->bindValue(2, $finalBytes, PDO::PARAM_LOB);
            $insBlob->execute();

            if ($startedTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('saveUserAvatar BLOB error: ' . $e->getMessage());
            throw new RuntimeException('ไม่สามารถบันทึกรูปโปรไฟล์ลงฐานข้อมูลได้');
        }

        // ลบไฟล์ดิสก์เก่าถ้าเคยมี
        if ($oldPath !== null && $oldPath !== '' && !str_starts_with($oldPath, 'blob:')) {
            $legacyFile = userAvatarDir() . DIRECTORY_SEPARATOR . basename($oldPath);
            if (is_file($legacyFile)) {
                @unlink($legacyFile);
            }
        }

        return 'blob:' . $attachmentId . ':' . substr($sha256, 0, 12);
    }
}

if (!function_exists('currentSessionAvatarPath')) {
    function currentSessionAvatarPath(): string
    {
        if (empty($_SESSION['user_id'])) {
            return '';
        }
        if (array_key_exists('avatar_path', $_SESSION)) {
            return (string)($_SESSION['avatar_path'] ?? '');
        }
        global $pdo;
        if ($pdo instanceof PDO) {
            try {
                $stmt = $pdo->prepare("SELECT avatar_path FROM users WHERE id = ? LIMIT 1");
                $stmt->execute([(int)$_SESSION['user_id']]);
                $val = $stmt->fetchColumn();
                $_SESSION['avatar_path'] = ($val !== false && $val !== null) ? (string)$val : '';
                return $_SESSION['avatar_path'];
            } catch (Throwable $e) {
                $_SESSION['avatar_path'] = '';
            }
        }
        return '';
    }
}
?>