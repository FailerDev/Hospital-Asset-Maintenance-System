<?php
// tools/verify_asset_disposal.php — verifies createAssetDisposal()/decideAssetDisposal()/
// assetDisposalGet() ใน src/modules/assets/disposals.php ครอบคลุม 11 กรณีตาม
// .superpowers/sdd/C03-task2-brief.md
//
// สร้างครุภัณฑ์ทดสอบตรงด้วย SQL (asset_code ขึ้นต้น __disptest_) และผู้ใช้จริง 2 คน
// (userA ผู้สร้างคำขอ, userB ผู้อนุมัติ) — เทียบ current_no ของ doc_counters (disp)
// ก่อน/หลังการเรียกที่คาดว่าจะถูกปฏิเสธ เหมือนวิธีที่ tools/verify_requisitions.php ทำกับ req
//
// Run: /c/xampp/php/php.exe tools/verify_asset_disposal.php
require_once __DIR__ . '/../src/db_config.php';
require_once __DIR__ . '/../src/modules/assets/disposals.php';

class VerifyCheckFailed extends RuntimeException {}

function check(string $label, bool $cond): void {
    echo ($cond ? "PASS" : "FAIL") . " - {$label}\n";
    if (!$cond) throw new VerifyCheckFailed($label);
}

if (!$pdo) { echo "FAIL - no DB connection\n"; exit(1); }

const CODE_PREFIX = '__disptest_';

/**
 * ลบร่องรอยอนุมัติ/รายการย่อย/หัวใบจำหน่าย/ครุภัณฑ์ทดสอบทั้งหมด (ตาม asset_code ขึ้นต้น
 * __disptest_) เรียกทั้งก่อนเริ่มและตอนจบ — หาใบจำหน่ายที่เกี่ยวข้องจาก asset_id ของรายการย่อย
 * แทนการจด id เพื่อให้ cleanup ทำงานถูกต้องไม่ว่าสคริปต์จะตายกลางคันที่จุดไหนก็ตาม
 *
 * ลำดับการลบ (ต้องเรียงแบบนี้เพื่อไม่ชน FOREIGN KEY):
 *   1. approvals (entity_type='asset_disposal', entity_id IN รายการที่เจอ) — ไม่มี FK เชื่อม
 *      asset_disposals แต่ต้องจับ id ไว้ก่อนที่ข้อ 2 จะลบ asset_disposals ทิ้ง
 *   2. asset_disposals (พา asset_disposal_items ไปด้วยผ่าน ON DELETE CASCADE)
 *   3. assets (fk_assetdispitem_asset เป็น ON DELETE RESTRICT แต่ asset_disposal_items ถูกลบไปแล้ว
 *      ในข้อ 2 จึงลบ assets ได้ตามปกติ)
 */
function cleanupDisposalTestData(PDO $pdo): void {
    $stmt = $pdo->prepare("SELECT id FROM `assets` WHERE asset_code LIKE ?");
    $stmt->execute([CODE_PREFIX . '%']);
    $assetIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if ($assetIds) {
        $in = implode(',', array_fill(0, count($assetIds), '?'));

        $dispStmt = $pdo->prepare("SELECT DISTINCT disposal_id FROM `asset_disposal_items` WHERE asset_id IN ({$in})");
        $dispStmt->execute($assetIds);
        $dispIds = $dispStmt->fetchAll(PDO::FETCH_COLUMN);

        if ($dispIds) {
            $inD = implode(',', array_fill(0, count($dispIds), '?'));
            $pdo->prepare("DELETE FROM `approvals` WHERE entity_type = 'asset_disposal' AND entity_id IN ({$inD})")->execute($dispIds);
            $pdo->prepare("DELETE FROM `asset_disposals` WHERE id IN ({$inD})")->execute($dispIds);
        }

        $pdo->prepare("DELETE FROM `assets` WHERE id IN ({$in})")->execute($assetIds);
    }
}

