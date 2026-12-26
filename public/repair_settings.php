<?php
$pageTitle = "ตั้งค่าระบบแจ้งซ่อม";
require_once __DIR__ . '/../src/init.php';

requirePermission('repair.repair.manage');

if (!isset($pdo) || $pdo === null) {
    $_SESSION['error'] = "ไม่สามารถเชื่อมต่อฐานข้อมูลได้";
    header("Location: setup"); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $_SESSION['error'] = "Token ความปลอดภัยไม่ถูกต้อง กรุณาลองใหม่อีกครั้ง";
        header("Location: repair_settings"); exit;
    }

    if (isset($_POST['save_document_settings'])) {
        $rawSettings = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
        $payload = [
            'document_form_prefix' => mb_substr(trim((string)($rawSettings['document_form_prefix'] ?? 'นม. 0033')), 0, 50),
            'director_name'        => mb_substr(trim((string)($rawSettings['director_name'] ?? '')), 0, 150),
            'director_title'       => mb_substr(trim((string)($rawSettings['director_title'] ?? '')), 0, 150),
            'admin_chief_name'     => mb_substr(trim((string)($rawSettings['admin_chief_name'] ?? '')), 0, 150),
            'admin_chief_title'    => mb_substr(trim((string)($rawSettings['admin_chief_title'] ?? '')), 0, 150),
        ];
        $ok = 0;
        foreach ($payload as $k => $v) if (saveSetting($k, $v)) $ok++;
        if ($ok > 0) logAudit('save_settings', 'settings', null, 'บันทึก ' . implode(', ', array_keys($payload)));
        $_SESSION[$ok > 0 ? 'success' : 'error'] = $ok > 0 ? "บันทึกการตั้งค่าเอกสารเรียบร้อยแล้ว" : "ไม่สามารถบันทึกการตั้งค่าได้";
        header("Location: repair_settings"); exit;
    }
}

$flashSuccess = $_SESSION['success'] ?? '';
$flashError   = $_SESSION['error']   ?? '';
unset($_SESSION['success'], $_SESSION['error']);

include __DIR__ . '/../src/header.php';
?>

<div class="space-y-5 max-w-5xl mx-auto">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าแรก', 'href' => 'index'],
        ['label' => 'ระบบแจ้งซ่อม', 'href' => 'repair_list'],
        ['label' => 'ตั้งค่าระบบแจ้งซ่อม'],
    ]); ?>

    <div>
        <h2 class="text-xl font-bold fl-t-strong tracking-tight">ตั้งค่าระบบแจ้งซ่อม</h2>
        <p class="text-sm fl-t-sub mt-0.5">ข้อมูลเอกสารราชการที่ใช้พิมพ์ใบงานขอซ่อมและใบส่งซ่อมภายนอก</p>
    </div>

    <?php if ($flashSuccess !== '') echo renderFlash('ok', $flashSuccess); ?>
    <?php if ($flashError !== '') echo renderFlash('bad', $flashError); ?>

    <form method="POST">
        <?php echo csrfField(); ?>

        <section class="fl-box">
            <div class="fl-box-head">
                <div class="flex items-center gap-3">
                    <div class="fl-tile fl-tone-warn">
                        <i class="fa-solid fa-file-signature text-base" aria-hidden="true"></i>
                    </div>
                    <div>
                        <h3>ตั้งค่าเอกสารราชการ</h3>
                        <p class="text-xs fl-t-sub">ชื่อ ผอ./หัวหน้าฝ่ายบริหาร · เลขที่ใบงาน · ใช้ในการพิมพ์ใบงานขอซ่อม</p>
                    </div>
                </div>
            </div>
            <div class="fl-box-body grid grid-cols-1 md:grid-cols-2 gap-4">
                <div class="md:col-span-2">
                    <label for="document_form_prefix" class="cc-label">คำนำหน้าเลขที่ใบงาน</label>
                    <input type="text" name="settings[document_form_prefix]" id="document_form_prefix" maxlength="50" value="<?php echo htmlspecialchars(getSetting('document_form_prefix','นม. 0033'), ENT_QUOTES, 'UTF-8'); ?>" placeholder="นม. 0033" class="cc-input md:w-64">
                    <p class="text-xs fl-t-sub mt-1">แสดงในช่อง "ที่ ___" ของใบงานขอซ่อม (หากต้องการแก้ชื่อโรงพยาบาล/จังหวัด ให้ตั้งค่าที่หน้า <a href="settings" class="fl-t-brand hover:underline">ตั้งค่าระบบ</a>)</p>
                </div>
                <div>
                    <label for="director_name" class="cc-label">ชื่อผู้อำนวยการ</label>
                    <input type="text" name="settings[director_name]" id="director_name" maxlength="150" value="<?php echo htmlspecialchars(getSetting('director_name',''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น นางสาว..." class="cc-input">
                </div>
                <div>
                    <label for="director_title" class="cc-label">ตำแหน่งผู้อำนวยการ</label>
                    <input type="text" name="settings[director_title]" id="director_title" maxlength="150" value="<?php echo htmlspecialchars(getSetting('director_title',''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="ผู้อำนวยการโรงพยาบาล..." class="cc-input">
                </div>
                <div>
                    <label for="admin_chief_name" class="cc-label">ชื่อหัวหน้ากลุ่มงานบริหาร</label>
                    <input type="text" name="settings[admin_chief_name]" id="admin_chief_name" maxlength="150" value="<?php echo htmlspecialchars(getSetting('admin_chief_name',''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น นาย..." class="cc-input">
                </div>
                <div>
                    <label for="admin_chief_title" class="cc-label">ตำแหน่งหัวหน้ากลุ่มงานบริหาร</label>
                    <input type="text" name="settings[admin_chief_title]" id="admin_chief_title" maxlength="150" value="<?php echo htmlspecialchars(getSetting('admin_chief_title',''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="หัวหน้ากลุ่มงาน..." class="cc-input">
                </div>
                <div class="md:col-span-2 flex flex-wrap gap-2 pt-2">
                    <button type="submit" name="save_document_settings" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-floppy-disk text-xs" aria-hidden="true"></i>บันทึกการตั้งค่าเอกสาร
                    </button>
                </div>
            </div>
        </section>
    </form>
</div>

<?php include __DIR__ . '/../src/footer.php'; ?>
