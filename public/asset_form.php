<?php
$pageTitle = "ครุภัณฑ์";
require_once __DIR__ . '/../src/init.php';

requirePermission('asset.asset.manage');

$success_message = $_SESSION['success'] ?? '';
$error_message   = $_SESSION['error']   ?? '';
$warning_message = $_SESSION['warning'] ?? '';
unset($_SESSION['success'], $_SESSION['error'], $_SESSION['warning']);

$asset = null;
$isEdit = false;
$assetId = null;

if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $isEdit = true;
    $assetId = (int)$_GET['id'];
    $pageTitle = "แก้ไขครุภัณฑ์";
    $asset = getAssetWithSpecs($pdo, $assetId);
    if (!$asset || !empty($asset['deleted_at'])) {
        $_SESSION['error'] = 'ไม่พบข้อมูลครุภัณฑ์ที่ต้องการแก้ไข';
        header("Location: asset_list"); exit;
    }
}

$isDisposed = $isEdit && (($asset['status'] ?? '') === 'จำหน่าย');

/**
 * แปลงวันที่ วว-ดด-ปปปป (พ.ศ. หรือ ค.ศ.) หรือ YYYY-MM-DD เป็น YYYY-MM-DD (ค.ศ.)
 * คืน null เมื่อว่าง, false เมื่อรูปแบบหรือไม่ใช่วันที่จริงในปฏิทิน
 */
function thaiDateToChristian($d) {
    $d = trim((string)$d);
    if ($d === '') return null;
    $p = preg_split('/[-\/]/', $d);
    if (count($p) !== 3 || !ctype_digit($p[0]) || !ctype_digit($p[1]) || !ctype_digit($p[2])) {
        return false;
    }
    if (strlen($p[0]) === 4) {
        $y = (int)$p[0]; $m = (int)$p[1]; $day = (int)$p[2];
    } else {
        $day = (int)$p[0]; $m = (int)$p[1]; $y = (int)$p[2];
    }
    if ($y > 2400) $y -= 543;
    if ($y < 1900 || $y > 2200 || !checkdate($m, $day, $y)) {
        return false;
    }
    return sprintf('%04d-%02d-%02d', $y, $m, $day);
}
function christianDateToThai($d) {
    if (empty($d)) return '';
    $p = explode('-', $d);
    if (count($p) === 3) return $p[2] . '-' . $p[1] . '-' . ((int)$p[0] + 543);
    return '';
}

// POST: CSV import (ตรวจก่อน single-asset handler เสมอ แม้เกิด upload error)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['import_category']) || isset($_FILES['csv_file']))) {
    if (!verifyCsrfToken()) {
        $_SESSION['error'] = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่";
        header("Location: asset_form"); exit;
    }
    $uploadErr = (int)($_FILES['csv_file']['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadErr !== UPLOAD_ERR_OK) {
        $errMap = [
            UPLOAD_ERR_INI_SIZE   => 'ไฟล์มีขนาดเกินที่เซิร์ฟเวอร์กำหนด (upload_max_filesize)',
            UPLOAD_ERR_FORM_SIZE  => 'ไฟล์มีขนาดเกินที่ฟอร์มกำหนด',
            UPLOAD_ERR_PARTIAL    => 'อัปโหลดไฟล์ไม่สมบูรณ์ กรุณาลองใหม่',
            UPLOAD_ERR_NO_FILE    => 'กรุณาเลือกไฟล์ CSV ก่อนนำเข้า',
            UPLOAD_ERR_NO_TMP_DIR => 'ไม่พบโฟลเดอร์ชั่วคราวบนเซิร์ฟเวอร์',
            UPLOAD_ERR_CANT_WRITE => 'ไม่สามารถเขียนไฟล์ลงดิสก์ได้',
            UPLOAD_ERR_EXTENSION  => 'การอัปโหลดถูกยกเลิกโดยส่วนขยาย PHP',
        ];
        $_SESSION['error'] = $errMap[$uploadErr] ?? 'เกิดข้อผิดพลาดในการอัปโหลดไฟล์ CSV';
        header("Location: asset_form"); exit;
    }
    $importCategory = $_POST['import_category'] ?? '';
    if (!array_key_exists($importCategory, assetCategories())) {
        $_SESSION['error'] = "กรุณาเลือกประเภทครุภัณฑ์สำหรับการนำเข้า";
        header("Location: asset_form"); exit;
    }
    $fileName = $_FILES['csv_file']['name'];
    if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'csv') {
        $_SESSION['error'] = "กรุณาอัปโหลดไฟล์ .csv เท่านั้น";
        header("Location: asset_form"); exit;
    }
    if ($_FILES['csv_file']['size'] > 10 * 1024 * 1024) {
        $_SESSION['error'] = "ขนาดไฟล์ไม่ควรเกิน 10 MB";
        header("Location: asset_form"); exit;
    }
    if ($_FILES['csv_file']['size'] === 0) {
        $_SESSION['error'] = "ไฟล์ที่อัปโหลดว่างเปล่า";
        header("Location: asset_form"); exit;
    }

    $r = importAssetsFromCSV($pdo, $_FILES['csv_file']['tmp_name'], $importCategory);
    $catLabel = assetCategories()[$importCategory] ?? $importCategory;
    $summary = "นำเข้า {$catLabel}: สำเร็จ {$r['imported']} จาก {$r['total']} แถว";
    if ($r['skipped'] > 0) $summary .= " · ข้าม {$r['skipped']} แถว";

    if ($r['imported'] > 0) $_SESSION['success'] = $summary;
    else                    $_SESSION['error']   = $summary;

    if (!empty($r['errors'])) {
        $shown = array_slice($r['errors'], 0, 8);
        $msg = implode("\n", $shown);
        if (count($r['errors']) > 8) $msg .= "\n... และอีก " . (count($r['errors']) - 8) . " ข้อผิดพลาด";
        $_SESSION['warning'] = $msg;
    }
    header("Location: asset_form"); exit;
}

