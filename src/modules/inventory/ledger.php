<?php
// src/modules/inventory/ledger.php — บัญชีเดินสะพัดวัสดุ (stock_ledger)
//
// *** กฎที่สำคัญที่สุดของทั้งโครงการ — อ่านก่อนแก้ไฟล์นี้หรือไฟล์ที่แตะ materials/material_lots ***
// ไม่มีโค้ดใดในระบบได้รับอนุญาตให้ UPDATE `materials` SET `qty_on_hand` หรือ
// UPDATE `material_lots` SET `qty_remaining` โดยตรงจากที่อื่นเด็ดขาด ทุกการเปลี่ยนแปลง
// ยอดคงเหลือต้องผ่าน postLedger() ในไฟล์นี้เท่านั้น เพราะ postLedger() เป็นจุดเดียวที่:
//   1. ตรวจว่าวัสดุ/ล็อตมีอยู่จริงก่อนเขียน (ตารางนี้ไม่มี FK ช่วยตรวจให้ — ดูด้านล่าง)
//   2. ล็อกแถวที่จะแก้ด้วย SELECT ... FOR UPDATE ก่อนอ่านค่าเก่า กันสองธุรกรรมพร้อมกัน
//      อ่านยอดเดิมทั้งคู่แล้วเขียนทับกัน (ยอดหนึ่งรายการจะหายไปเงียบ ๆ โดยไม่มี error)
//   3. ปฏิเสธก่อนเขียนถ้ายอดจะติดลบ — ไม่เขียนแถวใดทิ้งไว้เลยเมื่อปฏิเสธ
//   4. เขียนแถว ledger คู่กับการอัปเดต cache เสมอในธุรกรรมเดียว กัน cache กับประวัติ
//      แยกจากกันเมื่อมีความล้มเหลวกลางทาง
// ถ้าเผลอ UPDATE ตรงจากที่อื่น ยอดจะเพี้ยนแบบไม่มีร่องรอยในบัญชีเดินสะพัดให้ตรวจสอบ
// ย้อนหลังได้เลย — นี่คือปัญหาเดิมที่ทั้งแผน B01 มีไว้แก้ (ดูหัวข้อ "ทำไมแผนนี้สำคัญ
// ที่สุดของโครงการ" ใน .superpowers/sdd/B01-task2-brief.md)
//
// ข้อยกเว้นเดียวที่มีอยู่: tools/reconcile_stock.php โหมด --fix เท่านั้น มันแก้ cache
// (materials.qty_on_hand / material_lots.qty_remaining) ให้ตรงกับ SUM(qty_change)
// ของ stock_ledger ที่มันคำนวณเอง (ทิศทางเดียว ledger -> cache เท่านั้น ไม่มีทางย้อนกลับ
// และไม่มีทางเขียนแถวใน stock_ledger) และบันทึกทุกจุดที่แก้ผ่าน logAudit() เสมอ เพราะ
// การพบว่า cache ไม่ตรงกับ ledger แปลว่ามีบั๊กที่ข้าม postLedger() เกิดขึ้นจริง — ดูคอมเมนต์
// หัวไฟล์ tools/reconcile_stock.php
//
// *** ทำไม stock_ledger ไม่มี FOREIGN KEY ไปยัง materials หรือ material_lots ***
// ตารางนี้มี PRIMARY KEY เป็น (id, fiscal_year_id) แทนที่จะเป็น (id) เฉย ๆ เพื่อเปิดทาง
// ให้ partition ตาม fiscal_year_id ได้ในอนาคตโดยไม่ต้องสร้างตารางใหม่ทั้งใบ (ดูคอมเมนต์
// ที่ประกาศตารางใน src/upgrade_runner.php) แต่ตารางที่ partition แล้ว MySQL/MariaDB
// ไม่รองรับ FOREIGN KEY เด็ดขาด จึงไม่มี FK ในตารางนี้ตั้งแต่ต้น — นี่ไม่ใช่การลืมใส่
// ความถูกต้องของ material_id/lot_id/fiscal_year_id จึงบังคับที่ postLedger() แทน โดย
// ตรวจว่าวัสดุ ล็อต (และล็อตต้องเป็นของวัสดุนั้นจริง) และปีงบประมาณมีอยู่จริงก่อนเขียนเสมอ
//
// *** ทำไมไม่มีฟังก์ชันแก้ไข/ลบแถวในไฟล์นี้ ***
// บัญชีเดินสะพัดที่ตรวจสอบย้อนหลังได้ต้องไม่มีใครแก้ประวัติที่เขียนไปแล้ว ถ้าลงรายการผิด
// ให้เรียก postLedger() อีกครั้งด้วยรายการตรงข้าม (เช่น รับเข้าเกินจำนวนจริง ให้ลงรายการ
// txn_type='adjust' ปรับยอดส่วนที่เกินคืน) ไม่ใช่ UPDATE/DELETE แถวเดิม — วิธีนี้ทำให้ทั้ง
// รายการที่ผิดและรายการที่แก้ไขยังปรากฏอยู่ในประวัติครบทั้งคู่ (ตรวจสอบย้อนหลังได้ว่าใคร
// แก้อะไรเมื่อไร) แทนที่จะถูกลบทิ้งจนหาสาเหตุไม่เจอเมื่อยอดปิดงวดไม่ลง (ดูหัวข้อ "ทำไม
// แผนนี้สำคัญที่สุดของโครงการ" ใน B01-task2-brief.md)

