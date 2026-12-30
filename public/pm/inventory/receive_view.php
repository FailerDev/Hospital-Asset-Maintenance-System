<?php
// public/pm/inventory/receive_view.php — แสดงใบรับวัสดุเข้าคลัง (รองรับทั้งสถานะร่างและโพสต์แล้ว แยกคลัง หน่วยบรรจุ VAT/ส่วนลด และสถานะกักกัน Lot QC)
// กฎเหล็ก: ห้ามมีอักขระ Emoji เด็ดขาด ใช้เฉพาะ Font Awesome Icons และ FL-CLAIM classes (kit.css)

$pageTitle = 'ใบรับวัสดุเข้าคลัง';
require __DIR__ . '/../../../src/init.php';

requirePermission('inventory.material.view');

require_once __DIR__ . '/_warehouse_bar.php';
require_once __DIR__ . '/../../../src/modules/inventory/receiving.php';
require_once __DIR__ . '/../../../src/modules/shared/master_data.php';
require_once __DIR__ . '/../../../src/modules/shared/attachments.php';
require_once __DIR__ . '/../../../src/modules/shared/fiscal_year.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$id     = isset($_GET['id']) ? (int)$_GET['id'] : (isset($_POST['id']) ? (int)$_POST['id'] : 0);

// ---------------------------------------------------------------------------
// รับ POST — แนบไฟล์ / โพสต์ร่างใบรับเข้า / ลบร่าง / บันทึกผลตรวจ Lot QC (ISO 15189)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!verifyCsrfToken()) {
        $_SESSION['rcvv_error'] = 'Token ความปลอดภัยไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่อีกครั้ง';
        header('Location: ' . publicUrl('pm/inventory/receive_view?id=' . $id));
        exit;
    }

    $targetReceipt = ($id > 0) ? receiptGet($id) : null;
    if ($targetReceipt === null) {
        $_SESSION['rcvv_error'] = 'ไม่พบใบรับวัสดุเข้าคลังที่ระบุ';
        header('Location: ' . publicUrl('pm/inventory/index'));
        exit;
    }
    $whId = (int)($targetReceipt['warehouse_id'] ?? 1);

    try {
        if ($action === 'attach') {
            requirePermission('inventory.receipt.create');
            if (!canOnWarehouse('inventory.receipt.create', $whId, $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์แนบไฟล์ในคลังวัสดุนี้');
            }
            if (!isset($_FILES['attachment']) || (int)($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new RuntimeException('กรุณาเลือกไฟล์ที่ต้องการแนบ');
            }
            attachFile('stock_receipt', $id, $_FILES['attachment'], $userId);
            $_SESSION['rcvv_success'] = 'แนบไฟล์เรียบร้อยแล้ว';
        } elseif ($action === 'post_draft') {
            requirePermission('inventory.receipt.create');
            if (!canOnWarehouse('inventory.receipt.create', $whId, $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์ยืนยันรับเข้าคลังวัสดุนี้');
            }
            postReceiptDraft($id, $userId);
            $_SESSION['rcvv_success'] = 'ยืนยันโพสต์รับวัสดุเข้าคลังเรียบร้อยแล้ว';
        } elseif ($action === 'delete_draft') {
            requirePermission('inventory.receipt.create');
            if (!canOnWarehouse('inventory.receipt.create', $whId, $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์ลบร่างใบรับเข้าของคลังนี้');
            }
            deleteReceiptDraft($id, $userId);
            header('Location: ' . publicUrl('pm/inventory/index'));
            exit;
        } elseif ($action === 'lot_qc') {
            if (!canOnWarehouse('inventory.receipt.create|inventory.material.manage', $whId, $userId)) {
                throw new RuntimeException('คุณไม่มีสิทธิ์บันทึกผลตรวจ QC ของคลังนี้');
            }
            $lotId    = (int)($_POST['lot_id'] ?? 0);
            $decision = trim((string)($_POST['decision'] ?? 'pass'));
            $qcNote   = trim((string)($_POST['qc_note'] ?? ''));
            releaseLotQc($lotId, $decision, $qcNote !== '' ? $qcNote : null, $userId);
            $_SESSION['rcvv_success'] = 'อัปเดตสถานะ QC ของล็อตเรียบร้อยแล้ว';
        }
    } catch (PDOException $e) {
        error_log('receive_view.php (' . $action . '): ' . $e->getMessage());
        $_SESSION['rcvv_error'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['rcvv_error'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('receive_view.php (' . $action . '): ' . $e->getMessage());
        $_SESSION['rcvv_error'] = 'เกิดข้อผิดพลาดที่ไม่คาดคิด กรุณาลองใหม่อีกครั้ง หรือแจ้งผู้ดูแลระบบ';
    }

    header('Location: ' . publicUrl('pm/inventory/receive_view?id=' . $id));
    exit;
}

$successMsg = $_SESSION['rcvv_success'] ?? null;
$errorMsg   = $_SESSION['rcvv_error'] ?? null;
unset($_SESSION['rcvv_success'], $_SESSION['rcvv_error']);

$receipt   = ($id > 0) ? receiptGet($id) : null;
$forbidden = false;
if ($receipt === null) {
    http_response_code(404);
} else {
    $docWhId = (int)($receipt['warehouse_id'] ?? 0);
    if (!canOnWarehouse('inventory.material.view', $docWhId, $userId)) {
        http_response_code(403);
        $forbidden = true;
        $receipt   = null;
    }
}

$whId = $receipt !== null ? (int)($receipt['warehouse_id'] ?? 0) : 0;
$canOperateWh = $receipt !== null && $whId > 0 && canOnWarehouse('inventory.receipt.create', $whId, $userId);
$canQcWh      = $receipt !== null && $whId > 0 && canOnWarehouse('inventory.receipt.create|inventory.material.manage', $whId, $userId);

$fiscalYearBe = null;
if ($receipt !== null) {
    foreach (listFiscalYears() as $fy) {
        if ((int)$fy['id'] === (int)$receipt['fiscal_year_id']) {
            $fiscalYearBe = (int)$fy['year_be'];
            break;
        }
    }
}

$attachments = ($receipt !== null) ? listAttachments('stock_receipt', $id) : [];

$vatModeLabels = [
    'none'     => 'ไม่มี VAT / ยกเว้น VAT',
    'included' => 'ราคารวม VAT 7% แล้ว (Incl. VAT)',
    'excluded' => 'ราคาแยก VAT +7% (Excl. VAT)',
];

include __DIR__ . '/../../../src/header.php';
?>
<style>
    @media print {
        .fl-hdr, .fl-side, .no-print { display: none !important; }
        .fl-content { padding: 0 !important; }
        .fl-box { box-shadow: none !important; }
    }
</style>

<div class="pm-th space-y-6">
    <div class="no-print">
        <?php echo renderBreadcrumb([
            ['label' => 'ระบบพัสดุ', 'href' => publicUrl('pm/index')],
            ['label' => 'คลังวัสดุ', 'href' => publicUrl('pm/inventory/index')],
            ['label' => 'ใบรับวัสดุเข้าคลัง'],
        ]); ?>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 no-print">
        <div>
            <h2 class="text-xl font-bold fl-t-strong tracking-tight">ใบรับวัสดุเข้าคลัง</h2>
            <p class="text-sm fl-t-sub mt-0.5">
                <?php if ($receipt !== null && ($receipt['status'] ?? 'posted') === 'draft'): ?>
                    เอกสารสถานะร่าง — ยังไม่ได้ออกเลขที่เอกสารจริงและยังไม่ได้ตัดเข้าสต็อก สามารถแก้ไขหรือกดยืนยันโพสต์ได้
                <?php else: ?>
                    เอกสารที่โพสต์เข้าบัญชีเดินสะพัดแล้วแก้ไขย้อนหลังไม่ได้ — หากต้องการปรับยอดต้องทำเอกสารปรับปรุงแยกต่างหาก
                <?php endif; ?>
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="<?php echo h(publicUrl('pm/inventory/index')); ?>" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-arrow-left"></i> กลับหน้าแรกคลังวัสดุ
            </a>
            <?php if ($receipt !== null && $canOperateWh): ?>
                <?php if (($receipt['status'] ?? 'posted') === 'draft'): ?>
                    <a href="<?php echo h(publicUrl('pm/inventory/receive?draft_id=' . (int)$receipt['id'])); ?>" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-pen-to-square"></i> แก้ไขร่าง / ระบุล็อตต่อ
                    </a>
                <?php else: ?>
                    <a href="<?php echo h(publicUrl('pm/inventory/receive?warehouse_id=' . $whId)); ?>" class="cc-btn cc-btn-ghost">
                        <i class="fa-solid fa-plus"></i> รับเข้าใบใหม่
                    </a>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($receipt !== null): ?>
            <button type="button" onclick="window.print()" class="cc-btn cc-btn-ghost">
                <i class="fa-solid fa-print"></i> พิมพ์
            </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMsg !== null): ?>
        <div class="no-print"><?php echo renderFlash('ok', $successMsg); ?></div>
    <?php endif; ?>

    <?php if ($errorMsg !== null): ?>
        <div class="no-print"><?php echo renderFlash('bad', $errorMsg); ?></div>
    <?php endif; ?>

    <?php if ($forbidden): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-lock"></i>
                <b>ไม่มีสิทธิ์ดูเอกสาร</b>
                <p>คุณไม่มีสิทธิ์เข้าถึงใบรับวัสดุเข้าคลังของคลังวัสดุนี้</p>
            </div>
        </section>
    <?php elseif ($receipt === null): ?>
        <section class="fl-box">
            <div class="fl-empty">
                <i class="fa-solid fa-file-circle-question"></i>
                <b>ไม่พบใบรับวัสดุเข้าคลัง</b>
                <p>ไม่พบใบรับวัสดุเข้าคลังตามรหัสที่ระบุ หรืออาจถูกลบไปแล้ว</p>
            </div>
        </section>
    <?php else:
        $isDraft = (($receipt['status'] ?? 'posted') === 'draft');
        $vatMode = (string)($receipt['vat_mode'] ?? 'none');
        $discountAmt = (string)($receipt['discount_amount'] ?? '0.00');
    ?>

        <!-- ============= หัวเอกสาร ============= -->
        <section class="fl-box">
            <div class="fl-box-head">
                <div>
                    <p class="text-xs fl-t-sub"><?php echo $isDraft ? 'ร่างใบรับวัสดุเข้าคลัง' : 'ใบรับวัสดุเข้าคลังเลขที่'; ?></p>
                    <p class="text-2xl font-bold fl-t-strong pm-num">
                        <?php echo $isDraft ? ('ร่าง #' . (int)$receipt['id']) : h($receipt['doc_no']); ?>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <?php if (!empty($receipt['warehouse_name'])): ?>
                    <span class="fl-status fl-tone-brand">
                        <i class="fa-solid fa-warehouse"></i>
                        <?php echo h(($receipt['warehouse_code'] ? $receipt['warehouse_code'] . ' — ' : '') . $receipt['warehouse_name']); ?>
                    </span>
                    <?php endif; ?>
                    <?php if ($fiscalYearBe !== null): ?>
                    <span class="fl-status fl-tone-neutral">
                        ปีงบประมาณ <span class="pm-num"><?php echo (int)$fiscalYearBe; ?></span>
                    </span>
                    <?php endif; ?>
                    <?php if ($isDraft): ?>
                    <span class="fl-status fl-tone-warn">
                        <i class="fa-solid fa-file-pen"></i> ร่าง (ยังไม่ตัดสต็อก)
                    </span>
                    <?php else: ?>
                    <span class="fl-status fl-tone-ok">
                        <i class="fa-solid fa-circle-check"></i> บันทึกเข้าคลังแล้ว
                    </span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="fl-box-body space-y-4">
                <dl class="fl-details">
                    <div>
                        <dt>วันที่รับ</dt>
                        <dd><?php echo h(thaiDate($receipt['receipt_date'], false)); ?></dd>
                    </div>
                    <div>
                        <dt>ผู้ขาย / แหล่งที่มา</dt>
                        <dd><?php echo h($receipt['vendor_name'] ?? ($receipt['source'] ?? '-')); ?></dd>
                    </div>
                    <div>
                        <dt>เลขที่ใบส่งของ / ใบกำกับภาษี</dt>
                        <dd class="pm-num">
                            <?php
                            $dn  = trim((string)($receipt['delivery_note_no'] ?? ''));
                            $inv = trim((string)($receipt['invoice_no'] ?? ''));
                            echo h(($dn !== '' ? $dn : '-') . ' / ' . ($inv !== '' ? $inv : '-'));
                            ?>
                        </dd>
                    </div>
                    <div>
                        <dt>แหล่งเงินงบประมาณ</dt>
                        <dd><?php echo h($receipt['funding_source_name'] ?? '-'); ?></dd>
                    </div>
                    <?php if (!empty($receipt['contract_doc_no'])): ?>
                    <div>
                        <dt>อ้างอิงสัญญา</dt>
                        <dd class="pm-num"><?php echo h($receipt['contract_doc_no']); ?></dd>
                    </div>
                    <?php endif; ?>
                    <div>
                        <dt>รูปแบบภาษี (VAT)</dt>
                        <dd><?php echo h($vatModeLabels[$vatMode] ?? $vatMode); ?></dd>
                    </div>
                    <div>
                        <dt>ผู้บันทึก / ผู้โพสต์</dt>
                        <dd><?php echo h($receipt['poster_name'] ?? ($receipt['creator_name'] ?? '-')); ?></dd>
                    </div>
                    <div>
                        <dt>หมายเหตุ</dt>
                        <dd><?php echo h($receipt['note'] ?? '-'); ?></dd>
                    </div>
                </dl>

                <?php if ($isDraft && $canOperateWh): ?>
                <div class="pt-3 border-t fl-bd flex flex-wrap items-center justify-between gap-2 no-print">
                    <span class="text-xs fl-t-sub">ตรวจสอบเลขล็อตและวันหมดอายุให้ครบถ้วนก่อนกดยืนยันโพสต์รับเข้าคลัง</span>
                    <div class="flex flex-wrap items-center gap-2">
                        <form method="POST" action="<?php echo h(publicUrl('pm/inventory/receive_view?id=' . (int)$receipt['id'])); ?>" id="rcvvPostDraftForm">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="post_draft">
                            <input type="hidden" name="id" value="<?php echo (int)$receipt['id']; ?>">
                            <button type="submit" class="cc-btn cc-btn-primary">
                                <i class="fa-solid fa-check-double"></i> ยืนยันโพสต์รับเข้าคลังถาวร
                            </button>
                        </form>
                        <form method="POST" action="<?php echo h(publicUrl('pm/inventory/receive_view?id=' . (int)$receipt['id'])); ?>" id="rcvvDelDraftForm">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="delete_draft">
                            <input type="hidden" name="id" value="<?php echo (int)$receipt['id']; ?>">
                            <button type="submit" class="cc-btn cc-btn-danger">
                                <i class="fa-solid fa-trash"></i> ลบร่าง
                            </button>
                        </form>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- ============= รายการวัสดุ ============= -->
        <section class="fl-box">
            <div class="fl-box-head">
                <h3><i class="fa-solid fa-boxes-stacked fl-t-brand"></i> รายการวัสดุที่รับเข้า (<?php echo count($receipt['items']); ?>)</h3>
            </div>
            <div class="fl-table-wrap">
                <table class="fl-table min-w-[880px]">
                    <thead>
                        <tr>
                            <th>รหัส</th>
                            <th>ชื่อวัสดุ</th>
                            <th class="fl-num">จำนวนที่รับ (แพ็ค)</th>
                            <th class="fl-num">เข้าคลังจริง (หน่วยย่อย)</th>
                            <th class="fl-num">ต้นทุน/หน่วยย่อย</th>
                            <th class="fl-num">รวมเป็นเงิน</th>
                            <th>เลขล็อต</th>
                            <th>วันหมดอายุ</th>
                            <th>สถานะล็อต</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($receipt['items'])): ?>
                        <tr><td colspan="9">
                            <div class="fl-empty"><i class="fa-solid fa-inbox"></i><p>ไม่มีรายการในใบรับเข้านี้</p></div>
                        </td></tr>
                        <?php else:
                            $subtotal = '0.00';
                            foreach ($receipt['items'] as $ri):
                                $lineTotal = isset($ri['line_total']) && (float)$ri['line_total'] > 0
                                    ? bcadd((string)$ri['line_total'], '0', 2)
                                    : bcmul(bcadd((string)$ri['qty'], '0', 3), bcadd((string)$ri['unit_cost'], '0', 4), 2);
                                $subtotal = bcadd($subtotal, $lineTotal, 2);

                                $factor = (float)($ri['conversion_factor'] ?? 1);
                                $inQty  = $ri['input_qty'] ?? $ri['qty'];
                                $inUnit = $ri['input_unit_name'] ?? ($ri['base_unit_name'] ?? '');
                                $baseU  = $ri['base_unit_name'] ?? '';
                                $lotSt  = (string)($ri['lot_status'] ?? ((int)($ri['is_quarantined'] ?? 0) === 1 ? 'quarantine' : 'available'));
                        ?>
                        <tr>
                            <td class="font-semibold fl-t-strong pm-num"><?php echo h($ri['material_code']); ?></td>
                            <td><?php echo h($ri['material_name']); ?></td>
                            <td class="pm-num-r">
                                <?php echo h(formatQty($inQty)) . ($inUnit !== '' ? ' ' . h($inUnit) : ''); ?>
                                <?php if (abs($factor - 1.0) > 0.0001): ?>
                                    <span class="block text-[11px] fl-t-sub">x<?php echo h(formatQty($factor)); ?> <?php echo h($baseU); ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="pm-num-r font-bold fl-t-brand">
                                <?php echo h(formatQty($ri['qty'])) . ($baseU !== '' ? ' ' . h($baseU) : ''); ?>
                            </td>
                            <td class="pm-num-r"><?php echo number_format((float)$ri['unit_cost'], 4); ?></td>
                            <td class="pm-num-r font-semibold fl-t-strong"><?php echo number_format((float)$lineTotal, 2); ?></td>
                            <td class="font-mono text-xs fl-t-strong"><?php echo h($ri['lot_no'] ?? '-'); ?></td>
                            <td class="fl-t-sub"><?php echo !empty($ri['expiry_date']) ? h(thaiDate($ri['expiry_date'], false)) : '-'; ?></td>
                            <td class="whitespace-nowrap">
                                <?php if ($lotSt === 'quarantine'): ?>
                                    <span class="fl-status fl-tone-warn"><i class="fa-solid fa-flask-vial"></i> กักกันรอ QC</span>
                                    <?php if (!$isDraft && $canQcWh && !empty($ri['lot_id'])): ?>
                                        <form method="POST" action="<?php echo h(publicUrl('pm/inventory/receive_view?id=' . (int)$receipt['id'])); ?>" class="inline ml-1 no-print">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="action" value="lot_qc">
                                            <input type="hidden" name="id" value="<?php echo (int)$receipt['id']; ?>">
                                            <input type="hidden" name="lot_id" value="<?php echo (int)$ri['lot_id']; ?>">
                                            <input type="hidden" name="decision" value="pass">
                                            <button type="submit" class="cc-btn cc-btn-primary cc-btn-sm" title="ปลดล็อกผ่าน QC">
                                                <i class="fa-solid fa-check"></i> ผ่าน QC
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                <?php elseif ($lotSt === 'hold' || $lotSt === 'recalled'): ?>
                                    <span class="fl-status fl-tone-bad"><i class="fa-solid fa-ban"></i> ระงับจ่าย</span>
                                <?php else: ?>
                                    <span class="fl-status fl-tone-ok"><i class="fa-solid fa-circle-check"></i> พร้อมจ่าย</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach;
                            $afterDisc = bcsub($subtotal, $discountAmt, 2);
                            if (bccomp($afterDisc, '0', 2) < 0) {
                                $afterDisc = '0.00';
                            }
                            $vatAmount = '0.00';
                            $netTotal  = $afterDisc;
                            if ($vatMode === 'excluded') {
                                $vatAmount = bcdiv(bcmul($afterDisc, '7', 4), '100', 2);
                                $netTotal  = bcadd($afterDisc, $vatAmount, 2);
                            } elseif ($vatMode === 'included') {
                                $vatAmount = bcsub($afterDisc, bcdiv(bcmul($afterDisc, '100', 4), '107', 2), 2);
                            }
                        ?>
                    </tbody>
                    <tfoot>
                        <?php if ((float)$discountAmt > 0 || $vatMode !== 'none'): ?>
                        <tr>
                            <td colspan="5" class="text-right font-normal fl-t-sub">รวมมูลค่าตามรายการ</td>
                            <td class="pm-num-r font-semibold"><?php echo number_format((float)$subtotal, 2); ?></td>
                            <td colspan="3">บาท</td>
                        </tr>
                        <?php endif; ?>
                        <?php if ((float)$discountAmt > 0): ?>
                        <tr>
                            <td colspan="5" class="text-right font-normal fl-t-sub">หักส่วนลดท้ายบิล</td>
                            <td class="pm-num-r" style="color: var(--danger-soft-ink);">-<?php echo number_format((float)$discountAmt, 2); ?></td>
                            <td colspan="3">บาท</td>
                        </tr>
                        <?php endif; ?>
                        <?php if ($vatMode === 'excluded'): ?>
                        <tr>
                            <td colspan="5" class="text-right font-normal fl-t-sub">บวกภาษีมูลค่าเพิ่ม 7% (Excl. VAT)</td>
                            <td class="pm-num-r">+<?php echo number_format((float)$vatAmount, 2); ?></td>
                            <td colspan="3">บาท</td>
                        </tr>
                        <?php elseif ($vatMode === 'included'): ?>
                        <tr>
                            <td colspan="5" class="text-right font-normal fl-t-sub">ภาษีมูลค่าเพิ่ม 7% ที่รวมอยู่แล้ว (Incl. VAT)</td>
                            <td class="pm-num-r fl-t-sub"><?php echo number_format((float)$vatAmount, 2); ?></td>
                            <td colspan="3">บาท</td>
                        </tr>
                        <?php endif; ?>
                        <tr>
                            <td colspan="5" class="text-right">ยอดสุทธิทั้งสิ้น</td>
                            <td class="pm-num-r text-base"><?php echo number_format((float)$netTotal, 2); ?></td>
                            <td colspan="3">บาท</td>
                        </tr>
                    </tfoot>
                        <?php endif; ?>
                </table>
            </div>
        </section>

        <!-- ============= ไฟล์แนบ ============= -->
        <section class="fl-box no-print">
            <div class="fl-box-head">
                <div>
                    <h3><i class="fa-solid fa-paperclip fl-t-brand"></i> ไฟล์แนบ (ใบส่งของ / ใบกำกับภาษี / ใบรับรอง COA)</h3>
                    <p class="text-xs fl-t-sub mt-0.5">รองรับ PDF, JPG, PNG, WEBP, DOC(X), XLS(X) ขนาดไม่เกิน <?php echo (int)round(attachmentMaxSizeBytes() / 1048576); ?> MB</p>
                </div>
            </div>
            <div class="fl-box-body space-y-4">
                <?php if (empty($attachments)): ?>
                <p class="text-sm fl-t-sub">ยังไม่มีไฟล์แนบสำหรับเอกสารนี้</p>
                <?php else: ?>
                <ul class="divide-y fl-bd">
                    <?php foreach ($attachments as $a): ?>
                    <li class="py-2.5 flex items-center justify-between gap-3">
                        <div class="flex items-center gap-2 min-w-0">
                            <i class="fa-solid fa-paperclip fl-t-sub"></i>
                            <a href="<?php echo h(publicUrl('pm/attachment?id=' . (int)$a['id'])); ?>"
                               class="text-sm font-medium fl-t-brand hover:underline truncate">
                                <?php echo h($a['original_name']); ?>
                            </a>
                        </div>
                        <span class="text-xs fl-t-sub whitespace-nowrap pm-num"><?php echo number_format((int)$a['size_bytes'] / 1024, 1); ?> KB</span>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>

                <?php if ($canOperateWh): ?>
                <form method="POST" enctype="multipart/form-data" id="rcvvAttachForm" class="flex flex-col sm:flex-row items-start sm:items-end gap-3 pt-3 border-t fl-bd">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="attach">
                    <input type="hidden" name="id" value="<?php echo (int)$id; ?>">
                    <div class="flex-1 w-full">
                        <label for="f_attachment" class="cc-label">เลือกไฟล์แนบเพิ่มเติม</label>
                        <input type="file" id="f_attachment" name="attachment" required
                               class="block w-full text-sm fl-t file:mr-3 file:py-2 file:px-3 file:rounded-lg file:border-0 file:text-sm file:font-medium">
                    </div>
                    <button type="submit" id="rcvvAttachBtn" class="cc-btn cc-btn-primary">
                        <i class="fa-solid fa-upload"></i> แนบไฟล์
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </section>

    <?php endif; ?>
</div>

<script>
document.getElementById('rcvvAttachForm')?.addEventListener('submit', function () {
    var btn = document.getElementById('rcvvAttachBtn');
    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> กำลังอัปโหลด...'; }
});
document.getElementById('rcvvPostDraftForm')?.addEventListener('submit', function (e) {
    var f = this;
    if (f.dataset.confirmed === '1') return;
    e.preventDefault();
    window.pmConfirm('ยืนยันโพสต์ร่างใบรับเข้านี้เข้าสู่คลังวัสดุถาวร? เมื่อโพสต์แล้วจะออกเลขที่เอกสาร รว. และไม่สามารถแก้ไขย้อนหลังได้', {
        title: 'ยืนยันโพสต์รับเข้าคลัง',
        confirmText: 'ยืนยันโพสต์'
    }).then(function (ok) {
        if (ok) { f.dataset.confirmed = '1'; f.submit(); }
    });
});
document.getElementById('rcvvDelDraftForm')?.addEventListener('submit', function (e) {
    var f = this;
    if (f.dataset.confirmed === '1') return;
    e.preventDefault();
    window.pmConfirm('ยืนยันลบร่างใบรับเข้านี้?', {
        title: 'ยืนยันการลบร่าง',
        confirmText: 'ลบร่าง',
        danger: true
    }).then(function (ok) {
        if (ok) { f.dataset.confirmed = '1'; f.submit(); }
    });
});
</script>

<?php include __DIR__ . '/../../../src/footer.php'; ?>
