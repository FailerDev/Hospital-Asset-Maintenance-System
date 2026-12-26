<?php
/**
 * src/modules/contract/inspections_finalize.php — ปิดการตรวจรับ + กลไก auto-registration (E03 Task 3)
 *
 * *** จุดที่แตะทั้ง postLedger() (ประตูเดียวของบัญชีวัสดุ ตาม B01) และเส้นทางสร้างแถว assets
 * โดยตรง — จุดที่มีความเสี่ยงสูงสุดของทั้งโครงการ อ่านคอมเมนต์นี้ให้ครบก่อนแก้ไขไฟล์นี้ ***
 *
 * ลำดับภายในธุรกรรมของ finalizeInspection() ห้ามสลับเด็ดขาด:
 *   1. ตรวจ status='draft' + มีรายการอย่างน้อย 1 รายการ + องค์ประชุมครบ (ทั้งหมดคือการตรวจก่อน
 *      แตะฐานข้อมูล นอกจาก query อ่านเพื่อตรวจสอบ)
 *   2. เปิด/เข้าร่วม transaction
 *   3. จ่ายเลขที่เอกสาร nextDocNo('recv', ...) เป็นคำสั่งแรกในธุรกรรม (ทั้งกรณีผ่านและไม่ผ่าน
 *      เพราะใบตรวจรับที่ไม่ผ่านก็เป็นเอกสารราชการที่ต้องมีเลขที่เก็บหลักฐาน)
 *   4. คำนวณ result จากผลลงนาม (all_accepted ? 'ผ่าน' : 'ไม่ผ่าน')
 *   5. ถ้า result = 'ผ่าน': วนทุก inspection_item ตาม item_no แล้ว auto-register ทีละรายการ —
 *      asset ใช้ _registerInspectionAsset() (INSERT assets ตรง ๆ), material ใช้
 *      _registerInspectionMaterial() (เรียก receiveStock() ที่มีอยู่แล้วซ้ำตรง ๆ ไม่เขียนตรรกะ
 *      รับเข้าคลังใหม่) แล้ว UPDATE target_id + registered_at กลับเข้า inspection_items ทันที
 *      หลังแต่ละรายการสำเร็จ
 *   6. UPDATE inspections SET status='finalized', result, doc_no, finalized_at
 *   7. commit
 *
 * ความปลอดภัยจากการรันซ้ำ (idempotency ตามสเปกบรรทัด 539 "รันซ้ำไม่สร้างซ้ำ"): ข้อ 1 ตรวจ
 * status='draft' เป็นด่านแรกสุดเสมอผ่าน _inspectionRequireDraft() — เรียกซ้ำหลัง finalize สำเร็จ
 * แล้วจะโดน RuntimeException ทันทีตั้งแต่ก่อนแตะฐานข้อมูลเลย ไม่มีทางวนเข้าลูป
 * auto-registration ซ้ำได้ (พิสูจน์ใน tools/verify_inspections_finalize.php)
 */
require_once __DIR__ . '/inspections.php';
require_once __DIR__ . '/../inventory/receiving.php';
require_once __DIR__ . '/../shared/doc_number.php';