require_once __DIR__ . '/materials.php';
require_once __DIR__ . '/lots.php';
require_once __DIR__ . '/../shared/fiscal_year.php';

/** enum txn_type ที่ยอมรับ — ต้องตรงกับ enum ของคอลัมน์ stock_ledger.txn_type ทุกประการ */
function _ledgerValidTxnTypes(): array
{
    return ['receive', 'issue', 'return', 'adjust', 'dispose', 'count', 'transfer_out', 'transfer_in'];
}

/** ตรวจสตริงตัวเลขทศนิยมอย่างเคร่งครัด (ปฏิเสธ scientific notation เช่น 1e5) */
function _ledgerIsStrictDecimal($value): bool
{
    if ($value === null) {
        return false;
    }
    $s = trim((string)$value);
    return $s !== '' && (bool)preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/', $s);
}

/** ตรวจรูปแบบวันที่ YYYY-MM-DD ตามปฏิทินจริง */
function _ledgerIsValidYmd(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

/**
 * ลงรายการบัญชีเดินสะพัดวัสดุ 1 รายการ และปรับยอด cache (materials.qty_on_hand,
 * material_lots.qty_remaining ถ้ามี lot_id) ในธุรกรรมเดียวกัน คืน id ของแถว stock_ledger
 * ที่เขียน
 *
 * @param array{
 *   material_id: int,
 *   txn_type: string,
 *   qty_change: float|string,
 *   ref_type: string,
 *   ref_id: int,
 *   lot_id?: ?int,
 *   txn_date?: string,
 *   unit_cost?: float|string,
 *   doc_no?: ?string,
 *   department_id?: ?int,
 *   user_id?: ?int,
 *   note?: ?string,
 *   fiscal_year_id?: ?int
 * } $entry
 *
 * โยน InvalidArgumentException เมื่อข้อมูลนำเข้าไม่ถูกต้อง (ยังไม่แตะฐานข้อมูลเลยตอนโยน)
 * โยน RuntimeException เมื่อยอดคงเหลือไม่พอ (rollback ครบ ไม่มีแถวใดถูกเขียนทิ้งไว้)
 *
 * ถ้าผู้เรียกเปิด transaction ไว้แล้ว (เช่นตอนบันทึกใบเบิกพร้อมตัดสต็อกหลายรายการ)
 * ฟังก์ชันนี้จะทำงานในนั้นเลย ไม่ commit/rollback เอง — ปล่อยให้ผู้เรียกตัดสินใจ
 * เพื่อให้ทุกอย่างสำเร็จหรือล้มเหลวพร้อมกันทั้งชุด
 */
function postLedger(array $entry): int
{
    global $pdo;

    // =================================================================
    // 1. ตรวจก่อนแตะอะไร — ทุกอย่างในหัวข้อนี้ต้องผ่านก่อนจะเปิด transaction เลยด้วยซ้ำ
    //    เพื่อไม่ให้มี lock ใด ๆ ถูกถือไว้โดยเปล่าประโยชน์เมื่อ input ผิดตั้งแต่ต้น
    // =================================================================

    $materialId = (int)($entry['material_id'] ?? 0);
    $material = materialGet($materialId);
    if ($material === null) {
        throw new InvalidArgumentException("ไม่พบวัสดุรหัส {$materialId}");
    }
    if ($material['deleted_at'] !== null) {
        throw new InvalidArgumentException(
            "วัสดุ \"{$material['code']}\" ถูกปิดใช้งาน (soft delete) ไปแล้ว ลงรายการบัญชีเพิ่มไม่ได้"
        );
    }

    $txnType = (string)($entry['txn_type'] ?? '');
    if (!in_array($txnType, _ledgerValidTxnTypes(), true)) {
        throw new InvalidArgumentException(
            "txn_type ไม่ถูกต้อง: \"{$txnType}\" ต้องเป็นหนึ่งใน " . implode(', ', _ledgerValidTxnTypes())
        );
    }

    $qtyChangeRaw = $entry['qty_change'] ?? null;
    if (!_ledgerIsStrictDecimal($qtyChangeRaw)) {
        throw new InvalidArgumentException('qty_change ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง และไม่เป็นค่าว่าง');
    }
    // bcmath ปัดเป็นทศนิยม 3 ตำแหน่งตรงกับ decimal(12,3) ของคอลัมน์ ไม่ผ่าน float
    // เพื่อไม่ให้ค่าที่ใช้เทียบยอดคงเหลือ (ข้อ 4) คลาดเคลื่อนจากค่าที่เก็บจริงในฐานข้อมูล
    $qtyChange = bcadd(trim((string)$qtyChangeRaw), '0', 3);
    if (bccomp($qtyChange, '0', 3) === 0) {
        throw new InvalidArgumentException(
            'qty_change ต้องไม่เป็นศูนย์ — รายการที่ไม่เปลี่ยนอะไรไม่ควรมีอยู่ในบัญชี'
        );
    }

    $refType = trim((string)($entry['ref_type'] ?? ''));
    if ($refType === '') {
        throw new InvalidArgumentException('กรุณาระบุ ref_type — ทุกรายการต้องบอกได้ว่ามาจากเอกสารใบไหน');
    }
    $refId = (int)($entry['ref_id'] ?? 0);
    if ($refId <= 0) {
        throw new InvalidArgumentException('ref_id ต้องมากกว่า 0 — ทุกรายการต้องบอกได้ว่ามาจากเอกสารใบไหน');
    }

    $lotIdRaw = $entry['lot_id'] ?? null;
    $lotId = ($lotIdRaw === null || $lotIdRaw === '' || (int)$lotIdRaw <= 0) ? null : (int)$lotIdRaw;
    $lot = null;
    if ($lotId !== null) {
        $lot = lotGet($lotId);
        if ($lot === null) {
            throw new InvalidArgumentException("ไม่พบล็อตรหัส {$lotId}");
        }
        if ((int)$lot['material_id'] !== $materialId) {
            throw new InvalidArgumentException(
                "ล็อตรหัส {$lotId} ไม่ใช่ล็อตของวัสดุ \"{$material['code']}\" (รหัส {$materialId})"
            );
        }
    }

    if (array_key_exists('warehouse_id', $entry) && $entry['warehouse_id'] !== null && $entry['warehouse_id'] !== '') {
        $warehouseId = (int)$entry['warehouse_id'];
        if ($warehouseId <= 0) {
            throw new InvalidArgumentException('รหัสคลังวัสดุ (warehouse_id) ต้องมากกว่า 0');
        }
        $whChk = $pdo->prepare("SELECT COUNT(*) FROM `warehouses` WHERE id = ?");
        $whChk->execute([$warehouseId]);
        if ((int)$whChk->fetchColumn() === 0) {
            throw new InvalidArgumentException("ไม่พบคลังวัสดุรหัส {$warehouseId}");
        }
        if ($lot !== null && (int)($lot['warehouse_id'] ?? 1) !== $warehouseId) {
            throw new InvalidArgumentException(
                "ล็อตรหัส {$lotId} อยู่ในคลังรหัส {$lot['warehouse_id']} ไม่ตรงกับคลังที่ระบุ ({$warehouseId})"
            );
        }
    } elseif ($lot !== null && isset($lot['warehouse_id']) && (int)$lot['warehouse_id'] > 0) {
        $warehouseId = (int)$lot['warehouse_id'];
    } else {
        $warehouseId = 1;
    }

    $fiscalYearId = (array_key_exists('fiscal_year_id', $entry) && $entry['fiscal_year_id'] !== null && $entry['fiscal_year_id'] !== '')
        ? (int)$entry['fiscal_year_id']
        : currentFiscalYearId();
    if ($fiscalYearId <= 0) {
        throw new InvalidArgumentException(
            'ไม่พบปีงบประมาณปัจจุบัน กรุณาระบุ fiscal_year_id หรือกำหนดปีงบประมาณปัจจุบันก่อนลงรายการ'
        );
    }
    // ตารางนี้ไม่มี FK ไปยัง fiscal_years (เหตุผลเดียวกับที่ไม่มี FK ไปยัง materials — ดู
    // คอมเมนต์หัวไฟล์) จึงต้องตรวจว่ามีอยู่จริงเองตรงนี้ ไม่งั้นจะมีรายการที่อ้างปีงบที่ไม่มี
    // จริงหลุดเข้าไปได้เงียบ ๆ ซึ่งขัดกับหลักการตรวจสอบย้อนหลังของทั้งฟังก์ชันนี้
    $fyChk = $pdo->prepare("SELECT COUNT(*) FROM `fiscal_years` WHERE id = ?");
    $fyChk->execute([$fiscalYearId]);
    if ((int)$fyChk->fetchColumn() === 0) {
        throw new InvalidArgumentException("ไม่พบปีงบประมาณรหัส {$fiscalYearId}");
    }

    $txnDate = trim((string)($entry['txn_date'] ?? date('Y-m-d')));
    if (!_ledgerIsValidYmd($txnDate)) {
        throw new InvalidArgumentException("รูปแบบวันที่ทำรายการ (txn_date) ไม่ถูกต้อง: \"{$txnDate}\" ต้องเป็น YYYY-MM-DD");
    }

    $unitCostRaw = $entry['unit_cost'] ?? '0';
    if ($unitCostRaw === null || trim((string)$unitCostRaw) === '') {
        $unitCostRaw = '0';
    }
    if (!_ledgerIsStrictDecimal($unitCostRaw)) {
        throw new InvalidArgumentException('unit_cost ต้องเป็นตัวเลขทศนิยมที่ถูกต้อง');
    }
    $unitCost = bcadd(trim((string)$unitCostRaw), '0', 4);
    if (bccomp($unitCost, '0', 4) < 0) {
        throw new InvalidArgumentException('unit_cost ต้องไม่ติดลบ');
    }

    $docNo    = (isset($entry['doc_no']) && $entry['doc_no'] !== '') ? (string)$entry['doc_no'] : null;
    $deptId   = (isset($entry['department_id']) && $entry['department_id'] !== null && $entry['department_id'] !== '')
        ? (int)$entry['department_id'] : null;
    $userId   = (isset($entry['user_id']) && $entry['user_id'] !== null && $entry['user_id'] !== '')
        ? (int)$entry['user_id'] : null;
    $note     = (isset($entry['note']) && $entry['note'] !== '') ? (string)$entry['note'] : null;

    $periodYm = substr($txnDate, 0, 7);

    // =================================================================
    // 2. ทำทั้งหมดใน transaction เดียว — เข้าร่วม transaction ของผู้เรียกถ้ามีอยู่แล้ว
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        // =============================================================
        // 2.5 ห้ามโพสต์ย้อนหลังเข้างวดที่ปิดบัญชีไปแล้วหรือก่อนงวดที่ปิดล่าสุดของคลังนี้ (B05 Multi-Warehouse)
        // =============================================================
        $closedChk = $pdo->prepare(
            "SELECT EXISTS(SELECT 1 FROM `stock_monthly_summary` WHERE warehouse_id = ? AND material_id = ? AND period_ym >= ?)"
        );
        $closedChk->execute([$warehouseId, $materialId, $periodYm]);
        if ((int)$closedChk->fetchColumn() > 0) {
            throw new InvalidArgumentException(
                "ลงรายการย้อนหลังไม่ได้ งวดบัญชี {$periodYm} หรือเดือนถัดมาของคลังนี้ปิดไปแล้ว "
                . "หากจำเป็นต้องแก้ไข กรุณาเปิดงวดที่ปิดอยู่กลับมาก่อนที่เมนู \"บัญชีวัสดุ\""
            );
        }
        // =============================================================
        // 3. ล็อกแถวก่อนคำนวณ (materials -> warehouse_materials -> material_lots)
        // =============================================================
        $lockMat = $pdo->prepare("SELECT `qty_on_hand`, `min_qty`, `max_qty`, `location` FROM `materials` WHERE id = ? FOR UPDATE");
        $lockMat->execute([$materialId]);
        $matLockedRow = $lockMat->fetch(PDO::FETCH_ASSOC);
        if ($matLockedRow === false) {
            throw new InvalidArgumentException("ไม่พบวัสดุรหัส {$materialId}");
        }
        $curMatQty = bcadd((string)$matLockedRow['qty_on_hand'], '0', 3);

        $lockWhMat = $pdo->prepare(
            "SELECT `qty_on_hand`, `min_qty` FROM `warehouse_materials`
             WHERE `warehouse_id` = ? AND `material_id` = ? FOR UPDATE"
        );
        $lockWhMat->execute([$warehouseId, $materialId]);
        $whMatRow = $lockWhMat->fetch(PDO::FETCH_ASSOC);
        if ($whMatRow === false) {
            // ถ้ายังไม่มีแถวใน warehouse_materials เลย และเป็นการทำรายการบนคลังพัสดุกลาง (1) ของวัสดุที่ยังไม่เคยกระจายคลังอื่น
            // (เช่น fixture ของชุดทดสอบที่ INSERT materials/material_lots ตรงด้วย SQL) ให้ซิงก์ยอดฐานเดิมเข้ามาเป็นจุดตั้งต้น
            $anyWmStmt = $pdo->prepare("SELECT COUNT(*) FROM `warehouse_materials` WHERE `material_id` = ?");
            $anyWmStmt->execute([$materialId]);
            $hasAnyWm = (int)$anyWmStmt->fetchColumn() > 0;
            $initWhQty = (!$hasAnyWm && $warehouseId === 1) ? $curMatQty : '0.000';
            $initMin   = ($warehouseId === 1) ? bcadd((string)$matLockedRow['min_qty'], '0', 3) : '0.000';
            $initMax   = ($warehouseId === 1) ? bcadd((string)$matLockedRow['max_qty'], '0', 3) : '0.000';
            $initLoc   = ($warehouseId === 1) ? $matLockedRow['location'] : null;

            $insWm = $pdo->prepare(
                "INSERT INTO `warehouse_materials`
                    (`warehouse_id`, `material_id`, `qty_on_hand`, `min_qty`, `max_qty`, `bin_location`, `is_low_stock`, `is_active`)
                 VALUES (?, ?, ?, ?, ?, ?, IF(? > 0 AND ? <= ?, 1, 0), 1)"
            );
            $insWm->execute([$warehouseId, $materialId, $initWhQty, $initMin, $initMax, $initLoc, $initMin, $initWhQty, $initMin]);
            $curWhQty = $initWhQty;
        } else {
            $curWhQty = bcadd((string)$whMatRow['qty_on_hand'], '0', 3);
        }

        $curLotQty = null;
        $curLotStatus = 'available';
        if ($lotId !== null) {
            $lockLot = $pdo->prepare("SELECT `qty_remaining`, `lot_status` FROM `material_lots` WHERE id = ? FOR UPDATE");
            $lockLot->execute([$lotId]);
            $lotLockedRow = $lockLot->fetch(PDO::FETCH_ASSOC);
            if ($lotLockedRow === false) {
                throw new InvalidArgumentException("ไม่พบล็อตรหัส {$lotId}");
            }
            $curLotQty = bcadd((string)$lotLockedRow['qty_remaining'], '0', 3);
            $curLotStatus = (string)($lotLockedRow['lot_status'] ?? 'available');
        }

        // =============================================================
        // 4. ห้ามให้ยอดติดลบ — ตรวจทั้งระดับวัสดุรวม ระดับคลัง และระดับล็อต ก่อนเขียนอะไรทั้งสิ้น
        // =============================================================
        $newMatQty = bcadd($curMatQty, $qtyChange, 3);
        $newWhQty  = bcadd($curWhQty, $qtyChange, 3);
        $newLotQty = ($lotId !== null) ? bcadd($curLotQty, $qtyChange, 3) : null;

        if (bccomp($qtyChange, '0', 3) < 0) {
            $requested = ltrim($qtyChange, '-');

            if (bccomp($newMatQty, '0', 3) < 0) {
                throw new RuntimeException(
                    "ยอดคงเหลือวัสดุ \"{$material['code']}\" ไม่พอจ่าย ขอเบิก {$requested} แต่มีอยู่ {$curMatQty}"
                );
            }
            if (bccomp($newWhQty, '0', 3) < 0) {
                throw new RuntimeException(
                    "ยอดคงเหลือในคลัง (#{$warehouseId}) ของวัสดุ \"{$material['code']}\" ไม่พอจ่าย ขอเบิก {$requested} แต่ในคลังนี้มีอยู่ {$curWhQty}"
                );
            }
            if ($lotId !== null && bccomp($newLotQty, '0', 3) < 0) {
                throw new RuntimeException(
                    "ยอดคงเหลือของล็อตรหัส {$lotId} (วัสดุ \"{$material['code']}\") ไม่พอจ่าย "
                    . "ขอเบิก {$requested} แต่มีอยู่ {$curLotQty}"
                );
            }
        }

        // =============================================================
        // 5+6. เขียนยอดใหม่ลง cache (materials + warehouse_materials + material_lots)
        // =============================================================
        $updMat = $pdo->prepare(
            "UPDATE `materials` SET `qty_on_hand` = ?, `is_low_stock` = IF(`min_qty` > 0 AND ? <= `min_qty`, 1, 0) WHERE id = ?"
        );
        $updMat->execute([$newMatQty, $newMatQty, $materialId]);

        $updWhMat = $pdo->prepare(
            "UPDATE `warehouse_materials`
             SET `qty_on_hand` = ?, `is_low_stock` = IF(`min_qty` > 0 AND ? <= `min_qty`, 1, 0)
             WHERE `warehouse_id` = ? AND `material_id` = ?"
        );
        $updWhMat->execute([$newWhQty, $newWhQty, $warehouseId, $materialId]);

        $balStmt = $pdo->prepare("SELECT `qty_on_hand` FROM `materials` WHERE id = ?");
        $balStmt->execute([$materialId]);
        $balanceAfter = $balStmt->fetchColumn();

        $whBalStmt = $pdo->prepare("SELECT `qty_on_hand` FROM `warehouse_materials` WHERE `warehouse_id` = ? AND `material_id` = ?");
        $whBalStmt->execute([$warehouseId, $materialId]);
        $whBalanceAfter = $whBalStmt->fetchColumn();

        if ($lotId !== null) {
            // ล็อตที่ติดสถานะกักกัน (quarantine/hold/recalled) ต้อง is_available = 0 เสมอจนกว่าจะผ่าน QC (releaseLotQc)
            $isAvailable = (bccomp($newLotQty, '0', 3) > 0 && $curLotStatus === 'available') ? 1 : 0;
            $updLot = $pdo->prepare(
                "UPDATE `material_lots` SET `qty_remaining` = ?, `is_available` = ? WHERE id = ?"
            );
            $updLot->execute([$newLotQty, $isAvailable, $lotId]);
        }

        // =============================================================
        // 7. เขียนแถว ledger เป็นขั้นสุดท้ายเสมอ
        // =============================================================
        $ins = $pdo->prepare(
            "INSERT INTO `stock_ledger`
                (fiscal_year_id, warehouse_id, material_id, lot_id, txn_type, txn_date, qty_change,
                 balance_after, wh_balance_after, unit_cost, ref_type, ref_id, doc_no, department_id, user_id, note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([
            $fiscalYearId, $warehouseId, $materialId, $lotId, $txnType, $txnDate, $qtyChange,
            $balanceAfter, $whBalanceAfter, $unitCost, $refType, $refId, $docNo, $deptId, $userId, $note,
        ]);
        $id = (int)$pdo->lastInsertId();

        if ($owns) {
            $pdo->commit();
        }

        return $id;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ยอดคงเหลือของวัสดุหนึ่งชิ้น คำนวณจาก SUM(qty_change) ของ stock_ledger จริงเสมอ
 * ไม่ใช่จาก materials.qty_on_hand (cache) — ใช้ตรวจสอบว่า cache ยังตรงกับประวัติจริงหรือไม่
 */
function ledgerBalance(int $materialId, ?int $warehouseId = null): string
{
    global $pdo;

    if ($warehouseId !== null && $warehouseId > 0) {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(`qty_change`), 0) FROM `stock_ledger` WHERE warehouse_id = ? AND material_id = ?");
        $stmt->execute([$warehouseId, $materialId]);
    } else {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(`qty_change`), 0) FROM `stock_ledger` WHERE material_id = ?");
        $stmt->execute([$materialId]);
    }
    $sum = $stmt->fetchColumn();

    return bcadd((string)$sum, '0', 3);
}

function ledgerForMaterial(int $materialId, array $filter = []): array
{
    global $pdo;

    $where = ['material_id = ?'];
    $vals  = [$materialId];

    if (!empty($filter['warehouse_id']) && (int)$filter['warehouse_id'] > 0) {
        $where[] = 'warehouse_id = ?';
        $vals[]  = (int)$filter['warehouse_id'];
    }
    if (!empty($filter['txn_type'])) {
        $where[] = 'txn_type = ?';
        $vals[]  = (string)$filter['txn_type'];
    }
    if (!empty($filter['lot_id'])) {
        $where[] = 'lot_id = ?';
        $vals[]  = (int)$filter['lot_id'];
    }
    if (!empty($filter['date_from'])) {
        $where[] = 'txn_date >= ?';
        $vals[]  = (string)$filter['date_from'];
    }
    if (!empty($filter['date_to'])) {
        $where[] = 'txn_date <= ?';
        $vals[]  = (string)$filter['date_to'];
    }

    $sql = "SELECT * FROM `stock_ledger` WHERE " . implode(' AND ', $where)
         . " ORDER BY txn_date ASC, id ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * รายการ ledger ทั้งหมดที่เกิดจากเอกสารอ้างอิงใบเดียว (ref_type + ref_id)
 * ใช้แสดง "เอกสารนี้กระทบวัสดุ/ล็อตอะไรบ้าง" — เรียงตามลำดับที่เขียนจริง (id)
 */
function ledgerForRef(string $refType, int $refId): array
{
    global $pdo;

    $stmt = $pdo->prepare(
        "SELECT * FROM `stock_ledger` WHERE ref_type = ? AND ref_id = ? ORDER BY id ASC"
    );
    $stmt->execute([$refType, $refId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