// POST: save asset (form กรอกทีละแถว)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifyCsrfToken()) {
    $error_message = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isDisposed) {
        $error_message = "ครุภัณฑ์นี้จำหน่ายไปแล้ว ไม่สามารถแก้ไขหรือเปลี่ยนสถานะกลับคืนได้";
    } else {
        $category = $_POST['category'] ?? '';
        if (!array_key_exists($category, assetCategories())) {
            $error_message = "ประเภทครุภัณฑ์ไม่ถูกต้อง";
        } else {
            $received_date_raw = trim((string)($_POST['received_date'] ?? ''));
            $received_date = thaiDateToChristian($received_date_raw);

            $priceRaw = trim((string)($_POST['price'] ?? ''));
            $priceVal = null;
            $priceInvalid = false;
            if ($priceRaw !== '') {
                if (!is_numeric($priceRaw) || (float)$priceRaw < 0) {
                    $priceInvalid = true;
                } else {
                    $priceVal = round((float)$priceRaw, 2);
                }
            }

            // การจำหน่ายพัสดุต้องผ่านขั้นตอนยื่นขอ/อนุมัติของ pm/asset/disposal.php เท่านั้น (มีเหตุผล/
            // เอกสาร/อนุมัติ) ฟอร์มนี้จึงไม่ยอมให้บันทึกสถานะ 'จำหน่าย' ตรง ๆ — ถ้าเลือกไว้ ให้คงสถานะ
            // เดิมไว้ก่อน (หรือ 'ใช้งานได้' ถ้าเป็นการเพิ่มใหม่) แล้วพาไปยื่นขอจำหน่ายแทนหลังบันทึกสำเร็จ
            $requestedStatus = in_array($_POST['status'] ?? '', assetStatuses(), true) ? $_POST['status'] : 'ใช้งานได้';
            $wantsDisposal   = ($requestedStatus === 'จำหน่าย') && ($isEdit ? (($asset['status'] ?? '') !== 'จำหน่าย') : true);

            $data = [
                'asset_code'         => trim($_POST['asset_code'] ?? '') ?: null,
                'name'               => trim($_POST['name'] ?? ''),
                'category'           => $category,
                'location'           => trim($_POST['location'] ?? '') ?: null,
                'responsible_person' => trim($_POST['responsible_person'] ?? ''),
                'department_id'      => validateDepartmentId($_POST['department_id'] ?? 0),
                'status'             => $wantsDisposal ? ($isEdit ? $asset['status'] : 'ใช้งานได้') : $requestedStatus,
                'fiscal_year'        => trim((string)($_POST['fiscal_year'] ?? '')) !== '' ? (int)$_POST['fiscal_year'] : null,
                'received_date'      => $received_date === false ? null : $received_date,
                'quantity'           => trim((string)($_POST['quantity'] ?? '')) !== '' ? max(1, (int)$_POST['quantity']) : 1,
                'price'              => $priceVal,
                'notes'              => trim($_POST['notes'] ?? '') ?: null,
            ];

            if (empty($data['name'])) {
                $error_message = "กรุณากรอกชื่อ/รุ่นครุภัณฑ์";
            } elseif ($data['department_id'] === null) {
                $error_message = "กรุณาเลือกแผนกที่รับผิดชอบ";
            } elseif (empty($data['responsible_person'])) {
                $error_message = "กรุณากรอกผู้รับผิดชอบ";
            } elseif ($received_date === false) {
                $error_message = "รูปแบบวันที่ได้รับไม่ถูกต้อง กรุณากรอก วว/ดด/ปปปป (พ.ศ.) เช่น 15/01/2567";
            } elseif ($priceInvalid) {
                $error_message = "ราคาต้องเป็นตัวเลขที่ไม่ติดลบ";
            } else {
                // เก็บ spec fields ตาม category
                foreach (assetSpecFields($category) as $field) {
                    $data[$field['name']] = $_POST[$field['name']] ?? null;
                }

                try {
                    $savedId = saveAssetWithSpecs($pdo, $data, $isEdit, $assetId);
                    logAudit($isEdit ? 'update_asset' : 'create_asset', 'asset', $savedId, ($isEdit ? 'แก้ไข' : 'เพิ่ม') . "ครุภัณฑ์ {$data['name']}");

                    if ($wantsDisposal) {
                        $_SESSION['success'] = "บันทึกข้อมูลครุภัณฑ์เรียบร้อยแล้ว กรุณายื่นขอจำหน่ายพัสดุเพื่อให้ผู้มีสิทธิ์อนุมัติต่อไป";
                        header("Location: " . publicUrl('pm/asset/disposal?preselect=' . $savedId)); exit;
                    }

                    $_SESSION['success'] = $isEdit ? "อัปเดตข้อมูลครุภัณฑ์เรียบร้อยแล้ว" : "เพิ่มข้อมูลครุภัณฑ์เรียบร้อยแล้ว";
                    header("Location: asset_list"); exit;
                } catch (PDOException $e) {
                    error_log("Asset form save error: " . $e->getMessage());
                    if ($e->getCode() == 23000) {
                        $error_message = "เลขครุภัณฑ์นี้มีอยู่ในระบบแล้ว กรุณาใช้เลขครุภัณฑ์อื่น";
                    } else {
                        $error_message = "เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง";
                    }
                } catch (Throwable $e) {
                    error_log("Asset form save error: " . $e->getMessage());
                    $error_message = "เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง";
                }
            }
        }
    }
}

