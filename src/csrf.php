<?php
/**
 * CSRF Protection Functions
 * ฟังก์ชันสำหรับป้องกันการโจมตีแบบ CSRF
 */

/**
 * Generate CSRF token
 * สร้างโทเค็นสำหรับป้องกัน CSRF
 */
function generateCsrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Verify CSRF token
 * ตรวจสอบโทเค็น CSRF
 */
function verifyCsrfToken() {
    $token = $_POST['csrf_token'] ?? '';

    if (empty($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }

    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Get CSRF token field for forms
 * สร้างฟิลด์ hidden สำหรับฟอร์ม
 */
function csrfField() {
    $token = generateCsrfToken();
    return '<input type="hidden" name="csrf_token" value="' . $token . '">';
}

/**
 * Regenerate CSRF token (optional)
 * สร้างโทเค็นใหม่ (ใช้เมื่อต้องการเพิ่มความปลอดภัย)
 */
function regenerateCsrfToken() {
    unset($_SESSION['csrf_token']);
    return generateCsrfToken();
}

/**
 * Validate CSRF token from request
 * ตรวจสอบโทเค็นจาก request
 */
function validateCsrfToken($method = 'post') {
    $token = '';
    
    if ($method === 'post') {
        $token = $_POST['csrf_token'] ?? '';
    } else {
        $token = $_GET['csrf_token'] ?? '';
    }
    
    if (empty($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    
    $isValid = hash_equals($_SESSION['csrf_token'], $token);
    
    // Regenerate token after validation for extra security
    if ($isValid) {
        regenerateCsrfToken();
    }
    
    return $isValid;
}
?>