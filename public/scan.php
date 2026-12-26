<?php
$pageTitle = "ค้นหาครุภัณฑ์";
require_once __DIR__ . '/../src/init.php';

if (!isLoggedIn()) {
    header('Location: login');
    exit;
}

$deptId = (int)($_SESSION['department_id'] ?? 0);
if (!$deptId && !canManage()) {
    $ds = $pdo->prepare("SELECT department_id FROM users WHERE id = ? LIMIT 1");
    $ds->execute([(int)$_SESSION['user_id']]);
    $deptId = (int)$ds->fetchColumn();
    if ($deptId) $_SESSION['department_id'] = $deptId;
}

$notFound = false;
$scanError = '';
$searchCode = trim((string)($_GET['code'] ?? ''));
if ($searchCode !== '') {
    // ค้นหา asset_code (exact match) — user ทั่วไปจำกัดเฉพาะแผนกตัวเองเท่านั้น
    if (canManage()) {
        $stmt = $pdo->prepare("SELECT id, status FROM assets WHERE asset_code = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$searchCode]);
        $found = $stmt->fetch(PDO::FETCH_ASSOC);
    } elseif ($deptId > 0) {
        $stmt = $pdo->prepare("SELECT id, status FROM assets WHERE asset_code = ? AND department_id = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$searchCode, $deptId]);
        $found = $stmt->fetch(PDO::FETCH_ASSOC);
    } else {
        $found = false;
    }

    if ($found) {
        if ($found['status'] === 'จำหน่าย') {
            $scanError = 'ครุภัณฑ์นี้จำหน่ายไปแล้ว ไม่สามารถส่งซ่อมได้';
        } elseif ($found['status'] === 'ส่งซ่อม') {
            $scanError = 'ครุภัณฑ์นี้กำลังอยู่ระหว่างการส่งซ่อมอยู่แล้ว';
        } else {
            header("Location: repair?asset_id=" . (int)$found['id']);
            exit;
        }
    } else {
        $notFound = true;
    }
}

// Suggestions: 8 ครุภัณฑ์ล่าสุดของแผนก user (ถ้าไม่ใช่ admin/editor)
$suggestions = [];
if (canManage()) {
    $stmt = $pdo->query("SELECT id, asset_code, name, location FROM assets WHERE asset_code IS NOT NULL AND asset_code != '' AND status NOT IN ('ส่งซ่อม','จำหน่าย') AND deleted_at IS NULL ORDER BY updated_at DESC LIMIT 8");
    $suggestions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    if ($deptId > 0) {
        $stmt = $pdo->prepare("SELECT id, asset_code, name, location FROM assets WHERE department_id = ? AND asset_code IS NOT NULL AND asset_code != '' AND status NOT IN ('ส่งซ่อม','จำหน่าย') AND deleted_at IS NULL ORDER BY updated_at DESC LIMIT 8");
        $stmt->execute([$deptId]);
        $suggestions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

include __DIR__ . '/../src/header.php';
?>

<style>
.scan-tile-sm { width: 36px; height: 36px; font-size: 13px; border-radius: 10px; }
.scan-row-link { transition: background-color 0.15s ease; }
.scan-row-link:hover { background-color: var(--sunken); }
</style>

<div class="max-w-2xl mx-auto space-y-5">
    <?php echo renderBreadcrumb([
        ['label' => 'หน้าหลัก', 'href' => 'index'],
        ['label' => 'ค้นหาครุภัณฑ์'],
    ]); ?>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold fl-t-strong flex items-center gap-2">
                <i class="fa-solid fa-magnifying-glass fl-t-brand text-base"></i>
                ค้นหาครุภัณฑ์
            </h2>
            <p class="text-sm fl-t-sub mt-0.5">กรอกเลขครุภัณฑ์เพื่อเปิดหน้าแจ้งซ่อมโดยตรง</p>
        </div>
        <div class="fl-segmented self-start sm:self-auto" role="tablist" aria-label="วิธีค้นหาครุภัณฑ์">
            <a href="scan" class="fl-on" aria-current="page">
                <i class="fa-solid fa-barcode text-xs"></i> พิมพ์รหัส
            </a>
            <a href="scan_qr">
                <i class="fa-solid fa-qrcode text-xs"></i> สแกน QR
            </a>
        </div>
    </div>

    <!-- Search form -->
    <div class="fl-box">
        <div class="fl-box-body">
            <form method="GET" class="space-y-4">
                <div class="fl-field">
                    <label for="scan_code" class="cc-label">
                        เลขครุภัณฑ์ <span class="text-rose-500">*</span>
                    </label>
                    <div class="relative">
                        <i class="fa-solid fa-barcode absolute left-3.5 top-1/2 -translate-y-1/2 fl-t-sub pointer-events-none" aria-hidden="true"></i>
                        <input type="text" id="scan_code" name="code" autofocus required value="<?php echo htmlspecialchars($searchCode, ENT_QUOTES, 'UTF-8'); ?>"
                               placeholder="เช่น IT-2024-001"
                               autocomplete="off"
                               class="cc-input font-mono" style="padding-left: 2.5rem; height: 44px;">
                    </div>
                    <p class="text-xs fl-t-sub">ตัวพิมพ์ใหญ่/เล็กไม่สำคัญ · กดปุ่ม "ค้นหาและแจ้งซ่อม" หรือ Enter</p>
                </div>

                <?php if ($scanError !== ''): ?>
                <div role="alert" aria-live="polite">
                    <?php echo renderFlash('warn', $scanError . ' (' . $searchCode . ')'); ?>
                </div>
                <?php elseif ($notFound): ?>
                <div role="alert" aria-live="polite">
                    <?php
                    $nfMsg = 'ไม่พบครุภัณฑ์เลข "' . $searchCode . '" ในระบบ';
                    if (!canManage()) {
                        $nfMsg .= ' (เห็นเฉพาะครุภัณฑ์ของแผนก ' . ($_SESSION['department'] ?? '-') . ' เท่านั้น)';
                    }
                    echo renderFlash('bad', $nfMsg);
                    ?>
                </div>
                <?php endif; ?>

                <div class="flex flex-wrap gap-2">
                    <button type="submit" class="cc-btn cc-btn-primary flex-1">
                        <i class="fa-solid fa-magnifying-glass text-xs"></i>
                        ค้นหาและแจ้งซ่อม
                    </button>
                    <a href="repair" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-pen-to-square text-xs"></i>
                        กรอกข้อมูลเอง
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- Suggestions: ครุภัณฑ์ล่าสุดของแผนก -->
    <div class="fl-box">
        <div class="fl-box-head">
            <h3>
                <i class="fa-solid fa-cube fl-t-brand text-sm"></i>
                <?php echo canManage() ? 'ครุภัณฑ์ล่าสุด' : 'ครุภัณฑ์ของแผนกคุณ'; ?>
            </h3>
            <span class="text-xs fl-t-sub">คลิกเพื่อแจ้งซ่อม</span>
        </div>
        <?php if (!empty($suggestions)): ?>
        <ul class="divide-y fl-bd">
            <?php foreach ($suggestions as $s): ?>
            <li>
                <a href="repair?asset_id=<?php echo (int)$s['id']; ?>" class="flex items-center gap-3 px-5 py-3 scan-row-link">
                    <div class="fl-tile fl-tone-brand scan-tile-sm flex-shrink-0">
                        <i class="fa-solid fa-cube"></i>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-semibold fl-t-strong truncate"><?php echo htmlspecialchars($s['name'], ENT_QUOTES, 'UTF-8'); ?></p>
                        <p class="text-xs fl-t-sub mt-0.5 truncate">
                            <span class="font-mono"><?php echo htmlspecialchars($s['asset_code'], ENT_QUOTES, 'UTF-8'); ?></span>
                            · <?php echo htmlspecialchars($s['location'] ?? '-', ENT_QUOTES, 'UTF-8'); ?>
                        </p>
                    </div>
                    <i class="fa-solid fa-arrow-right fl-t-sub text-xs"></i>
                </a>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php else: ?>
        <div class="fl-empty p-8 text-center">
            <i class="fa-regular fa-folder-open text-2xl fl-t-sub mb-2 block"></i>
            <p class="text-sm fl-t-sub">ไม่พบรายการครุภัณฑ์ที่พร้อมแจ้งซ่อมในแผนกของคุณ</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php include __DIR__ . '/../src/footer.php'; ?>
