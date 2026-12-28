<?php
// public/asset_form.php — ฟอร์มลงทะเบียน/แก้ไขครุภัณฑ์แบบครบวงจรในจุดเดียว + แตกทะเบียนรายชิ้นอัตโนมัติ (/001..N)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'ลงทะเบียนครุภัณฑ์';
require_once __DIR__ . '/../src/init.php';

requirePermission('asset.asset.manage');

require_once __DIR__ . '/../src/modules/assets/registry.php';
require_once __DIR__ . '/../src/modules/shared/master_data.php';
require_once __DIR__ . '/../src/modules/shared/attachments.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

$success_message = $_SESSION['success'] ?? '';
$error_message   = $_SESSION['error']   ?? '';
$warning_message = $_SESSION['warning'] ?? '';
unset($_SESSION['success'], $_SESSION['error'], $_SESSION['warning']);

$asset   = null;
$isEdit  = false;
$assetId = null;

if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $isEdit    = true;
    $assetId   = (int)$_GET['id'];
    $pageTitle = 'แก้ไขครุภัณฑ์';
    $asset     = getAssetWithSpecs($pdo, $assetId);
    if (!$asset || !empty($asset['deleted_at'])) {
        $_SESSION['error'] = 'ไม่พบข้อมูลครุภัณฑ์ที่ต้องการแก้ไข';
        header('Location: asset_list');
        exit;
    }
    $extFull = assetGetFull($assetId);
    if ($extFull !== null) {
        $asset = array_merge($extFull, $asset);
    }
}

$isDisposed = $isEdit && (($asset['status'] ?? '') === 'จำหน่าย');

// ---------------------------------------------------------------------------
// 1. POST: นำเข้าครุภัณฑ์จากไฟล์ CSV (คงความเข้ากันได้เดิมครบ 100%)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['import_category']) || isset($_FILES['csv_file']))) {
    if (!verifyCsrfToken()) {
        $_SESSION['error'] = 'Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่';
        header('Location: asset_form');
        exit;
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
        header('Location: asset_form');
        exit;
    }
    $importCategory = (string)($_POST['import_category'] ?? '');
    if (!array_key_exists($importCategory, assetCategories())) {
        $_SESSION['error'] = 'กรุณาเลือกประเภทครุภัณฑ์สำหรับการนำเข้า';
        header('Location: asset_form');
        exit;
    }
    $fileName = (string)$_FILES['csv_file']['name'];
    if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'csv') {
        $_SESSION['error'] = 'กรุณาอัปโหลดไฟล์ .csv เท่านั้น';
        header('Location: asset_form');
        exit;
    }
    if ($_FILES['csv_file']['size'] > 10 * 1024 * 1024) {
        $_SESSION['error'] = 'ขนาดไฟล์ไม่ควรเกิน 10 MB';
        header('Location: asset_form');
        exit;
    }
    if ($_FILES['csv_file']['size'] === 0) {
        $_SESSION['error'] = 'ไฟล์ที่อัปโหลดว่างเปล่า';
        header('Location: asset_form');
        exit;
    }

    $r        = importAssetsFromCSV($pdo, $_FILES['csv_file']['tmp_name'], $importCategory);
    $catLabel = assetCategories()[$importCategory] ?? $importCategory;
    $summary  = "นำเข้า {$catLabel}: สำเร็จ {$r['imported']} จาก {$r['total']} แถว";
    if ($r['skipped'] > 0) {
        $summary .= " · ข้าม {$r['skipped']} แถว";
    }

    if ($r['imported'] > 0) {
        $_SESSION['success'] = $summary;
    } else {
        $_SESSION['error'] = $summary;
    }

    if (!empty($r['errors'])) {
        $shown = array_slice($r['errors'], 0, 8);
        $msg   = implode("\n", $shown);
        if (count($r['errors']) > 8) {
            $msg .= "\n... และอีก " . (count($r['errors']) - 8) . ' ข้อผิดพลาด';
        }
        $_SESSION['warning'] = $msg;
    }
    header('Location: asset_form');
    exit;
}

// ---------------------------------------------------------------------------
// 2. POST: แตกแถวครุภัณฑ์เดิมที่รวมก้อนไว้ (split_grouped)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'split_existing' && $isEdit && $assetId) {
    if (!verifyCsrfToken()) {
        $error_message = 'Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่';
    } else {
        try {
            $splitIds = splitGroupedAsset($assetId, [], $userId);
            $_SESSION['success'] = 'แตกทะเบียนครุภัณฑ์รวมก้อนออกเป็นรายชิ้นเรียบร้อยแล้ว (' . count($splitIds) . ' เครื่อง)';
            header('Location: asset_qr?ids=' . implode(',', $splitIds));
            exit;
        } catch (PDOException $e) {
            error_log('asset_form.php (split_existing): ' . $e->getMessage());
            $error_message = 'เกิดข้อผิดพลาดในการแตกทะเบียนครุภัณฑ์ กรุณาลองใหม่';
        } catch (InvalidArgumentException | RuntimeException $e) {
            $error_message = $e->getMessage();
        }
    }
}

