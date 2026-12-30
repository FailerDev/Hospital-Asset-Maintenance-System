<?php
require_once __DIR__ . '/../src/init.php';

header('Content-Type: application/json');

// 1) ต้อง login + เป็น admin
if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'ไม่มีสิทธิ์']);
    exit;
}

// 2) ต้องเป็น POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

// 3) CSRF token
if (empty($_POST['csrf_token']) || empty($_SESSION['csrf_token']) ||
    !hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Token ความปลอดภัยไม่ถูกต้อง']);
    exit;
}

// 4) Validate input
$action  = $_POST['action'] ?? '';

// Helper: ห้าม admin แก้ไขสถานะ/role ของตัวเอง (ป้องกัน lock-out) — ใช้กับ action ที่อ้างถึง user_id
$requireOtherUser = function (int $user_id) {
    if ($user_id <= 0) {
        echo json_encode(['success' => false, 'message' => 'ข้อมูลผู้ใช้ไม่ถูกต้อง']);
        exit;
    }
    if ($user_id === (int)$_SESSION['user_id']) {
        echo json_encode(['success' => false, 'message' => 'ไม่สามารถแก้ไขสถานะ/สิทธิ์ของตัวเองได้']);
        exit;
    }
};

// Helper: แปลงและตรวจเลขบัตรประชาชน 13 หลัก (MOD-11) แล้ว hash SHA-256 ทันที (ไม่เก็บเลขบัตรดิบ)
$parseCidHash = function (string $raw): array {
    $digits = preg_replace('/\D/', '', $raw);
    if ($digits === '' || $digits === null) {
        return ['ok' => true, 'hash' => null];
    }
    if (strlen($digits) !== 13) {
        return ['ok' => false, 'error' => 'เลขบัตรประชาชนต้องมี 13 หลัก'];
    }
    $sum = 0;
    for ($i = 0; $i < 12; $i++) {
        $sum += ((int)$digits[$i]) * (13 - $i);
    }
    $check = (11 - ($sum % 11)) % 10;
    if ($check !== (int)$digits[12]) {
        return ['ok' => false, 'error' => 'เลขบัตรประชาชนไม่ถูกต้อง กรุณาตรวจสอบทั้ง 13 หลัก'];
    }
    return ['ok' => true, 'hash' => hash('sha256', $digits)];
};

