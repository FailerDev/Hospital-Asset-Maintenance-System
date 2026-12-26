<?php
$pageTitle = "แจ้งซ่อมครุภัณฑ์";

require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn()) {
    header('Location: login');
    exit;
}

$currentUserDeptId = (int)($_SESSION['department_id'] ?? 0);
if (!$currentUserDeptId && !canManage()) {
    $ds = $pdo->prepare("SELECT department_id FROM users WHERE id = ? LIMIT 1");
    $ds->execute([(int)$_SESSION['user_id']]);
    $currentUserDeptId = (int)$ds->fetchColumn();
    if ($currentUserDeptId) $_SESSION['department_id'] = $currentUserDeptId;
}

// =============================================================================
// POST: submit repair (validate + transaction + แยก notification)
// =============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_repair'])) {
    if (!verifyCsrfToken()) {
        $_SESSION['error'] = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่";
        header("Location: repair");
        exit;
    }

    // ---- ดึงค่า + trim ----
    $asset_id             = !empty($_POST['asset_id']) ? (int)$_POST['asset_id'] : null;
    $staff_name           = trim((string)($_POST['staff_name']           ?? ''));
    $contact_phone        = trim((string)($_POST['contact_phone']        ?? ''));
    $department           = trim((string)($_POST['department']           ?? ''));
    $repair_location      = trim((string)($_POST['repair_location']      ?? ''));
    $model                = trim((string)($_POST['model']                ?? ''));
    $asset_category_label = trim((string)($_POST['asset_category_label'] ?? ''));
    $serial_number        = trim((string)($_POST['serial_number']        ?? ''));
    $problem_description  = trim((string)($_POST['problem_description']  ?? ''));
    $urgency = in_array($_POST['urgency'] ?? '', ['ปกติ','ด่วน','ด่วนมาก'], true) ? $_POST['urgency'] : 'ปกติ';

    // ---- Validate required fields ----
    $errors = [];
    if ($staff_name === '')          { $errors[] = 'กรุณากรอกชื่อ-นามสกุล'; }
    if ($repair_location === '')     { $errors[] = 'กรุณากรอกสถานที่ตั้ง'; }
    if ($model === '')               { $errors[] = 'กรุณากรอกชื่อ/รุ่นครุภัณฑ์'; }
    if ($serial_number === '')       { $errors[] = 'กรุณากรอกเลขครุภัณฑ์'; }
    if ($problem_description === '') { $errors[] = 'กรุณากรอกรายละเอียดปัญหา'; }

    // ---- Length limits ตาม DB schema ----
    if (mb_strlen($staff_name)           > 255)   { $errors[] = 'ชื่อ-นามสกุลยาวเกิน 255 ตัวอักษร'; }
    if (mb_strlen($contact_phone)        > 20)    { $errors[] = 'เบอร์ติดต่อยาวเกิน 20 ตัวอักษร'; }
    if (mb_strlen($department)           > 255)   { $errors[] = 'แผนกยาวเกิน 255 ตัวอักษร'; }
    if (mb_strlen($repair_location)      > 255)   { $errors[] = 'สถานที่ตั้งยาวเกิน 255 ตัวอักษร'; }
    if (mb_strlen($model)                > 255)   { $errors[] = 'ชื่อ/รุ่นยาวเกิน 255 ตัวอักษร'; }
    if (mb_strlen($asset_category_label) > 100)   { $errors[] = 'ประเภทย่อยยาวเกิน 100 ตัวอักษร'; }
    if (mb_strlen($serial_number)        > 100)   { $errors[] = 'เลขครุภัณฑ์ยาวเกิน 100 ตัวอักษร'; }
    if (mb_strlen($problem_description)  > 5000)  { $errors[] = 'รายละเอียดปัญหายาวเกิน 5000 ตัวอักษร'; }

    if (!empty($errors)) {
        $_SESSION['old_repair'] = [
            'asset_id'             => $asset_id,
            'staff_name'           => $staff_name,
            'contact_phone'        => $contact_phone,
            'department'           => $department,
            'repair_location'      => $repair_location,
            'model'                => $model,
            'asset_category_label' => $asset_category_label,
            'serial_number'        => $serial_number,
            'urgency'              => $urgency,
            'problem_description'  => $problem_description,
        ];
        $_SESSION['error'] = implode(' · ', $errors);
        header("Location: repair");
        exit;
    }

    // ---- ตรวจ asset ด้วย FOR UPDATE + Insert + update asset ใน transaction เดียว ----
    $repair_id  = null;
    $repairData = null;
    try {
        $pdo->beginTransaction();

        if ($asset_id !== null) {
            $ast = $pdo->prepare("SELECT id, status, department_id FROM assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $ast->execute([$asset_id]);
            $assetRow = $ast->fetch(PDO::FETCH_ASSOC);
            if (!$assetRow) {
                $pdo->rollBack();
                $_SESSION['error'] = 'ไม่พบครุภัณฑ์ที่เลือก (อาจถูกลบหรือไม่มีในระบบ)';
                header("Location: repair"); exit;
            }
            if ($assetRow['status'] === 'จำหน่าย') {
                $pdo->rollBack();
                $_SESSION['error'] = 'ครุภัณฑ์นี้จำหน่ายไปแล้ว ไม่สามารถแจ้งซ่อมได้';
                header("Location: repair"); exit;
            }
            if ($assetRow['status'] === 'ส่งซ่อม') {
                $pdo->rollBack();
                $_SESSION['error'] = 'ครุภัณฑ์นี้กำลังถูกแจ้งซ่อมอยู่แล้ว — กรุณารอให้สถานะเปลี่ยน';
                header("Location: repair"); exit;
            }
            if (!canManage()) {
                $assetDeptId = (int)($assetRow['department_id'] ?? 0);
                if ($currentUserDeptId === 0 || $assetDeptId === 0 || $currentUserDeptId !== $assetDeptId) {
                    $pdo->rollBack();
                    $_SESSION['error'] = 'ครุภัณฑ์นี้ไม่ได้อยู่ในแผนกของคุณ';
                    header("Location: repair"); exit;
                }
            }
            // กันแจ้งซ่อมซ้ำซ้อนแม้ asset ยังมีสถานะ 'ชำรุด'
            $actChk = $pdo->prepare("SELECT COUNT(*) FROM repairs WHERE asset_id = ? AND status != 'ซ่อมเสร็จ'");
            $actChk->execute([$asset_id]);
            if ((int)$actChk->fetchColumn() > 0) {
                $pdo->rollBack();
                $_SESSION['error'] = 'ครุภัณฑ์นี้มีรายการซ่อมที่ยังไม่เสร็จอยู่แล้ว';
                header("Location: repair"); exit;
            }
        }

        $stmt = $pdo->prepare("INSERT INTO repairs
            (asset_id, staff_name, contact_phone, department, repair_location, model, asset_category_label, serial_number, urgency, problem_description, status, user_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'รอดำเนินการ', ?)");
        $stmt->execute([
            $asset_id, $staff_name, $contact_phone ?: null, $department ?: null,
            $repair_location, $model, $asset_category_label, $serial_number,
            $urgency, $problem_description, (int)$_SESSION['user_id']
        ]);
        $repair_id = (int)$pdo->lastInsertId();

        if ($asset_id !== null) {
            // เปลี่ยนทั้ง 'ใช้งานได้' และ 'ชำรุด' เป็น 'ส่งซ่อม' (ไม่ทับ 'จำหน่าย')
            $up = $pdo->prepare("UPDATE assets SET status = 'ส่งซ่อม' WHERE id = ? AND status IN ('ใช้งานได้', 'ชำรุด')");
            $up->execute([$asset_id]);
        }

        $pdo->commit();

        // Build payload สำหรับ notification (เฉพาะกรณี commit สำเร็จ)
        $repairData = [
            'id'                   => $repair_id,
            'asset_id'             => $asset_id,
            'staff_name'           => $staff_name,
            'contact_phone'        => $contact_phone,
            'department'           => $department,
            'repair_location'      => $repair_location,
            'model'                => $model,
            'asset_category_label' => $asset_category_label,
            'serial_number'        => $serial_number,
            'urgency'              => $urgency,
            'problem_description'  => $problem_description,
            'status'               => 'รอดำเนินการ',
            'user_id'              => (int)$_SESSION['user_id'],
            'created_at'           => date('Y-m-d H:i:s'),
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log("Error submitting repair: " . $e->getMessage());
        $_SESSION['error'] = "เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง";
        header("Location: repair");
        exit;
    }

    // ---- Notification (แยก try-catch — fail ไม่ wipe success ของการ insert) ----
    $channels = [];
    try {
        $notificationResults = sendAllRepairNotifications($repairData);
        if (!empty($notificationResults['telegram'])) { $channels[] = 'Telegram'; }
        if (!empty($notificationResults['moph']))     { $channels[] = 'MOPH Line'; }
    } catch (Throwable $e) {
        error_log("Repair notification error: " . $e->getMessage());
    }

    $message = "บันทึกการส่งซ่อมเรียบร้อย (เลขที่: R" . str_pad((string)$repair_id, 4, '0', STR_PAD_LEFT) . ")";
    if (!empty($channels)) {
        $message .= " · แจ้งเตือนผ่าน: " . implode(', ', $channels);
    }
    $_SESSION['success'] = $message;
    header("Location: repair");
    exit;
}

// =============================================================================
// Data for view
// =============================================================================
// User role: เห็น asset เฉพาะแผนกตัวเอง (strict — assets ที่ department_id = NULL จะไม่เห็น)
// Admin/Editor: เห็นทุก asset (ยกเว้นที่ส่งซ่อมหรือจำหน่ายแล้ว)
if (canManage()) {
    $assets = $pdo->query("
        SELECT id, name, asset_code, category, location, responsible_person, department_id
        FROM assets
        WHERE status NOT IN ('ส่งซ่อม', 'จำหน่าย') AND deleted_at IS NULL
        ORDER BY name
    ")->fetchAll(PDO::FETCH_ASSOC);
} else {
    $stmt = $pdo->prepare("
        SELECT id, name, asset_code, category, location, responsible_person, department_id
        FROM assets
        WHERE status NOT IN ('ส่งซ่อม', 'จำหน่าย') AND deleted_at IS NULL
          AND department_id = ?
        ORDER BY name
    ");
    $stmt->execute([$currentUserDeptId]);
    $assets = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$preselectedAssetId = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : 0;
$preselectNotice = '';

// รองรับ ?code=XXX (lookup asset_code → id) — user ทั่วไปจำกัดเฉพาะแผนกตัวเองเท่านั้น
if ($preselectedAssetId === 0 && !empty($_GET['code'])) {
    if (canManage()) {
        $codeLookup = $pdo->prepare("SELECT id FROM assets WHERE asset_code = ? AND status NOT IN ('ส่งซ่อม', 'จำหน่าย') AND deleted_at IS NULL LIMIT 1");
        $codeLookup->execute([trim((string)$_GET['code'])]);
        $preselectedAssetId = (int)$codeLookup->fetchColumn();
    } elseif ($currentUserDeptId > 0) {
        $codeLookup = $pdo->prepare("SELECT id FROM assets WHERE asset_code = ? AND department_id = ? AND status NOT IN ('ส่งซ่อม', 'จำหน่าย') AND deleted_at IS NULL LIMIT 1");
        $codeLookup->execute([trim((string)$_GET['code']), $currentUserDeptId]);
        $preselectedAssetId = (int)$codeLookup->fetchColumn();
    }
}

// แจ้งเตือนหากสแกน QR (?asset_id=X) แต่ครุภัณฑ์ไม่สามารถแจ้งซ่อมได้
if ($preselectedAssetId > 0) {
    $selectableIds = array_map(fn($x) => (int)$x['id'], $assets);
    if (!in_array($preselectedAssetId, $selectableIds, true)) {
        $chk = $pdo->prepare("SELECT name, asset_code, status, department_id FROM assets WHERE id = ? AND deleted_at IS NULL LIMIT 1");
        $chk->execute([$preselectedAssetId]);
        $chkRow = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$chkRow) {
            $preselectNotice = 'ไม่พบครุภัณฑ์ที่ระบุในระบบ (อาจถูกลบแล้ว)';
        } elseif ($chkRow['status'] === 'ส่งซ่อม') {
            $preselectNotice = 'ครุภัณฑ์ "' . $chkRow['name'] . '" กำลังอยู่ระหว่างส่งซ่อมอยู่แล้ว ไม่สามารถแจ้งซ่อมซ้ำได้';
        } elseif ($chkRow['status'] === 'จำหน่าย') {
            $preselectNotice = 'ครุภัณฑ์ "' . $chkRow['name'] . '" จำหน่ายไปแล้ว ไม่สามารถแจ้งซ่อมได้';
        } elseif (!canManage() && (int)($chkRow['department_id'] ?? 0) !== $currentUserDeptId) {
            $preselectNotice = 'ครุภัณฑ์ "' . $chkRow['name'] . '" อยู่ในแผนกอื่น คุณสามารถแจ้งซ่อมได้เฉพาะครุภัณฑ์ในแผนกของคุณเท่านั้น';
        }
    }
}

$oldRepair = $_SESSION['old_repair'] ?? [];
unset($_SESSION['old_repair']);
if ($preselectedAssetId === 0 && !empty($oldRepair['asset_id'])) {
    $preselectedAssetId = (int)$oldRepair['asset_id'];
}
$oldUrgency = $oldRepair['urgency'] ?? 'ปกติ';

if (canManage()) {
    $recentRepairs = $pdo->query("
        SELECT r.id, r.model, r.staff_name, r.urgency, r.status, r.created_at, u.fullname AS user_fullname
        FROM repairs r LEFT JOIN users u ON r.user_id = u.id
        ORDER BY r.created_at DESC LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);

    $sc = $pdo->query("
        SELECT status, COUNT(*) as count FROM repairs
        WHERE DATE(created_at) = CURDATE() GROUP BY status
    ");
    $statusCounts = $sc->fetchAll(PDO::FETCH_KEY_PAIR);
} else {
    $rs = $pdo->prepare("
        SELECT r.id, r.model, r.staff_name, r.urgency, r.status, r.created_at
        FROM repairs r WHERE r.user_id = ? ORDER BY r.created_at DESC LIMIT 10
    ");
    $rs->execute([$_SESSION['user_id']]);
    $recentRepairs = $rs->fetchAll(PDO::FETCH_ASSOC);

    $sc = $pdo->prepare("
        SELECT status, COUNT(*) as count FROM repairs
        WHERE user_id = ? AND DATE(created_at) = CURDATE() GROUP BY status
    ");
    $sc->execute([$_SESSION['user_id']]);
    $statusCounts = $sc->fetchAll(PDO::FETCH_KEY_PAIR);
}

$flashSuccess = $_SESSION['success'] ?? '';
$flashError   = $_SESSION['error']   ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$repairToneMap = [
    'รอดำเนินการ'  => 'fl-tone-warn',
    'รับงานแล้ว'   => 'fl-tone-info',
    'กำลังซ่อม'    => 'fl-tone-brand',
    'รออะไหล่'     => 'fl-tone-warn',
    'ส่งต่อภายนอก' => 'fl-tone-info',
    'ซ่อมเสร็จ'    => 'fl-tone-ok',
];
$urgencyToneMap = [
    'ปกติ'    => 'fl-tone-ok',
    'ด่วน'    => 'fl-tone-warn',
    'ด่วนมาก' => 'fl-tone-bad',
];

include __DIR__ . '/../src/header.php';
?>

<style>
.repair-search-input { padding-right: 2.25rem; }
.repair-recent-card {
    background: var(--sunken);
    transition: background-color 0.15s ease, border-color 0.15s ease;
}
.repair-recent-card:hover {
    background: var(--surface);
    border-color: var(--card-border);
}
.repair-search-item { transition: background-color 0.12s ease; }
.repair-search-item:hover { background-color: var(--sunken); }
</style>

<div class="max-w-7xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม', 'href' => canManage() ? 'repair_list' : 'my_repairs'],
        ['label' => 'แจ้งซ่อมครุภัณฑ์'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">แจ้งซ่อมครุภัณฑ์</h2>
            <p class="text-sm fl-t-sub mt-0.5">ผู้แจ้ง: <?php echo htmlspecialchars($_SESSION['fullname'] ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="scan_qr" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-qrcode text-xs" aria-hidden="true"></i>สแกน QR ครุภัณฑ์
            </a>
            <a href="<?php echo canManage() ? 'repair_list' : 'my_repairs'; ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-list text-xs" aria-hidden="true"></i><?php echo canManage() ? 'รายการส่งซ่อมทั้งหมด' : 'รายการของฉัน'; ?>
            </a>
        </div>
    </div>

    <?php if ($flashSuccess !== '') echo renderFlash('ok', $flashSuccess); ?>
    <?php if ($flashError !== '') echo renderFlash('bad', $flashError); ?>
    <?php if ($preselectNotice !== '') echo renderFlash('warn', $preselectNotice); ?>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- ============= ฟอร์มส่งซ่อม ============= -->
        <div class="lg:col-span-2">
            <div class="fl-box">
                <div class="fl-box-head">
                    <h3>
                        <i class="fa-solid fa-screwdriver-wrench fl-t-brand" aria-hidden="true"></i>
                        ฟอร์มส่งซ่อม
                    </h3>
                </div>
                <div class="fl-box-body">
                    <form method="POST" id="repairForm" class="space-y-5">
                        <?php echo csrfField(); ?>

                        <!-- เลือกครุภัณฑ์ -->
                        <div class="fl-bg-sunken border fl-bd rounded-xl p-4 space-y-3">
                            <div class="flex items-center justify-between gap-2 flex-wrap">
                                <h4 class="text-sm font-bold fl-t-strong flex items-center gap-2">
                                    <i class="fa-solid fa-magnifying-glass fl-t-brand text-xs" aria-hidden="true"></i>
                                    ค้นหาครุภัณฑ์
                                </h4>
                                <?php if (!canManage()): ?>
                                    <span class="fl-status fl-tone-neutral">
                                        <i class="fa-solid fa-filter text-[10px]" aria-hidden="true"></i>เฉพาะแผนก <?php echo htmlspecialchars($_SESSION['department'] ?? '-', ENT_QUOTES, 'UTF-8'); ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <?php if (!canManage() && empty($assets)): ?>
                                <?php echo renderFlash('warn', 'ยังไม่มีครุภัณฑ์ของแผนก "' . ($_SESSION['department'] ?? '') . '" ในระบบ — ติดต่อแอดมินเพื่อระบุแผนกครุภัณฑ์ หรือกรอกข้อมูลด้านล่างเพื่อแจ้งซ่อมโดยไม่ผูกครุภัณฑ์'); ?>
                            <?php endif; ?>
                            <div>
                                <label for="asset-search" class="cc-label">ค้นหาครุภัณฑ์ (พิมพ์เพื่อค้นหา)</label>
                                <div class="relative">
                                    <input type="text" id="asset-search"
                                           class="cc-input repair-search-input"
                                           placeholder="พิมพ์ชื่อ/รุ่น, เลขครุภัณฑ์, สถานที่ตั้ง, ผู้รับผิดชอบ ..."
                                           autocomplete="off" onkeyup="filterAssets()">
                                    <i class="fa-solid fa-magnifying-glass absolute right-3 top-1/2 -translate-y-1/2 fl-t-sub text-xs" aria-hidden="true"></i>
                                </div>

                                <div id="asset-search-results" class="mt-2 max-h-60 overflow-y-auto hidden border fl-bd rounded-lg shadow-sm" style="background: var(--surface);"></div>

                                <label for="asset-select" class="sr-only">เลือกครุภัณฑ์จากระบบ</label>
                                <select name="asset_id" id="asset-select" class="cc-select mt-2" onchange="fillAssetInfo(this)">
                                    <option value="">-- เลือกครุภัณฑ์จากระบบ --</option>
                                    <?php foreach ($assets as $a):
                                        $catMeta = assetCategoryMeta($a['category']);
                                        $selected = ((int)$a['id'] === $preselectedAssetId) ? 'selected' : '';
                                    ?>
                                        <option value="<?php echo (int)$a['id']; ?>" <?php echo $selected; ?>
                                                data-name="<?php echo htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                                data-category="<?php echo htmlspecialchars($a['category'], ENT_QUOTES, 'UTF-8'); ?>"
                                                data-category-label="<?php echo htmlspecialchars($catMeta['label'], ENT_QUOTES, 'UTF-8'); ?>"
                                                data-code="<?php echo htmlspecialchars($a['asset_code'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                                data-location="<?php echo htmlspecialchars($a['location'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                                data-responsible="<?php echo htmlspecialchars($a['responsible_person'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <?php echo htmlspecialchars('[' . $catMeta['label'] . '] ' . $a['name'] . ' (' . ($a['asset_code'] ?? '-') . ') - ' . ($a['location'] ?? '-') . ' - ผู้รับผิดชอบ: ' . $a['responsible_person'], ENT_QUOTES, 'UTF-8'); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="text-xs fl-t-sub mt-1">หากไม่พบครุภัณฑ์ในระบบ ให้กรอกข้อมูลด้านล่าง</p>
                            </div>
                        </div>

                        <!-- ข้อมูลครุภัณฑ์ -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label for="repair_model" class="cc-label">ชื่อ/รุ่นครุภัณฑ์ <span class="text-rose-500">*</span></label>
                                <input type="text" name="model" id="repair_model" required maxlength="255"
                                       value="<?php echo htmlspecialchars($oldRepair['model'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                       class="cc-input"
                                       placeholder="เช่น Dell OptiPlex 7070, เตียงตรวจ Hill-Rom ...">
                            </div>

                            <div>
                                <label for="repair_cat_label" class="cc-label">ประเภทย่อย</label>
                                <input type="text" name="asset_category_label" id="repair_cat_label" maxlength="100"
                                       value="<?php echo htmlspecialchars($oldRepair['asset_category_label'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                       class="cc-input"
                                       placeholder="Notebook / เตียงตรวจ / โต๊ะ / รถพยาบาล ...">
                                <p class="text-xs fl-t-sub mt-1">จะเติมอัตโนมัติเมื่อเลือกจากรายการด้านบน</p>
                            </div>

                            <div>
                                <label for="repair_serial" class="cc-label">เลขครุภัณฑ์ <span class="text-rose-500">*</span></label>
                                <input type="text" name="serial_number" id="repair_serial" required maxlength="100"
                                       value="<?php echo htmlspecialchars($oldRepair['serial_number'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                       class="cc-input font-mono"
                                       placeholder="เช่น IT001, WR001">
                            </div>

                            <div>
                                <label for="repair_location" class="cc-label">สถานที่ตั้ง <span class="text-rose-500">*</span></label>
                                <input type="text" name="repair_location" id="repair_location" required maxlength="255"
                                       value="<?php echo htmlspecialchars($oldRepair['repair_location'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                       class="cc-input"
                                       placeholder="เช่น แผนก IT, ห้องตรวจ OPD">
                            </div>
                        </div>

                        <!-- ข้อมูลผู้ส่งซ่อม -->
                        <div class="fl-bg-sunken border fl-bd rounded-xl p-4">
                            <h4 class="text-sm font-bold fl-t-strong mb-3 flex items-center gap-2">
                                <i class="fa-regular fa-user fl-t-brand text-xs" aria-hidden="true"></i>
                                ข้อมูลผู้ส่งซ่อม
                            </h4>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <label for="staff_name" class="cc-label">ชื่อ-นามสกุล <span class="text-rose-500">*</span></label>
                                    <input type="text" name="staff_name" id="staff_name" required maxlength="255"
                                           value="<?php echo htmlspecialchars($oldRepair['staff_name'] ?? ($_SESSION['fullname'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                           class="cc-input"
                                           placeholder="กรุณากรอกชื่อ-นามสกุล">
                                </div>

                                <div>
                                    <label for="repair_department" class="cc-label">แผนก/ฝ่าย</label>
                                    <input type="text" name="department" id="repair_department" maxlength="255"
                                           value="<?php echo htmlspecialchars($oldRepair['department'] ?? ($_SESSION['department'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                           class="cc-input"
                                           placeholder="เช่น แผนก IT, ฝ่ายการแพทย์">
                                </div>

                                <div class="md:col-span-2">
                                    <label for="contact_phone" class="cc-label">เบอร์ติดต่อ</label>
                                    <input type="tel" name="contact_phone" id="contact_phone" maxlength="20"
                                           value="<?php echo htmlspecialchars($oldRepair['contact_phone'] ?? ($_SESSION['phone'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                           class="cc-input"
                                           placeholder="เช่น 089-123-4567">
                                </div>
                            </div>
                        </div>

                        <!-- ข้อมูลการซ่อม -->
                        <div class="fl-bg-sunken border fl-bd rounded-xl p-4 space-y-4">
                            <h4 class="text-sm font-bold fl-t-strong flex items-center gap-2">
                                <i class="fa-solid fa-circle-info fl-t-brand text-xs" aria-hidden="true"></i>
                                ข้อมูลการซ่อม
                            </h4>
                            <div>
                                <span class="cc-label">ความเร่งด่วน <span class="text-rose-500">*</span></span>
                                <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                                    <?php
                                    $urgencyOpts = [
                                        ['ปกติ',     'fl-tone-ok',   'fa-circle-check'],
                                        ['ด่วน',     'fl-tone-warn', 'fa-circle-exclamation'],
                                        ['ด่วนมาก',  'fl-tone-bad',  'fa-triangle-exclamation'],
                                    ];
                                    foreach ($urgencyOpts as [$val, $toneCls, $icon]):
                                        $checked = ($oldUrgency === $val);
                                    ?>
                                    <label class="relative flex cursor-pointer">
                                        <input type="radio" name="urgency" value="<?php echo $val; ?>" class="sr-only" data-tone="<?php echo $toneCls; ?>" <?php echo $checked ? 'checked' : ''; ?>>
                                        <div class="radio-option flex items-center justify-center gap-2 w-full p-3 border-2 rounded-xl transition-all font-semibold text-sm <?php echo $checked ? 'fl-toned ' . $toneCls : 'fl-bd'; ?>" style="<?php echo $checked ? '' : 'background: var(--surface);'; ?>">
                                            <i class="fa-solid <?php echo $icon; ?>" aria-hidden="true"></i>
                                            <span><?php echo $val; ?></span>
                                        </div>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <div>
                                <div class="flex items-center justify-between mb-1">
                                    <label for="problem_description" class="cc-label" style="margin-bottom: 0;">รายละเอียดปัญหา <span class="text-rose-500">*</span></label>
                                    <span id="problemCounter" class="text-xs fl-t-sub pm-num">0 / 5000</span>
                                </div>
                                <textarea name="problem_description" id="problem_description" required rows="4" maxlength="5000"
                                          class="cc-textarea"
                                          placeholder="อธิบายปัญหาที่เกิดขึ้นอย่างละเอียด..."><?php echo htmlspecialchars($oldRepair['problem_description'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                                <p class="text-xs fl-t-sub mt-1">กรุณาอธิบายปัญหาอย่างชัดเจนเพื่อให้ทีมซ่อมสามารถวินิจฉัยปัญหาได้ถูกต้อง</p>
                            </div>
                        </div>

                        <div class="flex flex-col sm:flex-row gap-3 pt-2">
                            <button type="button" id="resetBtn" class="flex-1 cc-btn cc-btn-ghost">
                                <i class="fa-solid fa-rotate-left text-xs" aria-hidden="true"></i>
                                ล้างข้อมูล
                            </button>
                            <button type="submit" name="submit_repair" id="submitBtn" class="flex-1 cc-btn cc-btn-primary">
                                <i class="fa-solid fa-paper-plane text-xs" id="submitIcon" aria-hidden="true"></i>
                                <span id="submitText">ส่งคำร้องขอซ่อม</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- ============= สถานะวันนี้ + Recent ============= -->
        <div class="lg:col-span-1 space-y-5">
            <div class="fl-box">
                <div class="fl-box-head">
                    <h3>
                        <i class="fa-solid fa-chart-simple fl-t-brand" aria-hidden="true"></i>
                        <?php echo canManage() ? 'สถานะวันนี้ (ทั้งหมด)' : 'สถานะวันนี้'; ?>
                    </h3>
                </div>
                <div class="fl-box-body space-y-3">
                    <?php foreach (repairStatuses() as $status):
                        $sMeta = repairStatusMeta($status);
                        $sTone = $repairToneMap[$status] ?? 'fl-tone-neutral';
                        $count = (int)($statusCounts[$status] ?? 0);
                    ?>
                    <div class="flex justify-between items-center">
                        <span class="text-sm fl-t-sub"><?php echo htmlspecialchars($sMeta['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <span class="fl-status <?php echo $sTone; ?> pm-num">
                            <i class="fa-solid <?php echo $sMeta['icon']; ?> text-[10px]" aria-hidden="true"></i>
                            <?php echo number_format($count); ?> รายการ
                        </span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- รายการส่งซ่อมล่าสุด -->
            <div class="fl-box">
                <div class="fl-box-head">
                    <h3>
                        <i class="fa-solid fa-clock-rotate-left fl-t-brand" aria-hidden="true"></i>
                        <?php echo canManage() ? 'รายการล่าสุด (ทั้งหมด)' : 'รายการล่าสุดของฉัน'; ?>
                    </h3>
                </div>
                <div class="fl-box-body">
                    <div class="space-y-2">
                        <?php if (empty($recentRepairs)): ?>
                            <div class="fl-empty py-6">
                                <i class="fa-solid fa-inbox" aria-hidden="true"></i>
                                <p>ยังไม่มีรายการส่งซ่อม</p>
                            </div>
                        <?php else: ?>
                            <?php foreach ($recentRepairs as $rp):
                                $statusMeta  = repairStatusMeta($rp['status']);
                                $urgencyMeta = repairUrgencyMeta($rp['urgency']);
                                $sTone = $repairToneMap[$rp['status']] ?? 'fl-tone-neutral';
                                $uTone = $urgencyToneMap[$rp['urgency']] ?? 'fl-tone-neutral';
                                $detailHref  = can('repair.repair.manage')
                                    ? 'repair_list?' . http_build_query([
                                        'q'          => (string)$rp['id'],
                                        'start_date' => date('Y-m-d', strtotime($rp['created_at'])),
                                        'end_date'   => date('Y-m-d', strtotime($rp['created_at'])),
                                    ])
                                    : 'my_repairs';
                            ?>
                            <a href="<?php echo htmlspecialchars($detailHref, ENT_QUOTES, 'UTF-8'); ?>" class="block p-3 rounded-xl border fl-bd repair-recent-card">
                                <div class="flex justify-between items-start gap-2 mb-1">
                                    <div class="flex-1 min-w-0">
                                        <p class="text-xs fl-t-sub font-mono">#R<?php echo str_pad((string)$rp['id'], 4, '0', STR_PAD_LEFT); ?></p>
                                        <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($rp['model'], ENT_QUOTES, 'UTF-8'); ?></p>
                                        <p class="text-xs fl-t-sub truncate">
                                            <?php echo htmlspecialchars($rp['staff_name'], ENT_QUOTES, 'UTF-8'); ?>
                                            <?php if (canManage() && !empty($rp['user_fullname']) && $rp['user_fullname'] !== $rp['staff_name']): ?>
                                                <span> · โดย <?php echo htmlspecialchars($rp['user_fullname'], ENT_QUOTES, 'UTF-8'); ?></span>
                                            <?php endif; ?>
                                        </p>
                                    </div>
                                    <span class="fl-status <?php echo $sTone; ?>">
                                        <?php echo htmlspecialchars($statusMeta['label'], ENT_QUOTES, 'UTF-8'); ?>
                                    </span>
                                </div>
                                <div class="flex justify-between items-center gap-2 mt-1.5">
                                    <span class="text-xs fl-t-sub">
                                        <?php echo htmlspecialchars(thaiDate($rp['created_at'], true), ENT_QUOTES, 'UTF-8'); ?>
                                    </span>
                                    <span class="fl-status <?php echo $uTone; ?>">
                                        <i class="fa-solid <?php echo $urgencyMeta['icon']; ?> text-[10px]" aria-hidden="true"></i>
                                        <?php echo htmlspecialchars($urgencyMeta['label'], ENT_QUOTES, 'UTF-8'); ?>
                                    </span>
                                </div>
                            </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <div class="mt-4 pt-3 border-t fl-bd">
                        <a href="<?php echo canManage() ? 'repair_list' : 'my_repairs'; ?>" class="cc-btn cc-btn-ghost w-full">
                            <i class="fa-solid fa-list text-xs" aria-hidden="true"></i>
                            <?php echo canManage() ? 'ดูรายการทั้งหมด' : 'ดูรายการทั้งหมดของฉัน'; ?>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// ===== Asset search dropdown =====
function filterAssets() {
    const searchInput   = document.getElementById('asset-search');
    const selectElement = document.getElementById('asset-select');
    const searchResults = document.getElementById('asset-search-results');
    const searchTerm    = searchInput.value.toLowerCase().trim();

    searchResults.innerHTML = '';
    searchResults.classList.add('hidden');

    if (searchTerm.length < 2) return;

    const options = selectElement.querySelectorAll('option');
    let found = false;
    options.forEach(option => {
        if (option.value && option.textContent.toLowerCase().includes(searchTerm)) {
            found = true;
            const item = document.createElement('div');
            item.className = 'px-3 py-2 cursor-pointer border-b fl-bd last:border-b-0 repair-search-item';

            const titleDiv = document.createElement('div');
            titleDiv.className = 'font-semibold text-sm fl-t-strong';
            titleDiv.appendChild(document.createTextNode((option.getAttribute('data-name') || '') + ' '));
            const catSpan = document.createElement('span');
            catSpan.className = 'text-xs fl-t-sub font-normal';
            catSpan.textContent = '[' + (option.getAttribute('data-category-label') || '') + ']';
            titleDiv.appendChild(catSpan);

            const metaDiv = document.createElement('div');
            metaDiv.className = 'text-xs fl-t-sub';
            metaDiv.textContent =
                'เลขครุภัณฑ์: ' + (option.getAttribute('data-code') || '-') + ' | ' +
                'สถานที่: ' + (option.getAttribute('data-location') || '-') + ' | ' +
                'ผู้รับผิดชอบ: ' + (option.getAttribute('data-responsible') || '-');

            item.appendChild(titleDiv);
            item.appendChild(metaDiv);
            item.addEventListener('click', () => {
                selectElement.value = option.value;
                fillAssetInfo(selectElement);
                searchInput.value = '';
                searchResults.classList.add('hidden');
            });
            searchResults.appendChild(item);
        }
    });

    if (!found) {
        const noResult = document.createElement('div');
        noResult.className = 'p-3 text-center text-sm fl-t-sub';
        noResult.textContent = 'ไม่พบครุภัณฑ์ที่ตรงกับการค้นหา';
        searchResults.appendChild(noResult);
    }
    searchResults.classList.remove('hidden');
}

document.addEventListener('click', function(e) {
    const sr = document.getElementById('asset-search-results');
    const si = document.getElementById('asset-search');
    if (sr && si && !sr.contains(e.target) && e.target !== si) sr.classList.add('hidden');
});

function fillAssetInfo(select) {
    const opt = select.options[select.selectedIndex];
    if (!opt || !opt.value) return;
    const set = (name, val) => { const el = document.querySelector(`input[name="${name}"]`); if (el) el.value = val || ''; };
    set('model',                opt.getAttribute('data-name'));
    set('asset_category_label', opt.getAttribute('data-category-label'));
    set('serial_number',        opt.getAttribute('data-code'));
    set('repair_location',      opt.getAttribute('data-location'));

    const responsible = opt.getAttribute('data-responsible');
    const staffInput  = document.querySelector('input[name="staff_name"]');
    if (responsible && staffInput && !staffInput.value) staffInput.value = responsible;
}

document.addEventListener('DOMContentLoaded', function() {
    const sel = document.getElementById('asset-select');
    const hasOldModel = <?php echo !empty($oldRepair['model']) ? 'true' : 'false'; ?>;
    if (sel && sel.value && !hasOldModel) fillAssetInfo(sel);
});

// ===== Urgency radio buttons (semantic token visual selection) =====
document.addEventListener('DOMContentLoaded', function() {
    const radios = document.querySelectorAll('input[name="urgency"]');
    const applyVisualState = () => {
        radios.forEach(r => {
            const box = r.parentElement.querySelector('.radio-option');
            const tone = r.dataset.tone;
            box.classList.remove('fl-toned', 'fl-tone-ok', 'fl-tone-warn', 'fl-tone-bad', 'fl-bd');
            if (r.checked) {
                box.classList.add('fl-toned', tone);
                box.style.background = '';
            } else {
                box.classList.add('fl-bd');
                box.style.background = 'var(--surface)';
            }
        });
    };
    applyVisualState();
    radios.forEach(r => {
        r.addEventListener('change', applyVisualState);
    });
});

// ===== Character counter for problem_description =====
(function () {
    const ta = document.getElementById('problem_description');
    const counter = document.getElementById('problemCounter');
    if (!ta || !counter) return;
    const update = () => {
        const len = ta.value.length;
        counter.textContent = `${len.toLocaleString()} / 5000`;
        counter.classList.toggle('text-rose-500', len > 4500);
    };
    ta.addEventListener('input', update);
    update();
})();

// ===== Reset button (clear form + search + dropdown) =====
document.getElementById('resetBtn')?.addEventListener('click', () => {
    document.getElementById('repairForm').reset();
    document.getElementById('asset-search').value = '';
    document.getElementById('asset-search-results').classList.add('hidden');
    document.getElementById('asset-select').value = '';
    const fullnameVal   = <?php echo json_encode($_SESSION['fullname']   ?? ''); ?>;
    const departmentVal = <?php echo json_encode($_SESSION['department'] ?? ''); ?>;
    const phoneVal      = <?php echo json_encode($_SESSION['phone']      ?? ''); ?>;
    document.querySelector('input[name="staff_name"]').value    = fullnameVal;
    document.querySelector('input[name="department"]').value    = departmentVal;
    document.querySelector('input[name="contact_phone"]').value = phoneVal;
    document.querySelector('input[name="model"]').value = '';
    document.querySelector('input[name="asset_category_label"]').value = '';
    document.querySelector('input[name="serial_number"]').value = '';
    document.querySelector('input[name="repair_location"]').value = '';
    document.getElementById('problem_description').value = '';
    const normalRadio = document.querySelector('input[name="urgency"][value="ปกติ"]');
    if (normalRadio) {
        normalRadio.checked = true;
        normalRadio.dispatchEvent(new Event('change'));
    }
    document.getElementById('problem_description').dispatchEvent(new Event('input'));
});

// ===== Form submit: validate + loading state =====
document.getElementById('repairForm').addEventListener('submit', function(e) {
    const requiredFields = this.querySelectorAll('[required]');
    let invalid = null;
    requiredFields.forEach(f => {
        if (!f.value.trim()) {
            f.style.borderColor = 'var(--danger-bg)';
            invalid = invalid || f;
        } else {
            f.style.borderColor = '';
        }
    });

    if (invalid) {
        e.preventDefault();
        invalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
        invalid.focus();
        if (typeof window.pmAlert === 'function') {
            window.pmAlert('กรุณากรอกข้อมูลในช่องที่กำหนดให้ครบถ้วน', 'warning', 'ข้อมูลไม่ครบถ้วน');
        }
        return;
    }

    const btn  = document.getElementById('submitBtn');
    const icon = document.getElementById('submitIcon');
    const text = document.getElementById('submitText');
    icon.className = 'fa-solid fa-spinner fa-spin text-xs';
    text.textContent = 'กำลังส่งคำร้อง...';
    setTimeout(() => { btn.disabled = true; }, 0);
});
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