// ---------------------------------------------------------------------------
// 3. POST: บันทึกครุภัณฑ์แบบครบวงจร (Create Unified / Create Bulk Split / Update Unified)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? 'save') === 'save') {
    if (!verifyCsrfToken()) {
        $error_message = 'Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่';
    } elseif ($isDisposed) {
        $error_message = 'ครุภัณฑ์นี้จำหน่ายไปแล้ว ไม่สามารถแก้ไขหรือเปลี่ยนสถานะกลับคืนได้';
    } else {
        $category = (string)($_POST['category'] ?? '');
        if (!array_key_exists($category, assetCategories())) {
            $error_message = 'ประเภทครุภัณฑ์ไม่ถูกต้อง';
        } else {
            $receivedRaw  = trim((string)($_POST['received_date'] ?? ''));
            $receivedDate = $receivedRaw !== '' ? thaiDateToMysql($receivedRaw) : null;

            $warrantyRaw  = trim((string)($_POST['warranty_expiry'] ?? ''));
            $warrantyDate = $warrantyRaw !== '' ? thaiDateToMysql($warrantyRaw) : null;

            $priceRaw     = trim((string)($_POST['price'] ?? ''));
            $priceVal     = null;
            $priceInvalid = false;
            if ($priceRaw !== '') {
                if (!is_numeric($priceRaw) || (float)$priceRaw < 0) {
                    $priceInvalid = true;
                } else {
                    $priceVal = round((float)$priceRaw, 2);
                }
            }

            $requestedStatus = in_array($_POST['status'] ?? '', assetStatuses(), true) ? (string)$_POST['status'] : 'ใช้งานได้';
            $wantsDisposal   = ($requestedStatus === 'จำหน่าย') && ($isEdit ? (($asset['status'] ?? '') !== 'จำหน่าย') : true);

            $qty = trim((string)($_POST['quantity'] ?? '')) !== '' ? max(1, (int)$_POST['quantity']) : 1;
            $splitBulk = !$isEdit && $qty > 1 && !empty($_POST['split_bulk']);

            $data = [
                'asset_code'         => trim((string)($_POST['asset_code'] ?? '')) ?: null,
                'auto_generate_code' => !empty($_POST['auto_generate_code']),
                'name'               => trim((string)($_POST['name'] ?? '')),
                'category'           => $category,
                'category_id'        => !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null,
                'risk_level'         => $_POST['risk_level'] ?? ($category === 'medical' ? 'medium' : 'non_medical'),
                'asset_class'        => $_POST['asset_class'] ?? null,
                'location'           => trim((string)($_POST['location'] ?? '')) ?: null,
                'responsible_person' => trim((string)($_POST['responsible_person'] ?? '')),
                'department_id'      => validateDepartmentId($_POST['department_id'] ?? 0),
                'status'             => $wantsDisposal ? ($isEdit ? $asset['status'] : 'ใช้งานได้') : $requestedStatus,
                'fiscal_year'        => trim((string)($_POST['fiscal_year'] ?? '')) !== '' ? (int)$_POST['fiscal_year'] : null,
                'received_date'      => $receivedDate,
                'quantity'           => $qty,
                'price'              => $priceVal,
                'unit_price'         => $priceVal,
                'life_years'         => isset($_POST['life_years']) && $_POST['life_years'] !== '' ? (int)$_POST['life_years'] : null,
                'salvage_value'      => isset($_POST['salvage_value']) && $_POST['salvage_value'] !== '' ? trim((string)$_POST['salvage_value']) : null,
                'funding_source_id'  => !empty($_POST['funding_source_id']) ? (int)$_POST['funding_source_id'] : null,
                'acquisition_type'   => trim((string)($_POST['acquisition_type'] ?? '')) ?: null,
                'vendor_id'          => !empty($_POST['vendor_id']) ? (int)$_POST['vendor_id'] : null,
                'brand'              => trim((string)($_POST['brand'] ?? '')) ?: null,
                'model'              => trim((string)($_POST['model'] ?? '')) ?: null,
                'serial_number'      => trim((string)($_POST['serial_number'] ?? '')) ?: null,
                'warranty_expiry'    => $warrantyDate,
                'notes'              => trim((string)($_POST['notes'] ?? '')) ?: null,
                'specs'              => $isEdit ? ['_edit' => true] : [],
            ];

            if ($data['name'] === '') {
                $error_message = 'กรุณากรอกชื่อ/รุ่นครุภัณฑ์';
            } elseif ($data['department_id'] === null) {
                $error_message = 'กรุณาเลือกแผนกที่รับผิดชอบ';
            } elseif ($data['responsible_person'] === '') {
                $error_message = 'กรุณากรอกผู้รับผิดชอบ';
            } elseif ($receivedRaw !== '' && $receivedDate === null) {
                $error_message = 'รูปแบบวันที่ได้รับไม่ถูกต้อง กรุณาระบุวันที่ให้ถูกต้อง';
            } elseif ($warrantyRaw !== '' && $warrantyDate === null) {
                $error_message = 'รูปแบบวันหมดประกันไม่ถูกต้อง';
            } elseif ($priceInvalid) {
                $error_message = 'ราคาต้องเป็นตัวเลขที่ไม่ติดลบ';
            } else {
                foreach (assetSpecFields($category) as $field) {
                    $fn = $field['name'];
                    $data[$fn] = $_POST[$fn] ?? null;
                }

                try {
                    if ($isEdit && $assetId !== null) {
                        updateAssetUnified($assetId, $data, $userId);
                        $savedIds = [$assetId];
                    } elseif ($splitBulk) {
                        $unitSns  = is_array($_POST['unit_sn'] ?? null) ? $_POST['unit_sn'] : [];
                        $unitLocs = is_array($_POST['unit_loc'] ?? null) ? $_POST['unit_loc'] : [];
                        $overrides = [];
                        for ($i = 0; $i < $qty; $i++) {
                            $overrides[$i] = [
                                'serial_number' => trim((string)($unitSns[$i] ?? '')),
                                'location'      => trim((string)($unitLocs[$i] ?? '')),
                            ];
                        }
                        $savedIds = createAssetBulkSplit($data, $qty, $overrides, $userId);
                    } else {
                        $newId    = createAssetUnified($data, $userId);
                        $savedIds = [$newId];
                    }

                    // แนบไฟล์รูปภาพ / คู่มือ PDF (ถ้ามีอัปโหลดมา) ให้กับแถวแรกหรือทุกแถวที่สร้าง
                    if (!empty($_FILES['asset_file']['name']) && (int)($_FILES['asset_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                        attachFile('asset', (int)$savedIds[0], $_FILES['asset_file'], $userId);
                    }

                    if ($wantsDisposal) {
                        $_SESSION['success'] = 'บันทึกข้อมูลครุภัณฑ์เรียบร้อยแล้ว กรุณายื่นขอจำหน่ายพัสดุเพื่อให้ผู้มีสิทธิ์อนุมัติต่อไป';
                        header('Location: ' . publicUrl('pm/asset/disposal?preselect=' . (int)$savedIds[0]));
                        exit;
                    }

                    if (count($savedIds) > 1) {
                        $_SESSION['success'] = 'ลงทะเบียนแตกครุภัณฑ์รายชิ้นสำเร็จจำนวน ' . count($savedIds) . ' เครื่อง';
                        if (!empty($_POST['print_qr_after_save'])) {
                            header('Location: asset_qr?ids=' . implode(',', $savedIds));
                            exit;
                        }
                    } else {
                        $_SESSION['success'] = $isEdit ? 'อัปเดตข้อมูลครุภัณฑ์แบบครบวงจรเรียบร้อยแล้ว' : 'เพิ่มข้อมูลครุภัณฑ์เรียบร้อยแล้ว';
                    }
                    header('Location: asset_list');
                    exit;
                } catch (PDOException $e) {
                    error_log('Asset form save error: ' . $e->getMessage());
                    if ((string)$e->getCode() === '23000') {
                        $error_message = 'เลขครุภัณฑ์นี้มีอยู่ในระบบแล้ว กรุณาใช้เลขครุภัณฑ์อื่น';
                    } else {
                        $error_message = 'เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง';
                    }
                } catch (InvalidArgumentException | RuntimeException $e) {
                    $error_message = $e->getMessage();
                } catch (Throwable $e) {
                    error_log('Asset form save error: ' . $e->getMessage());
                    $error_message = 'เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง';
                }
            }
        }
    }
}

// ---------------------------------------------------------------------------
// โหลดข้อมูลอ้างอิงสำหรับฟอร์มแบบครบวงจร
// ---------------------------------------------------------------------------
$departments     = getActiveDepartments();
$govCategories   = masterList('asset_categories', true);
$fundingSources  = masterList('funding_sources', true);
$vendorsJs       = [];
$nextCodeByCat   = [];

try {
    $vRows = $pdo->query("SELECT id, vendor_code, name, phone FROM `vendors` WHERE deleted_at IS NULL AND is_active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($vRows as $vr) {
        $vendorsJs[] = [
            'id'   => (int)$vr['id'],
            'code' => (string)$vr['vendor_code'],
            'name' => (string)$vr['name'],
        ];
    }
    foreach (array_keys(assetCategories()) as $ck) {
        $nextCodeByCat[$ck] = generateNextAssetCode($ck);
    }
} catch (Throwable $e) {
    error_log('asset_form.php (preload): ' . $e->getMessage());
}

$govCatByCode = [];
foreach ($govCategories as $gc) {
    $govCatByCode[(string)$gc['code']] = $gc;
}

$fv = function (string $key, $default = '') use ($asset) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists($key, $_POST)) {
        return $_POST[$key];
    }
    return $asset[$key] ?? $default;
};

