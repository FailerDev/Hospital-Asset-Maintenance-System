<?php
// tools/reconcile_stock.php — พิสูจน์ (และซ่อมได้) ว่ายอด cache ที่ maintain ไว้
// (materials.qty_on_hand, material_lots.qty_remaining) ยังตรงกับประวัติจริงใน
// stock_ledger หรือไม่ (แผน B01 Task 4)
//
// *** ทิศทางของ --fix สำคัญที่สุดของสคริปต์นี้ — อ่านก่อนแก้ ***
// stock_ledger คือความจริง (source of truth) ส่วน materials.qty_on_hand และ
// material_lots.qty_remaining เป็นเพียง cache ที่คำนวณมาจากมัน (ดูคอมเมนต์หัวไฟล์
// src/modules/inventory/ledger.php) ดังนั้นเมื่อค่าทั้งสองไม่ตรงกัน --fix จะแก้ค่า
// cache ให้ตรงกับ SUM(qty_change) ของ ledger เสมอ — "ledger ชนะ cache" ทิศทางเดียว
// เท่านั้น สคริปต์นี้ต้อง "ไม่มีทาง" เขียนแถวลง stock_ledger หรือแก้ไขแถวเดิมใน
// stock_ledger เด็ดขาด ไม่ว่าโหมดใด เพราะ stock_ledger คือบัญชีเดินสะพัดที่ต้อง
// ตรวจสอบย้อนหลังได้ ถ้าเผลอแก้กลับทาง (เอา cache ที่อาจพังไปเขียนทับประวัติที่ถูกต้อง)
// จะทำให้ประวัติที่ตรวจสอบได้เสียหายถาวรและปิดบังบั๊กที่แท้จริงไปเลย
//
// ยอด cache กับ ledger ไม่ตรงกันแปลว่า "มีบั๊ก" เกิดขึ้นที่ไหนสักแห่ง — ไม่ใช่เรื่องปกติ
// เพราะ postLedger() เป็นจุดเดียวที่ได้รับอนุญาตให้แก้ยอด cache และมันแก้ในธุรกรรม
// เดียวกับการเขียน ledger เสมอ (ดู src/modules/inventory/ledger.php) ความไม่ตรงกัน
// เกิดได้จากสองทางเท่านั้น: (1) มีโค้ดที่ข้าม postLedger() แล้ว UPDATE ตาราง cache
// ตรง ๆ หรือ (2) postLedger() ถูกขัดจังหวะกลางทาง (เช่น เซิร์ฟเวอร์ดับ) จนอัปเดต cache
// ไปแล้วแต่ยังไม่ทัน commit ธุรกรรม (ซึ่งไม่ควรเกิดเพราะ transaction เดียวกัน)
// --fix จึงต้อง logAudit() บันทึกทุกการแก้ไขไว้เสมอ (ค่าเดิม → ค่าใหม่ + ส่วนต่าง)
// เพราะการ "เงียบ ๆ" แก้ให้ตรงโดยไม่ทิ้งร่องรอย จะทำให้บั๊กต้นตอหายไปจากสายตาทันที
// แม้ยอดจะกลับมาถูกต้องแล้วก็ตาม
//
// โหมดการทำงาน:
//   php tools/reconcile_stock.php           รายงานอย่างเดียว ไม่แก้อะไร
//                                            exit 0 = ทุกอย่างตรง, exit 1 = พบความไม่ตรง
//   php tools/reconcile_stock.php --fix      รายงาน แล้วแก้ cache ให้ตรงกับ ledger ทีละแถว
//                                            พร้อม logAudit() ทุกจุดที่แก้ exit 0 เมื่อแก้ครบ
//                                            (หรือไม่มีอะไรต้องแก้ตั้งแต่แรก)
//
// Run: /c/xampp/php/php.exe tools/reconcile_stock.php [--fix]

require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/functions.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    fwrite(STDERR, "เชื่อมต่อฐานข้อมูลไม่ได้\n");
    exit(1);
}

/**
 * หาวัสดุที่ SUM(qty_change) ของ ledger ไม่ตรงกับ materials.qty_on_hand
 * คืน array ของแถวที่ไม่ตรง แต่ละแถวมี id, code, name, cached, ledger_sum, diff (ทุกค่าเป็น string ทศนิยม 3 ตำแหน่ง)
 */