/** สร้างครุภัณฑ์ทดสอบตรงๆ ด้วย SQL */
function makeDisposalTestAsset(PDO $pdo, string $suffix, string $status = 'ใช้งานได้', string $price = '50000.00'): int {
    $stmt = $pdo->prepare(
        "INSERT INTO `assets` (asset_code, name, category, responsible_person, status, price, received_date, life_years)
         VALUES (?, ?, 'office', 'ผู้ทดสอบ', ?, ?, CURDATE(), 0)"
    );
    $stmt->execute([CODE_PREFIX . $suffix, "ครุภัณฑ์ทดสอบจำหน่าย {$suffix}", $status, $price]);
    return (int)$pdo->lastInsertId();
}

function currentDocCounterNo(PDO $pdo, int $fyId, string $code): int {
    $stmt = $pdo->prepare("SELECT current_no FROM doc_counters WHERE fiscal_year_id = ? AND doc_type_code = ?");
    $stmt->execute([$fyId, $code]);
    $v = $stmt->fetchColumn();
    return $v === false ? 0 : (int)$v;
}

/**
 * หาผู้ใช้จริงอย่างน้อยสองคนที่มีสิทธิ์ทั้ง asset.asset.manage และ asset.disposal.approve
 * พร้อมกัน — ใช้ผู้ใช้จริงแทนการสร้างผู้ใช้ทดสอบใหม่ (recordDecision() ตรวจว่า approver_id
 * มีอยู่จริงในตาราง users)
 *
 * @return array{0:int,1:int} [userIdA, userIdB]
 */
function findTwoApproverUserIds(PDO $pdo): array {
    $stmt = $pdo->query(
        "SELECT DISTINCT u.id
         FROM `users` u
         JOIN `user_roles` ur ON ur.user_id = u.id
         JOIN `role_permissions` rp ON rp.role_id = ur.role_id
         JOIN `permissions` p ON p.id = rp.permission_id
         WHERE p.code IN ('asset.asset.manage','asset.disposal.approve')
         GROUP BY u.id
         HAVING COUNT(DISTINCT p.code) = 2
         ORDER BY u.id ASC
         LIMIT 2"
    );
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) < 2) {
        throw new RuntimeException(
            'ต้องมีผู้ใช้จริงอย่างน้อย 2 คนที่มีสิทธิ์ asset.asset.manage/asset.disposal.approve '
            . 'ครบทั้งสองสิทธิ์ เพื่อทดสอบกฎห้ามอนุมัติเอกสารของตนเอง (พบ ' . count($ids) . ' คน)'
        );
    }
    return [(int)$ids[0], (int)$ids[1]];
}

// เผื่อรันครั้งก่อนตายกลางคันแล้วเหลือขยะไว้ — เคลียร์ก่อนเริ่มเสมอ
cleanupDisposalTestData($pdo);

$anyFail = false;