$selectedCategory = (string)$fv('category', $_GET['category'] ?? 'computer');
if (!array_key_exists($selectedCategory, assetCategories())) {
    $selectedCategory = 'computer';
}
$selectedDeptId = (int)$fv('department_id', 0);
$selectedStatus = (string)$fv('status', 'ใช้งานได้');
$selectedQty    = (string)$fv('quantity', '1');
$selectedFy     = (string)$fv('fiscal_year', (string)((int)date('Y') + 543));
$selectedPrice  = (string)$fv('price', '');
$receivedIso    = thaiDateToMysql((string)$fv('received_date', '')) ?? '';
$warrantyIso    = thaiDateToMysql((string)$fv('warranty_expiry', '')) ?? '';

$defaultGovCat  = $govCatByCode[$selectedCategory] ?? null;
$selectedCatId  = (int)$fv('category_id', $defaultGovCat['id'] ?? 0);
$selectedLife   = (string)$fv('life_years', $defaultGovCat['default_life_years'] ?? 5);
$selectedSalv   = (string)$fv('salvage_value', '1.00');
$selectedRisk   = (string)$fv('risk_level', $selectedCategory === 'medical' ? 'medium' : 'non_medical');
$selectedClass  = (string)$fv('asset_class', 'capital');
$selectedVendorId   = (int)$fv('vendor_id', 0);
$selectedVendorName = (string)($asset['vendor_name'] ?? ($_POST['vendor_search_label'] ?? ''));

include __DIR__ . '/../src/header.php';
?>
<style>
    .fl-summary-clean { list-style: none; }
    .fl-summary-clean::-webkit-details-marker { display: none; }
    .af-combo-pop {
        position: fixed; z-index: 9999;
        background: var(--surface); border: 1px solid var(--card-border); border-radius: var(--radius-btn);
        box-shadow: var(--shadow-hover); max-height: 18rem; overflow-y: auto;
    }
    .af-combo-opt {
        display: flex; align-items: center; justify-content: space-between; gap: .75rem;
        padding: .55rem .85rem; cursor: pointer; font-size: .85rem; border-bottom: 1px solid var(--border);
    }
    .af-combo-opt:last-child { border-bottom: 0; }
    .af-combo-opt:hover, .af-combo-opt.is-active { background: var(--sunken); }
</style>