function finalizeInspection(int $inspectionId, ?int $userId = null): array
{
    global $pdo;

    // =================================================================
    // 1. เปิด/เข้าร่วม transaction ก่อนเสมอ แล้วล็อกแถว inspections (FOR UPDATE)
    //    ป้องกัน TOCTOU race ที่คำขอ finalize สองตัวผ่าน draft check พร้อมกัน
    // =================================================================
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }

    try {
        $inspection = _inspectionRequireDraft($inspectionId, true);

        $itemStmt = $pdo->prepare(
            "SELECT * FROM `inspection_items` WHERE inspection_id = ? ORDER BY item_no ASC FOR UPDATE"
        );
        $itemStmt->execute([$inspectionId]);
        $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$items) {
            throw new InvalidArgumentException('ใบตรวจรับต้องมีอย่างน้อยหนึ่งรายการก่อนปิดการตรวจรับ');
        }

        $quorum = inspectionQuorumStatus($inspectionId);
        if (!$quorum['complete']) {
            throw new InvalidArgumentException(
                "กรรมการลงนามยังไม่ครบองค์ประชุม ({$quorum['signed']}/{$quorum['total_members']} คน) ปิดการตรวจรับไม่ได้"
            );
        }

        $result = $quorum['all_accepted'] ? 'ผ่าน' : 'ไม่ผ่าน';

        // ---- 2. จ่ายเลขที่เอกสาร — หลังตรวจสอบทุกเงื่อนไขภายในล็อกผ่านหมดแล้วเท่านั้น ----
        $docNo = nextDocNo('recv', (int)$inspection['fiscal_year_id']);

        // ---- 3. auto-registration เฉพาะเมื่อผลตรวจรับ = 'ผ่าน' ----
        if ($result === 'ผ่าน') {
            foreach ($items as $item) {
                if ($item['registered_at'] !== null) {
                    throw new RuntimeException("รายการที่ {$item['item_no']} ถูกลงทะเบียนไปแล้ว");
                }

                if ($item['target_type'] === 'asset') {
                    $targetId = _registerInspectionAsset($item, $inspection, $userId);
                } else {
                    $targetId = _registerInspectionMaterial($item, $inspection, $docNo, $userId);
                }

                $upd = $pdo->prepare(
                    "UPDATE `inspection_items` SET target_id = ?, registered_at = NOW() WHERE id = ? AND registered_at IS NULL"
                );
                $upd->execute([$targetId, $item['id']]);
                if ($upd->rowCount() !== 1) {
                    throw new RuntimeException("รายการที่ {$item['item_no']} ถูกลงทะเบียนไปก่อนหน้าแล้ว");
                }
            }
        }

        // ---- 4. ปิดใบตรวจรับ ----
        $updInspection = $pdo->prepare(
            "UPDATE `inspections` SET status = 'finalized', result = ?, doc_no = ?, finalized_at = NOW()
             WHERE id = ? AND status = 'draft'"
        );
        $updInspection->execute([$result, $docNo, $inspectionId]);
        if ($updInspection->rowCount() !== 1) {
            throw new RuntimeException("ใบตรวจรับรหัส {$inspectionId} ถูกปิดการตรวจรับไปก่อนหน้าแล้ว");
        }

        if ($owns) {
            $pdo->commit();
        }

        return ['doc_no' => $docNo, 'result' => $result];
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * ลงทะเบียนครุภัณฑ์ใหม่จากรายการตรวจรับหนึ่งรายการ (target_type='asset') คืน id ของ assets ที่สร้าง
 * ต้องถูกเรียกภายใน transaction ของ finalizeInspection() เท่านั้น ไม่ตรวจ input ซ้ำ (ผู้เรียกตรวจ
 * แล้วตอน addInspectionItem() — Task 2) — asset_code ปล่อยเป็น NULL โดยตั้งใจ เพราะเลขครุภัณฑ์
 * ติดป้ายจริงเป็นขั้นตอนแยกที่เจ้าหน้าที่พัสดุทำทีหลังผ่านหน้าทะเบียนครุภัณฑ์ (detail.php ของ C04)
 * life_years/salvage_value ใช้ค่าเริ่มต้นจากหมวดครุภัณฑ์ (asset_categories.default_life_years/
 * default_salvage_rate) แก้ไขให้ตรงตามจริงทีหลังได้ผ่านหน้าเดียวกัน
 */
function _registerInspectionAsset(array $item, array $inspection, ?int $userId): int
{
    global $pdo;

    $catStmt = $pdo->prepare(
        "SELECT code, default_life_years, default_salvage_rate FROM `asset_categories` WHERE id = ?"
    );
    $catStmt->execute([$item['asset_category_id']]);
    $category = $catStmt->fetch(PDO::FETCH_ASSOC);
    if ($category === false) {
        throw new RuntimeException("ไม่พบหมวดครุภัณฑ์รหัส {$item['asset_category_id']} — ข้อมูลไม่สอดคล้องกัน");
    }

    $fyStmt = $pdo->prepare("SELECT year_be FROM `fiscal_years` WHERE id = ?");
    $fyStmt->execute([$inspection['fiscal_year_id']]);
    $yearBe = $fyStmt->fetchColumn();
    if ($yearBe === false) {
        throw new RuntimeException("ไม่พบปีงบประมาณรหัส {$inspection['fiscal_year_id']} — ข้อมูลไม่สอดคล้องกัน");
    }

    // assets.quantity เป็น int — ต้องเป็นจำนวนเต็มตั้งแต่ 1 ขึ้นไป
    $qtyStr = trim((string)$item['qty']);
    if (!preg_match('/^\d+(\.0+)?$/', $qtyStr) || (int)$qtyStr < 1) {
        throw new InvalidArgumentException("รายการที่ {$item['item_no']}: จำนวนครุภัณฑ์ต้องเป็นจำนวนเต็มตั้งแต่ 1 ขึ้นไป");
    }
    $qty = (int)$qtyStr;

    // assets.category เป็น ENUM เดิม 12 ค่า — ถ้าแอดมินเพิ่มหมวดใหม่ที่ code ไม่อยู่ใน ENUM ให้ map ไป 'other'
    static $legacyAssetCategories = [
        'computer', 'office', 'vehicle', 'medical', 'durable', 'structure',
        'construction', 'agriculture', 'electrical_radio', 'kitchen', 'advertising', 'other',
    ];
    $legacyCategory = in_array($category['code'], $legacyAssetCategories, true) ? $category['code'] : 'other';

    // assets.price คือราคาซื้อรวมทั้งแถว ไม่ใช่ราคาต่อหน่วย (ดูคอมเมนต์ในหัวแผน E03)
    $price = bcmul($item['unit_cost'], (string)$qty, 2);
    $salvageValue = bcdiv(bcmul($price, (string)$category['default_salvage_rate'], 4), '100', 2);

    $note = 'ลงทะเบียนอัตโนมัติจากการตรวจรับ'
        . (isset($item['note']) && $item['note'] !== null && $item['note'] !== '' ? " — {$item['note']}" : '');

    $ins = $pdo->prepare(
        "INSERT INTO `assets`
            (name, category, category_id, location, responsible_person, status,
             fiscal_year, fiscal_year_id, received_date, quantity, price,
             life_years, salvage_value, depreciation_method, acquisition_type,
             contract_id, inspection_item_id, notes)
         VALUES (?, ?, ?, NULL, '', 'ใช้งานได้',
                 ?, ?, ?, ?, ?,
                 ?, ?, 'straight_line', 'จัดซื้อ',
                 ?, ?, ?)"
    );
    $ins->execute([
        $item['asset_name'], $legacyCategory, $item['asset_category_id'],
        $yearBe, $inspection['fiscal_year_id'], $inspection['inspection_date'], $qty, $price,
        $category['default_life_years'], $salvageValue,
        $inspection['contract_id'], $item['id'], $note,
    ]);

    return (int)$pdo->lastInsertId();
}