try {
    if ($action === 'update_status') {
        $user_id = (int)($_POST['user_id'] ?? 0);
        $requireOtherUser($user_id);

        $status = $_POST['status'] ?? '';
        $allowed_status = ['active', 'pending', 'inactive'];
        if (!in_array($status, $allowed_status, true)) {
            echo json_encode(['success' => false, 'message' => 'สถานะไม่ถูกต้อง']);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE users SET status = ? WHERE id = ?");
        $stmt->execute([$status, $user_id]);
        error_log("user_action: admin {$_SESSION['user_id']} set user {$user_id} status -> {$status}");
        logAudit('update_user_status', 'user', $user_id, "เปลี่ยนสถานะเป็น {$status}");
        echo json_encode(['success' => true, 'message' => 'อัพเดทสถานะเรียบร้อยแล้ว']);
        exit;
    }

    if ($action === 'update_department') {
        $user_id = (int)($_POST['user_id'] ?? 0);
        if ($user_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'ข้อมูลผู้ใช้ไม่ถูกต้อง']);
            exit;
        }

        $department_id = validateDepartmentId($_POST['department_id'] ?? 0);
        if (!$department_id) {
            echo json_encode(['success' => false, 'message' => 'แผนกไม่ถูกต้องหรือยังไม่ได้เลือก']);
            exit;
        }
        $department_name = getDepartmentNameById($department_id);

        $stmt = $pdo->prepare("UPDATE users SET department = ?, department_id = ? WHERE id = ?");
        $stmt->execute([$department_name, $department_id, $user_id]);

        // ถ้าเปลี่ยนแผนกของตัวเอง ให้ sync session ด้วย
        if ($user_id === (int)$_SESSION['user_id']) {
            $_SESSION['department']    = $department_name;
            $_SESSION['department_id'] = $department_id;
        }

        error_log("user_action: admin {$_SESSION['user_id']} set user {$user_id} department -> {$department_name} (id={$department_id})");
        logAudit('update_user_department', 'user', $user_id, "เปลี่ยนแผนกเป็น {$department_name}");
        echo json_encode(['success' => true, 'message' => 'เปลี่ยนแผนกเรียบร้อยแล้ว']);
        exit;
    }

    if ($action === 'update_profile') {
        $user_id       = (int)($_POST['user_id'] ?? 0);
        $fullname      = trim((string)($_POST['fullname'] ?? ''));
        $position      = trim((string)($_POST['position'] ?? ''));
        $department_id = validateDepartmentId($_POST['department_id'] ?? 0);
        $department    = $department_id ? getDepartmentNameById($department_id) : '';
        $phone         = trim((string)($_POST['phone'] ?? ''));
        $new_password  = (string)($_POST['new_password'] ?? '');
        $cidRaw        = trim((string)($_POST['cid'] ?? ''));

        if ($user_id <= 0 || $fullname === '' || $position === '' || !$department_id) {
            echo json_encode(['success' => false, 'message' => 'กรุณากรอกข้อมูลที่จำเป็นให้ครบ (ชื่อ-สกุล, ตำแหน่ง, แผนก)']);
            exit;
        }
        if (mb_strlen($fullname, 'UTF-8') > 100 || mb_strlen($position, 'UTF-8') > 100 || mb_strlen($phone, 'UTF-8') > 20) {
            echo json_encode(['success' => false, 'message' => 'ข้อมูลบางช่องยาวเกินกำหนด']);
            exit;
        }
        if ($new_password !== '' && strlen($new_password) < 6) {
            echo json_encode(['success' => false, 'message' => 'รหัสผ่านใหม่ต้องยาวอย่างน้อย 6 ตัวอักษร']);
            exit;
        }

        $cidParsed = $parseCidHash($cidRaw);
        if (!$cidParsed['ok']) {
            echo json_encode(['success' => false, 'message' => $cidParsed['error']]);
            exit;
        }
        $hashCid = $cidParsed['hash'];
        if ($hashCid !== null) {
            $dupCid = $pdo->prepare("SELECT id FROM users WHERE hash_cid = ? AND id <> ?");
            $dupCid->execute([$hashCid, $user_id]);
            if ($dupCid->fetch()) {
                echo json_encode(['success' => false, 'message' => 'เลขบัตรประชาชนนี้ถูกผูกกับบัญชีอื่นแล้ว']);
                exit;
            }
        }

        $oldAvatarStmt = $pdo->prepare("SELECT avatar_path FROM users WHERE id = ? LIMIT 1");
        $oldAvatarStmt->execute([$user_id]);
        $oldAvatarPath = $oldAvatarStmt->fetchColumn();
        $oldAvatarPath = ($oldAvatarPath !== false && $oldAvatarPath !== null) ? (string)$oldAvatarPath : null;

        $removeAvatar = (($_POST['remove_avatar'] ?? '') === '1');
        $newAvatarPath = null;
        $avatarChanged = false;
        if (!empty($_FILES['avatar']) && (int)($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $newAvatarPath = saveUserAvatar($user_id, $_FILES['avatar'], $oldAvatarPath);
                $avatarChanged = true;
            } catch (RuntimeException $avErr) {
                echo json_encode(['success' => false, 'message' => $avErr->getMessage()]);
                exit;
            }
        } elseif ($removeAvatar && $oldAvatarPath !== null && $oldAvatarPath !== '') {
            deleteUserAvatar($oldAvatarPath);
            $newAvatarPath = null;
            $avatarChanged = true;
        }

        $setParts = ['fullname = ?', 'position = ?', 'department = ?', 'department_id = ?', 'phone = ?'];
        $params   = [$fullname, $position, $department, $department_id, $phone ?: null];
        if ($new_password !== '') {
            $setParts[] = 'password = ?';
            $params[]   = password_hash($new_password, PASSWORD_DEFAULT);
        }
        if ($hashCid !== null) {
            $setParts[] = 'hash_cid = ?';
            $params[]   = $hashCid;
        }
        if ($avatarChanged) {
            $setParts[] = 'avatar_path = ?';
            $params[]   = $newAvatarPath;
        }
        $params[] = $user_id;
        $stmt = $pdo->prepare("UPDATE users SET " . implode(', ', $setParts) . " WHERE id = ?");
        $stmt->execute($params);

        if ($user_id === (int)$_SESSION['user_id']) {
            $_SESSION['fullname']      = $fullname;
            $_SESSION['position']      = $position;
            $_SESSION['department']    = $department;
            $_SESSION['department_id'] = $department_id;
            $_SESSION['phone']         = $phone ?: null;
            if ($avatarChanged) {
                $_SESSION['avatar_path'] = $newAvatarPath ?? '';
            }
        }

        $extraNote = ($new_password !== '' ? ' + รีเซ็ตรหัสผ่าน' : '')
                   . ($hashCid !== null ? ' + อัปเดต CID' : '')
                   . ($avatarChanged ? ($newAvatarPath ? ' + อัปเดตรูปโปรไฟล์' : ' + ลบรูปโปรไฟล์') : '');
        error_log("user_action: admin {$_SESSION['user_id']} updated profile user {$user_id} ({$fullname}, dept_id={$department_id}{$extraNote})");
        logAudit('update_user_profile', 'user', $user_id, "แก้ไขข้อมูลผู้ใช้ {$fullname} (แผนก={$department}){$extraNote}");
        echo json_encode(['success' => true, 'message' => 'บันทึกข้อมูลผู้ใช้เรียบร้อยแล้ว']);
        exit;
    }

    if ($action === 'update_role') {
        $user_id = (int)($_POST['user_id'] ?? 0);
        $requireOtherUser($user_id);

        $role = $_POST['role'] ?? '';
        $allowed_role = $pdo->query("SELECT code FROM roles")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array($role, $allowed_role, true)) {
            echo json_encode(['success' => false, 'message' => 'สิทธิ์ไม่ถูกต้อง']);
            exit;
        }
        // dropdown เลือกได้ทีละบทบาทเดียว — ผู้ใช้ที่เคยถือหลายบทบาท (เช่นย้ายมาจาก
        // "editor" เดิม) จะเหลือบทบาทเดียวหลังบันทึก การถือหลายบทบาทผ่านหน้าจอ
        // ต้องรอหน้าจัดการบทบาทเต็มรูปแบบในแผนถัดไป
        assignRoleByCode($pdo, $user_id, $role);
        error_log("user_action: admin {$_SESSION['user_id']} set user {$user_id} role -> {$role}");
        logAudit('update_user_role', 'user', $user_id, "เปลี่ยนสิทธิ์เป็น {$role}");
        echo json_encode(['success' => true, 'message' => 'อัพเดทสิทธิ์เรียบร้อยแล้ว']);
        exit;
    }

    if ($action === 'update_2fa_force') {
        $user_id = (int)($_POST['user_id'] ?? 0);
        $requireOtherUser($user_id);

        $force = $_POST['twofa_force'] ?? '';
        $allowed_force = ['default', 'require', 'exempt'];
        if (!in_array($force, $allowed_force, true)) {
            echo json_encode(['success' => false, 'message' => 'ค่าที่เลือกไม่ถูกต้อง']);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE users SET twofa_force = ? WHERE id = ?");
        $stmt->execute([$force, $user_id]);
        error_log("user_action: admin {$_SESSION['user_id']} set user {$user_id} twofa_force -> {$force}");
        logAudit('update_user_2fa_force', 'user', $user_id, "ตั้งค่า 2FA เป็น {$force}");
        echo json_encode(['success' => true, 'message' => 'อัพเดทการตั้งค่า 2FA เรียบร้อยแล้ว']);
        exit;
    }

    if ($action === 'create') {
        $username       = trim((string)($_POST['username']   ?? ''));
        $password       = (string)($_POST['password']   ?? '');
        $fullname       = trim((string)($_POST['fullname']   ?? ''));
        $position       = trim((string)($_POST['position']   ?? ''));
        $department_id  = validateDepartmentId($_POST['department_id'] ?? 0);
        $department     = $department_id ? getDepartmentNameById($department_id) : '';
        $phone          = trim((string)($_POST['phone']      ?? ''));
        $cidRaw         = trim((string)($_POST['cid']        ?? ''));
        $role           = $_POST['role']   ?? 'staff';
        $status         = $_POST['status'] ?? 'active';

        $allowed_role   = $pdo->query("SELECT code FROM roles")->fetchAll(PDO::FETCH_COLUMN);
        $allowed_status = ['active', 'pending', 'inactive'];

        if ($username === '' || $password === '' || $fullname === '' || $position === '' || !$department_id) {
            echo json_encode(['success' => false, 'message' => 'กรุณากรอกข้อมูลที่จำเป็นให้ครบ (รวมแผนก)']);
            exit;
        }
        if (strlen($password) < 6) {
            echo json_encode(['success' => false, 'message' => 'รหัสผ่านต้องยาวอย่างน้อย 6 ตัวอักษร']);
            exit;
        }
        if (mb_strlen($username, 'UTF-8') > 50 || mb_strlen($fullname, 'UTF-8') > 100 || mb_strlen($position, 'UTF-8') > 100 || mb_strlen($phone, 'UTF-8') > 20) {
            echo json_encode(['success' => false, 'message' => 'ข้อมูลบางช่องยาวเกินกำหนด']);
            exit;
        }
        if (!in_array($role, $allowed_role, true) || !in_array($status, $allowed_status, true)) {
            echo json_encode(['success' => false, 'message' => 'สิทธิ์/สถานะไม่ถูกต้อง']);
            exit;
        }

        $cidParsed = $parseCidHash($cidRaw);
        if (!$cidParsed['ok']) {
            echo json_encode(['success' => false, 'message' => $cidParsed['error']]);
            exit;
        }
        $hashCid = $cidParsed['hash'];

        $check = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $check->execute([$username]);
        if ($check->fetch()) {
            echo json_encode(['success' => false, 'message' => 'ชื่อผู้ใช้นี้มีอยู่ในระบบแล้ว']);
            exit;
        }
        if ($hashCid !== null) {
            $dupCid = $pdo->prepare("SELECT id FROM users WHERE hash_cid = ?");
            $dupCid->execute([$hashCid]);
            if ($dupCid->fetch()) {
                echo json_encode(['success' => false, 'message' => 'เลขบัตรประชาชนนี้ถูกผูกกับบัญชีอื่นแล้ว']);
                exit;
            }
        }

        // INSERT ผู้ใช้ + assign บทบาท ต้องสำเร็จหรือล้มเหลวไปด้วยกัน มิฉะนั้นจะเหลือผู้ใช้
        // ที่ล็อกอินได้แต่ไม่มีบทบาท (ถูกปฏิเสธทุกหน้า) — ครอบด้วยธุรกรรมเดียว
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO users (username, password, fullname, position, department, department_id, phone, hash_cid, status)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $username,
            password_hash($password, PASSWORD_DEFAULT),
            $fullname, $position, $department, $department_id, $phone ?: null, $hashCid, $status,
        ]);
        $newId = (int)$pdo->lastInsertId();
        assignRoleByCode($pdo, $newId, $role);
        $pdo->commit();

        if (!empty($_FILES['avatar']) && (int)($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $avFile = saveUserAvatar($newId, $_FILES['avatar'], null);
                $pdo->prepare("UPDATE users SET avatar_path = ? WHERE id = ?")->execute([$avFile, $newId]);
            } catch (RuntimeException $avErr) {
                error_log("user_action: avatar upload skipped on create user {$newId}: " . $avErr->getMessage());
            }
        }
        error_log("user_action: admin {$_SESSION['user_id']} created user {$newId} ({$username}, role={$role}, status={$status}, dept_id={$department_id})");
        logAudit('create_user', 'user', $newId, "เพิ่มผู้ใช้ {$username} (role={$role}, แผนก={$department})");
        echo json_encode(['success' => true, 'message' => 'เพิ่มผู้ใช้เรียบร้อยแล้ว']);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'คำสั่งไม่ถูกต้อง']);
} catch (Throwable $e) {
    // Throwable ไม่ใช่แค่ PDOException — assignRoleByCode() โยน InvalidArgumentException
    // ถ้ารหัสบทบาทไม่มีจริง ต้องไม่ปล่อยให้ fatal error หลุดไปหา caller ที่รอ JSON
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("user_action DB error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการบันทึก กรุณาลองใหม่']);
}