function findMaterialMismatches(PDO $pdo): array
{
    $sql = "SELECT m.id, m.code, m.name, m.qty_on_hand AS cached,
                   COALESCE(
                       (SELECT SUM(sl.qty_change) FROM `stock_ledger` sl WHERE sl.material_id = m.id),
                       0
                   ) AS ledger_sum
            FROM `materials` m
            ORDER BY m.id ASC";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    $mismatches = [];
    foreach ($rows as $row) {
        $cached    = bcadd((string)$row['cached'], '0', 3);
        $ledgerSum = bcadd((string)$row['ledger_sum'], '0', 3);
        if (bccomp($cached, $ledgerSum, 3) !== 0) {
            $mismatches[] = [
                'id'         => (int)$row['id'],
                'code'       => $row['code'],
                'name'       => $row['name'],
                'cached'     => $cached,
                'ledger_sum' => $ledgerSum,
                'diff'       => bcsub($cached, $ledgerSum, 3),
            ];
        }
    }
    return $mismatches;
}

/**
 * หายอดคงคลังรายคลัง (warehouse_materials.qty_on_hand) ที่ไม่ตรงกับ SUM(qty_change) ของ stock_ledger
 */
function findWarehouseMaterialMismatches(PDO $pdo): array
{
    $sql = "SELECT wm.warehouse_id, w.code AS warehouse_code, wm.material_id, m.code, m.name,
                   wm.qty_on_hand AS cached,
                   COALESCE(
                       (SELECT SUM(sl.qty_change) FROM `stock_ledger` sl
                        WHERE sl.warehouse_id = wm.warehouse_id AND sl.material_id = wm.material_id),
                       0
                   ) AS ledger_sum
            FROM `warehouse_materials` wm
            JOIN `materials` m ON m.id = wm.material_id
            JOIN `warehouses` w ON w.id = wm.warehouse_id
            ORDER BY wm.warehouse_id ASC, wm.material_id ASC";
    try {
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }

    $mismatches = [];
    foreach ($rows as $row) {
        $cached    = bcadd((string)$row['cached'], '0', 3);
        $ledgerSum = bcadd((string)$row['ledger_sum'], '0', 3);
        if (bccomp($cached, $ledgerSum, 3) !== 0) {
            $mismatches[] = [
                'warehouse_id'   => (int)$row['warehouse_id'],
                'warehouse_code' => $row['warehouse_code'],
                'material_id'    => (int)$row['material_id'],
                'code'           => $row['code'],
                'name'           => $row['name'],
                'cached'         => $cached,
                'ledger_sum'     => $ledgerSum,
                'diff'           => bcsub($cached, $ledgerSum, 3),
            ];
        }
    }
    return $mismatches;
}

function fixWarehouseMaterialMismatch(PDO $pdo, int $warehouseId, int $materialId): bool
{
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare(
            "SELECT wm.qty_on_hand, m.code, m.name
             FROM `warehouse_materials` wm
             JOIN `materials` m ON m.id = wm.material_id
             WHERE wm.warehouse_id = ? AND wm.material_id = ? FOR UPDATE"
        );
        $lock->execute([$warehouseId, $materialId]);
        $row = $lock->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            $pdo->rollBack();
            return false;
        }
        $oldCached = bcadd((string)$row['qty_on_hand'], '0', 3);

        $sum = $pdo->prepare(
            "SELECT COALESCE(SUM(qty_change), 0) FROM `stock_ledger` WHERE warehouse_id = ? AND material_id = ?"
        );
        $sum->execute([$warehouseId, $materialId]);
        $ledgerSum = bcadd((string)$sum->fetchColumn(), '0', 3);

        if (bccomp($oldCached, $ledgerSum, 3) === 0) {
            $pdo->rollBack();
            return false;
        }

        $upd = $pdo->prepare(
            "UPDATE `warehouse_materials`
             SET `qty_on_hand` = ?, `is_low_stock` = IF(`min_qty` > 0 AND ? <= `min_qty`, 1, 0)
             WHERE `warehouse_id` = ? AND `material_id` = ?"
        );
        $upd->execute([$ledgerSum, $ledgerSum, $warehouseId, $materialId]);

        logAudit(
            'reconcile_fix',
            'warehouse_materials',
            $materialId,
            "แก้ยอด qty_on_hand รายคลัง (#{$warehouseId}) ของวัสดุ \"{$row['code']}\" จาก {$oldCached} เป็น {$ledgerSum}"
        );

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * หาล็อตที่ SUM(qty_change) ของ ledger (เฉพาะแถวของล็อตนั้น) ไม่ตรงกับ material_lots.qty_remaining
 * คืน array รูปแบบเดียวกับ findMaterialMismatches() แต่มี material_id และ lot_no เพิ่ม
 */