try {
    $fyId = currentFiscalYearId();
    check('setup: มีปีงบประมาณปัจจุบัน', $fyId > 0);

    $dispType = docTypeByCode('disp');
    check('setup: doc_types มีชนิดเอกสาร disp', $dispType !== null);
    $docNoPattern = '/^' . preg_quote($dispType['prefix'], '/') . '\d{3}\/\d{4}$/u';

    [$userA, $userB] = findTwoApproverUserIds($pdo);
    echo "    -> ใช้ผู้ใช้จริงสองคนทดสอบ: userA={$userA} (ผู้สร้างคำขอ) userB={$userB} (ผู้อนุมัติ)\n";

    // -----------------------------------------------------------
    // ข้อ 1: createAssetDisposal() สร้างคำขอสำเร็จพร้อมจ่ายเลขที่เอกสารทันที
    // -----------------------------------------------------------
    $asset1 = makeDisposalTestAsset($pdo, '1', 'ใช้งานได้', '50000.00');
    check('setup: สร้างครุภัณฑ์ทดสอบ 1 สำเร็จ', $asset1 > 0);

    $disp1Id = createAssetDisposal(
        ['disposal_date' => date('Y-m-d'), 'disposal_type' => 'sale', 'reason' => 'ทดสอบข้อ 1', 'fiscal_year_id' => $fyId],
        [$asset1],
        $userA
    );
    check('1. createAssetDisposal คืน id ของ asset_disposals ที่สร้าง', $disp1Id > 0);

    $disp1 = assetDisposalGet($disp1Id);
    check('1. assetDisposalGet พบใบที่เพิ่งสร้าง', $disp1 !== null);
    echo "    -> doc_no ที่ได้จริง: {$disp1['doc_no']}\n";
    check('1. doc_no ไม่เป็น NULL และตรงรูปแบบ ' . $dispType['prefix'] . 'xxx/ปีงบ',
        $disp1['doc_no'] !== null && preg_match($docNoPattern, $disp1['doc_no']) === 1);
    check('1. status = pending', $disp1['status'] === 'pending');
    check('1. asset_disposal_items มี 1 รายการ', count($disp1['items']) === 1);
    $bookValueNow = assetBookValue($asset1);
    check('1. book_value_at_disposal ตรงกับ assetBookValue() ของครุภัณฑ์นั้น ณ ตอนนี้',
        bccomp($disp1['items'][0]['book_value_at_disposal'], $bookValueNow, 2) === 0);
    check('1. book_value_at_disposal = 50000.00 (ยังไม่เคยคิดค่าเสื่อม)',
        bccomp($disp1['items'][0]['book_value_at_disposal'], '50000.00', 2) === 0);

    // -----------------------------------------------------------
    // ข้อ 2: createAssetDisposal([]) (ไม่มีครุภัณฑ์) ถูกปฏิเสธ ไม่กินเลขที่เอกสาร
    // -----------------------------------------------------------
    $counterBefore2 = currentDocCounterNo($pdo, $fyId, 'disp');
    $threw2 = false;
    $exMsg2 = '';
    try {
        createAssetDisposal(
            ['disposal_date' => date('Y-m-d'), 'disposal_type' => 'sale', 'reason' => 'ทดสอบข้อ 2', 'fiscal_year_id' => $fyId],
            [],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw2 = true; $exMsg2 = $e->getMessage(); }
    $counterAfter2 = currentDocCounterNo($pdo, $fyId, 'disp');
    check('2. ไม่มีครุภัณฑ์ ถูกปฏิเสธด้วย InvalidArgumentException', $threw2);
    check('2. current_no ของ doc_counters (disp) ไม่ขยับเลย (ไม่กินเลขทิ้ง)', $counterAfter2 === $counterBefore2);
    echo "    -> ข้อความจริง: {$exMsg2} | current_no ก่อน={$counterBefore2} หลัง={$counterAfter2}\n";

    // -----------------------------------------------------------
    // ข้อ 3: disposal_type ที่ไม่ถูกต้อง ถูกปฏิเสธ ไม่กินเลขที่เอกสาร
    // -----------------------------------------------------------
    $asset3 = makeDisposalTestAsset($pdo, '3');
    $counterBefore3 = currentDocCounterNo($pdo, $fyId, 'disp');
    $threw3 = false;
    $exMsg3 = '';
    try {
        createAssetDisposal(
            ['disposal_date' => date('Y-m-d'), 'disposal_type' => 'bogus_type', 'reason' => 'ทดสอบข้อ 3', 'fiscal_year_id' => $fyId],
            [$asset3],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw3 = true; $exMsg3 = $e->getMessage(); }
    $counterAfter3 = currentDocCounterNo($pdo, $fyId, 'disp');
    check('3. disposal_type ไม่ถูกต้อง ถูกปฏิเสธด้วย InvalidArgumentException', $threw3);
    check('3. current_no ของ doc_counters (disp) ไม่ขยับเลย', $counterAfter3 === $counterBefore3);
    echo "    -> ข้อความจริง: {$exMsg3}\n";

    // -----------------------------------------------------------
    // ข้อ 4: ครุภัณฑ์ที่ status='จำหน่าย' อยู่แล้ว ถูกปฏิเสธ
    // -----------------------------------------------------------
    $asset4 = makeDisposalTestAsset($pdo, '4', 'จำหน่าย');
    $threw4 = false;
    $exMsg4 = '';
    try {
        createAssetDisposal(
            ['disposal_date' => date('Y-m-d'), 'disposal_type' => 'sale', 'reason' => 'ทดสอบข้อ 4', 'fiscal_year_id' => $fyId],
            [$asset4],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw4 = true; $exMsg4 = $e->getMessage(); }
    check('4. ครุภัณฑ์ที่จำหน่ายไปแล้ว ถูกปฏิเสธด้วย InvalidArgumentException', $threw4);
    check('4. ข้อความมีคำว่า "จำหน่ายไปแล้ว"', strpos($exMsg4, 'จำหน่ายไปแล้ว') !== false);
    echo "    -> ข้อความจริง: {$exMsg4}\n";

    // -----------------------------------------------------------
    // ข้อ 5: ยื่นขอจำหน่ายครุภัณฑ์ที่มีคำขอ pending ค้างอยู่แล้วซ้ำ ถูกปฏิเสธ
    // -----------------------------------------------------------
    $asset5 = makeDisposalTestAsset($pdo, '5');
    $disp5aId = createAssetDisposal(
        ['disposal_date' => date('Y-m-d'), 'disposal_type' => 'donation', 'reason' => 'ทดสอบข้อ 5 — คำขอแรก', 'fiscal_year_id' => $fyId],
        [$asset5],
        $userA
    );
    check('setup ข้อ 5: คำขอแรกสร้างสำเร็จ status = pending', assetDisposalGet($disp5aId)['status'] === 'pending');

    $threw5 = false;
    $exMsg5 = '';
    try {
        createAssetDisposal(
            ['disposal_date' => date('Y-m-d'), 'disposal_type' => 'destroy', 'reason' => 'ทดสอบข้อ 5 — คำขอซ้ำ', 'fiscal_year_id' => $fyId],
            [$asset5],
            $userA
        );
    } catch (InvalidArgumentException $e) { $threw5 = true; $exMsg5 = $e->getMessage(); }
    check('5. ยื่นซ้ำครุภัณฑ์ที่มีคำขอ pending ค้างอยู่ ถูกปฏิเสธด้วย InvalidArgumentException', $threw5);
    check('5. ข้อความมีคำว่า "รออนุมัติอยู่แล้ว"', strpos($exMsg5, 'รออนุมัติอยู่แล้ว') !== false);
    echo "    -> ข้อความจริง: {$exMsg5}\n";

    // -----------------------------------------------------------
    // ข้อ 6: decideAssetDisposal(approve) โดย userB (คนละคนกับผู้สร้าง) สำเร็จ
    // -----------------------------------------------------------
    $asset6 = makeDisposalTestAsset($pdo, '6');
    $disp6Id = createAssetDisposal(
        ['disposal_date' => date('Y-m-d'), 'disposal_type' => 'sale', 'reason' => 'ทดสอบข้อ 6', 'fiscal_year_id' => $fyId],
        [$asset6],
        $userA
    );
    decideAssetDisposal($disp6Id, 'approve', 'อนุมัติทดสอบข้อ 6', $userB);
    $after6 = assetDisposalGet($disp6Id);
    check('6. หลังอนุมัติ asset_disposals.status = approved', $after6['status'] === 'approved');
    $asset6Status = $pdo->query("SELECT status FROM assets WHERE id = {$asset6}")->fetchColumn();
    check('6. assets.status ของครุภัณฑ์ในคำขอเป็น จำหน่าย', $asset6Status === 'จำหน่าย');
    check('6. มีแถวใน approvals (entity_type=asset_disposal) 1 แถว decision=approve',
        count($after6['approvals']) === 1 && $after6['approvals'][0]['decision'] === 'approve'
        && $after6['approvals'][0]['entity_type'] === 'asset_disposal');

    // -----------------------------------------------------------
    // ข้อ 7: decideAssetDisposal() โดยผู้สร้างคำขอเอง (userA) ถูกปฏิเสธ
    // -----------------------------------------------------------
    $asset7 = makeDisposalTestAsset($pdo, '7');
    $disp7Id = createAssetDisposal(
        ['disposal_date' => date('Y-m-d'), 'disposal_type' => 'sale', 'reason' => 'ทดสอบข้อ 7 — ห้ามอนุมัติเอง', 'fiscal_year_id' => $fyId],
        [$asset7],
        $userA
    );
    $threw7 = false;
    $exClass7 = '';
    $exMsg7 = '';
    try {
        decideAssetDisposal($disp7Id, 'approve', 'พยายามอนุมัติเอง', $userA);
    } catch (Throwable $e) {
        $threw7 = true;
        $exClass7 = get_class($e);
        $exMsg7 = $e->getMessage();
    }
    check('7. ผู้สร้าง (userA) พยายามอนุมัติใบของตัวเอง ถูกปฏิเสธ', $threw7);
    check('7. exception ที่โยนคือ RuntimeException (จาก canApprove())', $exClass7 === 'RuntimeException');
    check('7. ข้อความมีคำว่า "ห้ามอนุมัติหรือไม่อนุมัติเอกสารที่ตนเองสร้าง"',
        strpos($exMsg7, 'ห้ามอนุมัติหรือไม่อนุมัติเอกสารที่ตนเองสร้าง') !== false);
    $after7a = assetDisposalGet($disp7Id);
    check('7. status ยังเป็น pending เหมือนเดิม', $after7a['status'] === 'pending');
    check('7. ยังไม่มีแถวใน approvals เลย', $after7a['approvals'] === []);
    echo "    -> ข้อความจริง: [{$exClass7}] {$exMsg7}\n";

    // -----------------------------------------------------------
    // ข้อ 8: decideAssetDisposal(reject) สำเร็จ — assets.status ไม่เปลี่ยนแปลง
    // -----------------------------------------------------------
    $asset8 = makeDisposalTestAsset($pdo, '8', 'ชำรุด');
    $asset8StatusBefore = $pdo->query("SELECT status FROM assets WHERE id = {$asset8}")->fetchColumn();
    $disp8Id = createAssetDisposal(
        ['disposal_date' => date('Y-m-d'), 'disposal_type' => 'destroy', 'reason' => 'ทดสอบข้อ 8 — ไม่อนุมัติ', 'fiscal_year_id' => $fyId],
        [$asset8],
        $userA
    );
    decideAssetDisposal($disp8Id, 'reject', 'ไม่อนุมัติทดสอบข้อ 8', $userB);
    $after8 = assetDisposalGet($disp8Id);
    check('8. หลังไม่อนุมัติ asset_disposals.status = rejected', $after8['status'] === 'rejected');
    $asset8StatusAfter = $pdo->query("SELECT status FROM assets WHERE id = {$asset8}")->fetchColumn();
    check('8. assets.status ของครุภัณฑ์ในคำขอ ไม่เปลี่ยนแปลง (ยังเป็นค่าเดิมก่อนยื่นขอ = ชำรุด)',
        $asset8StatusAfter === $asset8StatusBefore && $asset8StatusAfter === 'ชำรุด');

    // -----------------------------------------------------------
    // ข้อ 9: decideAssetDisposal() ตัดสินใจซ้ำรอบเดียวกัน ถูกปฏิเสธ
    // -----------------------------------------------------------
    $threw9a = false;
    $exClass9a = '';
    try {
        decideAssetDisposal($disp6Id, 'approve', 'พยายามอนุมัติซ้ำหลังจาก approve ไปแล้ว', $userB);
    } catch (RuntimeException $e) { $threw9a = true; $exClass9a = get_class($e); }
    check('9a. อนุมัติใบที่ approved ไปแล้วซ้ำ ถูกปฏิเสธด้วย RuntimeException', $threw9a && $exClass9a === 'RuntimeException');

    $threw9b = false;
    $exMsg9b = '';
    try {
        decideAssetDisposal($disp8Id, 'reject', 'พยายามไม่อนุมัติซ้ำหลังจาก reject ไปแล้ว', $userB);
    } catch (RuntimeException $e) { $threw9b = true; $exMsg9b = $e->getMessage(); }
    check('9b. ตัดสินใจใบที่ rejected ไปแล้วซ้ำ ถูกปฏิเสธด้วย RuntimeException', $threw9b);
    check('9. ข้อความมีคำว่า "ตัดสินใจซ้ำไม่ได้"', strpos($exMsg9b, 'ตัดสินใจซ้ำไม่ได้') !== false);
    echo "    -> ข้อความจริง (9b): {$exMsg9b}\n";

    // -----------------------------------------------------------
    // ข้อ 10: zero-trace บนความล้มเหลวกลางทาง (createAssetDisposal) — เรียกภายใน transaction
    // ที่ผู้เรียกเปิดเองแล้ว rollBack ทันที
    // -----------------------------------------------------------
    $asset10 = makeDisposalTestAsset($pdo, '10');
    $counterBefore10 = currentDocCounterNo($pdo, $fyId, 'disp');

    $pdo->beginTransaction();
    $disp10Id = createAssetDisposal(
        ['disposal_date' => date('Y-m-d'), 'disposal_type' => 'transfer', 'reason' => 'ทดสอบข้อ 10 — rollback', 'fiscal_year_id' => $fyId],
        [$asset10],
        $userA
    );
    check('setup ข้อ 10: createAssetDisposal ภายใน transaction ของผู้เรียกสำเร็จ (คืน id)', $disp10Id > 0);
    $pdo->rollBack();

    $counterAfter10 = currentDocCounterNo($pdo, $fyId, 'disp');
    $dispCount10 = (int)$pdo->query("SELECT COUNT(*) FROM asset_disposals WHERE id = {$disp10Id}")->fetchColumn();
    $itemCount10 = (int)$pdo->query("SELECT COUNT(*) FROM asset_disposal_items WHERE disposal_id = {$disp10Id}")->fetchColumn();
    check('10. หลัง rollBack ไม่มีแถวใน asset_disposals เหลืออยู่เลย', $dispCount10 === 0);
    check('10. หลัง rollBack ไม่มีแถวใน asset_disposal_items เหลืออยู่เลย', $itemCount10 === 0);
    check('10. current_no ของ doc_counters (disp) กลับไปเท่าเดิมก่อนเรียก (เลขที่ปลดปล่อยคืนตาม rollback)',
        $counterAfter10 === $counterBefore10);
    echo "    -> current_no ก่อน={$counterBefore10} หลัง rollback={$counterAfter10}\n";

    // -----------------------------------------------------------
    // ข้อ 11: zero-trace บนความล้มเหลวกลางทาง (decideAssetDisposal ตอนอนุมัติ) — คำขอมีครุภัณฑ์
    // 2 ชิ้น เรียกภายใน transaction ที่ผู้เรียกเปิดเองแล้ว rollBack ทันทีหลังเรียกสำเร็จ
    // -----------------------------------------------------------
    $asset11a = makeDisposalTestAsset($pdo, '11a', 'ใช้งานได้');
    $asset11b = makeDisposalTestAsset($pdo, '11b', 'ส่งซ่อม');
    $asset11aStatusBefore = $pdo->query("SELECT status FROM assets WHERE id = {$asset11a}")->fetchColumn();
    $asset11bStatusBefore = $pdo->query("SELECT status FROM assets WHERE id = {$asset11b}")->fetchColumn();

    $disp11Id = createAssetDisposal(
        ['disposal_date' => date('Y-m-d'), 'disposal_type' => 'sale', 'reason' => 'ทดสอบข้อ 11 — rollback ตอนอนุมัติ', 'fiscal_year_id' => $fyId],
        [$asset11a, $asset11b],
        $userA
    );
    check('setup ข้อ 11: คำขอมีครุภัณฑ์ 2 ชิ้น สร้างสำเร็จ status = pending', assetDisposalGet($disp11Id)['status'] === 'pending');

    $pdo->beginTransaction();
    decideAssetDisposal($disp11Id, 'approve', 'ทดสอบข้อ 11 — จะ rollback', $userB);
    // ตรวจว่า "ระหว่างธุรกรรม" มันอัปเดตสำเร็จจริง (ก่อน rollback) เพื่อยืนยันว่าการทดสอบนี้มีความหมาย
    $asset11aStatusMidTx = $pdo->query("SELECT status FROM assets WHERE id = {$asset11a}")->fetchColumn();
    check('setup ข้อ 11: ระหว่างธุรกรรม (ก่อน rollback) assets.status ของชิ้นแรกถูกอัปเดตเป็นจำหน่ายแล้วจริง',
        $asset11aStatusMidTx === 'จำหน่าย');
    $pdo->rollBack();

    $after11 = assetDisposalGet($disp11Id);
    check('11. หลัง rollBack asset_disposals.status ยังเป็น pending เดิม', $after11['status'] === 'pending');

    $asset11aStatusAfter = $pdo->query("SELECT status FROM assets WHERE id = {$asset11a}")->fetchColumn();
    $asset11bStatusAfter = $pdo->query("SELECT status FROM assets WHERE id = {$asset11b}")->fetchColumn();
    check('11. assets.status ของชิ้นแรก (ที่ "อัปเดตสำเร็จ" ไปแล้วในลูปก่อนชิ้นที่สอง) กลับเป็นค่าเดิมเป๊ะ',
        $asset11aStatusAfter === $asset11aStatusBefore);
    check('11. assets.status ของชิ้นที่สอง กลับเป็นค่าเดิมเป๊ะ',
        $asset11bStatusAfter === $asset11bStatusBefore);
    echo "    -> asset11a status ก่อน={$asset11aStatusBefore} หลัง rollback={$asset11aStatusAfter} | "
       . "asset11b status ก่อน={$asset11bStatusBefore} หลัง rollback={$asset11bStatusAfter}\n";

    $approvalsCount11 = (int)$pdo->query("SELECT COUNT(*) FROM approvals WHERE entity_type = 'asset_disposal' AND entity_id = {$disp11Id}")->fetchColumn();
    check('11. ไม่มีแถวใหม่ใน approvals สำหรับคำขอนี้', $approvalsCount11 === 0);

    echo "ALL CHECKS RAN\n";
} catch (VerifyCheckFailed $e) {
    $anyFail = true;
} finally {
    // rollBack ก่อนเสมอถ้ายังมี transaction ค้างอยู่ (เช่น exception กลางคันนอกเหนือจากที่ดักไว้แล้ว)
    // ต้องทำก่อน cleanup ไม่งั้น DELETE ของ cleanup จะกลายเป็นส่วนหนึ่งของ transaction ที่ค้างอยู่นั้นไปด้วย
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanupDisposalTestData($pdo);

    // ตรวจซ้ำว่าเหลือ 0 แถวจริง
    $leftAssets = (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE asset_code LIKE '" . CODE_PREFIX . "%'")->fetchColumn();
    $leftApprovals = (int)$pdo->query("SELECT COUNT(*) FROM approvals a WHERE a.entity_type = 'asset_disposal' AND NOT EXISTS (SELECT 1 FROM asset_disposals ad WHERE ad.id = a.entity_id)")->fetchColumn();
    echo "cleanup: assets เหลือ {$leftAssets} แถว (ต้องเป็น 0)\n";
    echo "cleanup: approvals(asset_disposal) กำพร้าเหลือ {$leftApprovals} แถว (ต้องเป็น 0)\n";
    if ($leftAssets !== 0 || $leftApprovals !== 0) {
        $anyFail = true;
        echo "FAIL - cleanup ไม่สมบูรณ์\n";
    }
}

exit($anyFail ? 1 : 0);