<div class="pm-th space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ทะเบียนครุภัณฑ์', 'href' => publicUrl('asset_list')],
        ['label' => $isEdit ? 'แก้ไขครุภัณฑ์' : 'ลงทะเบียนครุภัณฑ์ใหม่'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight"><?php echo $isEdit ? 'แก้ไขครุภัณฑ์แบบครบวงจร' : 'ลงทะเบียนครุภัณฑ์แบบครบวงจร (Single Unified Form)'; ?></h2>
            <p class="text-sm fl-t-sub mt-0.5">บันทึกข้อมูลพื้นฐาน เกณฑ์ค่าเสื่อมบัญชีภาครัฐ ระดับความเสี่ยง HA ประกันผู้ขาย และแตกทะเบียนรายชิ้น (/001..N) ในหน้าเดียวจบ</p>
        </div>
        <div class="flex items-center gap-2">
            <?php if ($isEdit && $assetId): ?>
            <a href="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $assetId)); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-book-medical text-xs"></i> สมุดพก 360 องศา
            </a>
            <?php endif; ?>
            <a href="asset_list" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left text-xs"></i> กลับหน้ารายการ
            </a>
        </div>
    </div>

    <?php if (!empty($success_message)) echo renderFlash('ok', $success_message); ?>
    <?php if (!empty($error_message)) echo renderFlash('bad', $error_message); ?>
    <?php if (!empty($warning_message)): ?>
    <div class="fl-flash fl-flash-warn" role="alert">
        <i class="fa-solid fa-triangle-exclamation"></i>
        <span><?php echo nl2br(h($warning_message)); ?></span>
    </div>
    <?php endif; ?>

    <?php if ($isDisposed) echo renderFlash('warn', 'ครุภัณฑ์นี้จำหน่ายไปแล้ว ไม่สามารถแก้ไขหรือเปลี่ยนสถานะกลับคืนได้ (แสดงข้อมูลแบบอ่านอย่างเดียว)'); ?>

    <?php if ($isEdit && !$isDisposed && (int)($asset['quantity'] ?? 1) > 1): ?>
    <section class="fl-box" style="border-left: 4px solid var(--status-warn);">
        <div class="fl-box-body flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <h3 class="text-sm font-bold fl-t-strong"><i class="fa-solid fa-object-ungroup" style="color:var(--warn-soft-ink);"></i> ครุภัณฑ์รายการนี้ลงทะเบียนรวมก้อนไว้ <?php echo (int)$asset['quantity']; ?> ชิ้น</h3>
                <p class="text-xs fl-t-sub mt-0.5">กดปุ่มด้านขวาเพื่อแตกออกเป็นทะเบียนรายชิ้น (/001 ถึง /<?php echo str_pad((string)(int)$asset['quantity'], 3, '0', STR_PAD_LEFT); ?>) เพื่อติด QR แยกเครื่องและส่งซ่อมรายชิ้นได้ตามระเบียบพัสดุฯ ข้อ 202</p>
            </div>
            <form method="POST" action="asset_form?action=edit&id=<?php echo (int)$assetId; ?>">
                <?php echo csrfField(); ?>
                <input type="hidden" name="form_action" value="split_existing">
                <button type="submit" class="cc-btn cc-btn-primary cc-btn-sm">
                    <i class="fa-solid fa-object-ungroup"></i> แตกเป็นรายชิ้น <?php echo (int)$asset['quantity']; ?> เครื่อง + พิมพ์ QR
                </button>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <?php if (!$isEdit): ?>
    <!-- CSV Import section -->
    <details class="fl-box group">
        <summary class="fl-box-head cursor-pointer fl-summary-clean">
            <div class="flex items-center gap-3">
                <div class="fl-tile fl-tone-brand">
                    <i class="fa-solid fa-file-csv text-base"></i>
                </div>
                <div>
                    <h3 class="text-base font-bold fl-t-strong">นำเข้าข้อมูลครุภัณฑ์จำนวนมากจากไฟล์ CSV</h3>
                    <p class="text-xs fl-t-sub">ระบบเติมอายุใช้งานตามหมวดและมูลค่าซาก 1.00 บาท (หรือจัดกลุ่มต่ำกว่าเกณฑ์ &lt; 10,000 บาท) ให้อัตโนมัติทุกแถว</p>
                </div>
            </div>
            <i class="fa-solid fa-chevron-down fl-t-sub group-open:rotate-180 transition-transform"></i>
        </summary>
        <div class="fl-box-body border-t fl-bd">
            <form method="POST" enctype="multipart/form-data" class="space-y-4">
                <?php echo csrfField(); ?>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="import-category" class="cc-label">ประเภทครุภัณฑ์ของไฟล์ <span style="color:var(--danger-bg);">*</span></label>
                        <select name="import_category" id="import-category" required class="cc-select">
                            <?php foreach (assetCategories() as $catKey => $catLabel): ?>
                            <option value="<?php echo h($catKey); ?>"><?php echo h($catLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="csv_file" class="cc-label">ไฟล์ CSV <span style="color:var(--danger-bg);">*</span></label>
                        <input type="file" name="csv_file" id="csv_file" accept=".csv" required class="cc-input">
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-file-import text-xs"></i> นำเข้าข้อมูล CSV
                    </button>
                    <a id="template-download" href="download_template?category=computer" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-file-arrow-down text-xs"></i> ดาวน์โหลดเทมเพลต CSV
                    </a>
                </div>
            </form>
        </div>
    </details>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data" id="unifiedAssetForm" class="space-y-5">
        <?php echo csrfField(); ?>
        <input type="hidden" name="form_action" value="save">
        <input type="hidden" name="category_id" id="gov_category_id" value="<?php echo $selectedCatId > 0 ? $selectedCatId : ''; ?>">

        <fieldset <?php echo $isDisposed ? 'disabled' : ''; ?> class="space-y-5 border-0 p-0 min-w-0" style="margin:0;min-width:0;max-width:100%;">
            <!-- ส่วนที่ 1: ข้อมูลพื้นฐาน + รหัสอัตโนมัติ + ความเสี่ยงเครื่องมือแพทย์ -->
            <section class="fl-box">
                <div class="fl-box-head">
                    <div>
                        <h3><i class="fa-solid fa-cube fl-t-brand"></i> 1. ข้อมูลหลักและการจำแนกครุภัณฑ์</h3>
                        <p class="text-xs fl-t-sub mt-0.5">เลือกหมวดหมู่ครุภัณฑ์เพื่อกำหนดอายุการใช้งานมาตรฐานกรมบัญชีกลางและสเปกเฉพาะหมวด</p>
                    </div>
                </div>
                <div class="fl-box-body grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <label for="category-select" class="cc-label">หมวดครุภัณฑ์ <span style="color:var(--danger-bg);">*</span></label>
                        <select name="category" id="category-select" required <?php echo $isEdit ? 'disabled' : ''; ?> class="cc-select">
                            <?php foreach (assetCategories() as $catKey => $catLabel): ?>
                            <option value="<?php echo h($catKey); ?>" <?php echo ($selectedCategory === $catKey) ? 'selected' : ''; ?>><?php echo h($catLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($isEdit): ?>
                        <input type="hidden" name="category" value="<?php echo h($selectedCategory); ?>">
                        <?php endif; ?>
                    </div>
                    <div class="md:col-span-2">
                        <label for="asset_name" class="cc-label">ชื่อครุภัณฑ์ <span style="color:var(--danger-bg);">*</span></label>
                        <input type="text" name="name" id="asset_name" required value="<?php echo h((string)$fv('name', '')); ?>" placeholder="เช่น เครื่องให้สารน้ำทางหลอดเลือดดำอัตโนมัติ (Infusion Pump)" class="cc-input">
                    </div>

                    <div class="min-w-0">
                        <label for="asset_code" class="cc-label">เลขครุภัณฑ์</label>
                        <div class="flex gap-1.5 min-w-0">
                            <input type="text" name="asset_code" id="asset_code" value="<?php echo h((string)$fv('asset_code', '')); ?>" placeholder="เช่น MED-69-0001 หรือ 7440-001-0001" class="cc-input font-mono flex-1 min-w-0">
                            <?php if (!$isEdit): ?>
                            <button type="button" id="btnGenAssetCode" class="cc-btn cc-btn-ghost cc-btn-sm shrink-0" title="สร้างรหัสแนะนำอัตโนมัติ">
                                <i class="fa-solid fa-wand-magic-sparkles"></i> รหัสอัตโนมัติ
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div>
                        <label for="asset_brand" class="cc-label">ยี่ห้อ (Brand)</label>
                        <input type="text" name="brand" id="asset_brand" maxlength="100" value="<?php echo h((string)$fv('brand', '')); ?>" placeholder="เช่น Terumo, Philips, Dell" class="cc-input">
                    </div>
                    <div>
                        <label for="asset_model" class="cc-label">รุ่น (Model)</label>
                        <input type="text" name="model" id="asset_model" maxlength="100" value="<?php echo h((string)$fv('model', '')); ?>" placeholder="เช่น TE-LM700, OptiPlex 7010" class="cc-input">
                    </div>

                    <div id="singleSnBox">
                        <label for="asset_sn" class="cc-label">หมายเลขเครื่อง (Serial Number)</label>
                        <input type="text" name="serial_number" id="asset_sn" maxlength="100" value="<?php echo h((string)$fv('serial_number', '')); ?>" placeholder="S/N ประจำตัวเครื่อง" class="cc-input font-mono">
                    </div>
                    <div>
                        <label for="risk_level" class="cc-label">ระดับความเสี่ยงเครื่องมือแพทย์ (HA ENV-2)</label>
                        <select name="risk_level" id="risk_level" class="cc-select">
                            <option value="non_medical" <?php echo $selectedRisk === 'non_medical' ? 'selected' : ''; ?>>ครุภัณฑ์ทั่วไป (มิใช่เครื่องมือแพทย์)</option>
                            <option value="high" <?php echo $selectedRisk === 'high' ? 'selected' : ''; ?>>ความเสี่ยงสูง (ช่วยชีวิต: Defib/Ventilator/Pump)</option>
                            <option value="medium" <?php echo $selectedRisk === 'medium' ? 'selected' : ''; ?>>ความเสี่ยงปานกลาง (วินิจฉัย/บำบัด: ECG/Lab/Autoclave)</option>
                            <option value="low" <?php echo $selectedRisk === 'low' ? 'selected' : ''; ?>>ความเสี่ยงต่ำ (เตียงตรวจ/รถเข็น/หูฟัง)</option>
                        </select>
                    </div>
                    <div>
                        <label for="asset_status" class="cc-label">สถานะใช้งาน <span style="color:var(--danger-bg);">*</span></label>
                        <select name="status" id="asset_status" required class="cc-select">
                            <?php foreach (assetStatuses() as $s): ?>
                            <option value="<?php echo h($s); ?>" <?php echo ($selectedStatus === $s) ? 'selected' : ''; ?>><?php echo h($s); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </section>

            <?php if (!$isEdit): ?>
            <!-- ส่วนที่ 2: จำนวนที่รับเข้า + แตกทะเบียนรายชิ้นอัตโนมัติ (/001..N) -->
            <section class="fl-box">
                <div class="fl-box-head flex-wrap gap-2">
                    <div>
                        <h3><i class="fa-solid fa-layer-group fl-t-brand"></i> 2. จำนวนที่รับเข้าและการแตกทะเบียนรายชิ้น (/001..N)</h3>
                        <p class="text-xs fl-t-sub mt-0.5">เมื่อรับเข้ามากกว่า 1 เครื่อง ระบบเปิดโหมดแตกทะเบียนรายชิ้นให้อัตโนมัติ เพื่อให้แต่ละเครื่องมี QR Code, S/N และประวัติซ่อมแยกกันตามระเบียบพัสดุฯ</p>
                    </div>
                    <label class="flex items-center gap-2 text-xs font-semibold fl-t-strong cursor-pointer">
                        <input type="checkbox" name="split_bulk" id="splitBulkToggle" value="1" checked class="w-4 h-4">
                        แตกทะเบียนรายชิ้นอัตโนมัติ (/001 ถึง /N) เมื่อจำนวน &gt; 1
                    </label>
                </div>
                <div class="fl-box-body space-y-4">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-end">
                        <div>
                            <label for="asset_quantity" class="cc-label">จำนวนเครื่องที่รับเข้า (N)</label>
                            <input type="number" name="quantity" id="asset_quantity" min="1" max="100" value="<?php echo h($selectedQty); ?>" class="cc-input pm-num">
                        </div>
                        <div class="sm:col-span-2 flex items-center gap-4 pb-2">
                            <label class="flex items-center gap-2 text-xs fl-t cursor-pointer">
                                <input type="checkbox" name="print_qr_after_save" value="1" class="w-4 h-4">
                                เปิดหน้าพิมพ์สติกเกอร์ QR Code ทั้งชุดทันทีหลังบันทึกสำเร็จ
                            </label>
                        </div>
                    </div>

                    <div id="bulkSplitBox" class="hidden space-y-2 p-3.5 rounded-xl border fl-bd fl-bg-sunken">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-bold fl-t-strong"><i class="fa-solid fa-list-ol fl-t-brand"></i> ตารางระบุหมายเลขเครื่อง (S/N) และจุดติดตั้งแยกรายชิ้น</span>
                            <span class="text-xs fl-t-sub">ราคาต่อหน่วยด้านล่างจะถูกบันทึกให้แต่ละเครื่องเท่ากัน</span>
                        </div>
                        <div class="fl-table-wrap rounded-lg border fl-bd" style="background: var(--surface); max-height: 18rem; overflow-y: auto;">
                            <table class="fl-table">
                                <thead>
                                    <tr>
                                        <th style="width:5rem;">ลำดับ</th>
                                        <th>ตัวอย่างเลขครุภัณฑ์ที่จะสร้าง</th>
                                        <th>Serial Number (S/N) ประจำเครื่อง</th>
                                        <th>สถานที่ติดตั้งเฉพาะเครื่อง (ถ้าต่างจากค่าหลัก)</th>
                                    </tr>
                                </thead>
                                <tbody id="bulkSplitBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </section>
            <?php else: ?>
                <input type="hidden" name="quantity" value="<?php echo (int)($asset['quantity'] ?? 1); ?>">
            <?php endif; ?>

            <!-- ส่วนที่ 3: ที่ตั้งและหน่วยงานผู้ครอบครอง -->
            <section class="fl-box">
                <div class="fl-box-head">
                    <div>
                        <h3><i class="fa-solid fa-sitemap fl-t-brand"></i> 3. หน่วยงานผู้รับผิดชอบและสถานที่ติดตั้ง</h3>
                    </div>
                </div>
                <div class="fl-box-body grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <label for="department_id" class="cc-label">แผนกที่รับผิดชอบ <span style="color:var(--danger-bg);">*</span></label>
                        <select name="department_id" id="department_id" required class="cc-select">
                            <option value="">— เลือกแผนก —</option>
                            <?php foreach ($departments as $d): ?>
                            <option value="<?php echo (int)$d['id']; ?>" <?php echo ((int)$d['id'] === $selectedDeptId) ? 'selected' : ''; ?>><?php echo h($d['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="asset_location" class="cc-label">สถานที่ติดตั้ง / ห้อง</label>
                        <input type="text" name="location" id="asset_location" value="<?php echo h((string)$fv('location', '')); ?>" placeholder="เช่น ห้องฉุกเฉิน ER เตียง 2" class="cc-input">
                    </div>
                    <div>
                        <label for="responsible_person" class="cc-label">ผู้รับผิดชอบดูแล <span style="color:var(--danger-bg);">*</span></label>
                        <input type="text" name="responsible_person" id="responsible_person" required value="<?php echo h((string)$fv('responsible_person', '')); ?>" placeholder="ชื่อ-นามสกุล หรือหัวหน้างาน" class="cc-input">
                    </div>
                </div>
            </section>

            <!-- ส่วนที่ 4: ข้อมูลบัญชีภาครัฐ (ว.43/ว.804) แหล่งเงิน ผู้ขาย และการรับประกัน -->
            <section class="fl-box">
                <div class="fl-box-head flex-wrap gap-2">
                    <div>
                        <h3><i class="fa-solid fa-scale-balanced fl-t-brand"></i> 4. ข้อมูลการจัดซื้อ เกณฑ์ค่าเสื่อมราคาภาครัฐ และการรับประกัน</h3>
                        <p class="text-xs fl-t-sub mt-0.5">ราคาต่อหน่วย &gt;= 10,000 บาท คิดค่าเสื่อมเส้นตรงคงมูลค่าซาก 1.00 บาท · ราคา &lt; 10,000 บาท จัดเป็นครุภัณฑ์ต่ำกว่าเกณฑ์คุมทะเบียนโดยไม่คิดค่าเสื่อม</p>
                    </div>
                    <span id="classRuleBadge" class="fl-status fl-tone-brand">ครุภัณฑ์ตามเกณฑ์ทุน (&gt;= 10,000 บาท)</span>
                </div>
                <div class="fl-box-body grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div>
                        <label for="asset_price" class="cc-label">ราคาทุนต่อเครื่อง (บาท)</label>
                        <input type="number" step="0.01" min="0" name="price" id="asset_price" value="<?php echo h($selectedPrice); ?>" placeholder="35000.00" class="cc-input pm-num-r">
                    </div>
                    <div>
                        <label for="received_date" class="cc-label">วันที่ตรวจรับเข้า</label>
                        <input type="date" name="received_date" id="received_date" value="<?php echo h($receivedIso); ?>" class="cc-input pm-num">
                    </div>
                    <div>
                        <label for="fiscal_year" class="cc-label">ปีงบประมาณ (พ.ศ.)</label>
                        <input type="number" name="fiscal_year" id="fiscal_year" min="2500" max="2700" value="<?php echo h($selectedFy); ?>" class="cc-input pm-num">
                    </div>
                    <div>
                        <label for="funding_source_id" class="cc-label">แหล่งเงิน</label>
                        <select name="funding_source_id" id="funding_source_id" class="cc-select">
                            <option value="">— เลือกแหล่งเงิน —</option>
                            <?php foreach ($fundingSources as $fs): ?>
                            <option value="<?php echo (int)$fs['id']; ?>" <?php echo ((int)$fv('funding_source_id', 0) === (int)$fs['id']) ? 'selected' : ''; ?>><?php echo h($fs['name_th']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="asset_class" class="cc-label">ชั้นครุภัณฑ์ตามเกณฑ์คลัง</label>
                        <select name="asset_class" id="asset_class" class="cc-select">
                            <option value="capital" <?php echo $selectedClass === 'capital' ? 'selected' : ''; ?>>ครุภัณฑ์ตามเกณฑ์ทุน (&gt;= 10,000 บ.)</option>
                            <option value="low_value" <?php echo $selectedClass === 'low_value' ? 'selected' : ''; ?>>ครุภัณฑ์ต่ำกว่าเกณฑ์ (&lt; 10,000 บ.)</option>
                            <option value="donated_non_dep" <?php echo $selectedClass === 'donated_non_dep' ? 'selected' : ''; ?>>รับบริจาคไม่คิดค่าเสื่อม</option>
                        </select>
                    </div>
                    <div>
                        <label for="life_years" class="cc-label">อายุการใช้งานทางบัญชี (ปี)</label>
                        <input type="number" name="life_years" id="life_years" min="0" max="100" value="<?php echo h($selectedLife); ?>" class="cc-input pm-num-r">
                    </div>
                    <div>
                        <label for="salvage_value" class="cc-label">มูลค่าซากคงเหลือ (บาท)</label>
                        <input type="number" step="0.01" min="0" name="salvage_value" id="salvage_value" value="<?php echo h($selectedSalv); ?>" class="cc-input pm-num-r">
                    </div>
                    <div>
                        <label for="acquisition_type" class="cc-label">วิธีได้มา</label>
                        <select name="acquisition_type" id="acquisition_type" class="cc-select">
                            <?php
                            $acqOpts = ['จัดซื้อ', 'รับบริจาค', 'โอนย้ายจากหน่วยงานอื่น', 'สนับสนุนจาก สปสช./สสจ.'];
                            $curAcq  = (string)$fv('acquisition_type', 'จัดซื้อ');
                            foreach ($acqOpts as $ao):
                            ?>
                            <option value="<?php echo h($ao); ?>" <?php echo $curAcq === $ao ? 'selected' : ''; ?>><?php echo h($ao); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="sm:col-span-2">
                        <label for="vendor_search_input" class="cc-label">ผู้ขาย / บริษัทตัวแทนจำหน่าย (ค้นหาจากทะเบียนผู้ขาย)</label>
                        <input type="text" id="vendor_search_input" name="vendor_search_label" autocomplete="off"
                               value="<?php echo h($selectedVendorName); ?>" placeholder="พิมพ์ชื่อบริษัทผู้ขายเพื่อผูกข้อมูลรับประกัน..." class="cc-input">
                        <input type="hidden" name="vendor_id" id="vendor_id" value="<?php echo $selectedVendorId > 0 ? $selectedVendorId : ''; ?>">
                    </div>
                    <div>
                        <label for="warranty_expiry" class="cc-label">วันสิ้นสุดรับประกัน (Cost-Guard)</label>
                        <input type="date" name="warranty_expiry" id="warranty_expiry" value="<?php echo h($warrantyIso); ?>" class="cc-input pm-num">
                    </div>
                    <div>
                        <label for="asset_file" class="cc-label">แนบรูปถ่ายครุภัณฑ์ / คู่มือ PDF</label>
                        <input type="file" name="asset_file" id="asset_file" accept=".jpg,.jpeg,.png,.webp,.pdf" class="cc-input">
                    </div>
                </div>
            </section>

            <!-- ส่วนที่ 5: สเปกเฉพาะหมวด (Computer / Medical / Vehicle) -->
            <?php foreach (assetCategories() as $catKey => $catLabel):
                $fields = assetSpecFields($catKey);
                if (empty($fields)) {
                    continue;
                }
                $catMeta = assetCategoryMeta($catKey);
            ?>
            <section class="fl-box spec-section" data-category="<?php echo h($catKey); ?>" <?php echo ($catKey !== $selectedCategory) ? 'style="display:none"' : ''; ?>>
                <div class="fl-box-head">
                    <div class="flex items-center gap-3">
                        <div class="w-8 h-8 rounded-lg fl-bg-sunken flex items-center justify-center fl-t-brand">
                            <i class="fa-solid <?php echo h($catMeta['icon']); ?> text-xs"></i>
                        </div>
                        <div>
                            <h3>5. สเปกเฉพาะหมวด<?php echo h($catMeta['label']); ?></h3>
                            <p class="text-xs fl-t-sub">รายละเอียดทางเทคนิคสำหรับการซ่อมบำรุงและสอบเทียบ</p>
                        </div>
                    </div>
                </div>
                <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    <?php foreach ($fields as $f):
                        $val     = (string)($asset[$f['name']] ?? ($_POST[$f['name']] ?? ''));
                        $fieldId = 'spec_' . $catKey . '_' . $f['name'];
                    ?>
                    <div>
                        <label for="<?php echo h($fieldId); ?>" class="cc-label"><?php echo h($f['label']); ?></label>
                        <?php if (($f['type'] ?? 'text') === 'select'): ?>
                        <select name="<?php echo h($f['name']); ?>" id="<?php echo h($fieldId); ?>" <?php echo ($catKey !== $selectedCategory) ? 'disabled' : ''; ?> class="cc-select">
                            <option value="">-- เลือก --</option>
                            <?php foreach (($f['options'] ?? []) as $opt): ?>
                            <option value="<?php echo h($opt); ?>" <?php echo ($val === $opt) ? 'selected' : ''; ?>><?php echo h($opt); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php elseif ($f['type'] === 'date'): ?>
                        <input type="date" name="<?php echo h($f['name']); ?>" id="<?php echo h($fieldId); ?>" value="<?php echo h($val); ?>" <?php echo ($catKey !== $selectedCategory) ? 'disabled' : ''; ?> class="cc-input pm-num">
                        <?php elseif ($f['type'] === 'number'): ?>
                        <input type="number" name="<?php echo h($f['name']); ?>" id="<?php echo h($fieldId); ?>" value="<?php echo h($val); ?>" placeholder="<?php echo h($f['placeholder'] ?? ''); ?>" <?php echo ($catKey !== $selectedCategory) ? 'disabled' : ''; ?> class="cc-input pm-num">
                        <?php else: ?>
                        <input type="text" name="<?php echo h($f['name']); ?>" id="<?php echo h($fieldId); ?>" value="<?php echo h($val); ?>" placeholder="<?php echo h($f['placeholder'] ?? ''); ?>" <?php echo ($catKey !== $selectedCategory) ? 'disabled' : ''; ?> class="cc-input">
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php endforeach; ?>

            <!-- ส่วนที่ 6: หมายเหตุ -->
            <section class="fl-box">
                <div class="fl-box-head">
                    <h3><i class="fa-solid fa-note-sticky fl-t-brand"></i> หมายเหตุเพิ่มเติม</h3>
                </div>
                <div class="fl-box-body">
                    <textarea name="notes" id="asset_notes" rows="2" placeholder="ระบุอุปกรณ์ประกอบ เลขครุภัณฑ์เดิม หรือเงื่อนไขพิเศษ..." class="cc-textarea"><?php echo h((string)$fv('notes', '')); ?></textarea>
                </div>
            </section>
        </fieldset>

        <div class="flex items-center justify-end gap-3">
            <a href="asset_list" class="cc-btn cc-btn-ghost"><?php echo $isDisposed ? 'กลับหน้ารายการ' : 'ยกเลิก'; ?></a>
            <?php if (!$isDisposed): ?>
            <button type="submit" class="cc-btn cc-btn-primary">
                <i class="fa-solid fa-floppy-disk text-xs"></i>
                <?php echo $isEdit ? 'บันทึกการแก้ไขครุภัณฑ์' : 'บันทึกทะเบียนครุภัณฑ์'; ?>
            </button>
            <?php endif; ?>
        </div>
    </form>
</div>

<script>
(function () {
    var GOV_CATS  = <?php echo json_encode($govCatByCode, JSON_UNESCAPED_UNICODE); ?>;
    var NEXT_CODES = <?php echo json_encode($nextCodeByCat, JSON_UNESCAPED_UNICODE); ?>;
    var VENDORS   = <?php echo json_encode($vendorsJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    var isEdit    = <?php echo $isEdit ? 'true' : 'false'; ?>;
    var isDisposed = <?php echo $isDisposed ? 'true' : 'false'; ?>;

    function esc(s) { var d = document.createElement('div'); d.textContent = String(s); return d.innerHTML; }

    // CSV template link
    var impSel = document.getElementById('import-category');
    var impDl  = document.getElementById('template-download');
    if (impSel && impDl) {
        var updDl = function () { impDl.href = 'download_template?category=' + encodeURIComponent(impSel.value); };
        impSel.addEventListener('change', updDl);
        updDl();
    }

    var catSel     = document.getElementById('category-select');
    var govCatIdEl = document.getElementById('gov_category_id');
    var codeInp    = document.getElementById('asset_code');
    var btnGenCode = document.getElementById('btnGenAssetCode');
    var riskSel    = document.getElementById('risk_level');
    var priceInp   = document.getElementById('asset_price');
    var classSel   = document.getElementById('asset_class');
    var lifeInp    = document.getElementById('life_years');
    var salvInp    = document.getElementById('salvage_value');
    var badgeEl    = document.getElementById('classRuleBadge');

    function syncAccountingDefaults(fromCategoryChange) {
        var cat = catSel ? catSel.value : 'computer';
        var gc = GOV_CATS[cat] || null;
        if (gc && govCatIdEl) { govCatIdEl.value = String(gc.id); }

        var p = priceInp && priceInp.value !== '' ? parseFloat(priceInp.value) : NaN;
        if (!isEdit) {
            if (!isNaN(p) && p > 0 && p < 10000) {
                if (classSel) { classSel.value = 'low_value'; }
                if (lifeInp)  { lifeInp.value = '0'; }
                if (salvInp)  { salvInp.value = '0.00'; }
            } else if (fromCategoryChange || (classSel && classSel.value === 'low_value' && (isNaN(p) || p >= 10000))) {
                if (classSel) { classSel.value = 'capital'; }
                if (gc && lifeInp) { lifeInp.value = String(gc.default_life_years || 5); }
                if (gc && salvInp) {
                    var rate = parseFloat(gc.default_salvage_rate || '0');
                    salvInp.value = (rate > 0 && !isNaN(p) && p > 0) ? (p * rate / 100).toFixed(2) : '1.00';
                }
            }
        }

        if (badgeEl && classSel) {
            if (classSel.value === 'low_value') {
                badgeEl.className = 'fl-status fl-tone-neutral';
                badgeEl.textContent = 'ครุภัณฑ์ต่ำกว่าเกณฑ์ (< 10,000 บาท) — คุมทะเบียนไม่คิดค่าเสื่อม';
            } else if (classSel.value === 'donated_non_dep') {
                badgeEl.className = 'fl-status fl-tone-info';
                badgeEl.textContent = 'ครุภัณฑ์รับบริจาค — ไม่คิดค่าเสื่อมราคา';
            } else {
                badgeEl.className = 'fl-status fl-tone-brand';
                badgeEl.textContent = 'ครุภัณฑ์ตามเกณฑ์ทุน — คิดค่าเสื่อมเส้นตรง (คงมูลค่าซาก >= 1.00 บาท)';
            }
        }
    }

    function applyCategory(cat, userTriggered) {
        document.querySelectorAll('.spec-section').forEach(function (sec) {
            var match = sec.getAttribute('data-category') === cat;
            sec.style.display = match ? '' : 'none';
            sec.querySelectorAll('input, select, textarea').forEach(function (el) {
                el.disabled = isDisposed || !match;
            });
        });
        if (userTriggered && !isEdit && riskSel) {
            riskSel.value = (cat === 'medical') ? 'medium' : 'non_medical';
        }
        syncAccountingDefaults(userTriggered);
        renderBulkTable();
    }

    if (catSel) {
        catSel.addEventListener('change', function () { applyCategory(catSel.value, true); });
    }
    if (priceInp) {
        priceInp.addEventListener('input', function () { syncAccountingDefaults(false); });
    }
    if (classSel) {
        classSel.addEventListener('change', function () {
            if (classSel.value === 'low_value' || classSel.value === 'donated_non_dep') {
                if (lifeInp) { lifeInp.value = '0'; }
                if (salvInp) { salvInp.value = '0.00'; }
            } else if (catSel && GOV_CATS[catSel.value]) {
                if (lifeInp && parseInt(lifeInp.value || '0', 10) === 0) {
                    lifeInp.value = String(GOV_CATS[catSel.value].default_life_years || 5);
                }
                if (salvInp && parseFloat(salvInp.value || '0') === 0) {
                    salvInp.value = '1.00';
                }
            }
            syncAccountingDefaults(false);
        });
    }

    if (btnGenCode && codeInp && catSel) {
        btnGenCode.addEventListener('click', function () {
            codeInp.value = NEXT_CODES[catSel.value] || 'AST-69-0001';
            renderBulkTable();
        });
    }

    // Bulk /001..N Splitter Table
    var qtyInp      = document.getElementById('asset_quantity');
    var splitToggle = document.getElementById('splitBulkToggle');
    var bulkBox     = document.getElementById('bulkSplitBox');
    var bulkBody    = document.getElementById('bulkSplitBody');
    var singleSnBox = document.getElementById('singleSnBox');

    function renderBulkTable() {
        if (!qtyInp || !splitToggle || !bulkBox || !bulkBody) { return; }
        var n = Math.max(1, Math.min(100, parseInt(qtyInp.value || '1', 10) || 1));
        var show = (n > 1 && splitToggle.checked);
        bulkBox.classList.toggle('hidden', !show);
        if (singleSnBox) { singleSnBox.classList.toggle('opacity-50', show); }
        if (!show) { return; }

        var baseCode = (codeInp && codeInp.value.trim() !== '')
            ? codeInp.value.trim().replace(/\/+$/, '')
            : (NEXT_CODES[catSel ? catSel.value : 'other'] || 'AST-69-0001');
        var padLen = n >= 100 ? 3 : (n >= 10 ? 2 : 3);

        var prevSn = {};
        var prevLoc = {};
        bulkBody.querySelectorAll('tr').forEach(function (tr, idx) {
            var s = tr.querySelector('.bulk-sn');
            var l = tr.querySelector('.bulk-loc');
            if (s) { prevSn[idx] = s.value; }
            if (l) { prevLoc[idx] = l.value; }
        });

        var html = '';
        for (var i = 0; i < n; i++) {
            var seq = String(i + 1).padStart(padLen, '0');
            var previewCode = baseCode + '/' + seq;
            html += '<tr>'
                + '<td class="pm-num font-semibold">ชิ้นที่ ' + (i + 1) + '</td>'
                + '<td class="font-mono text-xs fl-t-brand pm-num">' + esc(previewCode) + '</td>'
                + '<td><input type="text" name="unit_sn[]" value="' + esc(prevSn[i] || '') + '" maxlength="100" class="cc-input font-mono bulk-sn" style="height:32px;font-size:12px;" placeholder="S/N เครื่องที่ ' + (i + 1) + '"></td>'
                + '<td><input type="text" name="unit_loc[]" value="' + esc(prevLoc[i] || '') + '" maxlength="255" class="cc-input bulk-loc" style="height:32px;font-size:12px;" placeholder="ใช้ค่าหลักตามส่วนที่ 3"></td>'
                + '</tr>';
        }
        bulkBody.innerHTML = html;
    }

    if (qtyInp)      { qtyInp.addEventListener('input', renderBulkTable); }
    if (splitToggle) { splitToggle.addEventListener('change', renderBulkTable); }
    if (codeInp)     { codeInp.addEventListener('input', renderBulkTable); }

    applyCategory(catSel ? catSel.value : 'computer', false);

    // Body-portaled fixed Vendor Combobox
    var vInp = document.getElementById('vendor_search_input');
    var vHid = document.getElementById('vendor_id');
    if (vInp && vHid && VENDORS.length > 0) {
        var pop = document.createElement('div');
        pop.className = 'af-combo-pop pm-th';
        pop.hidden = true;
        document.body.appendChild(pop);
        var slice = [];
        var activeIdx = -1;

        function posPop() {
            if (pop.hidden) { return; }
            var r = vInp.getBoundingClientRect();
            var vw = window.innerWidth || document.documentElement.clientWidth;
            var vh = window.innerHeight || document.documentElement.clientHeight;
            if (r.bottom < 0 || r.top > vh || (r.width === 0 && r.height === 0)) { pop.hidden = true; return; }
            var w = Math.min(Math.max(r.width, 300), vw - 16);
            var left = Math.max(8, Math.min(r.left, vw - w - 8));
            var sb = vh - r.bottom - 12;
            var sa = r.top - 12;
            pop.style.left = left + 'px';
            pop.style.width = w + 'px';
            if (sb < 200 && sa > sb) {
                pop.style.top = 'auto';
                pop.style.bottom = (vh - r.top + 4) + 'px';
                pop.style.maxHeight = Math.min(260, Math.max(120, sa)) + 'px';
            } else {
                pop.style.bottom = 'auto';
                pop.style.top = (r.bottom + 4) + 'px';
                pop.style.maxHeight = Math.min(260, Math.max(150, sb)) + 'px';
            }
        }

        function paintPop() {
            if (slice.length === 0) {
                pop.innerHTML = '<div class="p-3 text-center text-xs fl-t-sub">ไม่พบผู้ขายในทะเบียน</div>';
                return;
            }
            pop.innerHTML = slice.map(function (v, idx) {
                return '<div class="af-combo-opt' + (idx === activeIdx ? ' is-active' : '') + '" data-id="' + v.id + '">'
                    + '<div><strong>' + esc(v.name) + '</strong></div>'
                    + '<span class="text-xs fl-t-sub pm-num">' + esc(v.code) + '</span></div>';
            }).join('');
        }

        function pickV(v) {
            vInp.value = v.name;
            vHid.value = String(v.id);
            pop.hidden = true;
        }

        function openPop() {
            var q = vInp.value.trim().toLowerCase();
            slice = VENDORS.filter(function (v) { return q === '' || (v.code + ' ' + v.name).toLowerCase().indexOf(q) !== -1; }).slice(0, 40);
            activeIdx = -1;
            paintPop();
            pop.hidden = false;
            posPop();
        }

        vInp.addEventListener('focus', openPop);
        vInp.addEventListener('input', function () { vHid.value = ''; openPop(); });
        vInp.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown') { e.preventDefault(); if (pop.hidden) { openPop(); } activeIdx = Math.min(activeIdx + 1, slice.length - 1); paintPop(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); activeIdx = Math.max(activeIdx - 1, 0); paintPop(); }
            else if (e.key === 'Enter' && !pop.hidden && activeIdx >= 0 && slice[activeIdx]) { e.preventDefault(); pickV(slice[activeIdx]); }
            else if (e.key === 'Escape') { pop.hidden = true; }
        });
        pop.addEventListener('mousedown', function (e) {
            var opt = e.target.closest('.af-combo-opt');
            if (!opt) { return; }
            e.preventDefault();
            var id = parseInt(opt.getAttribute('data-id'), 10);
            var found = VENDORS.find(function (v) { return v.id === id; });
            if (found) { pickV(found); }
        });
        document.addEventListener('mousedown', function (e) { if (!pop.hidden && e.target !== vInp && !pop.contains(e.target)) { pop.hidden = true; } });
        document.addEventListener('focusin', function (e) { if (!pop.hidden && e.target !== vInp && !pop.contains(e.target)) { pop.hidden = true; } });
        window.addEventListener('scroll', function (e) { if (!pop.hidden && e.target !== pop && !pop.contains(e.target)) { posPop(); } }, true);
        window.addEventListener('resize', posPop);
    }
})();
</script>

<?php include __DIR__ . '/../src/footer.php'; ?>