function findLotMismatches(PDO $pdo): array
{
    $sql = "SELECT l.id, l.material_id, l.lot_no, l.qty_remaining AS cached,
                   COALESCE(
                       (SELECT SUM(sl.qty_change) FROM `stock_ledger` sl WHERE sl.lot_id = l.id),
                       0
                   ) AS ledger_sum
            FROM `material_lots` l
            ORDER BY l.id ASC";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    $mismatches = [];
    foreach ($rows as $row) {
        $cached    = bcadd((string)$row['cached'], '0', 3);
        $ledgerSum = bcadd((string)$row['ledger_sum'], '0', 3);
        if (bccomp($cached, $ledgerSum, 3) !== 0) {
            $mismatches[] = [
                'id'          => (int)$row['id'],
                'material_id' => (int)$row['material_id'],
                'lot_no'      => $row['lot_no'],
                'cached'      => $cached,
                'ledger_sum'  => $ledgerSum,
                'diff'        => bcsub($cached, $ledgerSum, 3),
            ];
        }
    }
    return $mismatches;
}

/**
 * แก้ materials.qty_on_hand ของแถวเดียวให้ตรงกับ SUM(qty_change) จริงของ ledger
 * ล็อกแถวด้วย FOR UPDATE แล้วคำนวณผลรวมซ้ำในธุรกรรมเดียวกันก่อนเขียน (กันแก้ทับ
 * ค่าที่มีคนอื่นเขียนผ่าน postLedger() แทรกเข้ามาระหว่างรายงานกับตอนแก้จริง)
 * ถ้าค่าที่ล็อกอ่านมาตรงกับ ledger อยู่แล้ว (มีคนแก้ไปก่อนหน้านี้แล้ว) จะไม่ทำอะไรและคืน false
 */
