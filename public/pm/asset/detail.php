<?php
// public/pm/asset/detail.php — สมุดพกครุภัณฑ์ 360 องศา (5-Tab Asset Lifecycle Passbook)
// กฎเหล็ก: ห้ามใช้อักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'สมุดพกครุภัณฑ์ 360 องศา';
require __DIR__ . '/../../../src/init.php';

requirePermission('asset.asset.view');

require_once __DIR__ . '/../../../src/modules/assets/registry.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$canEdit = can('asset.asset.manage');
$userId  = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$error   = null;
$success = $_SESSION['pm_asset_detail_success'] ?? null;
unset($_SESSION['pm_asset_detail_success']);

$assetId   = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
$activeTab = (string)($_GET['tab'] ?? 'general');
if (!in_array($activeTab, ['general', 'finance', 'repairs', 'pm_cal', 'custody'], true)) {
    $activeTab = 'general';
}

// ---------------------------------------------------------------------------
// ประมวลผล POST ก่อนโหลดข้อมูลแสดงผลและก่อน include header.php เสมอ
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action      = (string)($_POST['action'] ?? '');
    $postAssetId = (int)($_POST['asset_id'] ?? $assetId);
    $assetId     = $postAssetId;

    if (!verifyCsrfToken()) {
        http_response_code(400);
        $error = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง';
    } elseif ($action === 'update') {
        requirePermission('asset.asset.manage');
        try {
            updateAssetExtendedInfo($postAssetId, [
                'category_id'         => $_POST['category_id'] ?? null,
                'funding_source_id'   => $_POST['funding_source_id'] ?? null,
                'life_years'          => $_POST['life_years'] ?? 0,
                'salvage_value'       => $_POST['salvage_value'] ?? '0',
                'depreciation_method' => 'straight_line',
                'acquisition_type'    => $_POST['acquisition_type'] ?? null,
                'brand'               => $_POST['brand'] ?? null,
                'model'               => $_POST['model'] ?? null,
                'serial_number'       => $_POST['serial_number'] ?? null,
                'warranty_expiry'     => $_POST['warranty_expiry'] ?? null,
            ], $userId);

            if (isset($_POST['risk_level']) && in_array($_POST['risk_level'], ['high', 'medium', 'low', 'non_medical'], true)) {
                $pdo->prepare("UPDATE `assets` SET risk_level = ? WHERE id = ?")->execute([$_POST['risk_level'], $postAssetId]);
            }

            $_SESSION['pm_asset_detail_success'] = 'บันทึกข้อมูลเพิ่มเติมของครุภัณฑ์เรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/asset/detail?asset_id=' . $postAssetId . '&tab=general'));
            exit;
        } catch (PDOException $e) {
            error_log('detail.php (update): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            http_response_code(400);
            $error = $e->getMessage();
        }
    } elseif ($action === 'upload_file') {
        requirePermission('asset.asset.manage');
        $activeTab = 'custody';
        try {
            if (empty($_FILES['asset_file']['name']) || (int)($_FILES['asset_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new InvalidArgumentException('กรุณาเลือกไฟล์รูปภาพหรือเอกสาร PDF ที่ต้องการแนบ');
            }
            attachFile('asset', $postAssetId, $_FILES['asset_file'], $userId);
            $_SESSION['pm_asset_detail_success'] = 'อัปโหลดไฟล์แนบเข้าสมุดพกครุภัณฑ์เรียบร้อยแล้ว';
            header('Location: ' . publicUrl('pm/asset/detail?asset_id=' . $postAssetId . '&tab=custody'));
            exit;
        } catch (PDOException $e) {
            error_log('detail.php (upload): ' . $e->getMessage());
            http_response_code(500);
            $error = 'เกิดข้อผิดพลาดในการบันทึกไฟล์แนบ';
        } catch (InvalidArgumentException | RuntimeException $e) {
            http_response_code(400);
            $error = $e->getMessage();
        }
    } else {
        http_response_code(400);
        $error = 'คำสั่งไม่ถูกต้อง';
    }
}

if ($assetId <= 0) {
    header('Location: ' . publicUrl('asset_list'));
    exit;
}

$loadError       = null;
$profile         = null;
$asset           = null;
$categoryOptions = [];
$fundingOptions  = [];
$countHistory    = [];
$calAttsMap      = [];

try {
    $profile = assetFullProfile($assetId);
    if ($profile === null) {
        http_response_code(404);
    } else {
        $asset           = $profile['asset'];
        $categoryOptions = masterList('asset_categories', true);
        $fundingOptions  = masterList('funding_sources', true);

        $cntStmt = $pdo->prepare(
            "SELECT aci.*, ac.doc_no, ac.count_date, ac.status AS round_status
             FROM `asset_count_items` aci
             JOIN `asset_counts` ac ON ac.id = aci.count_id
             WHERE aci.asset_id = ?
             ORDER BY ac.count_date DESC, ac.id DESC LIMIT 20"
        );
        $cntStmt->execute([$assetId]);
        $countHistory = $cntStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($profile['calibrations'] as $cal) {
            $cid = (int)$cal['id'];
            $calAttsMap[$cid] = listAttachments('asset_calibration', $cid);
        }
    }
} catch (PDOException $e) {
    error_log('detail.php (load): ' . $e->getMessage());
    http_response_code(500);
    $loadError = 'ไม่สามารถโหลดข้อมูลครุภัณฑ์ได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
}

$qrVer = file_exists(__DIR__ . '/../../assets/js/qrcode.min.js') ? filemtime(__DIR__ . '/../../assets/js/qrcode.min.js') : '1';
include __DIR__ . '/../../../src/header.php';
?>
<script src="<?php echo h(publicUrl('assets/js/qrcode.min.js')); ?>?v=<?php echo $qrVer; ?>"></script>

<div class="space-y-5 pm-th">
    <?php echo renderBreadcrumb([
        ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
        ['label' => 'ทะเบียนครุภัณฑ์', 'href' => publicUrl('asset_list')],
        ['label' => $asset !== null ? ($asset['asset_code'] ?: 'สมุดพกครุภัณฑ์') : 'สมุดพกครุภัณฑ์'],
    ]); ?>

    <?php if ($success !== null): echo renderFlash('ok', $success); endif; ?>
    <?php if ($error !== null): echo renderFlash('bad', $error); endif; ?>

    <?php if ($loadError !== null): ?>
        <?php echo renderFlash('bad', $loadError); ?>
    <?php elseif ($asset === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบครุภัณฑ์ชิ้นนี้ หรือถูกลบไปแล้ว</b>
                <a href="<?php echo h(publicUrl('asset_list')); ?>" class="cc-btn cc-btn-ghost mt-2">
                    <i class="fa-solid fa-arrow-left"></i> กลับไปทะเบียนครุภัณฑ์
                </a>
            </div>
        </section>
    <?php else:
        $bookValue     = $profile['book_value'];
        $history       = $profile['depreciation_history'];
        $repairSummary = $profile['repair_summary'];
        $coverage      = $profile['warranty_coverage'];
        $calibrations  = $profile['calibrations'];
        $pmLogs        = $profile['pm_logs'];
        $transfers     = $profile['transfers'];
        $loans         = $profile['loans'];
        $attachments   = $profile['attachments'];
        $specs         = $profile['specs'];

        $legacyCatMeta = assetCategoryMeta($asset['category'] ?? 'other');
        $statusTone = $asset['status'] === 'ใช้งานได้' ? 'fl-tone-ok' : ($asset['status'] === 'ส่งซ่อม' ? 'fl-tone-warn' : 'fl-tone-bad');

        $riskMeta = [
            'high'        => ['label' => 'เครื่องมือแพทย์ความเสี่ยงสูง (High Risk)', 'tone' => 'fl-tone-bad'],
            'medium'      => ['label' => 'เครื่องมือแพทย์ความเสี่ยงปานกลาง',         'tone' => 'fl-tone-warn'],
            'low'         => ['label' => 'เครื่องมือแพทย์ความเสี่ยงต่ำ',             'tone' => 'fl-tone-info'],
            'non_medical' => ['label' => 'ครุภัณฑ์ทั่วไป',                           'tone' => 'fl-tone-neutral'],
        ][$asset['risk_level'] ?? 'non_medical'] ?? ['label' => 'ครุภัณฑ์ทั่วไป', 'tone' => 'fl-tone-neutral'];

        $loanMeta = [
            'loaned_ward'    => ['label' => 'กำลังถูกยืมข้ามแผนก',      'tone' => 'fl-tone-info'],
            'backup_in_use'  => ['label' => 'จ่ายเป็นเครื่องสำรองงานซ่อม', 'tone' => 'fl-tone-warn'],
            'loaned_patient' => ['label' => 'ผู้ป่วยยืมกลับบ้าน Home-Ward', 'tone' => 'fl-tone-ok'],
        ][$asset['loan_status'] ?? 'none'] ?? null;

        $firstImageAtt = null;
        foreach ($attachments as $att) {
            if (strpos((string)($att['mime_type'] ?? ''), 'image/') === 0) {
                $firstImageAtt = $att;
                break;
            }
        }

        $berPctFloat = min(100.0, max(0.0, (float)($repairSummary['ber_percent'] ?? 0)));
        $berRawFloat = (float)($repairSummary['ber_percent'] ?? 0);
        $berColor    = $berRawFloat >= 50.0 ? 'var(--danger-bg)' : ($berRawFloat >= 30.0 ? 'var(--warn-bg)' : 'var(--ok-bg)');

        $qrTargetUrl = rtrim((string)(env('APP_URL', '') ?: detectBaseUrl()), '/') . '/repair?asset_id=' . $assetId;

        $fv = function (string $key, $default = '') use ($asset, $error) {
            if ($error !== null && $_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists($key, $_POST)) {
                return $_POST[$key];
            }
            return $asset[$key] ?? $default;
        };
    ?>

    <!-- ==================== TOP 360 IDENTITY CARD ==================== -->
    <section class="fl-box" style="border-top: 4px solid var(--from);">
        <div class="fl-box-body space-y-4">
            <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-4">
                <div class="flex items-start gap-4 min-w-0">
                    <?php if ($firstImageAtt !== null): ?>
                        <a href="<?php echo h(publicUrl('pm/attachment?id=' . (int)$firstImageAtt['id'])); ?>" target="_blank"
                           class="w-20 h-20 rounded-2xl overflow-hidden border fl-bd shrink-0 block">
                            <img src="<?php echo h(publicUrl('pm/attachment?id=' . (int)$firstImageAtt['id'])); ?>" alt="<?php echo h($asset['name']); ?>" class="w-full h-full object-cover">
                        </a>
                    <?php else: ?>
                        <div class="fl-tile fl-tone-brand shrink-0" style="width:68px;height:68px;font-size:26px;border-radius:16px;">
                            <i class="fa-solid <?php echo h($legacyCatMeta['icon']); ?>"></i>
                        </div>
                    <?php endif; ?>

                    <div class="min-w-0 space-y-1.5">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="font-mono text-xs font-bold px-2.5 py-1 rounded-md fl-bg-sunken fl-t-strong pm-num">
                                <?php echo h($asset['asset_code'] ?: ('#' . $assetId)); ?>
                            </span>
                            <span class="fl-status <?php echo h($statusTone); ?>"><?php echo h($asset['status']); ?></span>
                            <span class="fl-status <?php echo h($riskMeta['tone']); ?>"><?php echo h($riskMeta['label']); ?></span>
                            <?php if ($loanMeta !== null): ?>
                                <span class="fl-status <?php echo h($loanMeta['tone']); ?>"><i class="fa-solid fa-hand-holding-medical"></i> <?php echo h($loanMeta['label']); ?></span>
                            <?php endif; ?>
                            <?php if (($asset['asset_class'] ?? '') === 'low_value'): ?>
                                <span class="fl-status fl-tone-neutral">ครุภัณฑ์ต่ำกว่าเกณฑ์ (&lt; 10,000 บ.)</span>
                            <?php endif; ?>
                        </div>

                        <h2 class="text-xl font-bold fl-t-strong tracking-tight"><?php echo h($asset['name']); ?></h2>
                        <p class="text-xs fl-t-sub">
                            หมวด: <strong class="fl-t"><?php echo h($asset['category_name'] ?? $legacyCatMeta['label']); ?></strong>
                            · แผนก: <strong class="fl-t"><?php echo h($asset['department_name'] ?? 'ยังไม่ระบุ'); ?></strong>
                            · ที่ตั้ง: <strong class="fl-t"><?php echo h($asset['location'] ?? '-'); ?></strong>
                            · ผู้ดูแล: <strong class="fl-t"><?php echo h($asset['responsible_person'] ?: '-'); ?></strong>
                            <?php if (!empty($asset['serial_number'])): ?> · <span class="font-mono">S/N: <?php echo h($asset['serial_number']); ?></span><?php endif; ?>
                        </p>
                    </div>
                </div>

                <!-- Quick Lifecycle Action Buttons -->
                <div class="flex flex-wrap items-center gap-2 shrink-0">
                    <button type="button" onclick="document.getElementById('assetQrDialog').showModal()" class="cc-btn cc-btn-ghost cc-btn-sm">
                        <i class="fa-solid fa-qrcode"></i> QR Code
                    </button>
                    <?php if ($canEdit && $asset['status'] !== 'จำหน่าย'): ?>
                        <a href="<?php echo h(publicUrl('asset_form?action=edit&id=' . $assetId)); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-pen"></i> แก้ไขครบวงจร
                        </a>
                        <a href="<?php echo h(publicUrl('pm/asset/transfer?ids=' . $assetId)); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-people-carry-box"></i> โอนย้ายแผนก
                        </a>
                        <?php if ($asset['status'] === 'ใช้งานได้' && ($asset['loan_status'] ?? 'none') === 'none'): ?>
                        <a href="<?php echo h(publicUrl('pm/asset/loan?asset_id=' . $assetId)); ?>" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-hand-holding-medical"></i> ให้ยืม
                        </a>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($asset['status'] !== 'จำหน่าย' && can('repair.repair.create')): ?>
                        <a href="<?php echo h(publicUrl('repair?asset_id=' . $assetId)); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                            <i class="fa-solid fa-screwdriver-wrench"></i> แจ้งซ่อม
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($coverage['is_covered'])): ?>
            <div class="p-3 rounded-xl border flex flex-wrap items-center justify-between gap-2 text-xs"
                 style="background: var(--ok-soft-bg); border-color: var(--ok-bg); color: var(--ok-soft-ink);">
                <div>
                    <i class="fa-solid fa-shield-halved mr-1"></i>
                    <strong>ความคุ้มครองประกัน / สัญญา MA (Cost-Guard Active):</strong>
                    <?php echo h($coverage['coverage_summary']); ?>
                </div>
                <a href="<?php echo h(publicUrl('pm/asset/service_contract')); ?>" class="underline font-semibold">ดูสัญญา MA</a>
            </div>
            <?php endif; ?>

            <!-- Financial & BER Summary Strip -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 pt-2 border-t fl-bd">
                <div class="p-3 rounded-xl fl-bg-sunken">
                    <div class="text-xs fl-t-sub">ราคาทุนที่จัดซื้อ</div>
                    <div class="text-lg font-bold fl-t-strong pm-num"><?php echo number_format((float)($asset['price'] ?? 0), 2); ?> บาท</div>
                    <div class="text-[11px] fl-t-sub">รับเข้า: <?php echo !empty($asset['received_date']) ? h(thaiDate($asset['received_date'], false)) : '-'; ?></div>
                </div>
                <div class="p-3 rounded-xl fl-bg-sunken">
                    <div class="text-xs fl-t-sub">มูลค่าทางบัญชีสุทธิ (Book Value)</div>
                    <div class="text-lg font-bold fl-t-brand pm-num"><?php echo number_format((float)$bookValue, 2); ?> บาท</div>
                    <div class="text-[11px] fl-t-sub">อายุใช้งาน <?php echo (int)$asset['life_years']; ?> ปี · ซาก <?php echo number_format((float)$asset['salvage_value'], 2); ?> บ.</div>
                </div>
                <div class="p-3 rounded-xl fl-bg-sunken">
                    <div class="text-xs fl-t-sub">ต้นทุนซ่อมจริงสะสม (True TCO)</div>
                    <div class="text-lg font-bold fl-t-strong pm-num"><?php echo number_format((float)$repairSummary['true_tco_total'], 2); ?> บาท</div>
                    <div class="text-[11px] fl-t-sub">อะไหล่คลัง <?php echo number_format((float)$repairSummary['actual_parts_cost'], 2); ?> + ภายนอก <?php echo number_format((float)$repairSummary['external_cost_total'], 2); ?></div>
                </div>
                <div class="p-3 rounded-xl fl-bg-sunken space-y-1.5">
                    <div class="flex items-center justify-between text-xs">
                        <span class="fl-t-sub">ดัชนีความคุ้มซ่อม (BER %)</span>
                        <strong class="pm-num" style="color:<?php echo $berColor; ?>;"><?php echo number_format($berRawFloat, 1); ?>%</strong>
                    </div>
                    <div class="w-full h-2.5 rounded-full overflow-hidden" style="background: var(--border);">
                        <div style="width: <?php echo $berPctFloat; ?>%; height: 100%; background: <?php echo $berColor; ?>;"></div>
                    </div>
                    <div class="text-[11px] fl-t-sub">
                        <?php if ($berRawFloat >= 50.0 && $asset['status'] !== 'จำหน่าย'): ?>
                            <a href="<?php echo h(publicUrl('pm/asset/disposal?preselect=' . $assetId)); ?>" class="font-bold underline" style="color:var(--danger-soft-ink);">เกินเกณฑ์ 50% — เสนอขอจำหน่าย</a>
                        <?php else: ?>
                            ยังอยู่ในเกณฑ์คุ้มค่าซ่อมบำรุง (&lt; 50%)
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- QR Preview Modal -->
    <dialog id="assetQrDialog" class="fl-modal">
        <div class="fl-modal-card pm-th" style="max-width:380px;">
            <div class="fl-modal-head">
                <h3 class="font-bold fl-t-strong"><i class="fa-solid fa-qrcode fl-t-brand"></i> สติกเกอร์ QR ประจำเครื่อง</h3>
                <button type="button" class="cc-btn cc-btn-ghost cc-btn-sm" onclick="document.getElementById('assetQrDialog').close()"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="fl-modal-body text-center space-y-3">
                <div id="detailQrCanvas" class="inline-block p-3 bg-white rounded-xl border"></div>
                <div class="font-mono font-bold fl-t-strong pm-num"><?php echo h($asset['asset_code'] ?: ('A-' . $assetId)); ?></div>
                <div class="text-sm fl-t"><?php echo h($asset['name']); ?></div>
                <div class="flex justify-center gap-2 pt-2">
                    <a href="<?php echo h(publicUrl('asset_qr?id=' . $assetId . '&layout=thermal_50x30')); ?>" target="_blank" class="cc-btn cc-btn-primary cc-btn-sm">
                        <i class="fa-solid fa-print"></i> พิมพ์สติกเกอร์ 50x30 มม.
                    </a>
                    <a href="<?php echo h(publicUrl('asset_qr?id=' . $assetId . '&layout=a4_3col')); ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm">
                        พิมพ์ A4
                    </a>
                </div>
            </div>
        </div>
    </dialog>

    <!-- ==================== 5 PASSBOOK TABS ==================== -->
    <div class="fl-tabs overflow-x-auto" id="passbookTabs" role="tablist">
        <button type="button" data-tab="general" class="<?php echo $activeTab === 'general' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-sliders"></i> 1. ข้อมูลทั่วไป & สเปกเฉพาะหมวด
        </button>
        <button type="button" data-tab="finance" class="<?php echo $activeTab === 'finance' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-chart-line"></i> 2. แหล่งเงิน & ค่าเสื่อมราคา (<?php echo count($history); ?>)
        </button>
        <button type="button" data-tab="repairs" class="<?php echo $activeTab === 'repairs' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-screwdriver-wrench"></i> 3. ประวัติซ่อม & อะไหล่คลัง (<?php echo count($repairSummary['repairs']); ?>)
        </button>
        <button type="button" data-tab="pm_cal" class="<?php echo $activeTab === 'pm_cal' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-compass-drafting"></i> 4. ประวัติ PM & สอบเทียบ ISO 17025 (<?php echo count($calibrations) + count($pmLogs); ?>)
        </button>
        <button type="button" data-tab="custody" class="<?php echo $activeTab === 'custody' ? 'fl-on' : ''; ?>">
            <i class="fa-solid fa-folder-tree"></i> 5. โอนย้าย / ยืม-คืน / ตรวจนับ & ไฟล์แนบ (<?php echo count($transfers) + count($loans) + count($attachments); ?>)
        </button>
    </div>

    <!-- TAB 1: ข้อมูลทั่วไป & สเปกเฉพาะหมวด -->
    <div id="pbPanel-general" class="pb-panel space-y-5 <?php echo $activeTab === 'general' ? '' : 'hidden'; ?>">
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-microchip fl-t-brand"></i> รายละเอียดคุณลักษณะและสเปกทางเทคนิค</h3>
            </div>
            <div class="fl-box-body space-y-4">
                <dl class="fl-details">
                    <div><dt>ยี่ห้อ / รุ่น</dt><dd><?php echo h(trim(($asset['brand'] ?? '') . ' ' . ($asset['model'] ?? '')) ?: '-'); ?></dd></div>
                    <div><dt>หมายเลขเครื่อง (S/N)</dt><dd class="font-mono"><?php echo h($asset['serial_number'] ?? '-'); ?></dd></div>
                    <div><dt>ผู้ขาย / ตัวแทนจำหน่าย</dt><dd><?php echo h($asset['vendor_name'] ?? '-'); ?><?php echo !empty($asset['vendor_phone']) ? h(' (' . $asset['vendor_phone'] . ')') : ''; ?></dd></div>
                    <div><dt>วันหมดประกัน</dt><dd class="pm-num"><?php echo !empty($asset['warranty_expiry']) ? h(thaiDate($asset['warranty_expiry'], false)) : '-'; ?></dd></div>
                    <div><dt>สัญญาจัดซื้อ</dt><dd><?php echo h($asset['contract_doc_no'] ?? '-'); ?></dd></div>
                    <div><dt>หมายเหตุ</dt><dd><?php echo h($asset['notes'] ?? '-'); ?></dd></div>
                </dl>

                <?php if (!empty($specs['computer'])): $cs = $specs['computer']; ?>
                <div class="pt-3 border-t fl-bd">
                    <h4 class="text-xs font-bold fl-t-sub mb-2">สเปกครุภัณฑ์คอมพิวเตอร์</h4>
                    <dl class="fl-details">
                        <div><dt>ชนิดเครื่อง</dt><dd><?php echo h($cs['computer_type'] ?? '-'); ?></dd></div>
                        <div><dt>CPU</dt><dd><?php echo h($cs['cpu'] ?? '-'); ?></dd></div>
                        <div><dt>RAM / Storage</dt><dd><?php echo h(($cs['ram'] ?? '-') . ' / ' . ($cs['hdd'] ?? '-')); ?></dd></div>
                        <div><dt>ระบบปฏิบัติการ (OS)</dt><dd><?php echo h($cs['os'] ?? '-'); ?></dd></div>
                        <div><dt>จอภาพ / อุปกรณ์ต่อพ่วง</dt><dd><?php echo h(($cs['monitor'] ?? '-') . ' · ' . ($cs['peripheral'] ?? '-')); ?></dd></div>
                    </dl>
                </div>
                <?php endif; ?>

                <?php if (!empty($specs['medical'])): $ms = $specs['medical']; ?>
                <div class="pt-3 border-t fl-bd">
                    <h4 class="text-xs font-bold fl-t-sub mb-2">สเปกเครื่องมือแพทย์</h4>
                    <dl class="fl-details">
                        <div><dt>ชนิดเครื่องมือแพทย์</dt><dd><?php echo h($ms['device_type'] ?? '-'); ?></dd></div>
                        <div><dt>ผู้ผลิต</dt><dd><?php echo h($ms['manufacturer'] ?? '-'); ?></dd></div>
                        <div><dt>สอบเทียบล่าสุด</dt><dd class="pm-num"><?php echo !empty($ms['calibration_date']) ? h(thaiDate($ms['calibration_date'], false)) : '-'; ?></dd></div>
                        <div><dt>ครบกำหนดสอบเทียบถัดไป</dt><dd class="pm-num font-bold fl-t-brand"><?php echo !empty($ms['next_calibration']) ? h(thaiDate($ms['next_calibration'], false)) : '-'; ?></dd></div>
                    </dl>
                </div>
                <?php endif; ?>

                <?php if (!empty($specs['vehicle'])): $vs = $specs['vehicle']; ?>
                <div class="pt-3 border-t fl-bd">
                    <h4 class="text-xs font-bold fl-t-sub mb-2">สเปกยานพาหนะและรถพยาบาล</h4>
                    <dl class="fl-details">
                        <div><dt>ประเภทรถ / ทะเบียน</dt><dd><?php echo h(($vs['vehicle_type'] ?? '-') . ' · ' . ($vs['license_plate'] ?? '-')); ?></dd></div>
                        <div><dt>เชื้อเพลิง / ปีรถ</dt><dd><?php echo h(($vs['fuel_type'] ?? '-') . ' · ' . ($vs['year'] ?? '-')); ?></dd></div>
                        <div><dt>เลขไมล์สะสม</dt><dd class="pm-num font-bold"><?php echo $vs['mileage'] !== null ? number_format((int)$vs['mileage']) . ' กม.' : '-'; ?></dd></div>
                    </dl>
                </div>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($canEdit && $asset['status'] !== 'จำหน่าย'): ?>
        <section class="fl-box">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-pen-to-square fl-t-brand"></i> แก้ไขข้อมูลทางบัญชี ความเสี่ยง และการรับประกัน</h3>
                    <p class="text-xs fl-t-sub mt-0.5">อัปเดตอายุใช้งาน ราคาซาก แหล่งเงิน ระดับความเสี่ยง HA และวันหมดประกันได้ทันที</p>
                </div>
            </div>
            <div class="fl-box-body">
                <form method="POST" action="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $assetId)); ?>">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="asset_id" value="<?php echo (int)$assetId; ?>">

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                        <div class="fl-field">
                            <label class="cc-label" for="adetCategoryId">หมวดครุภัณฑ์ (บัญชีภาครัฐ)</label>
                            <select id="adetCategoryId" name="category_id" class="cc-select">
                                <option value="">— ไม่ระบุ —</option>
                                <?php foreach ($categoryOptions as $opt): ?>
                                <option value="<?php echo (int)$opt['id']; ?>" <?php echo ((int)$fv('category_id', 0) === (int)$opt['id']) ? 'selected' : ''; ?>><?php echo h($opt['name_th']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="adetFundingSourceId">แหล่งเงิน</label>
                            <select id="adetFundingSourceId" name="funding_source_id" class="cc-select">
                                <option value="">— ไม่ระบุ —</option>
                                <?php foreach ($fundingOptions as $opt): ?>
                                <option value="<?php echo (int)$opt['id']; ?>" <?php echo ((int)$fv('funding_source_id', 0) === (int)$opt['id']) ? 'selected' : ''; ?>><?php echo h($opt['name_th']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="adetRisk">ระดับความเสี่ยงเครื่องมือแพทย์</label>
                            <select id="adetRisk" name="risk_level" class="cc-select">
                                <option value="non_medical" <?php echo $fv('risk_level') === 'non_medical' ? 'selected' : ''; ?>>ครุภัณฑ์ทั่วไป</option>
                                <option value="high" <?php echo $fv('risk_level') === 'high' ? 'selected' : ''; ?>>ความเสี่ยงสูง (High Risk)</option>
                                <option value="medium" <?php echo $fv('risk_level') === 'medium' ? 'selected' : ''; ?>>ความเสี่ยงปานกลาง</option>
                                <option value="low" <?php echo $fv('risk_level') === 'low' ? 'selected' : ''; ?>>ความเสี่ยงต่ำ</option>
                            </select>
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="adetLifeYears">อายุใช้งาน (ปี)</label>
                            <input type="number" id="adetLifeYears" name="life_years" min="0" max="100" class="cc-input pm-num" value="<?php echo h((string)$fv('life_years', 0)); ?>">
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="adetSalvageValue">มูลค่าซากคงเหลือ (บาท)</label>
                            <input type="number" id="adetSalvageValue" name="salvage_value" min="0" step="0.01" class="cc-input pm-num" value="<?php echo h((string)$fv('salvage_value', '1.00')); ?>">
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="adetAcquisitionType">วิธีได้มา</label>
                            <input type="text" id="adetAcquisitionType" name="acquisition_type" maxlength="30" class="cc-input" value="<?php echo h((string)$fv('acquisition_type', '')); ?>">
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="adetBrand">ยี่ห้อ</label>
                            <input type="text" id="adetBrand" name="brand" maxlength="100" class="cc-input" value="<?php echo h((string)$fv('brand', '')); ?>">
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="adetModel">รุ่น</label>
                            <input type="text" id="adetModel" name="model" maxlength="100" class="cc-input" value="<?php echo h((string)$fv('model', '')); ?>">
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="adetSerialNumber">Serial Number</label>
                            <input type="text" id="adetSerialNumber" name="serial_number" maxlength="100" class="cc-input font-mono" value="<?php echo h((string)$fv('serial_number', '')); ?>">
                        </div>
                        <div class="fl-field">
                            <label class="cc-label" for="adetWarrantyExpiry">วันหมดประกัน</label>
                            <input type="date" id="adetWarrantyExpiry" name="warranty_expiry" class="cc-input pm-num" value="<?php echo h((string)$fv('warranty_expiry', '')); ?>">
                        </div>
                    </div>
                    <div class="mt-4">
                        <button type="submit" class="cc-btn cc-btn-primary"><i class="fa-solid fa-floppy-disk"></i> บันทึกข้อมูลเพิ่มเติม</button>
                    </div>
                </form>
            </div>
        </section>
        <?php endif; ?>
    </div>

    <!-- TAB 2: แหล่งเงิน & ตารางค่าเสื่อมราคา -->
    <div id="pbPanel-finance" class="pb-panel space-y-5 <?php echo $activeTab === 'finance' ? '' : 'hidden'; ?>">
        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <div>
                    <h3><i class="fa-solid fa-chart-line fl-t-brand"></i> ตารางค่าเสื่อมราคาสะสมรายปีงบประมาณ (วิธีเส้นตรง กรมบัญชีกลาง)</h3>
                    <p class="text-xs fl-t-sub mt-0.5">แหล่งเงิน: <?php echo h($asset['funding_source_name'] ?? 'ไม่ระบุ'); ?> · วิธีได้มา: <?php echo h($asset['acquisition_type'] ?? '-'); ?></p>
                </div>
                <a href="<?php echo h(publicUrl('pm/asset/depreciation?tab=single&asset_id=' . $assetId)); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                    <i class="fa-solid fa-calculator"></i> คำนวณค่าเสื่อมเพิ่ม
                </a>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[720px]">
                    <thead>
                        <tr>
                            <th>ปีงบประมาณ</th>
                            <th class="fl-num">มูลค่าต้นปี (บาท)</th>
                            <th class="fl-num">ค่าเสื่อมปีนี้ (บาท)</th>
                            <th class="fl-num">มูลค่าสุทธิปลายปี (บาท)</th>
                            <th>ประมวลผลเมื่อ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($history)): ?>
                        <tr><td colspan="5" class="text-center py-8 fl-t-sub">ยังไม่เคยคำนวณค่าเสื่อมราคาของครุภัณฑ์ชิ้นนี้</td></tr>
                        <?php else: foreach ($history as $row): ?>
                        <tr>
                            <td class="font-semibold fl-t-strong pm-num">พ.ศ. <?php echo (int)$row['year_be']; ?></td>
                            <td class="pm-num-r"><?php echo number_format((float)$row['opening_book_value'], 2); ?></td>
                            <td class="pm-num-r"><?php echo number_format((float)$row['depreciation_amount'], 2); ?></td>
                            <td class="pm-num-r font-bold fl-t-brand"><?php echo number_format((float)$row['closing_book_value'], 2); ?></td>
                            <td class="pm-num fl-t-sub"><?php echo h(thaiDate($row['calculated_at'], true)); ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <!-- TAB 3: ประวัติซ่อม & อะไหล่คลังจริง -->
    <div id="pbPanel-repairs" class="pb-panel space-y-5 <?php echo $activeTab === 'repairs' ? '' : 'hidden'; ?>">
        <section class="fl-box">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-screwdriver-wrench fl-t-brand"></i> ประวัติงานซ่อมบำรุงและต้นทุนอะไหล่คลังจริงสะสม</h3>
                    <p class="text-xs fl-t-sub mt-0.5">รวมต้นทุนอะไหล่ตัดจ่ายจากคลังช่าง/คอมพิวเตอร์ และค่าจ้างซ่อมภายนอกจริง (True TCO)</p>
                </div>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[840px]">
                    <thead>
                        <tr>
                            <th>รหัสใบซ่อม</th>
                            <th>วันที่แจ้ง</th>
                            <th>อาการ / สาเหตุรากเหง้า</th>
                            <th>สถานะ</th>
                            <th class="fl-num">อะไหล่คลังจริง</th>
                            <th class="fl-num">ซ่อมภายนอก</th>
                            <th class="fl-num">รวมต้นทุนจริง</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($repairSummary['repairs'])): ?>
                        <tr><td colspan="7" class="text-center py-8 fl-t-sub">ยังไม่มีประวัติการแจ้งซ่อมของครุภัณฑ์ชิ้นนี้</td></tr>
                        <?php else: foreach ($repairSummary['repairs'] as $r):
                            $rCode = !empty($r['doc_no']) ? $r['doc_no'] : ('#R' . str_pad((string)(int)$r['id'], 4, '0', STR_PAD_LEFT));
                        ?>
                        <tr>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($rCode); ?></td>
                            <td class="pm-num text-xs"><?php echo h(thaiDate($r['created_at'], true)); ?></td>
                            <td>
                                <div><?php echo h(mb_strimwidth((string)$r['problem_description'], 0, 85, '...')); ?></div>
                                <?php if (!empty($r['root_cause'])): ?>
                                    <div class="text-xs fl-t-sub">สาเหตุ: <?php echo h($r['root_cause']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><span class="fl-status fl-tone-info"><?php echo h($r['status']); ?></span></td>
                            <td class="pm-num-r"><?php echo (float)$r['actual_parts_cost'] > 0 ? number_format((float)$r['actual_parts_cost'], 2) : '-'; ?></td>
                            <td class="pm-num-r"><?php echo (float)$r['effective_external_cost'] > 0 ? number_format((float)$r['effective_external_cost'], 2) : '-'; ?></td>
                            <td class="pm-num-r font-bold fl-t-strong"><?php echo (float)$r['true_repair_cost'] > 0 ? number_format((float)$r['true_repair_cost'], 2) : '-'; ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <!-- TAB 4: ประวัติ PM & ใบรับรองสอบเทียบ ISO 17025 -->
    <div id="pbPanel-pm_cal" class="pb-panel space-y-5 <?php echo $activeTab === 'pm_cal' ? '' : 'hidden'; ?>">
        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <div>
                    <h3><i class="fa-solid fa-compass-drafting fl-t-brand"></i> ประวัติการสอบเทียบเครื่องมือแพทย์ (ISO/IEC 17025 Calibration — สท.)</h3>
                    <p class="text-xs fl-t-sub mt-0.5">หลักฐานย้อนหลังสำหรับการตรวจประเมินคุณภาพโรงพยาบาล (HA) และห้องปฏิบัติการ ISO 15189</p>
                </div>
                <?php if (can('repair.repair.manage')): ?>
                <a href="<?php echo h(publicUrl('pm_schedule')); ?>" class="cc-btn cc-btn-primary cc-btn-sm">
                    <i class="fa-solid fa-plus"></i> บันทึกผลสอบเทียบ / PM
                </a>
                <?php endif; ?>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[800px]">
                    <thead>
                        <tr>
                            <th>เลขที่ (สท.)</th>
                            <th>วันที่สอบเทียบ</th>
                            <th>ครบกำหนดถัดไป</th>
                            <th>หน่วยงานผู้สอบเทียบ / เลขใบรับรอง</th>
                            <th>ความคลาดเคลื่อน</th>
                            <th>ผลสอบเทียบ</th>
                            <th class="text-right">ใบรับรอง PDF</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($calibrations)): ?>
                        <tr><td colspan="7" class="text-center py-8 fl-t-sub">ยังไม่มีประวัติการสอบเทียบของครุภัณฑ์ชิ้นนี้</td></tr>
                        <?php else: foreach ($calibrations as $cal):
                            $resTone = $cal['result'] === 'pass' ? 'fl-tone-ok' : ($cal['result'] === 'adjusted_pass' ? 'fl-tone-warn' : 'fl-tone-bad');
                            $resTxt  = $cal['result'] === 'pass' ? 'ผ่านเกณฑ์ (Pass)' : ($cal['result'] === 'adjusted_pass' ? 'ปรับตั้งแล้วผ่าน' : 'ไม่ผ่าน (ห้ามใช้งาน)');
                            $cFiles  = $calAttsMap[(int)$cal['id']] ?? [];
                        ?>
                        <tr>
                            <td class="font-semibold pm-num"><?php echo h($cal['doc_no']); ?></td>
                            <td class="pm-num"><?php echo h(thaiDate($cal['calibration_date'], false)); ?></td>
                            <td class="pm-num font-semibold fl-t-brand"><?php echo h(thaiDate($cal['next_calibration_date'], false)); ?></td>
                            <td class="text-xs">
                                <div class="font-semibold fl-t-strong"><?php echo h($cal['effective_agency_name'] ?? '-'); ?></div>
                                <?php if (!empty($cal['certificate_no'])): ?><div class="fl-t-sub font-mono">Cert: <?php echo h($cal['certificate_no']); ?></div><?php endif; ?>
                            </td>
                            <td class="text-xs pm-num"><?php echo h($cal['max_error_text'] ?? '-'); ?></td>
                            <td><span class="fl-status <?php echo h($resTone); ?>"><?php echo h($resTxt); ?></span></td>
                            <td class="text-right">
                                <?php if (empty($cFiles)): ?>
                                    <span class="text-xs fl-t-sub">-</span>
                                <?php else: foreach ($cFiles as $cf): ?>
                                    <a href="<?php echo h(publicUrl('pm/attachment?id=' . (int)$cf['id'])); ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm">
                                        <i class="fa-solid fa-file-pdf"></i> PDF
                                    </a>
                                <?php endforeach; endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-clipboard-check fl-t-brand"></i> ประวัติการบำรุงรักษาเชิงป้องกัน (PM — บร.)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[740px]">
                    <thead>
                        <tr>
                            <th>เลขที่ (บร.)</th>
                            <th>วันที่ทำ PM</th>
                            <th>แผนงาน / รายการตรวจเช็ค</th>
                            <th>ผู้ดำเนินการ</th>
                            <th>ผลตรวจ</th>
                            <th>รอบถัดไป</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pmLogs)): ?>
                        <tr><td colspan="6" class="text-center py-8 fl-t-sub">ยังไม่มีประวัติการทำ PM ของครุภัณฑ์ชิ้นนี้</td></tr>
                        <?php else: foreach ($pmLogs as $pl): ?>
                        <tr>
                            <td class="font-semibold pm-num"><?php echo h($pl['doc_no']); ?></td>
                            <td class="pm-num"><?php echo h(thaiDate($pl['performed_date'], false)); ?></td>
                            <td class="text-xs">
                                <div class="font-semibold fl-t-strong"><?php echo h($pl['schedule_title'] ?? 'บำรุงรักษาตามรอบ'); ?></div>
                                <div class="fl-t-sub"><?php echo h($pl['checklist_summary_text'] ?? ''); ?></div>
                            </td>
                            <td><?php echo h($pl['effective_performer'] ?? '-'); ?></td>
                            <td><span class="fl-status <?php echo $pl['result'] === 'pass' ? 'fl-tone-ok' : 'fl-tone-warn'; ?>"><?php echo h($pl['result']); ?></span></td>
                            <td class="pm-num"><?php echo !empty($pl['next_due_date']) ? h(thaiDate($pl['next_due_date'], false)) : '-'; ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <!-- TAB 5: โอนย้าย / ยืม-คืน / ตรวจนับ & ไฟล์แนบ -->
    <div id="pbPanel-custody" class="pb-panel space-y-5 <?php echo $activeTab === 'custody' ? '' : 'hidden'; ?>">
        <section class="fl-box">
            <div class="fl-box-head flex-wrap gap-2">
                <h3><i class="fa-solid fa-paperclip fl-t-brand"></i> รูปถ่ายครุภัณฑ์ คู่มือการใช้งาน และเอกสารแนบ (<?php echo count($attachments); ?>)</h3>
            </div>
            <div class="fl-box-body space-y-4">
                <?php if (empty($attachments)): ?>
                    <p class="text-xs fl-t-sub">ยังไม่มีไฟล์แนบของครุภัณฑ์ชิ้นนี้</p>
                <?php else: ?>
                    <div class="flex flex-wrap gap-2">
                        <?php foreach ($attachments as $att): ?>
                        <a href="<?php echo h(publicUrl('pm/attachment?id=' . (int)$att['id'])); ?>" target="_blank" class="cc-btn cc-btn-ghost cc-btn-sm">
                            <i class="fa-solid fa-file-arrow-down"></i> <?php echo h($att['original_name']); ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if ($canEdit && $asset['status'] !== 'จำหน่าย'): ?>
                <form method="POST" enctype="multipart/form-data" action="<?php echo h(publicUrl('pm/asset/detail?asset_id=' . $assetId . '&tab=custody')); ?>" class="flex flex-wrap items-center gap-2 pt-3 border-t fl-bd">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="upload_file">
                    <input type="hidden" name="asset_id" value="<?php echo (int)$assetId; ?>">
                    <input type="file" name="asset_file" accept=".jpg,.jpeg,.png,.webp,.pdf" required class="cc-input" style="width:auto;">
                    <button type="submit" class="cc-btn cc-btn-primary cc-btn-sm"><i class="fa-solid fa-upload"></i> อัปโหลดไฟล์เพิ่ม</button>
                </form>
                <?php endif; ?>
            </div>
        </section>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
            <section class="fl-box">
                <div class="fl-box-head">
                    <h3><i class="fa-solid fa-people-carry-box fl-t-brand"></i> ประวัติโอนย้ายแผนก (อค.)</h3>
                </div>
                <div class="fl-table-wrap">
                    <table class="fl-table">
                        <thead><tr><th>เลขที่</th><th>วันที่</th><th>ต้นทาง -> ปลายทาง</th><th>สถานะ</th></tr></thead>
                        <tbody>
                            <?php if (empty($transfers)): ?>
                            <tr><td colspan="4" class="text-center py-6 text-xs fl-t-sub">ไม่เคยโอนย้ายหน่วยงาน</td></tr>
                            <?php else: foreach ($transfers as $tr): ?>
                            <tr>
                                <td class="pm-num font-semibold"><a href="<?php echo h(publicUrl('pm/asset/transfer?id=' . (int)$tr['id'])); ?>" class="fl-t-brand hover:underline"><?php echo h($tr['doc_no']); ?></a></td>
                                <td class="pm-num text-xs"><?php echo h(thaiDate($tr['transfer_date'], false)); ?></td>
                                <td class="text-xs"><?php echo h(($tr['from_department_name'] ?? '-') . ' -> ' . ($tr['to_department_name'] ?? '-')); ?></td>
                                <td><span class="fl-status fl-tone-info text-[11px]"><?php echo h($tr['status']); ?></span></td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="fl-box">
                <div class="fl-box-head">
                    <h3><i class="fa-solid fa-hand-holding-medical fl-t-brand"></i> ประวัติการให้ยืม-คืน (ยอ.)</h3>
                </div>
                <div class="fl-table-wrap">
                    <table class="fl-table">
                        <thead><tr><th>เลขที่</th><th>ผู้ยืม / HN</th><th>วันที่ยืม</th><th>สถานะ</th></tr></thead>
                        <tbody>
                            <?php if (empty($loans)): ?>
                            <tr><td colspan="4" class="text-center py-6 text-xs fl-t-sub">ไม่เคยมีประวัติการให้ยืม</td></tr>
                            <?php else: foreach ($loans as $ln): ?>
                            <tr>
                                <td class="pm-num font-semibold"><?php echo h($ln['doc_no']); ?></td>
                                <td class="text-xs"><?php echo h($ln['borrower_name'] . (!empty($ln['patient_hn']) ? ' (HN ' . $ln['patient_hn'] . ')' : '')); ?></td>
                                <td class="pm-num text-xs"><?php echo h(thaiDate($ln['loan_date'], false)); ?></td>
                                <td><span class="fl-status <?php echo $ln['status'] === 'returned' ? 'fl-tone-ok' : 'fl-tone-warn'; ?> text-[11px]"><?php echo h($ln['status']); ?></span></td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-clipboard-list fl-t-brand"></i> ประวัติการตรวจนับครุภัณฑ์ประจำปี (ตน.)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table">
                    <thead><tr><th>รอบตรวจนับ</th><th>วันที่ตรวจ</th><th>ที่ตั้งตามทะเบียน</th><th>ผลตรวจพบ</th><th>ที่ตั้งจริง / หมายเหตุ</th></tr></thead>
                    <tbody>
                        <?php if (empty($countHistory)): ?>
                        <tr><td colspan="5" class="text-center py-6 text-xs fl-t-sub">ยังไม่มีประวัติการตรวจนับประจำปี</td></tr>
                        <?php else: foreach ($countHistory as $ch): ?>
                        <tr>
                            <td class="pm-num font-semibold"><?php echo h($ch['doc_no'] ?: ('รอบ #' . (int)$ch['count_id'])); ?></td>
                            <td class="pm-num text-xs"><?php echo h(thaiDate($ch['count_date'], false)); ?></td>
                            <td class="text-xs"><?php echo h($ch['expected_location'] ?? '-'); ?></td>
                            <td><span class="fl-status fl-tone-info text-[11px]"><?php echo h($ch['found_status']); ?></span></td>
                            <td class="text-xs"><?php echo h(trim(($ch['actual_location'] ?? '') . ' ' . ($ch['note'] ?? '')) ?: '-'); ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <script>
    (function () {
        var qrEl = document.getElementById('detailQrCanvas');
        if (qrEl && typeof QRCode !== 'undefined') {
            new QRCode(qrEl, {
                text: <?php echo json_encode($qrTargetUrl, JSON_UNESCAPED_SLASHES); ?>,
                width: 148,
                height: 148,
                correctLevel: QRCode.CorrectLevel.M
            });
        }

        var tabBtns = document.querySelectorAll('#passbookTabs button[data-tab]');
        tabBtns.forEach(function (btn) {
            btn.addEventListener('click', function () {
                var target = btn.getAttribute('data-tab');
                tabBtns.forEach(function (b) { b.classList.toggle('fl-on', b === btn); });
                document.querySelectorAll('.pb-panel').forEach(function (p) {
                    p.classList.toggle('hidden', p.id !== 'pbPanel-' + target);
                });
            });
        });
    })();
    </script>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