$received_date_iso = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rdParsed = thaiDateToChristian((string)($_POST['received_date'] ?? ''));
    $received_date_iso = is_string($rdParsed) ? $rdParsed : '';
} elseif (!empty($asset['received_date'])) {
    $rdParsed = thaiDateToChristian((string)$asset['received_date']);
    $received_date_iso = is_string($rdParsed) ? $rdParsed : '';
}
$selectedCategory = $asset['category'] ?? ($_POST['category'] ?? 'computer');
$selectedDeptId   = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (int)($_POST['department_id'] ?? 0)
    : (int)($asset['department_id'] ?? 0);
$selectedStatus   = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (string)($_POST['status'] ?? ($asset['status'] ?? 'ใช้งานได้'))
    : (string)($asset['status'] ?? 'ใช้งานได้');
$selectedQty      = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (string)($_POST['quantity'] ?? '1')
    : (string)($asset['quantity'] ?? '1');
$selectedFy       = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (string)($_POST['fiscal_year'] ?? '')
    : (string)($asset['fiscal_year'] ?? '');
$selectedPrice    = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (string)($_POST['price'] ?? '')
    : (isset($asset['price']) && $asset['price'] !== null ? (string)$asset['price'] : '');
$departments      = getActiveDepartments();

include __DIR__ . '/../src/header.php';
?>