function fixMaterialMismatch(PDO $pdo, int $materialId): bool
{
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare("SELECT `code`, `name`, `qty_on_hand` FROM `materials` WHERE id = ? FOR UPDATE");
        $lock->execute([$materialId]);
        $mat = $lock->fetch(PDO::FETCH_ASSOC);
        if ($mat === false) {
            $pdo->rollBack();
            return false;
        }
        $oldCached = bcadd((string)$mat['qty_on_hand'], '0', 3);

        $sum = $pdo->prepare("SELECT COALESCE(SUM(qty_change), 0) FROM `stock_ledger` WHERE material_id = ?");
        $sum->execute([$materialId]);
        $ledgerSum = bcadd((string)$sum->fetchColumn(), '0', 3);

        if (bccomp($oldCached, $ledgerSum, 3) === 0) {
            // มีคนแก้ไปแล้วระหว่างรายงานกับตอนนี้ — ไม่มีอะไรต้องทำ
            $pdo->rollBack();
            return false;
        }

        // *** จุดเดียวในทั้งระบบนอกเหนือจาก postLedger() ที่ได้รับอนุญาตให้ UPDATE
        // materials.qty_on_hand ตรง ๆ — เขียน cache ให้ตรงกับ ledger เท่านั้น ไม่แตะ
        // stock_ledger แม้แต่บรรทัดเดียว ***
        $upd = $pdo->prepare(
            "UPDATE `materials` SET `qty_on_hand` = ?, `is_low_stock` = IF(`min_qty` > 0 AND ? <= `min_qty`, 1, 0) WHERE id = ?"
        );
        $upd->execute([$ledgerSum, $ledgerSum, $materialId]);

        logAudit(
            'reconcile_fix',
            'materials',
            $materialId,
            "แก้ยอด qty_on_hand ของวัสดุ \"{$mat['code']}\" ({$mat['name']}) "
            . "จาก {$oldCached} เป็น {$ledgerSum} (ตรงกับ SUM(qty_change) ของ stock_ledger, "
            . "ส่วนต่างเดิม " . bcsub($oldCached, $ledgerSum, 3) . ") — cache ไม่ตรงกับ ledger "
            . "แปลว่ามีบั๊กที่ข้าม postLedger() เกิดขึ้นที่ไหนสักแห่ง ต้องตามหาสาเหตุต่อ"
        );

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** เหมือน fixMaterialMismatch() แต่สำหรับ material_lots.qty_remaining ของล็อตเดียว */
function fixLotMismatch(PDO $pdo, int $lotId): bool
{
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare("SELECT `material_id`, `lot_no`, `qty_remaining` FROM `material_lots` WHERE id = ? FOR UPDATE");
        $lock->execute([$lotId]);
        $lot = $lock->fetch(PDO::FETCH_ASSOC);
        if ($lot === false) {
            $pdo->rollBack();
            return false;
        }
        $oldCached = bcadd((string)$lot['qty_remaining'], '0', 3);

        $sum = $pdo->prepare("SELECT COALESCE(SUM(qty_change), 0) FROM `stock_ledger` WHERE lot_id = ?");
        $sum->execute([$lotId]);
        $ledgerSum = bcadd((string)$sum->fetchColumn(), '0', 3);

        if (bccomp($oldCached, $ledgerSum, 3) === 0) {
            $pdo->rollBack();
            return false;
        }

        // *** จุดเดียวในทั้งระบบนอกเหนือจาก postLedger() ที่ได้รับอนุญาตให้ UPDATE
        // material_lots.qty_remaining ตรง ๆ — เขียน cache ให้ตรงกับ ledger เท่านั้น ***
        $lotStatusStmt = $pdo->prepare("SELECT `lot_status` FROM `material_lots` WHERE id = ?");
        $lotStatusStmt->execute([$lotId]);
        $lotStatus = (string)($lotStatusStmt->fetchColumn() ?: 'available');
        $isAvailable = (bccomp($ledgerSum, '0', 3) > 0 && $lotStatus === 'available') ? 1 : 0;
        $upd = $pdo->prepare(
            "UPDATE `material_lots` SET `qty_remaining` = ?, `is_available` = ? WHERE id = ?"
        );
        $upd->execute([$ledgerSum, $isAvailable, $lotId]);

        $lotLabel = $lot['lot_no'] !== null && $lot['lot_no'] !== '' ? $lot['lot_no'] : "#{$lotId}";
        logAudit(
            'reconcile_fix',
            'material_lots',
            $lotId,
            "แก้ยอด qty_remaining ของล็อต \"{$lotLabel}\" (วัสดุรหัส {$lot['material_id']}) "
            . "จาก {$oldCached} เป็น {$ledgerSum} (ตรงกับ SUM(qty_change) ของ stock_ledger, "
            . "ส่วนต่างเดิม " . bcsub($oldCached, $ledgerSum, 3) . ") — cache ไม่ตรงกับ ledger "
            . "แปลว่ามีบั๊กที่ข้าม postLedger() เกิดขึ้นที่ไหนสักแห่ง ต้องตามหาสาเหตุต่อ"
        );

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// =============================================================================
// เริ่มทำงานจริง
// =============================================================================
$fix = in_array('--fix', $argv, true);

echo "=== KNHRE reconcile_stock — ตรวจความตรงกันของ cache ยอดคงเหลือกับ stock_ledger ===\n";
echo "โหมด: " . ($fix ? '--fix (แก้ cache ให้ตรงกับ ledger)' : 'รายงานอย่างเดียว') . "\n\n";

$matMismatches = findMaterialMismatches($pdo);
$whMatMismatches = findWarehouseMaterialMismatches($pdo);
$lotMismatches = findLotMismatches($pdo);

echo "ตรวจ materials.qty_on_hand: พบไม่ตรง " . count($matMismatches) . " รายการ\n";
foreach ($matMismatches as $m) {
    echo "  [ไม่ตรง] material id={$m['id']} code={$m['code']} ({$m['name']}): "
        . "cache={$m['cached']} ledger_sum={$m['ledger_sum']} diff={$m['diff']}\n";
}

echo "\nตรวจ warehouse_materials.qty_on_hand: พบไม่ตรง " . count($whMatMismatches) . " รายการ\n";
foreach ($whMatMismatches as $wm) {
    echo "  [ไม่ตรง] warehouse={$wm['warehouse_code']}(#{$wm['warehouse_id']}) material id={$wm['material_id']} code={$wm['code']}: "
        . "cache={$wm['cached']} ledger_sum={$wm['ledger_sum']} diff={$wm['diff']}\n";
}

echo "\nตรวจ material_lots.qty_remaining: พบไม่ตรง " . count($lotMismatches) . " รายการ\n";
foreach ($lotMismatches as $l) {
    $label = $l['lot_no'] !== null && $l['lot_no'] !== '' ? $l['lot_no'] : "#{$l['id']}";
    echo "  [ไม่ตรง] lot id={$l['id']} lot_no={$label} material_id={$l['material_id']}: "
        . "cache={$l['cached']} ledger_sum={$l['ledger_sum']} diff={$l['diff']}\n";
}

$totalMismatches = count($matMismatches) + count($whMatMismatches) + count($lotMismatches);

if ($totalMismatches === 0) {
    echo "\nไม่พบความไม่ตรงกัน — cache ทั้งหมดตรงกับ stock_ledger\n";
    exit(0);
}

if (!$fix) {
    echo "\nพบความไม่ตรงกันทั้งหมด {$totalMismatches} รายการ — รันด้วย --fix เพื่อแก้ cache ให้ตรงกับ ledger\n";
    exit(1);
}

// --fix: แก้ทีละแถว แต่ละแถวเป็นธุรกรรมของตัวเอง (แถวหนึ่งพังไม่ทำให้แถวอื่นที่แก้ไปแล้วเสียหาย)
echo "\n--fix: กำลังแก้ cache ให้ตรงกับ ledger ทีละรายการ...\n";
$fixedCount = 0;
foreach ($matMismatches as $m) {
    if (fixMaterialMismatch($pdo, $m['id'])) {
        echo "  [แก้แล้ว] material id={$m['id']} code={$m['code']}: {$m['cached']} -> {$m['ledger_sum']}\n";
        $fixedCount++;
    }
}
foreach ($whMatMismatches as $wm) {
    if (fixWarehouseMaterialMismatch($pdo, $wm['warehouse_id'], $wm['material_id'])) {
        echo "  [แก้แล้ว] warehouse={$wm['warehouse_code']} material id={$wm['material_id']} code={$wm['code']}: {$wm['cached']} -> {$wm['ledger_sum']}\n";
        $fixedCount++;
    }
}
foreach ($lotMismatches as $l) {
    if (fixLotMismatch($pdo, $l['id'])) {
        $label = $l['lot_no'] !== null && $l['lot_no'] !== '' ? $l['lot_no'] : "#{$l['id']}";
        echo "  [แก้แล้ว] lot id={$l['id']} lot_no={$label}: {$l['cached']} -> {$l['ledger_sum']}\n";
        $fixedCount++;
    }
}

echo "\nแก้ไปทั้งหมด {$fixedCount} รายการ (บันทึกลง audit_logs ทุกรายการ)\n";

// ตรวจซ้ำหลังแก้ — ต้องไม่เหลือความไม่ตรงกันแล้ว (เว้นแต่มีคนเขียนแทรกเข้ามาพอดีระหว่างนี้)
$remaining = count(findMaterialMismatches($pdo)) + count(findWarehouseMaterialMismatches($pdo)) + count(findLotMismatches($pdo));
if ($remaining > 0) {
    echo "\nยังเหลือความไม่ตรงกันอีก {$remaining} รายการหลังแก้ — โปรดรันสคริปต์นี้ซ้ำ\n";
    exit(1);
}

echo "ตรวจซ้ำแล้ว — cache ทั้งหมดตรงกับ stock_ledger\n";
exit(0);