/**
 * รับวัสดุเข้าคลังจากรายการตรวจรับหนึ่งรายการ (target_type='material') คืน id ของ stock_receipts
 * ที่สร้าง — เรียก receiveStock() ที่มีอยู่แล้ว (B02) ซ้ำตรง ๆ ไม่เขียนตรรกะรับเข้าคลังใหม่ เพื่อไม่
 * ให้มีจุดเขียน material_lots/postLedger() สองจุดที่พฤติกรรมอาจเพี้ยนไปจากกันทีละน้อยในอนาคต —
 * receiveStock() เข้าร่วม transaction ของ finalizeInspection() เองอัตโนมัติ (ตรวจ
 * $pdo->inTransaction() ภายในตัวมันเอง) จึงไม่ commit/rollback ซ้อนกัน
 */
function _registerInspectionMaterial(array $item, array $inspection, string $inspectionDocNo, ?int $userId): int
{
    global $pdo;

    $note = 'ลงทะเบียนอัตโนมัติจากการตรวจรับ'
        . (isset($item['note']) && $item['note'] !== null && $item['note'] !== '' ? " — {$item['note']}" : '');

    // หาคลังหลักของวัสดุ (ค่าเริ่มต้นคลังพัสดุกลาง = 1) และผู้ขายจากสัญญา (ถ้ามี)
    $warehouseId = 1;
    $matStmt = $pdo->prepare("SELECT primary_warehouse_id FROM `materials` WHERE id = ?");
    $matStmt->execute([$item['material_id']]);
    $pWh = $matStmt->fetchColumn();
    if ($pWh !== false && $pWh !== null && (int)$pWh > 0) {
        $warehouseId = (int)$pWh;
    }

    $vendorId = null;
    if (!empty($inspection['contract_id'])) {
        $cStmt = $pdo->prepare("SELECT vendor_id FROM `contracts` WHERE id = ?");
        $cStmt->execute([$inspection['contract_id']]);
        $vId = $cStmt->fetchColumn();
        if ($vId !== false && $vId !== null) {
            $vendorId = (int)$vId;
        }
    }

    return receiveStock(
        [
            'warehouse_id'           => $warehouseId,
            'receipt_date'           => $inspection['inspection_date'],
            'source'                 => 'ตรวจรับ ' . $inspectionDocNo,
            'vendor_id'              => $vendorId,
            'contract_id'            => $inspection['contract_id'] ?? null,
            'inspection_id'          => $inspection['id'] ?? null,
            'invoice_no'             => $inspection['invoice_no'] ?? null,
            'delivery_note_no'       => $inspection['delivery_note_no'] ?? null,
            'note'                   => $note,
            'fiscal_year_id'         => $inspection['fiscal_year_id'],
            'allow_missing_lot_meta' => true,
        ],
        [
            [
                'inspection_item_id' => $item['id'] ?? null,
                'material_id'        => $item['material_id'],
                'qty'                => $item['qty'],
                'unit_cost'          => $item['unit_cost'],
            ],
        ],
        $userId
    );
}