<style>
.fl-summary-clean { list-style: none; }
.fl-summary-clean::-webkit-details-marker { display: none; }
.fl-file-input { width: 100%; font-size: 13.5px; color: var(--ink); cursor: pointer; }
.fl-file-input::file-selector-button {
    margin-right: 12px;
    padding: 8px 14px;
    border-radius: 10px;
    border: 1px solid var(--border);
    background: var(--sunken);
    color: var(--ink-strong);
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    transition: background-color 0.15s ease;
}
.fl-file-input::file-selector-button:hover {
    background: var(--border);
}
</style>

<div class="space-y-5 max-w-5xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ครุภัณฑ์', 'href' => 'asset_list'],
        ['label' => $isEdit ? 'แก้ไขครุภัณฑ์' : 'เพิ่มครุภัณฑ์'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight"><?php echo $isEdit ? 'แก้ไขครุภัณฑ์' : 'เพิ่มครุภัณฑ์'; ?></h2>
            <p class="text-sm fl-t-sub mt-0.5">เลือกประเภทครุภัณฑ์ก่อน ฟิลด์เฉพาะประเภทจะปรากฏให้กรอก</p>
        </div>
        <a href="asset_list" class="cc-btn cc-btn-ghost">
            <i class="fa-solid fa-arrow-left text-xs" aria-hidden="true"></i>กลับหน้ารายการ
        </a>
    </div>

    <?php if (!empty($success_message)) echo renderFlash('ok', $success_message); ?>
    <?php if (!empty($error_message)) echo renderFlash('bad', $error_message); ?>

    <?php if (!empty($warning_message)): ?>
    <div class="fl-flash fl-flash-warn" role="alert">
        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
        <span><?php echo nl2br(htmlspecialchars($warning_message, ENT_QUOTES, 'UTF-8')); ?></span>
    </div>
    <?php endif; ?>

    <?php if ($isDisposed) echo renderFlash('warn', 'ครุภัณฑ์นี้จำหน่ายไปแล้ว ไม่สามารถแก้ไขหรือเปลี่ยนสถานะกลับคืนได้ (แสดงข้อมูลแบบอ่านอย่างเดียว)'); ?>

    <?php if (!$isEdit): ?>
    <!-- CSV Import section -->
    <details class="fl-box group">
        <summary class="fl-box-head cursor-pointer fl-summary-clean">
            <div class="flex items-center gap-3">
                <div class="fl-tile fl-tone-brand">
                    <i class="fa-solid fa-file-csv text-base" aria-hidden="true"></i>
                </div>
                <div>
                    <h3 class="text-base font-bold fl-t-strong">นำเข้าข้อมูลจาก CSV</h3>
                    <p class="text-xs fl-t-sub">เพิ่มครุภัณฑ์หลายรายการพร้อมกัน · 1 ไฟล์ต่อ 1 ประเภท</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down fl-t-sub group-open:rotate-180 transition-transform" aria-hidden="true"></i>
        </summary>
        <div class="fl-box-body border-t fl-bd">
            <form method="POST" enctype="multipart/form-data" class="space-y-4">
                <?php echo csrfField(); ?>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="import-category" class="cc-label">ประเภทครุภัณฑ์ของไฟล์ <span class="text-rose-500">*</span></label>
                        <select name="import_category" id="import-category" required class="cc-select">
                            <?php foreach (assetCategories() as $catKey => $catLabel): ?>
                            <option value="<?php echo htmlspecialchars($catKey, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($catLabel, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="text-xs fl-t-sub mt-1">ทุกแถวใน CSV จะถูกบันทึกเป็นประเภทนี้</p>
                    </div>
                    <div>
                        <label for="csv_file" class="cc-label">ไฟล์ CSV <span class="text-rose-500">*</span></label>
                        <input type="file" name="csv_file" id="csv_file" accept=".csv" required
                               class="fl-file-input">
                        <p class="text-xs fl-t-sub mt-1">ขนาดไม่เกิน 10 MB · บังคับ: ชื่อ/รุ่น, ผู้รับผิดชอบ</p>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-file-import text-xs" aria-hidden="true"></i>นำเข้าข้อมูล
                    </button>
                    <a id="template-download" href="download_template?category=computer" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-file-arrow-down text-xs" aria-hidden="true"></i>ดาวน์โหลดเทมเพลต
                    </a>
                </div>
                <p class="text-xs fl-t-sub">วิธีใช้: เลือกประเภท → ดาวน์โหลดเทมเพลตของประเภทนั้น → กรอกข้อมูล → อัปโหลดกลับ · แถวที่ <strong>เลขครุภัณฑ์ซ้ำ</strong>จะถูก<strong>ข้าม</strong> + รายงานในสรุป</p>
            </form>
        </div>
    </details>
    <?php endif; ?>

    <form method="POST" class="space-y-5">
        <?php echo csrfField(); ?>

        <fieldset <?php echo $isDisposed ? 'disabled' : ''; ?> class="space-y-5 border-0 p-0" style="margin: 0;">
            <!-- Common: ข้อมูลพื้นฐาน -->
            <section class="fl-box">
                <div class="fl-box-head">
                    <div>
                        <h3>ข้อมูลพื้นฐาน</h3>
                        <p class="text-xs fl-t-sub mt-0.5">ข้อมูลทั่วไปของครุภัณฑ์ทุกประเภท</p>
                    </div>
                </div>
                <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="category-select" class="cc-label">ประเภทครุภัณฑ์ <span class="text-rose-500">*</span></label>
                        <select name="category" id="category-select" required <?php echo $isEdit ? 'disabled' : ''; ?> class="cc-select">
                            <?php foreach (assetCategories() as $catKey => $catLabel): ?>
                            <option value="<?php echo htmlspecialchars($catKey, ENT_QUOTES, 'UTF-8'); ?>" <?php echo ($selectedCategory === $catKey) ? 'selected' : ''; ?>><?php echo htmlspecialchars($catLabel, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($isEdit): ?>
                        <input type="hidden" name="category" value="<?php echo htmlspecialchars($selectedCategory, ENT_QUOTES, 'UTF-8'); ?>">
                        <p class="text-xs fl-t-sub mt-1">ไม่สามารถเปลี่ยนประเภทของครุภัณฑ์ที่มีอยู่แล้ว</p>
                        <?php endif; ?>
                    </div>
                    <div>
                        <label for="asset_name" class="cc-label">ชื่อ/รุ่น <span class="text-rose-500">*</span></label>
                        <input type="text" name="name" id="asset_name" required value="<?php echo htmlspecialchars($_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['name'] ?? '') : (string)($asset['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น Dell OptiPlex 7070, เตียงตรวจ Hill-Rom ..." class="cc-input">
                    </div>
                    <div>
                        <label for="asset_code" class="cc-label">เลขครุภัณฑ์</label>
                        <input type="text" name="asset_code" id="asset_code" value="<?php echo htmlspecialchars($_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['asset_code'] ?? '') : (string)($asset['asset_code'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="รพ.ครุภัณฑ์.XXXX" class="cc-input font-mono">
                        <p class="text-xs fl-t-sub mt-1">ห้ามซ้ำในระบบ</p>
                    </div>
                    <div>
                        <label for="asset_status" class="cc-label">สถานะ <span class="text-rose-500">*</span></label>
                        <select name="status" id="asset_status" required <?php echo $isDisposed ? 'disabled' : ''; ?> class="cc-select">
                            <?php foreach (assetStatuses() as $s): ?>
                            <option value="<?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?>" <?php echo ($selectedStatus === $s) ? 'selected' : ''; ?>><?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (!$isDisposed): ?>
                        <p class="text-xs fl-t-sub mt-1">เลือก "จำหน่าย" แล้วบันทึก ระบบจะพาไปยื่นขอจำหน่ายพัสดุเพื่อรออนุมัติ — ยังไม่เปลี่ยนสถานะจริงจนกว่าจะได้รับอนุมัติ</p>
                        <?php endif; ?>
                    </div>
                    <div>
                        <label for="asset_quantity" class="cc-label">จำนวน</label>
                        <input type="number" name="quantity" id="asset_quantity" min="1" value="<?php echo htmlspecialchars($selectedQty, ENT_QUOTES, 'UTF-8'); ?>" class="cc-input pm-num">
                    </div>
                </div>
            </section>

            <!-- Spec section per category — แสดงเฉพาะของ category ที่เลือก -->
            <?php foreach (assetCategories() as $catKey => $catLabel):
                $fields = assetSpecFields($catKey);
                if (empty($fields)) continue;
                $catMeta = assetCategoryMeta($catKey);
            ?>
            <section class="fl-box spec-section" data-category="<?php echo htmlspecialchars($catKey, ENT_QUOTES, 'UTF-8'); ?>" <?php echo ($catKey !== $selectedCategory) ? 'style="display:none"' : ''; ?>>
                <div class="fl-box-head">
                    <div class="flex items-center gap-3">
                        <div class="w-8 h-8 rounded-lg fl-bg-sunken flex items-center justify-center fl-t-brand">
                            <i class="fa-solid <?php echo $catMeta['icon']; ?> text-xs" aria-hidden="true"></i>
                        </div>
                        <div>
                            <h3>รายละเอียด<?php echo htmlspecialchars($catMeta['label'], ENT_QUOTES, 'UTF-8'); ?></h3>
                            <p class="text-xs fl-t-sub">ฟิลด์เฉพาะของประเภทนี้ — กรอกเท่าที่ทราบ</p>
                        </div>
                    </div>
                </div>
                <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 gap-4">
                    <?php foreach ($fields as $f):
                        $val = $asset[$f['name']] ?? ($_POST[$f['name']] ?? '');
                        $fieldId = 'spec_' . $catKey . '_' . $f['name'];
                    ?>
                    <div>
                        <label for="<?php echo htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8'); ?>" class="cc-label"><?php echo htmlspecialchars($f['label'], ENT_QUOTES, 'UTF-8'); ?></label>
                        <?php if (($f['type'] ?? 'text') === 'select'): ?>
                        <select name="<?php echo htmlspecialchars($f['name'], ENT_QUOTES, 'UTF-8'); ?>" id="<?php echo htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8'); ?>" <?php echo ($catKey !== $selectedCategory) ? 'disabled' : ''; ?> class="cc-select">
                            <option value="">-- เลือก --</option>
                            <?php foreach (($f['options'] ?? []) as $opt): ?>
                            <option value="<?php echo htmlspecialchars($opt, ENT_QUOTES, 'UTF-8'); ?>" <?php echo ($val === $opt) ? 'selected' : ''; ?>><?php echo htmlspecialchars($opt, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php elseif ($f['type'] === 'date'): ?>
                        <input type="date" name="<?php echo htmlspecialchars($f['name'], ENT_QUOTES, 'UTF-8'); ?>" id="<?php echo htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($val, ENT_QUOTES, 'UTF-8'); ?>" <?php echo ($catKey !== $selectedCategory) ? 'disabled' : ''; ?> class="cc-input">
                        <?php elseif ($f['type'] === 'number'): ?>
                        <input type="number" name="<?php echo htmlspecialchars($f['name'], ENT_QUOTES, 'UTF-8'); ?>" id="<?php echo htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($val, ENT_QUOTES, 'UTF-8'); ?>" placeholder="<?php echo htmlspecialchars($f['placeholder'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" <?php echo ($catKey !== $selectedCategory) ? 'disabled' : ''; ?> class="cc-input pm-num">
                        <?php else: ?>
                        <input type="text" name="<?php echo htmlspecialchars($f['name'], ENT_QUOTES, 'UTF-8'); ?>" id="<?php echo htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($val, ENT_QUOTES, 'UTF-8'); ?>" placeholder="<?php echo htmlspecialchars($f['placeholder'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" <?php echo ($catKey !== $selectedCategory) ? 'disabled' : ''; ?> class="cc-input">
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php endforeach; ?>

            <!-- Common: ที่ตั้งและผู้รับผิดชอบ -->
            <section class="fl-box">
                <div class="fl-box-head">
                    <div>
                        <h3>ที่ตั้งและผู้รับผิดชอบ</h3>
                        <p class="text-xs fl-t-sub mt-0.5">เลือกแผนกเพื่อให้ผู้ใช้แผนกนั้นเห็นในฟอร์มส่งซ่อม</p>
                    </div>
                </div>
                <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="department_id" class="cc-label">แผนกที่รับผิดชอบ <span class="text-rose-500">*</span></label>
                        <select name="department_id" id="department_id" required class="cc-select">
                            <option value="">เลือกแผนก</option>
                            <?php foreach ($departments as $d): ?>
                                <option value="<?php echo (int)$d['id']; ?>" <?php echo ((int)$d['id'] === $selectedDeptId) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="asset_location" class="cc-label">สถานที่ติดตั้ง</label>
                        <input type="text" name="location" id="asset_location" value="<?php echo htmlspecialchars($asset['location'] ?? ($_POST['location'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น ห้อง IT ชั้น 3, OPD ห้อง 5" class="cc-input">
                        <p class="text-xs fl-t-sub mt-1">รายละเอียดที่ตั้ง (free-text)</p>
                    </div>
                    <div class="md:col-span-2">
                        <label for="responsible_person" class="cc-label">ผู้รับผิดชอบ <span class="text-rose-500">*</span></label>
                        <input type="text" name="responsible_person" id="responsible_person" required value="<?php echo htmlspecialchars($asset['responsible_person'] ?? ($_POST['responsible_person'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="นายสมชาย ใจดี" class="cc-input">
                    </div>
                </div>
            </section>

            <!-- Common: การจัดซื้อ -->
            <section class="fl-box">
                <div class="fl-box-head">
                    <div>
                        <h3>การจัดซื้อ</h3>
                        <p class="text-xs fl-t-sub mt-0.5">ปีงบประมาณ วันที่ได้รับ ราคา</p>
                    </div>
                </div>
                <div class="fl-box-body grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <label for="fiscal_year" class="cc-label">ปีงบประมาณ (พ.ศ.)</label>
                        <input type="number" name="fiscal_year" id="fiscal_year" min="2500" max="2700" value="<?php echo htmlspecialchars($selectedFy, ENT_QUOTES, 'UTF-8'); ?>" placeholder="2567" class="cc-input pm-num">
                    </div>
                    <div>
                        <label for="received_date" class="cc-label">วันที่ได้รับ (พ.ศ.)</label>
                        <input type="date" name="received_date" id="received_date" value="<?php echo htmlspecialchars($received_date_iso, ENT_QUOTES, 'UTF-8'); ?>" class="cc-input pm-num">
                    </div>
                    <div>
                        <label for="asset_price" class="cc-label">ราคา (บาท)</label>
                        <input type="number" step="0.01" min="0" name="price" id="asset_price" value="<?php echo htmlspecialchars($selectedPrice, ENT_QUOTES, 'UTF-8'); ?>" placeholder="22500.00" class="cc-input pm-num">
                    </div>
                </div>
            </section>

            <!-- Common: หมายเหตุ -->
            <section class="fl-box">
                <div class="fl-box-head">
                    <h3>หมายเหตุ</h3>
                </div>
                <div class="fl-box-body">
                    <label for="asset_notes" class="sr-only">หมายเหตุ</label>
                    <textarea name="notes" id="asset_notes" rows="3" placeholder="ข้อมูลเพิ่มเติม..." class="cc-textarea"><?php echo htmlspecialchars($asset['notes'] ?? ($_POST['notes'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                </div>
            </section>
        </fieldset>

        <div class="flex items-center justify-end gap-3">
            <a href="asset_list" class="cc-btn cc-btn-ghost"><?php echo $isDisposed ? 'กลับหน้ารายการ' : 'ยกเลิก'; ?></a>
            <?php if (!$isDisposed): ?>
            <button type="submit" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-check text-xs" aria-hidden="true"></i>
                <?php echo $isEdit ? 'บันทึกการแก้ไข' : 'เพิ่มครุภัณฑ์'; ?>
            </button>
            <?php endif; ?>
        </div>
    </form>
</div>

<script>
// เปลี่ยน URL ของปุ่ม "ดาวน์โหลดเทมเพลต" ตาม category ที่เลือก
(function() {
    const sel = document.getElementById('import-category');
    const dl  = document.getElementById('template-download');
    if (sel && dl) {
        const update = () => { dl.href = 'download_template?category=' + encodeURIComponent(sel.value); };
        sel.addEventListener('change', update);
        update();
    }
})();

// Toggle spec section ตาม category ที่เลือก + enable/disable inputs (input ที่ disabled จะไม่ส่งใน POST)
(function() {
    const isDisposed = <?php echo $isDisposed ? 'true' : 'false'; ?>;
    const select = document.getElementById('category-select');
    if (!select) return;
    const sections = document.querySelectorAll('.spec-section');

    function applyCategory(cat) {
        sections.forEach(sec => {
            const match = sec.getAttribute('data-category') === cat;
            sec.style.display = match ? '' : 'none';
            sec.querySelectorAll('input, select, textarea').forEach(el => {
                el.disabled = isDisposed || !match;
            });
        });
    }

    select.addEventListener('change', () => applyCategory(select.value));
    applyCategory(select.value);
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
